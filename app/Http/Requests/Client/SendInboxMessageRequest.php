<?php

namespace App\Http\Requests\Client;

use App\Services\WhatsApp\MessageMedia;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SendInboxMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('chat')->tenant_id === $this->user()->tenant_id;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['type' => $this->input('type') ?? 'text']);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:text,template,media'],
            'body' => ['required_if:type,text', 'nullable', 'string', Rule::when($this->input('type') === 'media', 'max:1024', 'max:4096')],
            'template_id' => ['required_if:type,template', 'nullable', 'integer'],
            'variables' => ['nullable', 'array'],
            'attachment' => ['exclude_unless:type,media', 'required', 'file'],
        ];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->input('type') !== 'media' || $validator->errors()->isNotEmpty()) {
                return;
            }

            $file = $this->file('attachment');
            $type = MessageMedia::uploadType($file->getMimeType());
            if ($type === null || $file->getSize() === 0) {
                $validator->errors()->add('attachment', __('Choose a supported image, video, audio file, or document.'));

                return;
            }

            $limit = MessageMedia::maxUploadMegabytes($type);
            if ($file->getSize() > $limit * 1024 * 1024) {
                $validator->errors()->add('attachment', __('The attachment must be :limit MB or smaller.', ['limit' => $limit]));
            }
            if ($type === 'audio' && $this->filled('body')) {
                $validator->errors()->add('body', __('Send the audio caption as a separate text message.'));
            }
        }];
    }
}
