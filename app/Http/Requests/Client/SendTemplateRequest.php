<?php

namespace App\Http\Requests\Client;

use App\Models\MessageTemplate;
use App\Services\WhatsApp\TemplateSendFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Validator;

class SendTemplateRequest extends FormRequest
{
    public MessageTemplate $template;

    /** @var list<string> */
    public array $phones;

    /** @var list<array<string, mixed>> */
    public array $components;

    public function authorize(): bool
    {
        return $this->user()->tenant_id !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'template_id' => ['required', 'integer'],
            'contact_ids' => ['required', 'array', 'list', 'min:1'],
            'contact_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'variables' => ['present', 'array'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $tenant = $this->user()->tenant;
            $template = $tenant->messageTemplates()->with('whatsappAccount')->find($this->integer('template_id'));
            $account = $template?->whatsappAccount;

            if (! $template?->isApproved() || $account?->tenant_id !== $tenant->id || $account->status !== 'active') {
                $validator->errors()->add('template_id', __('Choose an approved template from an active WhatsApp number.'));

                return;
            }

            $fields = new TemplateSendFields($template);

            if (! $fields->supported) {
                $validator->errors()->add('template_id', __('This template type is unavailable for group sends.'));

                return;
            }

            $contactIds = $this->input('contact_ids');
            $phones = $tenant->contacts()->whereIntegerInRaw('id', $contactIds)->pluck('phone')
                ->map(fn (string $phone): string => '+'.preg_replace('/\D/', '', $phone));

            if ($phones->count() !== count($contactIds) || $phones->contains(fn (string $phone): bool => ! preg_match('/^\+[1-9]\d{1,14}$/D', $phone))) {
                $validator->errors()->add('contact_ids', __('Choose contacts with valid international phone numbers.'));

                return;
            }

            $attributes = array_column($fields->fields(), 'label', 'key');
            $labels = [];

            foreach ($attributes as $key => $label) {
                $labels['variables.'.$key] = $label;
            }

            $fieldValidator = ValidatorFactory::make(
                ['variables' => $this->input('variables')],
                $fields->validationRules(),
                attributes: $labels,
            );

            if ($fieldValidator->fails()) {
                $validator->errors()->merge($fieldValidator->errors());

                return;
            }

            $this->template = $template;
            $this->phones = $phones->unique()->values()->all();
            $this->components = $fields->payload($fieldValidator->validated()['variables'] ?? []);
        }];
    }
}
