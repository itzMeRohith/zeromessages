<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 30);
            $table->uuid('reference')->unique();
            $table->timestamp('collected_at')->nullable();
            $table->string('source')->nullable();
            $table->string('evidence_reference')->nullable();
            $table->string('verified_by')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'phone']);
        });
        Schema::create('crm_campaign_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('idempotency_key');
            $table->string('request_hash', 64);
            $table->foreignId('campaign_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_campaign_submissions');
        Schema::dropIfExists('marketing_consents');
    }
};
