<?php

require dirname(__DIR__).'/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
if ((getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? null)) === 'production') {
    fwrite(STDERR, 'Developer installation and demo scripts are disabled in production. Use the guarded container entrypoint.'.PHP_EOL);
    exit(1);
}
