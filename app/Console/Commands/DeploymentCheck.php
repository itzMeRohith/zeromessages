<?php

namespace App\Console\Commands;

use App\Services\Deployment\DeploymentGuard;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class DeploymentCheck extends Command
{
    protected $signature = 'zeromsg:deployment {action=diagnose : mount, start, check, ready, diagnose or adopt} {--installation-id=} {--confirm-adoption : Confirm this database and APP_KEY belong to the intended installation}';

    protected $description = 'Validate persistent storage, database integrity and installation identity without exposing data';

    public function handle(DeploymentGuard $guard): int
    {
        try {
            $action = $this->argument('action');
            $result = match ($action) {
                'mount' => $guard->mount(),
                'start' => $guard->start(),
                'check' => $guard->check(),
                'ready' => $guard->ready(),
                'diagnose' => $guard->diagnose(),
                'adopt' => $this->adopt($guard),
                default => throw new RuntimeException('Unknown deployment safety action.'),
            };
            $this->line(json_encode($result ?? ['status' => 'ok', 'action' => $action], JSON_THROW_ON_ERROR));

            return isset($result['valid']) && ! $result['valid'] ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception::class === RuntimeException::class ? $exception->getMessage() : 'Deployment validation failed. Check database availability, permissions and reviewed migrations. No services were started.');

            return self::FAILURE;
        }
    }

    private function adopt(DeploymentGuard $guard): void
    {
        if (! $this->option('confirm-adoption') || ! $this->option('installation-id')) {
            throw new RuntimeException('Offline adoption requires --installation-id and --confirm-adoption after administrator verification and stopping all writers.');
        }
        $guard->adopt($this->option('installation-id'));
    }
}
