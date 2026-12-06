<?php

namespace App\Services\Deployment;

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DeploymentGuard
{
    public function __construct(private MountValidator $mounts) {}

    public function mount(): void
    {
        if (app()->isProduction() && ! config('deployment.require_persistent_storage')) {
            throw new RuntimeException('Production requires REQUIRE_PERSISTENT_STORAGE=true.');
        }
        if (config('deployment.require_persistent_storage')) {
            $this->mounts->validate(storage_path(), storage_path('app'));
        }
    }

    /** @return array{driver: string, path: string} */
    public function configuration(): array
    {
        if (! config('app.key')) {
            throw new RuntimeException('A permanent APP_KEY is required.');
        }
        $key = config('app.key');
        $decoded = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if (! is_string($decoded) || ! Encrypter::supported($decoded, config('app.cipher'))) {
            throw new RuntimeException('APP_KEY format is invalid for the configured cipher.');
        }
        $mode = config('deployment.mode');
        if (! in_array($mode, ['install', 'existing'], true)) {
            throw new RuntimeException('DEPLOYMENT_MODE must be install or existing.');
        }
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
            throw new RuntimeException('Unsupported production database driver.');
        }
        $path = (string) $connection->getDatabaseName();
        $raw = config('database.connections.'.config('database.default'));
        if ($driver === 'sqlite') {
            if (! empty($raw['url'])) {
                throw new RuntimeException('SQLite DB_URL is not supported. Unset it and use the canonical DB_DATABASE path.');
            }
            if (app()->isProduction() && $path !== storage_path('app/database.sqlite')) {
                throw new RuntimeException('Production SQLite DB_DATABASE must be storage/app/database.sqlite under the application root.');
            }
            if (is_link($path) || (is_dir(dirname($path)) && str_replace('\\', '/', realpath(dirname($path))) !== str_replace('\\', '/', dirname($path)))) {
                throw new RuntimeException('Database path must be canonical and must not traverse symbolic links.');
            }
            if (config('deployment.require_persistent_storage')) {
                $this->mounts->validate(storage_path(), $path);
            }
        } elseif (! empty($raw['url']) && config('deployment.explicit_database') && config('deployment.explicit_database') !== $path) {
            throw new RuntimeException('DB_URL and DB_DATABASE select different external databases.');
        }
        $this->mount();

        return ['driver' => $driver, 'path' => $path];
    }

    public function sqlite(): SqliteDatabase
    {
        $configuration = $this->configuration();
        if ($configuration['driver'] !== 'sqlite') {
            throw new RuntimeException('Built-in consistent backups support SQLite. Use verified database-native backup tooling for external databases.');
        }

        return new SqliteDatabase($configuration['path']);
    }

    /** @return array<string, mixed> */
    public function check(bool $integrity = true, bool $identity = true): array
    {
        $configuration = $this->configuration();
        if ($configuration['driver'] === 'sqlite') {
            $sqlite = new SqliteDatabase($configuration['path']);
            $pdo = $sqlite->validate($integrity);
            $installation = $identity ? $sqlite->identity($pdo, storage_path(), config('app.key'), config('deployment.installation_id')) : null;
        } else {
            try {
                DB::connection()->getPdo();
                foreach (SqliteDatabase::TABLES as $table) {
                    if (! Schema::hasTable($table)) {
                        throw new RuntimeException('External database application schema is incomplete.');
                    }
                }
                if (! DB::table('migrations')->exists()) {
                    throw new RuntimeException('External database has no Laravel migration history.');
                }
                $installation = $identity ? $this->externalIdentity() : null;
            } catch (Throwable $exception) {
                throw new RuntimeException($exception::class === RuntimeException::class ? $exception->getMessage() : 'External database connectivity or schema validation failed.');
            }
        }

        return ['driver' => $configuration['driver'], 'database_path' => $configuration['driver'] === 'sqlite' ? $configuration['path'] : null,
            'persistent_mount' => config('deployment.require_persistent_storage') ? 'verified' : 'not required outside production',
            'file_size' => $configuration['driver'] === 'sqlite' ? filesize($configuration['path']) : null,
            'integrity' => $integrity ? 'ok' : 'startup validation previously passed', 'installation_id' => $installation['id'] ?? null,
            'key_verified' => $identity, 'pending_migrations' => array_keys($this->pending())];
    }

    /** @return array<string, string> */
    public function pending(): array
    {
        $files = app('migrator')->getMigrationFiles(database_path('migrations'));
        $ran = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration')->all() : [];

        return array_diff_key($files, array_flip($ran));
    }

    public function start(): void
    {
        $configuration = $this->configuration();
        $install = config('deployment.mode') === 'install';
        if ($install) {
            if (! config('deployment.allow_initialization')) {
                throw new RuntimeException('Installation requires ALLOW_DATABASE_INITIALIZATION=true.');
            }
            if (file_exists(storage_path('.zeromsg-installation.json'))) {
                throw new RuntimeException('Installation marker already exists. Use existing mode.');
            }
            if ($configuration['driver'] === 'sqlite') {
                $handle = @fopen($configuration['path'], 'x');
                if (! $handle) {
                    throw new RuntimeException('Install refuses to overwrite any existing database, including an empty file.');
                }
                fclose($handle);
                chmod($configuration['path'], 0600);
            } elseif (Schema::getTables() !== []) {
                throw new RuntimeException('Install refuses to initialize a nonempty external database schema.');
            }
        } else {
            $this->check();
        }
        $pending = $this->pending();
        if ($pending) {
            if (! config('deployment.run_migrations')) {
                throw new RuntimeException('Pending migrations require an explicitly enabled reviewed migration deployment.');
            }
            $reviewed = json_decode((string) file_get_contents(database_path('reviewed-migrations.json')), true, 512, JSON_THROW_ON_ERROR);
            foreach ($pending as $name => $file) {
                if (! isset($reviewed[$name]) || ! hash_equals($reviewed[$name], hash('sha256', str_replace("\r\n", "\n", file_get_contents($file))))) {
                    throw new RuntimeException('Pending migration is unreviewed or changed. Review and update database/reviewed-migrations.json.');
                }
            }
            if (! $install) {
                if (! config('deployment.backup.before_migration')) {
                    throw new RuntimeException('Pending migrations require DATABASE_BACKUP_BEFORE_MIGRATION=true.');
                }
                $this->backup();
            }
            try {
                $exitCode = Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
            } catch (Throwable) {
                throw new RuntimeException('Forward migration failed. Startup stopped; preserve database and pre-migration backup for offline recovery.');
            }
            if ($exitCode !== 0) {
                throw new RuntimeException('Forward migration failed. Startup stopped; preserve database and pre-migration backup for offline recovery.');
            }
        }
        if ($install) {
            $this->adopt(config('deployment.installation_id') ?: (string) Str::uuid(), false);
        }
        $this->check();
        (new SqliteDatabase(''))->atomicJson(config('deployment.readiness_file'), [
            'installation_id' => $this->installationId(), 'database' => hash('sha256', $configuration['driver'].':'.$configuration['path']),
        ]);
    }

    public function installationId(): string
    {
        $marker = json_decode((string) @file_get_contents(storage_path('.zeromsg-installation.json')), true);

        return $marker['id'] ?? '';
    }

    public function ready(): void
    {
        $configuration = $this->configuration();
        $ready = json_decode((string) @file_get_contents(config('deployment.readiness_file')), true);
        if (($ready['installation_id'] ?? null) !== $this->installationId() || empty($ready['installation_id'])
            || ($ready['database'] ?? null) !== hash('sha256', $configuration['driver'].':'.$configuration['path'])) {
            throw new RuntimeException('Deployment readiness validation has not completed.');
        }
        $this->check(false);
        if ($this->pending()) {
            throw new RuntimeException('Required database migrations are pending.');
        }
    }

    public function adopt(string $id, bool $legacyBackup = true): void
    {
        $configuration = $this->configuration();
        $this->check(true, false);
        if (! preg_match('/^[a-zA-Z0-9_-]{8,100}$/', $id) || (config('deployment.installation_id') && config('deployment.installation_id') !== $id)) {
            throw new RuntimeException('Explicit installation identifier is invalid or conflicts with DATABASE_INSTALLATION_ID.');
        }
        foreach (DB::table('whatsapp_accounts')->select('access_token', 'app_secret')->cursor() as $account) {
            foreach (['access_token', 'app_secret'] as $field) {
                $payload = json_decode(base64_decode($account->{$field} ?? '', true) ?: '', true);
                if (is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac'])) {
                    try {
                        Crypt::decryptString($account->{$field});
                    } catch (Throwable) {
                        throw new RuntimeException('APP_KEY cannot decrypt existing Meta credentials. Adoption stopped.');
                    }
                }
            }
        }
        if ($configuration['driver'] === 'sqlite') {
            $sqlite = new SqliteDatabase($configuration['path']);
            if ($legacyBackup && ! file_exists(storage_path('.zeromsg-installation.json'))) {
                $sqlite->locked(storage_path(), function () use ($sqlite): void {
                    $directory = config('deployment.backup.path');
                    $this->backupLocation($directory);
                    if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
                        throw new RuntimeException('Cannot create legacy adoption backup directory.');
                    }
                    $file = $directory.'/legacy-before-adoption-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.sqlite';
                    $pdo = $sqlite->validate();
                    $pdo->exec('VACUUM INTO '.$pdo->quote($file));
                    chmod($file, 0600);
                    (new SqliteDatabase($file))->validate();
                    $sqlite->atomicJson($file.'.json', ['sha256' => hash_file('sha256', $file), 'purpose' => 'pre-adoption; offline legacy recovery only']);
                });
            }
            $sqlite->adopt(storage_path(), config('app.key'), $id);
        } else {
            $identity = ['id' => $id, 'key_check' => SqliteDatabase::keyCheck(config('app.key'), $id)];
            if (Schema::hasTable('zeromsg_installation')) {
                $existing = (array) DB::table('zeromsg_installation')->where('singleton', 1)->first(['installation_id as id', 'key_check']);
                if ($existing !== $identity) {
                    throw new RuntimeException('External database installation identity conflicts.');
                }
            } else {
                Schema::create('zeromsg_installation', function ($table): void {
                    $table->integer('singleton')->primary();
                    $table->string('installation_id', 100);
                    $table->string('key_check', 64);
                });
                DB::table('zeromsg_installation')->insert(['singleton' => 1, 'installation_id' => $id, 'key_check' => $identity['key_check']]);
            }
            (new SqliteDatabase(''))->atomicJson(storage_path('.zeromsg-installation.json'), $identity);
        }
    }

    /** @return array<string, string> */
    private function externalIdentity(): array
    {
        $row = (array) DB::table('zeromsg_installation')->where('singleton', 1)->first(['installation_id as id', 'key_check']);
        $marker = json_decode((string) @file_get_contents(storage_path('.zeromsg-installation.json')), true);
        if ($row !== $marker || empty($row['id']) || (config('deployment.installation_id') && config('deployment.installation_id') !== $row['id'])
            || ! hash_equals($row['key_check'], SqliteDatabase::keyCheck(config('app.key'), $row['id']))) {
            throw new RuntimeException('External database installation identity or APP_KEY does not match.');
        }

        return $row;
    }

    public function backupLocation(string $directory): void
    {
        if (config('deployment.require_persistent_storage')) {
            $this->mounts->validate(storage_path(), $directory);
        }
        $ancestor = $directory;
        while (! file_exists($ancestor) && dirname($ancestor) !== $ancestor) {
            $ancestor = dirname($ancestor);
        }
        if (str_replace('\\', '/', realpath($ancestor)) !== str_replace('\\', '/', $ancestor) || str_contains($directory, '/../') || str_contains($directory, '/./')) {
            throw new RuntimeException('Backup path must be canonical without symbolic links.');
        }
    }

    /** @return array<string, mixed> */
    public function backup(): array
    {
        $sqlite = $this->sqlite();
        $directory = config('deployment.backup.path');
        $this->backupLocation($directory);

        return $sqlite->backup($directory, storage_path(), config('app.key'), config('deployment.installation_id'), config('deployment.backup.retention_days'));
    }

    /** @return array<string, mixed> */
    public function diagnose(): array
    {
        try {
            $result = ['valid' => true, ...$this->check()];
        } catch (Throwable $exception) {
            $raw = config('database.connections.'.config('database.default'), []);

            return ['valid' => false, 'driver' => $raw['driver'] ?? 'unknown',
                'database_path' => ($raw['driver'] ?? '') === 'sqlite' && empty($raw['url']) ? ($raw['database'] ?? null) : null,
                'persistent_mount' => 'not verified', 'file_size' => null, 'integrity' => 'not verified',
                'installation_id' => $this->installationId(), 'table_counts' => [],
                'error' => $exception::class === RuntimeException::class ? $exception->getMessage() : 'Database validation failed.'];
        }
        $counts = [];
        foreach (SqliteDatabase::TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return [...$result, 'table_counts' => $counts];
    }
}
