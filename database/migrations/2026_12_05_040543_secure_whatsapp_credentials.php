<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('whatsapp_accounts')->whereNotNull('phone_number_id')->groupBy('phone_number_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Resolve duplicate WhatsApp phone number connections before migrating. No accounts were deleted.');
        }
        Schema::table('whatsapp_accounts', function (Blueprint $table): void {
            $table->text('app_secret')->nullable()->change();
            $table->string('webhook_subscription_status')->default('pending');
            $table->unique('phone_number_id');
        });
        Schema::table('message_templates', function (Blueprint $table): void {
            $table->string('parameter_format')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table): void {
            $table->dropUnique(['phone_number_id']);
            $table->dropColumn('webhook_subscription_status');
        });
        Schema::table('message_templates', fn (Blueprint $table) => $table->dropColumn('parameter_format'));
    }
};
