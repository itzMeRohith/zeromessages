<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\WhatsApp\TemplateSynchronizer;
use Illuminate\Console\Command;

class SyncWhatsAppTemplates extends Command
{
    protected $signature = 'whatsapp:sync-templates {--tenant= : Limit synchronization to a tenant ID}';

    protected $description = 'Verify connected accounts and import complete Meta template definitions';

    public function handle(TemplateSynchronizer $synchronizer): int
    {
        $failed = false;
        Tenant::query()->when($this->option('tenant'), fn ($query, $id) => $query->whereKey($id))
            ->whereHas('whatsappAccounts', fn ($query) => $query->where('status', 'active'))
            ->eachById(function (Tenant $tenant) use ($synchronizer, &$failed): void {
                $result = $synchronizer->sync($tenant);
                $this->line(json_encode(['tenant_id' => $tenant->id, ...$result], JSON_THROW_ON_ERROR));
                $failed = $failed || ! $result['success'];
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
