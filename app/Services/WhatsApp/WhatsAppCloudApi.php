<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class WhatsAppCloudApi
{
    protected string $apiUrl;

    protected string $apiVersion;

    /**
     * Create a new WhatsApp Cloud API instance.
     */
    public function __construct()
    {
        $this->apiUrl = config('whatsapp.api_url');
        $this->apiVersion = config('whatsapp.api_version');
    }

    protected ?string $customToken = null;

    /**
     * Set a custom access token for the next request(s).
     */
    public function withToken(?string $token): self
    {
        $this->customToken = $token;

        return $this;
    }

    /**
     * Build an authenticated HTTP client.
     */
    protected function client(): PendingRequest
    {
        $token = $this->customToken;

        return Http::baseUrl("{$this->apiUrl}/{$this->apiVersion}")
            ->withToken($token)
            ->connectTimeout(10)
            ->timeout(30)
            ->acceptJson()
            ->throw();
    }

    /**
     * Send a template message to a recipient.
     *
     * @param  array<string, mixed>  $components
     */
    public function sendTemplateMessage(
        string $phoneNumberId,
        string $to,
        string $templateName,
        string $languageCode,
        array $components = [],
    ): Response {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $languageCode],
            ],
        ];

        if (! empty($components)) {
            $payload['template']['components'] = $components;
        }

        return $this->client()->post("{$phoneNumberId}/messages", $payload);
    }

    /**
     * Request a verification code for a phone number.
     */
    public function requestVerificationCode(
        string $phoneNumberId,
        string $codeMethod = 'SMS',
        string $language = 'en',
    ): Response {
        return $this->client()->post("{$phoneNumberId}/request_code", [
            'code_method' => $codeMethod,
            'language' => $language,
        ]);
    }

    /**
     * Verify a phone number with a code.
     */
    public function verifyCode(string $phoneNumberId, string $code): Response
    {
        return $this->client()->post("{$phoneNumberId}/verify_code", [
            'code' => $code,
        ]);
    }

    /**
     * Register a phone number.
     */
    public function registerPhoneNumber(string $phoneNumberId, string $pin): Response
    {
        return $this->client()->post("{$phoneNumberId}/register", [
            'messaging_product' => 'whatsapp',
            'pin' => $pin,
        ]);
    }

    /**
     * Get details for a specific phone number.
     *
     * @return array<string, mixed>
     */
    public function getPhoneNumberDetails(string $phoneNumberId): array
    {
        $response = $this->client()->get($phoneNumberId, [
            'fields' => 'display_phone_number,verified_name,quality_rating,messaging_limit_tier',
        ]);

        return $response->json();
    }

    /**
     * Get phone numbers for a WABA.
     *
     * @return array<string, mixed>
     */
    public function getPhoneNumbers(string $wabaId): array
    {
        $response = $this->client()->get("{$wabaId}/phone_numbers");

        return $response->json('data', []);
    }

    /**
     * Create a message template.
     *
     * @param  array<string, mixed>  $templateData
     */
    public function createTemplate(string $wabaId, array $templateData): Response
    {
        return $this->client()->post("{$wabaId}/message_templates", $templateData);
    }

    /**
     * Get message templates for a WABA.
     *
     * @return array<string, mixed>
     */
    public function getTemplates(string $wabaId): array
    {
        return $this->getPaginatedEdge("{$wabaId}/message_templates", [
            'fields' => 'id,name,language,status,category,components,parameter_format',
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function getPaginatedEdge(string $edge, array $query = []): array
    {
        $templates = [];
        $after = null;
        $seen = [];
        do {
            try {
                $response = $this->client()->get($edge, array_filter([
                    ...$query, 'limit' => 100, 'after' => $after,
                ], fn ($value) => $value !== null));
            } catch (RequestException $exception) {
                if (isset($query['fields']) && str_contains($query['fields'], ',parameter_format')
                    && (int) $exception->response->json('error.code') === 100
                    && str_contains((string) $exception->response->json('error.message'), 'parameter_format')) {
                    $query['fields'] = str_replace(',parameter_format', '', $query['fields']);

                    continue;
                }
                throw $exception;
            }
            $data = $response->json('data');
            if (! is_array($data)) {
                throw new RuntimeException('Meta returned an invalid collection.');
            }
            $templates = array_merge($templates, $data);
            if (! $response->json('paging.next')) {
                break;
            }
            $next = $response->json('paging.cursors.after');
            if (! is_string($next) || $next === '' || isset($seen[$next]) || count($seen) >= 1000) {
                throw new RuntimeException('Meta pagination did not advance safely.');
            }
            $seen[$next] = true;
            $after = $next;
        } while (true);

        return $templates;
    }

    /** @return array<string, mixed> */
    public function getWaba(string $wabaId): array
    {
        return $this->client()->get($wabaId, ['fields' => 'id'])->json();
    }

    /** @return array<string, mixed> */
    public function inspectToken(string $appId, string $appSecret, string $token): array
    {
        return $this->client()->withToken($appId.'|'.$appSecret)
            ->get('debug_token', ['input_token' => $token])->json('data', []);
    }

    /**
     * Delete a message template.
     */
    public function deleteTemplate(string $wabaId, string $templateName): Response
    {
        return $this->client()->delete("{$wabaId}/message_templates", [
            'name' => $templateName,
        ]);
    }

    /**
     * Get the business profile for a phone number.
     *
     * @return array<string, mixed>
     */
    public function getBusinessProfile(string $phoneNumberId): array
    {
        $response = $this->client()->get("{$phoneNumberId}/whatsapp_business_profile", [
            'fields' => 'about,address,description,email,profile_picture_url,websites,vertical',
        ]);

        return $response->json('data', []);
    }

    /**
     * Send a free-text session response message.
     */
    public function sendTextMessage(string $phoneNumberId, string $to, string $body): Response
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ];

        return $this->client()->post("{$phoneNumberId}/messages", $payload);
    }

    public function uploadMedia(string $phoneNumberId, UploadedFile $file, string $filename): string
    {
        $stream = fopen($file->getPathname(), 'rb');
        if ($stream === false) {
            throw new RuntimeException('Could not read the attachment.');
        }

        try {
            $mimeType = $file->getMimeType();
            $response = $this->client()->timeout(120)
                ->attach('file', $stream, $filename, ['Content-Type' => $mimeType])
                ->post("{$phoneNumberId}/media", ['messaging_product' => 'whatsapp', 'type' => $mimeType]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $mediaId = $response->json('id');
        if (! $response->successful() || ! is_string($mediaId) || $mediaId === '') {
            throw new RuntimeException('Meta media ID missing.');
        }

        return $mediaId;
    }

    public function sendMediaMessage(string $phoneNumberId, string $to, string $type, string $mediaId, string $filename, ?string $caption): Response
    {
        $media = ['id' => $mediaId];
        if ($type === 'document') {
            $media['filename'] = $filename;
        }
        if ($type !== 'audio' && $caption !== null) {
            $media['caption'] = $caption;
        }

        return $this->client()->post("{$phoneNumberId}/messages", [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => $type,
            $type => $media,
        ]);
    }

    public function downloadMedia(string $phoneNumberId, string $mediaId): Response
    {
        $url = $this->client()->withoutRedirecting()->get(rawurlencode($mediaId), [
            'phone_number_id' => $phoneNumberId,
        ])->json('url');
        $parts = is_string($url) ? parse_url($url) : false;

        if (($parts['scheme'] ?? null) !== 'https'
            || ! in_array($parts['host'] ?? null, ['lookaside.fbsbx.com', 'lookaside.facebook.com'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || ($parts['port'] ?? 443) !== 443) {
            throw new RuntimeException('Meta returned an invalid media URL.');
        }

        return $this->client()->withoutRedirecting()
            ->accept('*/*')
            ->withOptions(['stream' => true])
            ->get($url);
    }
}
