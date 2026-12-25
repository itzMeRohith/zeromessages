<?php

namespace App\Services\WhatsApp;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\MarketingConsent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class CrmCampaignGuard
{
    public static function applies(Campaign $campaign): bool
    {
        return DB::table('crm_campaign_submissions')->where('campaign_id', $campaign->id)->exists();
    }

    public static function eligible(Campaign $campaign, CampaignRecipient $recipient): bool
    {
        $account = $campaign->whatsappAccount;
        $template = $campaign->messageTemplate;
        $consent = MarketingConsent::query()->where('tenant_id', $campaign->tenant_id)->where('phone', $recipient->phone_number)->first();

        return $account->status === 'active' && $account->tenant_id === $campaign->tenant_id
            && $template !== null && $template->tenant_id === $campaign->tenant_id
            && $template->whatsapp_account_id === $account->id && $template->isApproved()
            && strtoupper($template->category) === 'MARKETING' && ($consent?->eligible() ?? false);
    }

    public static function rateAllowed(Campaign $campaign): bool
    {
        return RateLimiter::attempt('crm-whatsapp:'.$campaign->whatsapp_account_id,
            max(1, (int) config('whatsapp.rate_limit.messages_per_second', 1)), fn (): bool => true, 1);
    }
}
