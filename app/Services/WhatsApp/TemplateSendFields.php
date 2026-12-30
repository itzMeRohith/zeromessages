<?php

namespace App\Services\WhatsApp;

use App\Models\MessageTemplate;

class TemplateSendFields
{
    public bool $supported = true;

    public array $definition;

    private array $sections = [];

    public function __construct(MessageTemplate $template)
    {
        $definition = $template->components;
        $this->definition = is_string($definition) ? (json_decode($definition, true) ?: []) : ($definition ?? []);

        if (strtoupper($template->category) === 'AUTHENTICATION') {
            $this->supported = false;

            return;
        }

        foreach ($this->definition as $component) {
            $type = strtolower($component['type']);

            match ($type) {
                'header' => $this->addHeader($component),
                'body' => $this->addTextSection('body', $component['text'] ?? '', 'Message'),
                'buttons' => $this->addButtons($component['buttons'] ?? []),
                'footer' => null,
                default => $this->supported = false,
            };
        }
    }

    /** @return list<array{key: string, label: string, type: string, placeholder?: string}> */
    public function fields(): array
    {
        return array_merge(...array_column($this->sections, 'fields'));
    }

    public function validationRules(): array
    {
        $rules = [];

        foreach ($this->fields() as $field) {
            $rules['variables.'.$field['key']] = match ($field['type']) {
                'image', 'video', 'document' => ['required', 'string', 'url:https', 'max:2048'],
                'coupon_code' => ['required', 'string', 'max:15'],
                default => ['required', 'string', 'max:1024'],
            };
        }

        return $rules;
    }

    /**
     * @param  array<string, string>  $values
     * @return list<array<string, mixed>>
     */
    public function payload(array $values): array
    {
        $components = [];

        foreach ($this->sections as $section) {
            $fields = $section['fields'];
            unset($section['fields']);
            $section['parameters'] = [];

            foreach ($fields as $field) {
                $value = $values[$field['key']];
                $type = $field['type'];
                $parameter = match ($type) {
                    'image', 'video', 'document' => [$type => ['link' => $value]],
                    'coupon_code' => ['coupon_code' => $value],
                    default => ['text' => $value],
                };

                if (isset($field['placeholder']) && ! ctype_digit($field['placeholder']) && $section['type'] !== 'button') {
                    $parameter['parameter_name'] = $field['placeholder'];
                }

                $section['parameters'][] = ['type' => $type] + $parameter;
            }

            $components[] = $section;
        }

        return $components;
    }

    private function addHeader(array $component): void
    {
        $format = strtolower($component['format'] ?? 'text');

        if ($format === 'text') {
            $this->addTextSection('header', $component['text'] ?? '', 'Header');

            return;
        }

        if (! in_array($format, ['image', 'video', 'document'], true)) {
            $this->supported = false;

            return;
        }

        $this->sections[] = ['type' => 'header', 'fields' => [[
            'key' => 'header_media',
            'label' => __('Header :format URL', ['format' => $format]),
            'type' => $format,
        ]]];
    }

    private function addButtons(array $buttons): void
    {
        foreach ($buttons as $index => $button) {
            $type = strtolower($button['type']);
            $section = ['type' => 'button', 'sub_type' => $type, 'index' => (string) $index];

            if ($type === 'url') {
                $fields = $this->textFields($button['url'] ?? '', 'button_'.$index, $button['text']);
            } elseif ($type === 'copy_code') {
                $fields = [[
                    'key' => 'button_'.$index.'_code',
                    'label' => __(':button code', ['button' => $button['text']]),
                    'type' => 'coupon_code',
                ]];
            } else {
                $this->supported = $this->supported && in_array($type, ['phone_number', 'quick_reply'], true);

                continue;
            }

            if ($fields !== []) {
                $this->sections[] = $section + ['fields' => $fields];
            }
        }
    }

    private function addTextSection(string $type, string $text, string $label): void
    {
        $fields = $this->textFields($text, $type, __($label));

        if ($fields !== []) {
            $this->sections[] = ['type' => $type, 'fields' => $fields];
        }
    }

    /** @return list<array{key: string, label: string, type: string, placeholder: string}> */
    private function textFields(string $text, string $keyPrefix, string $label): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $matches);
        $placeholders = array_values(array_unique($matches[1]));

        if ($placeholders !== [] && ctype_digit($placeholders[0])) {
            sort($placeholders, SORT_NUMERIC);
        }

        return array_map(fn (string $name): array => [
            'key' => $keyPrefix.'_'.$name,
            'label' => $label.' · '.(ctype_digit($name) ? '{{'.$name.'}}' : str_replace('_', ' ', $name)),
            'type' => 'text',
            'placeholder' => $name,
        ], $placeholders);
    }
}
