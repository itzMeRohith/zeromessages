<?php

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;

class ConnectWhatsappAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isClient() && $this->user()?->tenant_id !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'phone_number_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:255'],
            'waba_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:255'],
            'app_id' => ['required', 'string', 'regex:/^[0-9]+$/', 'max:255'],
            'access_token' => [$this->route('account') ? 'nullable' : 'required', 'string', 'max:8192'],
            'app_secret' => [$this->route('account') ? 'nullable' : 'required', 'string', 'max:255'],
        ];
    }
}
