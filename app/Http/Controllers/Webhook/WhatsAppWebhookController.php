<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Services\WhatsApp\WebhookHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    /**
     * Verify the webhook subscription (GET request from Meta).
     */
    public function verify(Request $request, WebhookHandler $handler, ?string $tenant_token = null): Response
    {
        $result = $handler->verifySubscription($request, $tenant_token);

        if ($result['verified']) {
            return response($result['challenge'], 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    /**
     * Handle incoming webhook events (POST request from Meta).
     */
    public function handle(Request $request, WebhookHandler $handler, ?string $tenant_token = null): JsonResponse
    {

        if (! $handler->isValidSignature($request, $tenant_token)) {
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $handler->handle($request->all());

        return response()->json(['status' => 'ok']);
    }
}
