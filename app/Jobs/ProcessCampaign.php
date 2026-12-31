<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Services\WhatsApp\CrmCampaignGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessCampaign implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Campaign $campaign,
    ) {}

    public function failed(?\Throwable $exception): void
    {
        if (! CrmCampaignGuard::applies($this->campaign)
            && ! $this->campaign->recipients()->whereNotNull('template_variables->prepared_components')->exists()) {
            return;
        }
        $this->campaign->recipients()->where('status', 'pending')->update([
            'status' => 'failed', 'error_message' => 'Campaign queue dispatch failed; manual reconciliation required',
        ]);
        $this->campaign->update([
            'status' => 'failed', 'failed_count' => $this->campaign->recipients()->where('status', 'failed')->count(),
        ]);
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $this->campaign->refresh();
        if ($this->campaign->status === 'paused') {
            Log::info("Campaign {$this->campaign->id} is paused, skipping");

            return;
        }

        $this->campaign->update([
            'status' => 'processing',
            'started_at' => $this->campaign->started_at ?? now(),
        ]);

        $batchSize = config('whatsapp.rate_limit.batch_size', 50);
        $batchDelay = config('whatsapp.rate_limit.batch_delay_seconds', 2);
        $messagesPerSecond = max(1, (int) config('whatsapp.rate_limit.messages_per_second', 1));

        $pendingRecipients = $this->campaign->recipients()
            ->where('status', 'pending')
            ->get();

        if ($pendingRecipients->isEmpty()) {
            if ($this->campaign->recipients()->where('status', 'processing')->exists()) {
                return;
            }
            $this->campaign->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            return;
        }

        $batches = $pendingRecipients->chunk($batchSize);

        $messageIndex = 0;
        foreach ($batches as $batchIndex => $batch) {
            foreach ($batch as $recipient) {
                $delaySeconds = max($batchIndex * $batchDelay, intdiv($messageIndex, $messagesPerSecond));
                $job = SendCampaignMessage::dispatch($this->campaign, $recipient)
                    ->delay(now()->addSeconds($delaySeconds));
                $messageIndex++;
                if (CrmCampaignGuard::applies($this->campaign)) {
                    $job->onConnection('database');
                }
            }
        }

        Log::info("Campaign {$this->campaign->id} dispatched", [
            'total_recipients' => $pendingRecipients->count(),
            'batches' => $batches->count(),
        ]);
    }
}
