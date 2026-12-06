<?php

/** Offline only: never boots Laravel or starts application services. */
require dirname(__DIR__).'/vendor/autoload.php';

use App\Services\Deployment\MountValidator;
use App\Services\Deployment\SqliteDatabase;

$options = getopt('', ['backup:', 'storage:', 'database:', 'installation-id:', 'confirm-replace:', 'writers-stopped']);
try {
    foreach (['backup', 'storage', 'installation-id', 'confirm-replace'] as $option) {
        if (empty($options[$option])) {
            throw new RuntimeException('Explicit --backup, --storage, --installation-id and --confirm-replace are required.');
        }
    }
    if (! isset($options['writers-stopped']) || $options['confirm-replace'] !== $options['installation-id']) {
        throw new RuntimeException('Stop the Swarm service and all other writers; pass --writers-stopped and --confirm-replace=INSTALLATION_ID.');
    }
    $storage = realpath($options['storage']);
    if (! $storage || $storage !== rtrim($options['storage'], '/')) {
        throw new RuntimeException('Storage must be an existing canonical absolute path.');
    }
    $database = $options['database'] ?? $storage.'/app/database.sqlite';
    if ($database !== $storage.'/app/database.sqlite') {
        throw new RuntimeException('Restore target must be the persistent storage/app/database.sqlite path.');
    }
    (new MountValidator)->validate($storage, $database);
    $key = getenv('APP_KEY') ?: '';
    if ($key === '') {
        throw new RuntimeException('Supply the original APP_KEY through the environment, never command arguments.');
    }
    $archive = (new SqliteDatabase($database))->restore($options['backup'], $storage, $key, $options['installation-id']);
    fwrite(STDOUT, json_encode(['status' => 'restored', 'preserved_database_directory' => $archive], JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, ($exception::class === RuntimeException::class ? $exception->getMessage() : 'Offline restore failed. Keep all writers stopped; preserve the database, backup and recovery directory.').PHP_EOL);
    exit(1);
}
