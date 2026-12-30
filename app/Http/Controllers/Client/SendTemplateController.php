<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\SendTemplateRequest;
use App\Jobs\ProcessCampaign;
use App\Models\Campaign;
use App\Models\MessageTemplate;
use App\Services\WhatsApp\TemplateSendFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SendTemplateController extends Controller
{
    public function create(Request $request): Response
    {
        $tenant = $request->user()->tenant;
        $templates = $tenant->messageTemplates()
            ->where('status', 'approved')
            ->whereHas('whatsappAccount', fn (Builder $account) => $account->where('tenant_id', $tenant->id)->where('status', 'active'))
            ->with('whatsappAccount:id,phone_number,display_name')
            ->orderBy('name')
            ->get()
            ->map(function (MessageTemplate $template): array {
                $fields = new TemplateSendFields($template);

                return [
                    'id' => $template->id,
                    'name' => $template->name,
                    'language' => $template->language,
                    'category' => $template->category,
                    'sender' => $template->whatsappAccount->display_name ?: $template->whatsappAccount->phone_number,
                    'sender_number' => $template->whatsappAccount->phone_number,
                    'supported' => $fields->supported,
                    'components' => $fields->definition,
                    'fields' => $fields->fields(),
                ];
            });

        return Inertia::render('client/campaigns/send-template', [
            'contacts' => $tenant->contacts()->orderBy('name')->orderBy('id')->get(['id', 'name', 'phone']),
            'templates' => $templates,
        ]);
    }

    public function store(SendTemplateRequest $request): RedirectResponse
    {
        $campaign = DB::transaction(function () use ($request): Campaign {
            $template = $request->template;
            $campaign = $request->user()->tenant->campaigns()->create([
                'name' => $template->name,
                'message_type' => 'template',
                'message_template_id' => $template->id,
                'whatsapp_account_id' => $template->whatsapp_account_id,
                'total_recipients' => count($request->phones),
                'status' => 'processing',
            ]);

            $campaign->recipients()->createMany(array_map(fn (string $phone): array => [
                'phone_number' => $phone,
                'template_variables' => ['prepared_components' => $request->components],
            ], $request->phones));

            $queueConnection = config('queue.default');
            $queue = config('queue.connections.'.$queueConnection);
            $sharesDatabase = ($queue['driver'] ?? null) === 'database'
                && ($queue['connection'] ?? DB::getDefaultConnection()) === DB::getDefaultConnection();

            $dispatch = ProcessCampaign::dispatch($campaign);

            if ($sharesDatabase) {
                $dispatch->beforeCommit();
            } else {
                $dispatch->afterCommit();
            }

            return $campaign;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Template messages queued.')]);

        return to_route('client.campaigns.show', $campaign);
    }
}
