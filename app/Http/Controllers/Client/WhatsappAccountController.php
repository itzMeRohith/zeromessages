<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ConnectWhatsappAccountRequest;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\ManualConnection;
use App\Services\WhatsApp\TemplateSynchronizer;
use App\Services\WhatsApp\WhatsAppCloudApi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WhatsappAccountController extends Controller
{
    /**
     * Display a listing of WhatsApp accounts.
     */
    public function index(Request $request): Response
    {
        $tenant = $request->user()->tenant;

        $accounts = $tenant->whatsappAccounts()
            ->latest()
            ->get()
            ->map(fn (WhatsappAccount $account): array => [
                'id' => $account->id,
                'phone_number' => $account->phone_number,
                'display_name' => $account->display_name,
                'status' => $account->status,
                'quality_rating' => $account->quality_rating,
                'messaging_limit_tier' => $account->messaging_limit_tier ?? 'TIER_250',
                'phone_number_id' => $account->phone_number_id,
                'waba_id' => $account->waba_id,
                'app_id' => $account->app_id,
                'has_app_secret' => filled($account->app_secret),
                'has_access_token' => filled($account->access_token),
                'webhook_subscription_status' => $account->webhook_subscription_status,
                'verified_at' => $account->verified_at?->format('Y-m-d H:i'),
                'created_at' => $account->created_at->format('Y-m-d'),
            ]);

        return Inertia::render('client/whatsapp-accounts/index', [
            'accounts' => $accounts,
            'webhook_verify_token' => $tenant->webhook_token,
            'webhook_url' => $tenant->webhook_token ? url("webhook/whatsapp/{$tenant->webhook_token}") : url('webhook/whatsapp'),
        ]);
    }

    public function create(): RedirectResponse
    {
        return to_route('client.whatsapp-accounts.index');
    }

    /**
     * Store a new WhatsApp account and request verification code.
     */
    public function requestCode(ConnectWhatsappAccountRequest $request, WhatsAppCloudApi $whatsAppApi): RedirectResponse
    {
        return $this->saveConnection($request);
    }

    private function saveConnection(Request $request, ?WhatsappAccount $account = null): RedirectResponse
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant && $request->user()->isClient(), 403);
        if ($account) {
            abort_unless($account->tenant_id === $tenant->id, 403);
        }
        $validated = $request->validate([
            'phone_number_id' => ['required', 'regex:/^[0-9]+$/', 'max:255'],
            'waba_id' => ['required', 'regex:/^[0-9]+$/', 'max:255'],
            'app_id' => ['required', 'regex:/^[0-9]+$/', 'max:255'],
            'access_token' => [$account ? 'nullable' : 'required', 'string', 'max:8192'],
            'app_secret' => [$account ? 'nullable' : 'required', 'string', 'max:255'],
        ]);
        foreach (['access_token', 'app_secret'] as $field) {
            $validated[$field] = $validated[$field] ?? $account?->{$field};
            if (! $validated[$field]) {
                throw ValidationException::withMessages([$field => 'This credential is required.']);
            }
        }
        $connection = app(ManualConnection::class);
        $phone = $connection->validate($validated);
        $attributes = [...$validated,
            'phone_number' => $phone['display_phone_number'] ?? null,
            'display_name' => $phone['verified_name'] ?? null,
            'quality_rating' => $phone['quality_rating'] ?? null,
            'status' => 'active', 'verified_at' => now(),
            'webhook_subscription_status' => 'pending',
        ];
        $account = DB::transaction(function () use ($tenant, $validated, $attributes, $account) {
            // Serialize ownership claims across tenants, including claims for different phones in the same WABA.
            Tenant::orderBy('id')->lockForUpdate()->firstOrFail();
            $conflict = WhatsappAccount::where(function ($query) use ($validated, $tenant) {
                $query->where('phone_number_id', $validated['phone_number_id'])
                    ->orWhere(fn ($query) => $query->where('waba_id', $validated['waba_id'])->where('tenant_id', '!=', $tenant->id));
            })->when($account, fn ($query) => $query->where('id', '!=', $account->id))->exists();
            if ($conflict) {
                throw ValidationException::withMessages(['phone_number_id' => 'This WhatsApp account is already connected.']);
            }
            if ($account) {
                $account->update($attributes);

                return $account;
            }

            return $tenant->whatsappAccounts()->create($attributes);
        }, 3);
        $subscribed = $connection->subscribe($account);
        $sync = app(TemplateSynchronizer::class)->sync($tenant, $account->id);
        Inertia::flash('template_sync', $sync);
        Inertia::flash('toast', ['type' => $subscribed ? 'success' : 'warning',
            'message' => $subscribed ? 'Account connected. WABA app subscription succeeded; confirm callback settings in Meta.' : 'Account connected, but webhook subscription failed. Check Meta permissions and retry.']);

        if (! $sync['success']) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => 'Account connected. Template synchronization needs attention. '.$sync['message']]);
        }

        return to_route('client.whatsapp-accounts.index');
    }

    public function subscribe(Request $request, WhatsappAccount $account, ManualConnection $connection): RedirectResponse
    {
        abort_unless($request->user()->isClient() && $account->tenant_id === $request->user()->tenant_id, 403);
        abort_unless($account->isActive(), 422);
        $connection->validate($account->only(['phone_number_id', 'waba_id', 'app_id', 'access_token', 'app_secret']));
        $success = $connection->subscribe($account);
        Inertia::flash('toast', ['type' => $success ? 'success' : 'error', 'message' => $success ? 'WABA app subscription succeeded.' : 'Webhook subscription failed. Check Meta configuration and retry.']);

        return to_route('client.whatsapp-accounts.index');
    }

    /**
     * Verify a WhatsApp account with the received code.
     */
    public function verify(Request $request, WhatsappAccount $account, WhatsAppCloudApi $whatsAppApi): RedirectResponse
    {
        return $this->saveConnection($request, $account);
    }

    /**
     * Sync WhatsApp accounts from Meta for a given WABA ID.
     */
    public function sync(Request $request, WhatsAppCloudApi $whatsAppApi): RedirectResponse
    {
        throw ValidationException::withMessages(['waba_id' => 'Use manual setup with app credentials to validate each WhatsApp account.']);
    }

    /**
     * Handle Facebook Login Embedded Signup access token.
     */
    public function embeddedSignup(Request $request, WhatsAppCloudApi $whatsAppApi): RedirectResponse
    {
        abort_unless(config('whatsapp.embedded_signup_enabled') && ctype_digit((string) config('whatsapp.app_id')) && ctype_digit((string) config('whatsapp.config_id')), 404);

        $request->validate(['code' => ['required', 'string'], 'phone_number_id' => ['required', 'regex:/^[0-9]+$/'], 'waba_id' => ['required', 'regex:/^[0-9]+$/']]);
        try {
            $response = Http::connectTimeout(10)->timeout(30)->get(config('whatsapp.api_url').'/'.config('whatsapp.api_version').'/oauth/access_token', [
                'client_id' => config('whatsapp.app_id'), 'client_secret' => config('whatsapp.app_secret'),
                'code' => $request->input('code'),
            ]);
            if (! $response->successful() || ! $response->json('access_token')) {
                throw new \RuntimeException;
            }
        } catch (\Throwable) {
            throw ValidationException::withMessages(['code' => 'Meta authorization failed. Try manual setup or check app eligibility and configuration.']);
        }
        $request->merge(['access_token' => $response->json('access_token'), 'app_id' => config('whatsapp.app_id'), 'app_secret' => config('whatsapp.app_secret')]);

        return $this->saveConnection($request);
    }

    /**
     * Update the credentials/details of a WhatsApp account.
     */
    public function update(ConnectWhatsappAccountRequest $request, WhatsappAccount $account, WhatsAppCloudApi $whatsAppApi): RedirectResponse
    {
        return $this->saveConnection($request, $account);
    }

    /**
     * Delete a WhatsApp account.
     */
    public function destroy(Request $request, WhatsappAccount $account): RedirectResponse
    {
        $tenant = $request->user()->tenant;

        if ($account->tenant_id !== $tenant->id) {
            abort(403);
        }

        $account->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('WhatsApp number deleted successfully.')]);

        return to_route('client.whatsapp-accounts.index');
    }
}
