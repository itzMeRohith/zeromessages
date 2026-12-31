<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\SystemNotification;
use App\Services\WhatsApp\CampaignSendRateLimiter;
use App\Services\WhatsApp\CrmCampaignGuard;
use App\Services\WhatsApp\WhatsAppCloudApi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class SendCampaignMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 0;

    /**
     * The number of seconds to wait before retrying.
     */
    public int $backoff = 10;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Campaign $campaign,
        public CampaignRecipient $recipient,
    ) {}

    public function middleware(): array
    {
        $lockPrefix = $this->recipient->hasPreparedTemplateComponents() ? 'campaign-recipient:' : 'crm-recipient:';

        return $this->usesRecipientClaim()
            ? [(new WithoutOverlapping($lockPrefix.$this->recipient->id))->shared()->releaseAfter(5)->expireAfter(180)]
            : [];
    }

    public function retryUntil(): ?\DateTimeInterface
    {
        return now()->addDay();
    }

    protected function usesRecipientClaim(): bool
    {
        return $this->recipient->hasPreparedTemplateComponents() || CrmCampaignGuard::applies($this->campaign);
    }

    /**
     * Execute the job.
     */
    public function handle(WhatsAppCloudApi $whatsAppApi): void
    {
        $isCrm = CrmCampaignGuard::applies($this->campaign);
        $hasPreparedComponents = $this->recipient->hasPreparedTemplateComponents();
        $usesRecipientClaim = $isCrm || $hasPreparedComponents;

        if ($usesRecipientClaim) {
            $this->campaign->refresh();
            $this->recipient->refresh();
            if ($this->recipient->status === 'processing') {
                $this->recipient->update(['status' => 'failed', 'error_message' => 'Previous worker result unknown; reconcile before resending']);
                $this->campaign->increment('failed_count');
                $this->checkCampaignCompletion();

                return;
            }
            if ($this->campaign->status === 'paused' || $this->recipient->status !== 'pending') {
                return;
            }
            if ($this->job !== null && ! ($this->job instanceof SyncJob) && ! CampaignSendRateLimiter::allow($this->campaign->whatsapp_account_id)) {
                $this->release(max(1, CampaignSendRateLimiter::cooldownSeconds($this->campaign->whatsapp_account_id)));

                return;
            }
            $claimed = CampaignRecipient::query()->whereKey($this->recipient->id)->where('status', 'pending')->update(['status' => 'processing']);
            if (! $claimed) {
                return;
            }
            $this->recipient->refresh();
            if ($isCrm && ! CrmCampaignGuard::eligible($this->campaign, $this->recipient)) {
                $this->recipient->update(['status' => 'failed', 'error_message' => 'Consent, suppression, account or template eligibility changed before dispatch']);
                $this->campaign->increment('failed_count');
                $this->checkCampaignCompletion();

                return;
            }
        }
        // Skip if campaign is paused or recipient already processed
        if (! $usesRecipientClaim && ($this->campaign->status === 'paused' || $this->recipient->status !== 'pending')) {
            return;
        }

        if (! $usesRecipientClaim && $this->job !== null && ! ($this->job instanceof SyncJob) && ! CampaignSendRateLimiter::allow($this->campaign->whatsapp_account_id)) {
            $this->release(max(1, CampaignSendRateLimiter::cooldownSeconds($this->campaign->whatsapp_account_id)));

            return;
        }

        $account = $this->campaign->whatsappAccount;

        try {
            if ($hasPreparedComponents && ($account?->status !== 'active' || ! $this->campaign->messageTemplate?->isApproved())) {
                throw new \RuntimeException('Account or template is no longer available.');
            }

            // Configure custom token if account has one (Embedded Signup)
            if ($account->access_token) {
                $whatsAppApi->withToken($account->access_token);
            }

            if ($this->campaign->message_type === 'direct' && $this->campaign->direct_image_path !== null) {
                $path = Storage::disk('local')->path($this->campaign->direct_image_path);
                $file = new UploadedFile($path, basename($path), null, null, true);
                $mediaId = $whatsAppApi->uploadMedia($account->phone_number_id, $file, $file->getClientOriginalName());
                $response = $whatsAppApi->sendMediaMessage(
                    $account->phone_number_id,
                    $this->recipient->phone_number,
                    'image',
                    $mediaId,
                    $file->getClientOriginalName(),
                    $this->campaign->direct_message_body,
                );
            } elseif ($this->campaign->message_type === 'direct') {
                $response = $whatsAppApi->sendTextMessage(
                    $account->phone_number_id,
                    $this->recipient->phone_number,
                    $this->campaign->direct_message_body ?? '',
                );
            } else {
                $response = $this->sendTemplateMessage($whatsAppApi, $account->phone_number_id);
            }

            $messageId = $response->json('messages.0.id');
            if (! $response->successful() || ! is_string($messageId) || $messageId === '') {
                throw new \RuntimeException('Meta acceptance missing');
            }

            $this->recipient->update([
                'status' => 'sent',
                'whatsapp_message_id' => $messageId,
                'sent_at' => now(),
                'error_message' => null,
            ]);

            // Update campaign counter
            $this->campaign->increment('sent_count');

            $this->checkCampaignCompletion();

        } catch (\Exception $e) {
            if ($e instanceof RequestException && (int) $e->response->json('error.code') === 130429
                && $this->recipient->rate_limit_retry_count < CampaignSendRateLimiter::MAX_RETRIES) {
                $retryCount = $this->recipient->rate_limit_retry_count + 1;
                $delay = CampaignSendRateLimiter::retryDelay($retryCount);
                CampaignSendRateLimiter::cooldown($this->campaign->whatsapp_account_id, $delay);
                $this->recipient->update([
                    'status' => 'pending',
                    'rate_limit_retry_count' => $retryCount,
                    'error_message' => 'WhatsApp rate limit hit; retry scheduled.',
                ]);
                if ($this->job instanceof SyncJob) {
                    self::dispatch($this->campaign, $this->recipient)->onConnection('database')->delay(now()->addSeconds($delay));
                } else {
                    $this->release($delay);
                }

                return;
            }

            Log::error('Failed to send campaign message', [
                'campaign_id' => $this->campaign->id,
                'recipient_id' => $this->recipient->id,
                'error' => 'Meta message request failed',
            ]);

            $this->recipient->update([
                'status' => 'failed',
                'error_message' => $e instanceof RequestException && (int) $e->response->json('error.code') === 130429
                    ? 'WhatsApp rate limit hit (130429); retries exhausted.'
                    : 'Meta message request failed',
            ]);

            $this->campaign->increment('failed_count');

            // Check if campaign is completed after failure
            $this->checkCampaignCompletion();
        }
    }

    /**
     * Send a templated WhatsApp campaign message.
     */
    public function failed(?\Throwable $exception): void
    {
        $changed = CampaignRecipient::query()->whereKey($this->recipient->id)->whereIn('status', ['pending', 'processing'])
            ->update(['status' => 'failed', 'error_message' => 'Queue delivery failed or result unknown; manual reconciliation required']);
        if ($changed) {
            $this->campaign->increment('failed_count');
            $this->checkCampaignCompletion();
        }
    }

    protected function sendTemplateMessage(WhatsAppCloudApi $whatsAppApi, string $phoneNumberId): Response
    {
        $template = $this->campaign->messageTemplate;
        $variables = $this->recipient->template_variables ?? [];
        $components = $this->recipient->hasPreparedTemplateComponents()
            ? $variables['prepared_components']
            : ($variables === [] ? [] : $template->getTemplateComponents($variables));

        if ($this->campaign->direct_image_path !== null) {
            $path = Storage::disk('local')->path($this->campaign->direct_image_path);
            $file = new UploadedFile($path, basename($path), null, null, true);
            $mediaId = $whatsAppApi->uploadMedia($phoneNumberId, $file, $file->getClientOriginalName());
            $components = array_values(array_filter($components, fn (array $component): bool => $component['type'] !== 'header'));
            array_unshift($components, [
                'type' => 'header',
                'parameters' => [['type' => 'image', 'image' => ['id' => $mediaId]]],
            ]);
        }

        return $whatsAppApi->sendTemplateMessage(
            $phoneNumberId,
            $this->recipient->phone_number,
            $template->name,
            $template->language,
            $components,
        );
    }

    /**
     * Calculate the cost for this message based on country pricing.
     */
    protected function calculateCost(): float
    {
        // Default fallback cost
        return 0.05;
    }

    /**
     * Check if the campaign has finished processing all recipients.
     */
    protected function checkCampaignCompletion(): void
    {
        $campaign = $this->campaign->fresh();

        if (! $campaign || $campaign->status !== 'processing') {
            return;
        }

        if ($campaign->hasProcessedAllRecipients()) {
            $campaign->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            // Notify if failures occurred
            if ($campaign->failed_count > 0) {
                SystemNotification::create([
                    'tenant_id' => $campaign->tenant_id,
                    'title' => 'فشل جزئي أو كلي في إرسال الحملة',
                    'message' => "اكتملت الحملة \"{$campaign->name}\" مع فشل إرسال {$campaign->failed_count} رسالة من أصل {$campaign->total_recipients}.",
                    'type' => 'error',
                ]);
            }
        }
    }
}
