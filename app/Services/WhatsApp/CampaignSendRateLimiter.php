<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class CampaignSendRateLimiter
{
    public const MAX_RETRIES = 3;

    public static function allow(int $accountId): bool
    {
        return self::cooldownSeconds($accountId) === 0
            && RateLimiter::attempt(
                'whatsapp-send:'.$accountId,
                max(1, (int) config('whatsapp.rate_limit.messages_per_second', 1)),
                fn (): bool => true,
                1,
            );
    }

    public static function cooldown(int $accountId, int $seconds): void
    {
        $seconds = max($seconds, self::cooldownSeconds($accountId));
        Cache::put('whatsapp-cooldown:'.$accountId, now()->addSeconds($seconds)->timestamp, $seconds);
    }

    public static function cooldownSeconds(int $accountId): int
    {
        return max(0, (int) Cache::get('whatsapp-cooldown:'.$accountId, 0) - now()->timestamp);
    }

    public static function retryDelay(int $retryCount): int
    {
        return min(600, 60 * (2 ** max(0, $retryCount - 1)));
    }
}
