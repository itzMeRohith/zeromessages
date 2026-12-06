<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('message_templates')->select('whatsapp_account_id', 'name', 'language')
            ->groupBy('whatsapp_account_id', 'name', 'language')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate template identities exist. Reconcile their campaign references before adding the unique index.');
        }
        Schema::table('message_templates', function (Blueprint $table): void {
            $table->unique(['whatsapp_account_id', 'name', 'language'], 'message_templates_account_name_language_unique');
        });
    }

    public function down(): void
    {
        Schema::table('message_templates', function (Blueprint $table): void {
            $table->dropUnique('message_templates_account_name_language_unique');
        });
    }
};
