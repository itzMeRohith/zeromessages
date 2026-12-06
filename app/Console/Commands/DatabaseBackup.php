<?php

namespace App\Console\Commands;

use App\Services\Deployment\DeploymentGuard;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class DatabaseBackup extends Command
{
    protected $signature = 'zeromsg:backup';

    protected $description = 'Create and verify a consistent SQLite snapshot with checksum and retention';

    public function handle(DeploymentGuard $guard): int
    {
        try {
            $this->line(json_encode($guard->backup(), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception::class === RuntimeException::class ? $exception->getMessage() : 'Database backup failed. No verified backup was published.');

            return self::FAILURE;
        }
    }
}
