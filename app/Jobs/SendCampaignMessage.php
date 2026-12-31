<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\SystemNotification;
use App\Services\WhatsApp\CrmCampaignGuard;
use App\Services\WhatsApp\WhatsAppCloudApi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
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
    public int $tries = 3;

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
    ) {
        if ($this->usesRecipientClaim()) {
            $this->tries = 0;
        }
    }

    public function middleware(): array
    {
        $lockPrefix = $this->recipient->hasPreparedTemplateComponents() ? 'campaign-recipient:' : 'crm-recipient:';

        return $this->usesRecipientClaim()
            ? [(new WithoutOverlapping($lockPrefix.$this->recipient->id))->shared()->releaseAfter(5)->expireAfter(180)]
            : [];
    }

    public function retryUntil(): ?\DateTimeInterface
    {
        if ($this->recipient->hasPreparedTemplateComponents()) {
            return now()->addDay();
        }

        return CrmCampaignGuard::applies($this->campaign) ? $this->campaign->created_at->copy()->addDay() : null;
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
            if ($isCrm && ! CrmCampaignGuard::rateAllowed($this->campaign)) {
                $this->release(1);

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
            ]);

            // Update campaign counter
            $this->campaign->increment('sent_count');

            $this->checkCampaignCompletion();

        } catch (\Exception $e) {
            Log::error('Failed to send campaign message', [
                'campaign_id' => $this->campaign->id,
                'recipient_id' => $this->recipient->id,
                'error' => 'Meta message request failed',
            ]);

            $this->recipient->update([
                'status' => 'failed',
                'error_message' => 'Meta message request failed',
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
        if (! $this->usesRecipientClaim()) {
            return;
        }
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
