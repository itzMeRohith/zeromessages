<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Fillable(['tenant_id', 'phone', 'reference', 'collected_at', 'source', 'evidence_reference', 'verified_by', 'opted_out_at'])]
class MarketingConsent extends Model
{
    protected function casts(): array
    {
        return ['collected_at' => 'datetime', 'opted_out_at' => 'datetime'];
    }

    public function eligible(): bool
    {
        return $this->collected_at !== null && $this->collected_at->lte(now())
            && filled($this->evidence_reference) && filled($this->verified_by) && $this->opted_out_at === null;
    }

    public static function suppress(int $tenantId, string $phone): void
    {
        static::query()->upsert([
            'tenant_id' => $tenantId, 'phone' => $phone, 'reference' => (string) Str::uuid(),
            'opted_out_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ], ['tenant_id', 'phone'], ['opted_out_at', 'updated_at']);
    }
}
