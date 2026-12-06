<?php

return [
    'explicit_database' => env('DB_DATABASE'),
    'readiness_file' => sys_get_temp_dir().'/zeromsg-ready.json',
    'mode' => env('DEPLOYMENT_MODE', 'existing'),
    'allow_initialization' => (bool) env('ALLOW_DATABASE_INITIALIZATION', false),
    'require_persistent_storage' => (bool) env('REQUIRE_PERSISTENT_STORAGE', env('APP_ENV') === 'production'),
    'installation_id' => env('DATABASE_INSTALLATION_ID'),
    'run_migrations' => (bool) env('RUN_MIGRATIONS', false),
    'backup' => [
        'enabled' => (bool) env('DATABASE_BACKUP_ENABLED', true),
        'before_migration' => (bool) env('DATABASE_BACKUP_BEFORE_MIGRATION', true),
        'path' => env('DATABASE_BACKUP_PATH', storage_path('backups')),
        'retention_days' => (int) env('DATABASE_BACKUP_RETENTION_DAYS', 30),
    ],
];
