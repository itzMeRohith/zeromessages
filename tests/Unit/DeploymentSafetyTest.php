<?php

use App\Services\Deployment\DeploymentGuard;
use App\Services\Deployment\MountValidator;
use App\Services\Deployment\SqliteDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->root = str_replace('\\', '/', sys_get_temp_dir()).'/zeromsg-safety-'.bin2hex(random_bytes(8));
    mkdir($this->root.'/app', 0700, true);
    $this->app->useStoragePath($this->root);
    $this->key = 'base64:'.base64_encode(str_repeat('s', 32));
    $this->id = 'synthetic-installation';
    config(['app.key' => $this->key, 'database.default' => 'deployment_test',
        'database.connections.deployment_test' => ['driver' => 'sqlite', 'database' => $this->root.'/app/database.sqlite', 'foreign_key_constraints' => true],
        'deployment.mode' => 'existing', 'deployment.allow_initialization' => false,
        'deployment.require_persistent_storage' => false, 'deployment.installation_id' => $this->id,
        'deployment.run_migrations' => true, 'deployment.backup.before_migration' => true,
        'deployment.backup.path' => $this->root.'/backups', 'deployment.backup.retention_days' => 30,
        'deployment.readiness_file' => $this->root.'/ready.json']);
});

afterEach(function () {
    DB::purge('deployment_test');
    if (str_starts_with($this->root, str_replace('\\', '/', sys_get_temp_dir()).'/zeromsg-safety-')) {
        File::deleteDirectory($this->root);
    }
});

function installSyntheticDatabase(object $test): DeploymentGuard
{
    config(['deployment.mode' => 'install', 'deployment.allow_initialization' => true]);
    $guard = app(DeploymentGuard::class);
    $guard->start();
    config(['deployment.mode' => 'existing', 'deployment.allow_initialization' => false]);

    return $guard;
}

test('mount validation accepts bind mounts and named volumes but rejects unsafe coverings', function (string $root, string $filesystem) {
    $info = "1 0 0:1 / / rw - overlay overlay rw\n2 1 8:1 $root /var/www/html/storage rw - $filesystem /dev/sda1 rw\n";
    expect((new MountValidator)->validate('/var/www/html/storage', '/var/www/html/storage/app/database.sqlite', $info)['target'])->toBe('/var/www/html/storage');
})->with([['/srv/zeromsg/storage', 'ext4'], ['/var/lib/docker/volumes/zeromsg/_data', 'xfs']]);

test('missing readonly ephemeral nested and wrong production mounts fail', function (string $info, string $database) {
    expect(fn () => (new MountValidator)->validate('/var/www/html/storage', $database, $info))->toThrow(RuntimeException::class);
})->with([
    ['1 0 0:1 / / rw - overlay overlay rw', '/var/www/html/storage/app/database.sqlite'],
    ['2 1 8:1 /data /var/www/html/storage ro - ext4 /dev/sda1 rw', '/var/www/html/storage/app/database.sqlite'],
    ['2 1 8:1 /data /var/www/html/storage rw - tmpfs tmpfs rw', '/var/www/html/storage/app/database.sqlite'],
    ["2 1 8:1 /data /var/www/html/storage rw - ext4 /dev/sda1 rw\n3 2 8:1 /other /var/www/html/storage/app rw - ext4 /dev/sda1 rw", '/var/www/html/storage/app/database.sqlite'],
    ['2 1 8:1 /data /var/www/html/storage rw - ext4 /dev/sda1 rw', '/var/www/html/database/database.sqlite'],
]);

test('mount parser decodes escaped path names', function () {
    $info = '2 1 8:1 /data /persistent\\040storage rw - ext4 /dev/sda1 rw';
    expect((new MountValidator)->validate('/persistent storage', '/persistent storage/app', $info)['target'])->toBe('/persistent storage');
});

test('missing zero-byte and corrupt databases refuse startup without replacement', function (string $kind) {
    $path = config('database.connections.deployment_test.database');
    if ($kind !== 'missing') {
        file_put_contents($path, $kind === 'empty' ? '' : str_repeat('corrupt', 100));
    }
    $before = file_exists($path) ? hash_file('sha256', $path) : null;
    expect(fn () => app(DeploymentGuard::class)->start())->toThrow(RuntimeException::class);
    expect(file_exists($path) ? hash_file('sha256', $path) : null)->toBe($before);
})->with(['missing', 'empty', 'corrupt']);

test('first installation requires explicit authorization and never overwrites an existing database', function () {
    config(['deployment.mode' => 'install']);
    expect(fn () => app(DeploymentGuard::class)->start())->toThrow(RuntimeException::class, 'ALLOW_DATABASE_INITIALIZATION');
    $guard = installSyntheticDatabase($this);
    expect($guard->check()['installation_id'])->toBe($this->id)->and($guard->pending())->toBe([]);
    config(['deployment.mode' => 'install', 'deployment.allow_initialization' => true]);
    expect(fn () => $guard->start())->toThrow(RuntimeException::class, 'marker');
});

test('existing startup repeated migrations and uploaded files preserve all synthetic records', function () {
    $guard = installSyntheticDatabase($this);
    DB::table('tenants')->insert(['name' => 'Synthetic tenant', 'email' => 'synthetic@example.test', 'status' => 'active']);
    file_put_contents($this->root.'/app/upload.txt', 'persistent upload');
    $before = DB::table('tenants')->first();
    $guard->start();
    $guard->start();
    $guard->ready();
    expect(DB::table('tenants')->first())->toEqual($before)->and(file_get_contents($this->root.'/app/upload.txt'))->toBe('persistent upload');
});

test('identity key and installation mismatch refuse startup', function (string $failure) {
    $guard = installSyntheticDatabase($this);
    match ($failure) {
        'id' => config(['deployment.installation_id' => 'other-installation']),
        'key' => config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]),
        'missing_key' => config(['app.key' => '']),
        'database_id' => DB::table('zeromsg_installation')->update(['installation_id' => 'unrelated-installation']),
        'marker' => unlink($this->root.'/.zeromsg-installation.json'),
    };
    expect(fn () => $guard->start())->toThrow(RuntimeException::class);
})->with(['id', 'key', 'missing_key', 'marker', 'database_id']);

test('legacy adoption is explicit backed up and bound to database identity', function () {
    $guard = installSyntheticDatabase($this);
    unlink($this->root.'/.zeromsg-installation.json');
    DB::statement('DROP TABLE zeromsg_installation');
    $this->artisan('zeromsg:deployment', ['action' => 'adopt', '--installation-id' => $this->id])->assertFailed();
    $this->artisan('zeromsg:deployment', ['action' => 'adopt', '--installation-id' => $this->id, '--confirm-adoption' => true])->assertSuccessful();
    expect(glob($this->root.'/backups/legacy-*.sqlite'))->toHaveCount(1);
    $guard->check();
});

test('verified snapshots include WAL writes preserve newest backup and support offline atomic restoration', function () {
    $guard = installSyntheticDatabase($this);
    DB::statement('PRAGMA journal_mode = WAL');
    DB::table('tenants')->insert(['name' => 'Before backup', 'email' => 'restore@example.test']);
    $backup = $guard->backup();
    expect(hash_file('sha256', $backup['file']))->toBe($backup['sha256']);
    DB::table('tenants')->update(['name' => 'After backup']);
    DB::disconnect('deployment_test');
    $database = new SqliteDatabase($this->root.'/app/database.sqlite');
    $archive = $database->restore($backup['file'], $this->root, $this->key, $this->id);
    expect(is_file($archive.'/database.sqlite'))->toBeTrue()->and(DB::table('tenants')->value('name'))->toBe('Before backup');
    $guard->check();
    $old = $backup['file'];
    touch($old, time() - 40 * 86400);
    $new = $guard->backup();
    expect(is_file($old))->toBeFalse()->and(is_file($new['file']))->toBeTrue();
});

test('backup failures and concurrent operations fail clearly without publishing snapshots', function () {
    $guard = installSyntheticDatabase($this);
    config(['deployment.backup.path' => $this->root.'/app/database.sqlite/invalid']);
    $this->artisan('zeromsg:backup')->assertFailed();
    config(['deployment.backup.path' => $this->root.'/backups']);
    $lock = fopen($this->root.'/.zeromsg-database.lock', 'c');
    flock($lock, LOCK_EX);
    expect(fn () => $guard->backup())->toThrow(RuntimeException::class, 'Another database');
    flock($lock, LOCK_UN);
    fclose($lock);
});

test('backup checksum and foreign identity failures leave active database untouched', function () {
    $guard = installSyntheticDatabase($this);
    $backup = $guard->backup();
    $database = new SqliteDatabase($this->root.'/app/database.sqlite');
    $before = hash_file('sha256', $database->path);
    file_put_contents($backup['file'], 'bad snapshot');
    expect(fn () => $database->restore($backup['file'], $this->root, $this->key, $this->id))->toThrow(RuntimeException::class);
    expect(hash_file('sha256', $database->path))->toBe($before);
});

test('diagnostics contain counts and identifiers without customer data or credentials', function () {
    $guard = installSyntheticDatabase($this);
    DB::table('tenants')->insert(['name' => 'Private customer', 'email' => 'private@example.test']);
    $diagnostics = $guard->diagnose();
    expect($diagnostics['table_counts']['tenants'])->toBe(1)->and(json_encode($diagnostics))->not->toContain('Private customer', 'private@example.test', $this->key);
});

test('production path and DB_URL conflicts cannot select a fallback database', function () {
    $this->app['env'] = 'production';
    config(['deployment.require_persistent_storage' => true]);
    config(['database.connections.deployment_test.database' => $this->root.'/wrong.sqlite']);
    DB::purge('deployment_test');
    expect(fn () => app(DeploymentGuard::class)->configuration())->toThrow(RuntimeException::class, 'Production SQLite');
});

test('external connection configuration is preserved without a SQLite fallback', function (string $driver, int $port) {
    config(['database.default' => 'external_test', 'deployment.explicit_database' => 'synthetic',
        'database.connections.external_test' => ['driver' => $driver, 'host' => '127.0.0.1', 'port' => $port, 'database' => 'synthetic', 'username' => 'synthetic', 'password' => 'synthetic']]);
    $configuration = app(DeploymentGuard::class)->configuration();
    expect($configuration)->toBe(['driver' => $driver, 'path' => 'synthetic'])->and(is_file($this->root.'/app/database.sqlite'))->toBeFalse();
    DB::purge('external_test');
})->with([['mysql', 3306], ['pgsql', 5432], ['mariadb', 3306]]);

test('public production readiness returns only a sanitized failure', function () {
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'logging.default' => 'null']);
    $this->getJson('/up')->assertStatus(500)->assertDontSee($this->root)->assertDontSee($this->key);
});

test('pre-migration snapshot failures stop migrations and keep records', function () {
    $guard = installSyntheticDatabase($this);
    DB::table('tenants')->insert(['name' => 'Keep tenant', 'email' => 'keep@example.test']);
    $last = array_key_last(app('migrator')->getMigrationFiles(database_path('migrations')));
    DB::table('migrations')->where('migration', $last)->delete();
    config(['deployment.backup.path' => $this->root.'/app/database.sqlite/blocked']);
    $this->artisan('zeromsg:deployment', ['action' => 'start'])->assertFailed();
    expect(DB::table('tenants')->value('name'))->toBe('Keep tenant')->and($guard->pending())->toHaveKey($last);
});

test('failed forward migrations retain a verified pre-migration snapshot and stop readiness', function () {
    $guard = installSyntheticDatabase($this);
    DB::table('tenants')->insert(['name' => 'Keep tenant', 'email' => 'migration@example.test']);
    $last = array_key_last(app('migrator')->getMigrationFiles(database_path('migrations')));
    DB::table('migrations')->where('migration', $last)->delete();
    // Reapplying the existing unique-index migration fails rather than deleting records.
    $this->artisan('zeromsg:deployment', ['action' => 'start'])->assertFailed();
    expect(glob($this->root.'/backups/zeromsg-*.sqlite'))->toHaveCount(1)
        ->and(DB::table('tenants')->value('name'))->toBe('Keep tenant');
    expect(fn () => $guard->ready())->toThrow(RuntimeException::class);
});

test('diagnostics fail safely for a missing database and SQLite URLs are rejected', function () {
    $this->artisan('zeromsg:deployment', ['action' => 'diagnose'])->assertFailed();
    expect(app(DeploymentGuard::class)->diagnose())->toMatchArray(['valid' => false, 'driver' => 'sqlite', 'table_counts' => []]);
    config(['database.connections.deployment_test.url' => 'sqlite:///:memory:']);
    DB::purge('deployment_test');
    expect(fn () => app(DeploymentGuard::class)->configuration())->toThrow(RuntimeException::class, 'DB_URL');
});

test('missing application schema and read-only database files are refused', function () {
    $path = $this->root.'/app/database.sqlite';
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('CREATE TABLE empty_table (id INTEGER)');
    $pdo = null;
    expect(fn () => (new SqliteDatabase($path))->validate())->toThrow(RuntimeException::class, 'schema');
    chmod($path, 0400);
    clearstatcache(true, $path);
    expect(fn () => (new SqliteDatabase($path))->validate())->toThrow(RuntimeException::class);
    chmod($path, 0600);
});

test('unreviewed pending migrations cannot bypass the manifest or trigger writes', function () {
    installSyntheticDatabase($this);
    $guard = Mockery::mock(DeploymentGuard::class, [new MountValidator])->makePartial();
    $guard->shouldReceive('pending')->andReturn(['unreviewed_migration' => database_path('migrations/0001_01_01_000000_create_users_table.php')]);
    expect(fn () => $guard->start())->toThrow(RuntimeException::class, 'unreviewed');
    expect(glob($this->root.'/backups/zeromsg-*.sqlite'))->toBe([]);
});

test('developer setup lifecycle guard refuses production before key generation', function () {
    $process = new Process([PHP_BINARY, database_path('guard-local-install.php')], base_path(), ['APP_ENV' => 'production']);
    $process->run();
    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('disabled in production');
});

test('valid SQLite headers do not hide internal database corruption', function () {
    installSyntheticDatabase($this);
    DB::disconnect('deployment_test');
    $path = $this->root.'/app/database.sqlite';
    $file = fopen($path, 'r+b');
    fseek($file, 100);
    fwrite($file, "\0");
    fclose($file);
    expect(fn () => (new SqliteDatabase($path))->validate())->toThrow(RuntimeException::class);
});

test('conflicting external URL and database selections fail without opening SQLite', function () {
    config(['database.default' => 'url_test', 'deployment.explicit_database' => 'intended_database',
        'database.connections.url_test' => ['driver' => 'mysql', 'url' => 'mysql://synthetic:synthetic@127.0.0.1/unintended_database', 'database' => 'intended_database']]);
    expect(fn () => app(DeploymentGuard::class)->configuration())->toThrow(RuntimeException::class, 'DB_URL and DB_DATABASE');
    expect(file_exists($this->root.'/app/database.sqlite'))->toBeFalse();
    DB::purge('url_test');
});
