<?php

namespace App\Services\Deployment;

use PDO;
use Pdo\Sqlite;
use RuntimeException;
use Throwable;

/** SQLite operations shared by Artisan and the offline recovery script. */
class SqliteDatabase
{
    public const TABLES = ['password_reset_tokens', 'passkeys', 'migrations', 'tenants', 'users', 'whatsapp_accounts', 'message_templates', 'contacts', 'contact_groups',
        'contact_group_memberships', 'whatsapp_chats', 'whatsapp_messages', 'campaigns', 'campaign_recipients', 'automation_flows',
        'api_keys', 'outgoing_webhooks', 'system_notifications', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    public function __construct(public string $path) {}

    public function connect(): PDO
    {
        clearstatcache(true, $this->path);
        if (! is_file($this->path) || is_link($this->path) || filesize($this->path) === 0) {
            throw new RuntimeException('SQLite database is missing, empty, or a symbolic link. Refusing initialization.');
        }
        if (! is_readable($this->path) || ! is_writable($this->path) || ! is_writable(dirname($this->path))) {
            throw new RuntimeException('Application user cannot read/write the SQLite database and sidecar directory.');
        }
        $file = fopen($this->path, 'rb');
        $header = fread($file, 100);
        fclose($file);
        if (strlen($header) < 100 || substr($header, 0, 16) !== "SQLite format 3\0" || ! in_array(ord($header[18]), [1, 2], true) || ! in_array(ord($header[19]), [1, 2], true)) {
            throw new RuntimeException('SQLite database header or format is invalid.');
        }
        try {
            $pdo = new PDO('sqlite:'.$this->path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, (PHP_VERSION_ID >= 80500 ? Sqlite::ATTR_OPEN_FLAGS : PDO::SQLITE_ATTR_OPEN_FLAGS) => (PHP_VERSION_ID >= 80500 ? Sqlite::OPEN_READWRITE : PDO::SQLITE_OPEN_READWRITE)]);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $pdo->exec('PRAGMA synchronous = FULL');

            return $pdo;
        } catch (Throwable) {
            throw new RuntimeException('SQLite database cannot be opened safely.');
        }
    }

    public function validate(bool $integrity = true): PDO
    {
        $pdo = $this->connect();
        try {
            if ($integrity && $pdo->query('PRAGMA quick_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']) {
                throw new RuntimeException;
            }
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
            if (array_diff(self::TABLES, $tables) || ! $pdo->query("SELECT COUNT(*) FROM migrations WHERE migration = '0001_01_01_000000_create_users_table'")->fetchColumn()) {
                throw new RuntimeException('SQLite application schema or Laravel migration history is incomplete.');
            }
            foreach (['migrations' => ['migration', 'batch'], 'users' => ['id', 'tenant_id', 'email', 'password'],
                'whatsapp_accounts' => ['id', 'tenant_id', 'waba_id', 'phone_number_id', 'access_token', 'app_secret'],
                'message_templates' => ['id', 'tenant_id', 'whatsapp_account_id', 'name', 'language', 'status', 'components'],
                'whatsapp_messages' => ['id', 'whatsapp_chat_id', 'body'], 'api_keys' => ['id', 'tenant_id', 'key']] as $table => $columns) {
                $actual = $pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_COLUMN, 1);
                if (array_diff($columns, $actual)) {
                    throw new RuntimeException('SQLite application schema is incomplete.');
                }
            }
        } catch (Throwable $exception) {
            throw new RuntimeException($exception::class === RuntimeException::class && $exception->getMessage() !== ''
                ? $exception->getMessage() : 'SQLite integrity check or schema validation failed.');
        }

        return $pdo;
    }

    public static function keyCheck(string $key, string $id): string
    {
        if ($key === '') {
            throw new RuntimeException('A permanent APP_KEY is required.');
        }

        return hash_hmac('sha256', 'zeromsg-installation:'.$id, $key);
    }

    /** @return array{id: string, key_check: string} */
    public function identity(PDO $pdo, string $storage, string $key, ?string $expectedId = null): array
    {
        try {
            $marker = json_decode((string) @file_get_contents($storage.'/.zeromsg-installation.json'), true, 512, JSON_THROW_ON_ERROR);
            $database = $pdo->query('SELECT installation_id AS id, key_check FROM zeromsg_installation WHERE singleton = 1')->fetch(PDO::FETCH_ASSOC);
            if (! is_array($marker) || ! $database || $marker !== $database || ($expectedId && $marker['id'] !== $expectedId)
                || ! hash_equals($marker['key_check'], self::keyCheck($key, $marker['id']))) {
                throw new RuntimeException;
            }

            return $marker;
        } catch (Throwable) {
            throw new RuntimeException('Installation identity or APP_KEY does not match. Explicit offline adoption is required for legacy databases.');
        }
    }

    public function adopt(string $storage, string $key, string $id): void
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{8,100}$/', $id)) {
            throw new RuntimeException('Installation identifier must contain 8-100 letters, digits, underscores or hyphens.');
        }
        $this->locked($storage, function () use ($storage, $key, $id): void {
            $pdo = $this->validate();
            $marker = $storage.'/.zeromsg-installation.json';
            $existing = $pdo->query("SELECT name FROM sqlite_master WHERE name='zeromsg_installation'")->fetchColumn();
            $identity = ['id' => $id, 'key_check' => self::keyCheck($key, $id)];
            if (file_exists($marker)) {
                $this->identity($pdo, $storage, $key, $id);

                return;
            }
            if ($existing) {
                $row = $pdo->query('SELECT installation_id AS id, key_check FROM zeromsg_installation WHERE singleton=1')->fetch(PDO::FETCH_ASSOC);
                if ($row !== $identity) {
                    throw new RuntimeException('Database already belongs to another installation or key.');
                }
            } else {
                $pdo->beginTransaction();
                $pdo->exec('CREATE TABLE zeromsg_installation (singleton INTEGER PRIMARY KEY CHECK(singleton=1), installation_id VARCHAR(100) NOT NULL, key_check VARCHAR(64) NOT NULL)');
                $statement = $pdo->prepare('INSERT INTO zeromsg_installation VALUES (1, ?, ?)');
                $statement->execute([$id, $identity['key_check']]);
                $pdo->commit();
            }
            $this->atomicJson($marker, $identity);
        });
    }

    /** @return array<string, mixed> */
    public function backup(string $directory, string $storage, string $key, ?string $expectedId = null, int $retentionDays = 30): array
    {
        return $this->locked($storage, function () use ($directory, $storage, $key, $expectedId, $retentionDays): array {
            $pdo = $this->validate();
            $identity = $this->identity($pdo, $storage, $key, $expectedId);
            if ((! is_dir($directory) && ! mkdir($directory, 0700, true)) || ! is_writable($directory) || is_link($directory)) {
                throw new RuntimeException('Persistent backup directory is unavailable or not writable.');
            }
            $directory = rtrim($directory, '/\\');
            $filename = $directory.'/zeromsg-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.sqlite';
            $temporary = $filename.'.partial';
            try {
                $pdo->exec('VACUUM INTO '.$pdo->quote($temporary));
                chmod($temporary, 0600);
                (new self($temporary))->validate();
                $metadata = ['version' => 1, 'created_at' => gmdate(DATE_ATOM), 'installation_id' => $identity['id'],
                    'sha256' => hash_file('sha256', $temporary), 'size' => filesize($temporary), 'method' => 'VACUUM INTO'];
                $this->syncFile($temporary);
                if (! rename($temporary, $filename)) {
                    throw new RuntimeException;
                }
                $this->atomicJson($filename.'.json', $metadata);
                $this->prune($directory, $retentionDays, $filename, $identity['id']);

                return ['file' => $filename, ...$metadata];
            } catch (Throwable) {
                @unlink($temporary);
                throw new RuntimeException('Consistent database backup failed; migrations must not proceed.');
            }
        });
    }

    private function prune(string $directory, int $days, string $latest, string $installationId): void
    {
        if ($days < 1) {
            return;
        }
        foreach (glob($directory.'/zeromsg-*.sqlite') ?: [] as $file) {
            if ($file === $latest || filemtime($file) >= time() - $days * 86400) {
                continue;
            }
            $metadata = json_decode((string) @file_get_contents($file.'.json'), true);
            if (($metadata['installation_id'] ?? null) === $installationId && isset($metadata['sha256'])
                && hash_equals($metadata['sha256'], hash_file('sha256', $file))) {
                @unlink($file);
                @unlink($file.'.json');
            }
        }
    }

    public function restore(string $backup, string $storage, string $key, string $installationId): string
    {
        return $this->locked($storage, function () use ($backup, $storage, $key, $installationId): string {
            if (realpath($backup) === realpath($this->path)) {
                throw new RuntimeException('Restore source must be a separate explicit backup.');
            }
            $metadata = json_decode((string) @file_get_contents($backup.'.json'), true);
            if (! is_file($backup) || ($metadata['installation_id'] ?? null) !== $installationId
                || ! isset($metadata['sha256']) || ! hash_equals($metadata['sha256'], hash_file('sha256', $backup))) {
                throw new RuntimeException('Backup metadata, checksum or installation identity is invalid.');
            }
            $source = (new self($backup))->validate();
            $row = $source->query('SELECT installation_id AS id, key_check FROM zeromsg_installation WHERE singleton=1')->fetch(PDO::FETCH_ASSOC);
            $marker = json_decode((string) @file_get_contents($storage.'/.zeromsg-installation.json'), true);
            if ($row !== $marker || ($row['id'] ?? null) !== $installationId || ! hash_equals($row['key_check'], self::keyCheck($key, $installationId))) {
                throw new RuntimeException('Restore would change installation identity or APP_KEY.');
            }
            $temporary = $this->path.'.restore-'.bin2hex(random_bytes(6));
            $source->exec('VACUUM INTO '.$source->quote($temporary));
            $source = null;
            chmod($temporary, 0600);
            (new self($temporary))->validate();
            $this->syncFile($temporary);
            $archive = $storage.'/recovery-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
            if (! mkdir($archive, 0700)) {
                throw new RuntimeException('Cannot preserve the current database.');
            }
            if (is_link($this->path)) {
                throw new RuntimeException('Database target must not be a symbolic link.');
            }
            if (is_file($this->path)) {
                if (PHP_OS_FAMILY !== 'Windows') {
                    if (! chown($temporary, fileowner($this->path)) || ! chgrp($temporary, filegroup($this->path))) {
                        throw new RuntimeException('Cannot preserve database ownership. Restore aborted before replacement.');
                    }
                }
                if (! copy($this->path, $archive.'/database.sqlite') || ! hash_equals(hash_file('sha256', $this->path), hash_file('sha256', $archive.'/database.sqlite'))) {
                    throw new RuntimeException('Cannot preserve current database; restore aborted.');
                }
                chmod($archive.'/database.sqlite', 0600);
                $this->syncFile($archive.'/database.sqlite');
            }
            $preserved = [];
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                $original = $this->path.$suffix;
                $saved = $archive.'/database.sqlite'.$suffix;
                if (! is_file($original)) {
                    continue;
                }
                if ($suffix !== '' && (! copy($original, $saved) || ! hash_equals(hash_file('sha256', $original), hash_file('sha256', $saved)))) {
                    throw new RuntimeException('Cannot preserve SQLite sidecars. Restore aborted before replacement.');
                }
                chmod($saved, 0600);
                $this->syncFile($saved);
                $preserved[basename($saved)] = hash_file('sha256', $saved);
            }
            $this->atomicJson($archive.'/recovery.json', ['created_at' => gmdate(DATE_ATOM), 'installation_id' => $installationId, 'sha256' => $preserved]);
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                if (file_exists($this->path.$suffix) && ! unlink($this->path.$suffix)) {
                    throw new RuntimeException('Cannot remove stale sidecars. Keep writers stopped; the complete original recovery set has been preserved.');
                }
            }
            if (! rename($temporary, $this->path)) {
                throw new RuntimeException('Atomic restore failed. Keep writers stopped; recover the preserved database and sidecars.');
            }
            $this->validate();

            return $archive;
        });
    }

    /** @template T @param callable(): T $callback @return T */
    public function locked(string $storage, callable $callback): mixed
    {
        $file = $storage.'/.zeromsg-database.lock';
        if (is_link($file)) {
            throw new RuntimeException('Unsafe database lock path.');
        }
        $handle = @fopen($file, 'c');
        if (! $handle || ! flock($handle, LOCK_EX | LOCK_NB)) {
            if ($handle) {
                fclose($handle);
            }
            throw new RuntimeException('Another database backup, adoption or restoration is running.');
        }
        chmod($file, 0600);
        $previousMask = umask(0077);
        try {
            return $callback();
        } finally {
            umask($previousMask);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @param array<string, mixed> $data */
    public function atomicJson(string $path, array $data): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.partial';
        if (file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX) === false) {
            throw new RuntimeException('Cannot write database operation metadata.');
        }
        chmod($temporary, 0600);
        $this->syncFile($temporary);
        if (! rename($temporary, $path)) {
            throw new RuntimeException('Cannot publish database operation metadata.');
        }
    }

    private function syncFile(string $path): void
    {
        $handle = fopen($path, 'r+b');
        if (! fsync($handle)) {
            fclose($handle);
            throw new RuntimeException('Cannot flush database backup to disk.');
        }
        fclose($handle);
    }
}
