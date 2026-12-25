<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessCampaign;
use App\Models\Campaign;
use App\Models\MarketingConsent;
use App\Models\MessageTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CrmMarketingController extends Controller
{
    public function accounts(Request $request): JsonResponse
    {
        return response()->json($request->attributes->get('tenant')->whatsappAccounts()
            ->where('status', 'active')->get(['id', 'waba_id', 'phone_number_id', 'phone_number', 'display_name', 'quality_rating', 'messaging_limit_tier']));
    }

    public function templates(Request $request, ?string $id = null): JsonResponse
    {
        $request->validate(['waba_id' => ['required', 'string', 'max:100']]);
        $templates = $request->attributes->get('tenant')->messageTemplates()->with('whatsappAccount')
            ->where('status', 'approved')->where('category', 'MARKETING')
            ->whereHas('whatsappAccount', fn ($query) => $query->where('waba_id', $request->input('waba_id'))->where('status', 'active'));
        if ($id !== null) {
            return response()->json($this->templateData($templates->findOrFail($id)));
        }

        return response()->json($templates->get()->map(fn (MessageTemplate $template): array => $this->templateData($template)));
    }

    /** @return array<string, mixed> */
    private function templateData(MessageTemplate $template): array
    {
        return [
            'id' => $template->id, 'name' => $template->name, 'language' => $template->language,
            'category' => $template->category, 'status' => $template->status,
            'waba_id' => $template->whatsappAccount->waba_id,
            'whatsapp_account_id' => $template->whatsapp_account_id,
            'components' => $template->components,
        ];
    }

    public function checkConsents(Request $request): JsonResponse
    {
        $data = $request->validate(['phones' => ['required', 'array', 'min:1', 'max:1000'], 'phones.*' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/']]);
        $records = MarketingConsent::query()->where('tenant_id', $request->attributes->get('tenant')->id)
            ->whereIn('phone', $data['phones'])->get()->keyBy('phone');

        return response()->json(collect($data['phones'])->unique()->values()->map(function (string $phone) use ($records): array {
            $consent = $records->get($phone);

            return ['phone' => $phone, 'eligible' => $consent?->eligible() ?? false,
                'reference' => $consent?->reference, 'source' => $consent?->source,
                'collected_at' => $consent?->collected_at?->toIso8601String()];
        }));
    }

    public function consent(Request $request): JsonResponse
    {
        $request->merge(['phones' => [$request->input('phone')]]);

        return response()->json($this->checkConsents($request)->getData(true)[0]);
    }

    public function storeConsent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
            'collected_at' => ['required', 'date', 'before_or_equal:now'],
            'source' => ['required', 'string', 'max:255'],
            'evidence_reference' => ['required', 'string', 'max:255'],
            'verified_by' => ['required', 'string', 'max:255'],
            'evidence_verified' => ['required', 'accepted'],
        ]);
        $tenant = $request->attributes->get('tenant');
        $consent = DB::transaction(function () use ($tenant, $data): MarketingConsent {
            $tenant->newQuery()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $existing = MarketingConsent::query()->where('tenant_id', $tenant->id)->where('phone', $data['phone'])->first();
            abort_if($existing?->opted_out_at !== null, 409, 'Recipient is suppressed; consent registration cannot clear an opt-out.');

            return MarketingConsent::query()->updateOrCreate(['tenant_id' => $tenant->id, 'phone' => $data['phone']], [
                'reference' => (string) Str::uuid(), 'collected_at' => $data['collected_at'],
                'source' => $data['source'], 'evidence_reference' => $data['evidence_reference'], 'verified_by' => $data['verified_by'],
            ]);
        });

        return response()->json(['reference' => $consent->reference, 'eligible' => $consent->eligible()]);
    }

    public function optOut(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/']]);
        MarketingConsent::suppress($request->attributes->get('tenant')->id, $data['phone']);

        return response()->json(['success' => true]);
    }

    public function storeCampaign(Request $request): JsonResponse
    {
        $request->merge(['idempotency_key' => $request->header('Idempotency-Key')]);
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:255'],
            'waba_id' => ['required', 'string', 'max:100'], 'template_id' => ['required', 'integer'],
            'variables' => ['present', 'array', 'max:30'], 'variables.*' => ['string', 'max:1024'],
            'recipients' => ['required', 'array', 'min:1', 'max:1000'],
            'recipients.*.phone' => ['required', 'string', 'distinct', 'regex:/^\+[1-9]\d{7,14}$/'],
            'recipients.*.consent_reference' => ['required', 'uuid'],
        ]);
        $tenant = $request->attributes->get('tenant');
        // The database queue shares the application connection: enqueue and campaign commit atomically.
        abort_unless(config('queue.connections.database.driver') === 'database'
            && in_array(config('queue.connections.database.connection'), [null, config('database.default')], true), 503, 'CRM requires a transactional database queue.');
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $campaign = DB::transaction(function () use ($tenant, $data, $hash): Campaign {
            $tenant->newQuery()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $existing = DB::table('crm_campaign_submissions')->where('tenant_id', $tenant->id)->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'Idempotency payload mismatch.');

                return $tenant->campaigns()->findOrFail($existing->campaign_id);
            }
            $template = $tenant->messageTemplates()->with('whatsappAccount')->where('status', 'approved')->where('category', 'MARKETING')->findOrFail($data['template_id']);
            $account = $template->whatsappAccount;
            abort_unless($account->tenant_id === $tenant->id && $account->status === 'active' && $account->waba_id === $data['waba_id'], 422, 'Template account mismatch.');
            $this->validateVariables($template, $data['variables']);
            $consents = MarketingConsent::query()->where('tenant_id', $tenant->id)->whereIn('phone', array_column($data['recipients'], 'phone'))->get()->keyBy('phone');
            foreach ($data['recipients'] as $recipient) {
                $consent = $consents->get($recipient['phone']);
                abort_unless($consent?->eligible() && hash_equals($consent->reference, $recipient['consent_reference']), 422, 'Verified marketing consent required.');
            }
            $campaign = $tenant->campaigns()->create([
                'whatsapp_account_id' => $account->id, 'message_template_id' => $template->id,
                'message_type' => 'template', 'name' => $data['name'], 'status' => 'queued', 'total_recipients' => count($data['recipients']),
            ]);
            foreach ($data['recipients'] as $recipient) {
                $campaign->recipients()->create(['phone_number' => $recipient['phone'], 'template_variables' => $data['variables']]);
            }
            DB::table('crm_campaign_submissions')->insert([
                'tenant_id' => $tenant->id, 'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash,
                'campaign_id' => $campaign->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            ProcessCampaign::dispatch($campaign)->onConnection('database')->beforeCommit();

            return $campaign;
        });

        return response()->json(['id' => $campaign->id, 'status' => $campaign->status], 202);
    }

    /** @param array<int, string> $variables */
    private function validateVariables(MessageTemplate $template, array $variables): void
    {
        foreach ($template->components ?? [] as $component) {
            if (strtoupper($component['type'] ?? '') === 'HEADER') {
                abort_if(strtoupper($component['format'] ?? 'TEXT') !== 'TEXT' || str_contains($component['text'] ?? '', '{{'), 422, 'Dynamic or media headers are not supported by the existing queue engine.');
            }
        }
        foreach ($template->getTemplateComponents($variables) as $component) {
            foreach ($component['parameters'] ?? [] as $parameter) {
                abort_if(($parameter['text'] ?? '') === '', 422, 'Template parameter missing.');
            }
        }
    }

    private function findCampaign(Request $request, string $id): Campaign
    {
        $tenant = $request->attributes->get('tenant');
        $mapping = DB::table('crm_campaign_submissions')->where('tenant_id', $tenant->id)->where('campaign_id', $id)->first();
        abort_unless($mapping, 404);

        return $tenant->campaigns()->findOrFail($id);
    }

    public function campaign(Request $request, string $id): JsonResponse
    {
        $campaign = $this->findCampaign($request, $id);

        return response()->json($campaign->only(['id', 'name', 'status', 'total_recipients', 'sent_count', 'delivered_count', 'read_count', 'failed_count', 'started_at', 'completed_at']));
    }

    public function recipients(Request $request, string $id): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'phone' => ['sometimes', 'string', 'regex:/^\+[1-9]\d{7,14}$/']]);
        $query = $this->findCampaign($request, $id)->recipients()->orderBy('id');
        if ($request->filled('phone')) {
            $query->where('phone_number', $request->input('phone'));
        }

        return response()->json($query->paginate(100, ['id', 'phone_number', 'status', 'whatsapp_message_id', 'sent_at', 'delivered_at', 'read_at', 'error_message']));
    }
}
