import { Head, Link, useForm } from '@inertiajs/react';
import { Search, Send } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { TemplatePreview } from '@/components/template-preview';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { index as contactsIndex } from '@/routes/client/contacts';
import { store } from '@/routes/client/send-template';
import { index as templatesIndex } from '@/routes/client/templates';

type Contact = {
    id: number;
    name: string;
    phone: string;
};

type TemplateButton = {
    type: 'QUICK_REPLY' | 'PHONE_NUMBER' | 'URL' | 'COPY_CODE';
    text: string;
};

type Template = {
    id: number;
    name: string;
    language: string;
    category: string;
    sender: string;
    sender_number: string;
    supported: boolean;
    components: {
        type: string;
        format?: string;
        text?: string;
        buttons?: TemplateButton[];
    }[];
    fields: {
        key: string;
        label: string;
        type: 'text' | 'image' | 'video' | 'document' | 'coupon_code';
    }[];
};

const contactPageSize = 50;

export default function SendTemplate({
    contacts,
    templates,
}: {
    contacts: Contact[];
    templates: Template[];
}) {
    const [search, setSearch] = useState('');
    const [contactLimit, setContactLimit] = useState(contactPageSize);
    const form = useForm<{
        contact_ids: number[];
        template_id: string;
        variables: Record<string, string>;
        header_image: File | null;
    }>({ contact_ids: [], template_id: '', variables: {}, header_image: null });

    const template = templates.find(
        ({ id }) => String(id) === form.data.template_id,
    );
    const hasSendableTemplates = templates.some(({ supported }) => supported);
    const searchTerm = search.trim().toLowerCase();
    const phoneSearch = searchTerm.replace(/\D/g, '');
    const filteredContacts = contacts.filter(
        (contact) =>
            contact.name.toLowerCase().includes(searchTerm) ||
            (phoneSearch &&
                contact.phone.replace(/\D/g, '').includes(phoneSearch)),
    );
    const selectedContacts = new Set(form.data.contact_ids);
    const contactError = Object.entries(form.errors).find(
        ([key]) => key === 'contact_ids' || key.startsWith('contact_ids.'),
    )?.[1];

    function selectContact(id: number, checked: boolean) {
        form.clearErrors('contact_ids');
        form.setData(
            'contact_ids',
            checked
                ? [...form.data.contact_ids, id]
                : form.data.contact_ids.filter((contactId) => contactId !== id),
        );
    }

    function selectTemplate(id: string) {
        form.clearErrors();
        form.setData({
            ...form.data,
            template_id: id,
            variables: {},
            header_image: null,
        });
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();

        if (!form.processing && template?.supported && selectedContacts.size) {
            form.submit(store());
        }
    }

    function previewText(type: 'header' | 'body' | 'footer') {
        const text = template?.components.find(
            (component) => component.type.toLowerCase() === type,
        )?.text;

        return text?.replace(
            /\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g,
            (placeholder, name: string) =>
                form.data.variables[`${type}_${name}`] || placeholder,
        );
    }

    const previewButtons = template?.components.find(
        (component) => component.type.toUpperCase() === 'BUTTONS',
    )?.buttons;

    return (
        <>
            <Head title="Send Template" />
            <div className="mx-auto flex max-w-5xl flex-col gap-6">
                <header className="border-b pb-4">
                    <h1 className="text-2xl font-bold tracking-tight">
                        Send Template
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Send the same WhatsApp template to each selected
                        contact.
                    </p>
                </header>

                <form onSubmit={submit}>
                    <fieldset
                        disabled={form.processing}
                        className="grid min-w-0 gap-4 lg:grid-cols-2"
                    >
                        <Card className="self-start">
                            <CardHeader>
                                <CardTitle>Contacts</CardTitle>
                            </CardHeader>
                            <CardContent className="flex flex-col gap-3">
                                {contacts.length === 0 ? (
                                    <Link
                                        href={contactsIndex()}
                                        className="text-sm font-medium text-primary underline underline-offset-4"
                                    >
                                        Add contacts
                                    </Link>
                                ) : (
                                    <>
                                        <div className="relative">
                                            <Search
                                                aria-hidden="true"
                                                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                            />
                                            <Input
                                                aria-label="Search contacts"
                                                type="search"
                                                className="pl-9"
                                                placeholder="Search by name or phone"
                                                value={search}
                                                onChange={(event) => {
                                                    setSearch(
                                                        event.target.value,
                                                    );
                                                    setContactLimit(
                                                        contactPageSize,
                                                    );
                                                }}
                                            />
                                        </div>
                                        <div className="flex min-h-8 items-center justify-between gap-2">
                                            <span
                                                aria-live="polite"
                                                className="text-sm text-muted-foreground"
                                            >
                                                {selectedContacts.size} selected
                                            </span>
                                            {selectedContacts.size > 0 && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        form.setData(
                                                            'contact_ids',
                                                            [],
                                                        )
                                                    }
                                                >
                                                    Clear selection
                                                </Button>
                                            )}
                                        </div>
                                        <div className="max-h-96 divide-y overflow-y-auto rounded-md border">
                                            {filteredContacts
                                                .slice(0, contactLimit)
                                                .map((contact) => (
                                                    <label
                                                        key={contact.id}
                                                        className="flex cursor-pointer items-center gap-3 px-3 py-2.5 hover:bg-muted/60"
                                                    >
                                                        <Checkbox
                                                            checked={selectedContacts.has(
                                                                contact.id,
                                                            )}
                                                            onCheckedChange={(
                                                                checked,
                                                            ) =>
                                                                selectContact(
                                                                    contact.id,
                                                                    checked ===
                                                                        true,
                                                                )
                                                            }
                                                        />
                                                        <span className="min-w-0">
                                                            <span className="block truncate text-sm font-medium">
                                                                {contact.name}
                                                            </span>
                                                            <span className="block text-xs text-muted-foreground">
                                                                {contact.phone}
                                                            </span>
                                                        </span>
                                                    </label>
                                                ))}
                                            {filteredContacts.length >
                                                contactLimit && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    className="w-full rounded-none"
                                                    onClick={() =>
                                                        setContactLimit(
                                                            contactLimit +
                                                                contactPageSize,
                                                        )
                                                    }
                                                >
                                                    Show more contacts
                                                </Button>
                                            )}
                                            {filteredContacts.length === 0 && (
                                                <p className="p-3 text-sm text-muted-foreground">
                                                    No matching contacts.
                                                </p>
                                            )}
                                        </div>
                                    </>
                                )}
                                <InputError message={contactError} />
                            </CardContent>
                        </Card>

                        <Card className="self-start">
                            <CardHeader>
                                <CardTitle>Message</CardTitle>
                            </CardHeader>
                            <CardContent className="flex flex-col gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="send-template-id">
                                        Approved template
                                    </Label>
                                    <Select
                                        value={form.data.template_id}
                                        onValueChange={selectTemplate}
                                        disabled={
                                            form.processing ||
                                            !hasSendableTemplates
                                        }
                                    >
                                        <SelectTrigger
                                            id="send-template-id"
                                            className="w-full"
                                            aria-invalid={
                                                !!form.errors.template_id
                                            }
                                        >
                                            <SelectValue placeholder="Choose a template" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {templates.map((item) => (
                                                <SelectItem
                                                    key={item.id}
                                                    value={String(item.id)}
                                                    disabled={!item.supported}
                                                >
                                                    {item.name} ·{' '}
                                                    {item.language} ·{' '}
                                                    {item.sender_number}
                                                    {!item.supported &&
                                                        ' (Unavailable for group sends)'}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {!hasSendableTemplates && (
                                        <p className="text-sm text-muted-foreground">
                                            No approved templates available for
                                            group sends.{' '}
                                            <Link
                                                href={templatesIndex()}
                                                className="font-medium text-primary underline underline-offset-4"
                                            >
                                                View templates
                                            </Link>
                                        </p>
                                    )}
                                    <InputError
                                        message={form.errors.template_id}
                                    />
                                    {template && (
                                        <p className="text-sm text-muted-foreground">
                                            From {template.sender}
                                            {template.sender !==
                                                template.sender_number &&
                                                ` (${template.sender_number})`}
                                        </p>
                                    )}
                                </div>

                                {template?.fields.map((field) => {
                                    const inputId = `template-${field.key}`;
                                    const error =
                                        form.errors[`variables.${field.key}`];
                                    const isUrl = [
                                        'image',
                                        'video',
                                        'document',
                                    ].includes(field.type);

                                    if (
                                        field.key === 'header_media' &&
                                        field.type === 'image'
                                    ) {
                                        return (
                                            <div
                                                key={field.key}
                                                className="grid gap-2"
                                            >
                                                <Label htmlFor="template-header-image">
                                                    Attach header image
                                                </Label>
                                                <Input
                                                    id="template-header-image"
                                                    type="file"
                                                    accept="image/jpeg,image/png"
                                                    onChange={(event) => {
                                                        form.clearErrors(
                                                            'header_image',
                                                            'variables.header_media',
                                                        );
                                                        form.setData(
                                                            'header_image',
                                                            event.target
                                                                .files?.[0] ??
                                                                null,
                                                        );
                                                    }}
                                                />
                                                <p className="text-xs text-muted-foreground">
                                                    JPEG or PNG, up to 5 MB. The
                                                    same image is sent to every
                                                    selected contact.
                                                </p>
                                                <InputError
                                                    message={
                                                        form.errors.header_image
                                                    }
                                                />
                                                <Label htmlFor={inputId}>
                                                    Or use an HTTPS image URL
                                                </Label>
                                                <Input
                                                    id={inputId}
                                                    type="url"
                                                    placeholder="https://"
                                                    required={
                                                        !form.data.header_image
                                                    }
                                                    disabled={
                                                        !!form.data.header_image
                                                    }
                                                    value={
                                                        form.data.variables[
                                                            field.key
                                                        ] ?? ''
                                                    }
                                                    onChange={(event) => {
                                                        form.clearErrors(
                                                            `variables.${field.key}`,
                                                        );
                                                        form.setData(
                                                            'variables',
                                                            {
                                                                ...form.data
                                                                    .variables,
                                                                [field.key]:
                                                                    event.target
                                                                        .value,
                                                            },
                                                        );
                                                    }}
                                                />
                                                <InputError message={error} />
                                            </div>
                                        );
                                    }

                                    return (
                                        <div
                                            key={field.key}
                                            className="grid gap-2"
                                        >
                                            <Label htmlFor={inputId}>
                                                {field.label}
                                            </Label>
                                            <Input
                                                id={inputId}
                                                type={isUrl ? 'url' : 'text'}
                                                placeholder={
                                                    isUrl
                                                        ? 'https://'
                                                        : undefined
                                                }
                                                required
                                                aria-invalid={!!error}
                                                aria-describedby={
                                                    error
                                                        ? `${inputId}-error`
                                                        : undefined
                                                }
                                                value={
                                                    form.data.variables[
                                                        field.key
                                                    ] ?? ''
                                                }
                                                onChange={(event) => {
                                                    form.clearErrors(
                                                        `variables.${field.key}`,
                                                    );
                                                    form.setData('variables', {
                                                        ...form.data.variables,
                                                        [field.key]:
                                                            event.target.value,
                                                    });
                                                }}
                                            />
                                            <InputError
                                                id={`${inputId}-error`}
                                                message={error}
                                            />
                                        </div>
                                    );
                                })}

                                {template && (
                                    <TemplatePreview
                                        name={template.name}
                                        headerType="TEXT"
                                        headerText={previewText('header')}
                                        bodyText={previewText('body')}
                                        footerText={previewText('footer')}
                                        buttons={previewButtons}
                                    />
                                )}

                                <Button
                                    type="submit"
                                    className="w-full sm:w-fit sm:self-end"
                                    disabled={
                                        !template?.supported ||
                                        selectedContacts.size === 0 ||
                                        form.processing
                                    }
                                >
                                    <Send
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                    {form.processing
                                        ? 'Queueing…'
                                        : 'Send Template'}
                                </Button>
                            </CardContent>
                        </Card>
                    </fieldset>
                </form>
            </div>
        </>
    );
}

SendTemplate.layout = (page: React.ReactNode) => page;
