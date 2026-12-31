import { Head, Link, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    Megaphone,
    Calendar,
    MessageSquare,
    FileText,
} from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { TemplatePreview } from '@/components/template-preview';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { FileUpload } from '@/components/ui/file-upload';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';

interface WabaAccount {
    id: number;
    phone_number: string;
    display_name: string | null;
}

interface TemplateComponent {
    type: string;
    format?: string;
    text?: string;
    buttons?: any[];
}

interface MessageTemplate {
    id: number;
    name: string;
    language: string;
    category: string;
    whatsapp_account_id: number;
    components: TemplateComponent[];
}

interface Group {
    id: number;
    name: string;
    contacts_count: number;
}

interface CampaignCreateProps {
    accounts: WabaAccount[];
    templates: MessageTemplate[];
    groups: Group[];
    timezones: string[];
    defaultTimezone: string;
}

interface ParsedRecipient {
    phone_number: string;
    variables: string[] | null;
}

export default function CampaignCreate({
    accounts,
    templates,
    groups,
    timezones,
    defaultTimezone,
}: CampaignCreateProps) {
    const [selectedAccId, setSelectedAccId] = React.useState(
        accounts.length > 0 ? String(accounts[0].id) : '',
    );
    const [selectedTempId, setSelectedTempId] = React.useState('');
    const [messageType, setMessageType] = React.useState<'template' | 'direct'>(
        'template',
    );
    const [targetType, setTargetType] = React.useState<
        'file' | 'group' | 'manual'
    >('file');
    const [manualNumbers, setManualNumbers] = React.useState('');
    const [imagePreview, setImagePreview] = React.useState<string | null>(null);
    const [templateImagePreview, setTemplateImagePreview] = React.useState<
        string | null
    >(null);
    const [recipients, setRecipients] = React.useState<ParsedRecipient[]>([]);
    const [parsing, setParsing] = React.useState(false);
    const { data, setData, post, processing, errors } = useForm({
        name: '',
        whatsapp_account_id: '',
        message_type: 'template',
        message_template_id: '',
        direct_message_body: '',
        direct_image: null as File | null,
        template_header_image: null as File | null,
        scheduled_at: '',
        scheduled_timezone: defaultTimezone,
        contact_group_id: '',
        recipients: [] as any[],
    });

    // Filter templates to only show the ones created for the selected phone number
    const filteredTemplates = React.useMemo(() => {
        if (!selectedAccId) {
            return [];
        }

        return templates.filter(
            (t) => String(t.whatsapp_account_id) === selectedAccId,
        );
    }, [templates, selectedAccId]);

    // Update form state when selected ids change
    React.useEffect(() => {
        setData('whatsapp_account_id', selectedAccId);
    }, [selectedAccId, setData]);

    React.useEffect(() => {
        setData('message_template_id', selectedTempId);
    }, [selectedTempId, setData]);

    React.useEffect(() => {
        setData('message_type', messageType);

        if (messageType === 'direct') {
            setTimeout(() => setSelectedTempId(''), 0);
            setData('message_template_id', '');
            setData('template_header_image', null);
            setTemplateImagePreview(null);
        } else {
            setData('direct_message_body', '');
            setData('direct_image', null);
            setImagePreview(null);
        }
    }, [messageType, setData]);

    React.useEffect(() => {
        if (targetType === 'file' || targetType === 'manual') {
            setData('contact_group_id', '');
            setTimeout(() => setRecipients([]), 0);
        } else {
            setData('recipients', []);
            setTimeout(() => setRecipients([]), 0);
        }
    }, [targetType, setData]);

    React.useEffect(() => {
        if (!data.direct_image) {
            return;
        }
        const url = URL.createObjectURL(data.direct_image);
        setImagePreview(url);
        return () => URL.revokeObjectURL(url);
    }, [data.direct_image]);

    React.useEffect(() => {
        if (!data.template_header_image) {
            return;
        }
        const url = URL.createObjectURL(data.template_header_image);
        setTemplateImagePreview(url);
        return () => URL.revokeObjectURL(url);
    }, [data.template_header_image]);

    const handleManualNumbers = (value: string) => {
        setManualNumbers(value);
        const parsed = [
            ...new Set(
                value
                    .split(/[\s,;]+/)
                    .map((phone) => phone.trim())
                    .filter(Boolean),
            ),
        ].map((phone_number) => ({ phone_number, variables: null }));
        setRecipients(parsed);
        setData('recipients', parsed);
    };

    const handleGroupSelect = (val: string) => {
        setData('contact_group_id', val);
        const selectedGroup = groups.find((g) => String(g.id) === val);

        if (selectedGroup) {
            // Set dummy preview recipient mapping name as first parameter
            setRecipients([
                { phone_number: '+1234567890', variables: ['[Contact Name]'] },
            ]);
        } else {
            setRecipients([]);
        }
    };

    const activeTemplate = React.useMemo(() => {
        return templates.find((t) => String(t.id) === selectedTempId);
    }, [templates, selectedTempId]);

    // Handle recipient CSV file upload
    const handleFileSelect = async (file: File | null) => {
        if (!file) {
            setRecipients([]);
            setData('recipients', []);

            return;
        }

        setParsing(true);
        const formData = new FormData();
        formData.append('file', file);

        try {
            // Get CSRF Token from cookie
            const response = await fetch(
                '/dashboard/campaigns/upload-recipients',
                {
                    method: 'POST',
                    body: formData,
                    headers: {
                        // Laravel checks this automatically if session/cookies exist
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                },
            );

            if (!response.ok) {
                throw new Error('Failed to parse file.');
            }

            const resData = await response.json();
            setRecipients(resData.recipients || []);
            setData('recipients', resData.recipients || []);
            toast.success(`Successfully parsed ${resData.count} recipients!`);
        } catch (e: any) {
            toast.error(e.message || 'Failed to parse recipient file.');
            setRecipients([]);
            setData('recipients', []);
        } finally {
            setParsing(false);
        }
    };

    const handleFormSubmit = (e: React.FormEvent) => {
        e.preventDefault();

        if (targetType !== 'group' && recipients.length === 0) {
            toast.error('Please add recipient phone numbers.');

            return;
        }

        if (targetType === 'group' && !data.contact_group_id) {
            toast.error('Please select a contact group.');

            return;
        }

        if (messageType === 'template' && !data.message_template_id) {
            toast.error('Please select an approved template.');

            return;
        }

        if (messageType === 'direct' && !data.direct_message_body.trim()) {
            toast.error('Please write the direct message body.');

            return;
        }

        post('/dashboard/campaigns', {
            onSuccess: () => {
                toast.success('Campaign launched / scheduled successfully!');
            },
        });
    };

    // Render preview variable values from the first recipient in list
    const firstRecipientVars = React.useMemo(() => {
        if (recipients.length === 0 || !recipients[0].variables) {
            return {};
        }

        const vars: Record<string, string> = {};
        recipients[0].variables.forEach((val, idx) => {
            vars[String(idx + 1)] = val;
        });

        return vars;
    }, [recipients]);

    // Extract template specs for visual mockup preview
    const templateSpecs = React.useMemo(() => {
        if (!activeTemplate) {
            return null;
        }

        const headerComponent = activeTemplate.components.find(
            (c) => c.type === 'HEADER',
        );
        const bodyComponent = activeTemplate.components.find(
            (c) => c.type === 'BODY',
        );
        const footerComponent = activeTemplate.components.find(
            (c) => c.type === 'FOOTER',
        );
        const buttonsComponent = activeTemplate.components.find(
            (c) => c.type === 'BUTTONS',
        );

        return {
            headerType: (headerComponent?.format === 'TEXT'
                ? 'TEXT'
                : 'NONE') as 'TEXT' | 'NONE',
            headerText: headerComponent?.text || '',
            bodyText: bodyComponent?.text || '',
            footerText: footerComponent?.text || '',
            buttons: buttonsComponent?.buttons || [],
        };
    }, [activeTemplate]);

    return (
        <>
            <Head title="Create Campaign" />
            <div className="flex flex-col gap-6 text-left">
                {/* Back Link */}
                <div className="flex items-center">
                    <Button variant="ghost" size="sm" asChild className="-ml-2">
                        <Link
                            href="/dashboard/campaigns"
                            className="inline-flex items-center gap-1"
                        >
                            <ArrowLeft className="h-4 w-4" />
                            <span>Back to Campaigns</span>
                        </Link>
                    </Button>
                </div>

                <div>
                    <h1 className="text-2xl font-bold tracking-tight">
                        Launch Campaign
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Broadcast a WhatsApp template or direct session message
                        to a list of users.
                    </p>
                </div>

                <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-5 lg:gap-6">
                    {/* Setup Form */}
                    <Card className="min-w-0 lg:col-span-3">
                        <CardHeader>
                            <div className="flex items-center gap-2">
                                <Megaphone className="h-5 w-5 text-emerald-600" />
                                <CardTitle>Campaign Configuration</CardTitle>
                            </div>
                            <CardDescription>
                                Select details, import your contact list, and
                                manage scheduling.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form
                                onSubmit={handleFormSubmit}
                                className="space-y-6"
                            >
                                {/* Basic Name & Outbound */}
                                <div className="flex flex-col gap-1.5">
                                    <Label htmlFor="name">Campaign Name</Label>
                                    <Input
                                        id="name"
                                        value={data.name}
                                        onChange={(e) =>
                                            setData('name', e.target.value)
                                        }
                                        placeholder="e.g. Eid Mubarak Greetings"
                                        required
                                    />
                                    {errors.name && (
                                        <span className="text-xs text-rose-500">
                                            {errors.name}
                                        </span>
                                    )}
                                </div>

                                <div className="space-y-4 border-t pt-4">
                                    <div className="flex flex-wrap items-center justify-between gap-1">
                                        <h3 className="text-sm font-semibold">
                                            Message Type
                                        </h3>
                                        <span className="text-xs text-muted-foreground">
                                            Direct messages must be policy-safe.
                                        </span>
                                    </div>
                                    <div className="grid gap-3 md:grid-cols-2">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setMessageType('template')
                                            }
                                            className={`flex min-h-20 items-start gap-3 rounded-lg border p-4 text-left transition-all ${
                                                messageType === 'template'
                                                    ? 'border-emerald-500 bg-emerald-50/70 text-emerald-950 dark:bg-emerald-950/20 dark:text-emerald-100'
                                                    : 'bg-background hover:bg-muted/50'
                                            }`}
                                        >
                                            <FileText className="mt-0.5 h-5 w-5 shrink-0" />
                                            <span className="space-y-1">
                                                <span className="block text-sm font-semibold">
                                                    Approved Template
                                                </span>
                                                <span className="block text-xs text-muted-foreground">
                                                    Best for outbound marketing
                                                    or messages outside the
                                                    WhatsApp session window.
                                                </span>
                                            </span>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setMessageType('direct')
                                            }
                                            className={`flex min-h-20 items-start gap-3 rounded-lg border p-4 text-left transition-all ${
                                                messageType === 'direct'
                                                    ? 'border-emerald-500 bg-emerald-50/70 text-emerald-950 dark:bg-emerald-950/20 dark:text-emerald-100'
                                                    : 'bg-background hover:bg-muted/50'
                                            }`}
                                        >
                                            <MessageSquare className="mt-0.5 h-5 w-5 shrink-0" />
                                            <span className="space-y-1">
                                                <span className="block text-sm font-semibold">
                                                    Direct Message
                                                </span>
                                                <span className="block text-xs text-muted-foreground">
                                                    Plain text campaign for
                                                    opted-in/session-safe
                                                    recipients.
                                                </span>
                                            </span>
                                        </button>
                                    </div>
                                    {errors.message_type && (
                                        <span className="text-xs text-rose-500">
                                            {errors.message_type}
                                        </span>
                                    )}
                                </div>

                                <div className="grid gap-4 md:grid-cols-2">
                                    <div className="flex flex-col gap-1.5">
                                        <Label htmlFor="whatsapp_account_id">
                                            Outbound Number Channel
                                        </Label>
                                        <Select
                                            value={selectedAccId}
                                            onValueChange={(val) => {
                                                setSelectedAccId(val);
                                                setSelectedTempId(''); // reset template
                                            }}
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Select Number" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {accounts.map((acc) => (
                                                    <SelectItem
                                                        key={acc.id}
                                                        value={String(acc.id)}
                                                    >
                                                        {acc.display_name
                                                            ? `${acc.display_name} (${acc.phone_number})`
                                                            : acc.phone_number}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        {errors.whatsapp_account_id && (
                                            <span className="text-xs text-rose-500">
                                                {errors.whatsapp_account_id}
                                            </span>
                                        )}
                                    </div>

                                    {messageType === 'template' ? (
                                        <div className="flex flex-col gap-1.5">
                                            <Label htmlFor="message_template_id">
                                                Message Template (Approved Only)
                                            </Label>
                                            <Select
                                                value={selectedTempId}
                                                onValueChange={(value) => {
                                                    setSelectedTempId(value);
                                                    setData(
                                                        'template_header_image',
                                                        null,
                                                    );
                                                    setTemplateImagePreview(
                                                        null,
                                                    );
                                                }}
                                                disabled={
                                                    filteredTemplates.length ===
                                                    0
                                                }
                                            >
                                                <SelectTrigger>
                                                    <SelectValue
                                                        placeholder={
                                                            filteredTemplates.length >
                                                            0
                                                                ? 'Select Template'
                                                                : 'No templates for this number'
                                                        }
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {filteredTemplates.map(
                                                        (temp) => (
                                                            <SelectItem
                                                                key={temp.id}
                                                                value={String(
                                                                    temp.id,
                                                                )}
                                                            >
                                                                {temp.name} (
                                                                {temp.language})
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                            {errors.message_template_id && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.message_template_id}
                                                </span>
                                            )}
                                            {activeTemplate?.components.some(
                                                (component) =>
                                                    component.type.toUpperCase() ===
                                                        'HEADER' &&
                                                    component.format?.toUpperCase() ===
                                                        'IMAGE',
                                            ) && (
                                                <div className="mt-3 flex flex-col gap-2">
                                                    <Label htmlFor="template_header_image">
                                                        Template header image
                                                    </Label>
                                                    <Input
                                                        key={selectedTempId}
                                                        id="template_header_image"
                                                        type="file"
                                                        accept="image/jpeg,image/png"
                                                        onChange={(event) => {
                                                            setData(
                                                                'template_header_image',
                                                                event.target
                                                                    .files?.[0] ??
                                                                    null,
                                                            );
                                                            if (
                                                                !event.target
                                                                    .files?.[0]
                                                            )
                                                                setTemplateImagePreview(
                                                                    null,
                                                                );
                                                        }}
                                                    />
                                                    <span className="text-xs text-muted-foreground">
                                                        JPEG or PNG, up to 5 MB.
                                                        This image is sent to
                                                        every recipient.
                                                    </span>
                                                    {errors.template_header_image && (
                                                        <span className="text-xs text-rose-500">
                                                            {
                                                                errors.template_header_image
                                                            }
                                                        </span>
                                                    )}
                                                </div>
                                            )}
                                            {activeTemplate &&
                                                !activeTemplate.components.some(
                                                    (component) =>
                                                        component.type.toUpperCase() ===
                                                            'HEADER' &&
                                                        component.format?.toUpperCase() ===
                                                            'IMAGE',
                                                ) && (
                                                    <p className="mt-2 text-xs text-muted-foreground">
                                                        This approved template
                                                        has no image header.
                                                        Choose an image-header
                                                        template to attach a
                                                        photo, or use Direct
                                                        Message.
                                                    </p>
                                                )}
                                        </div>
                                    ) : (
                                        <div className="flex flex-col gap-1.5">
                                            <Label htmlFor="direct_message_body">
                                                Direct Message Body
                                            </Label>
                                            <Textarea
                                                id="direct_message_body"
                                                value={data.direct_message_body}
                                                onChange={(e) =>
                                                    setData(
                                                        'direct_message_body',
                                                        e.target.value,
                                                    )
                                                }
                                                maxLength={
                                                    data.direct_image
                                                        ? 1024
                                                        : 4096
                                                }
                                                placeholder="Write a clear, consent-safe direct message..."
                                                className="min-h-28 resize-y"
                                            />
                                            <div className="flex justify-between gap-2 text-[10px] text-muted-foreground">
                                                <span>
                                                    Use only for opted-in or
                                                    active-session contacts.
                                                </span>
                                                <span>
                                                    {
                                                        data.direct_message_body
                                                            .length
                                                    }
                                                    /
                                                    {data.direct_image
                                                        ? 1024
                                                        : 4096}
                                                </span>
                                            </div>
                                            {errors.direct_message_body && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.direct_message_body}
                                                </span>
                                            )}
                                            <Label htmlFor="direct_image">
                                                Image (optional)
                                            </Label>
                                            <Input
                                                id="direct_image"
                                                type="file"
                                                accept="image/jpeg,image/png"
                                                onChange={(event) => {
                                                    setData(
                                                        'direct_image',
                                                        event.target
                                                            .files?.[0] ?? null,
                                                    );
                                                    if (
                                                        !event.target.files?.[0]
                                                    )
                                                        setImagePreview(null);
                                                }}
                                            />
                                            <span className="text-xs text-muted-foreground">
                                                JPEG or PNG, up to 5 MB. Sent
                                                with the message as its caption.
                                            </span>
                                            {errors.direct_image && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.direct_image}
                                                </span>
                                            )}
                                        </div>
                                    )}
                                </div>

                                {/* Target Type and Recipients */}
                                <div className="space-y-4 border-t pt-4">
                                    <div className="flex items-center justify-between">
                                        <h3 className="text-sm font-semibold">
                                            Target Recipients
                                        </h3>
                                    </div>

                                    {/* Target Tabs */}
                                    <div className="flex w-full gap-2 rounded-lg border bg-zinc-50 p-1 sm:w-fit dark:bg-zinc-900">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setTargetType('file')
                                            }
                                            className={`flex-1 rounded-md px-3 py-1.5 text-xs font-semibold transition-all sm:flex-initial ${
                                                targetType === 'file'
                                                    ? 'bg-white text-zinc-900 shadow-sm dark:bg-zinc-800 dark:text-white'
                                                    : 'text-muted-foreground hover:text-zinc-900 dark:hover:text-white'
                                            }`}
                                        >
                                            CSV File Upload
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setTargetType('manual')
                                            }
                                            className={`flex-1 rounded-md px-3 py-1.5 text-xs font-semibold transition-all sm:flex-initial ${targetType === 'manual' ? 'bg-white text-zinc-900 shadow-sm dark:bg-zinc-800 dark:text-white' : 'text-muted-foreground hover:text-zinc-900 dark:hover:text-white'}`}
                                        >
                                            Paste Numbers
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setTargetType('group')
                                            }
                                            className={`flex-1 rounded-md px-3 py-1.5 text-xs font-semibold transition-all sm:flex-initial ${
                                                targetType === 'group'
                                                    ? 'bg-white text-zinc-900 shadow-sm dark:bg-zinc-800 dark:text-white'
                                                    : 'text-muted-foreground hover:text-zinc-900 dark:hover:text-white'
                                            }`}
                                        >
                                            Target Contact Group
                                        </button>
                                    </div>

                                    {targetType === 'manual' ? (
                                        <div className="space-y-2">
                                            <Label htmlFor="manual_numbers">
                                                Phone numbers
                                            </Label>
                                            <Textarea
                                                id="manual_numbers"
                                                value={manualNumbers}
                                                onChange={(event) =>
                                                    handleManualNumbers(
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="+15551234567\n+15557654321"
                                                className="min-h-28"
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                Separate numbers with a new
                                                line, comma, or space.{' '}
                                                {recipients.length} recipients.
                                            </p>
                                            {errors.recipients && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.recipients}
                                                </span>
                                            )}
                                        </div>
                                    ) : targetType === 'file' ? (
                                        <div className="space-y-3">
                                            <FileUpload
                                                onFileSelect={handleFileSelect}
                                            />
                                            {recipients.length > 0 && (
                                                <div className="flex items-center justify-between rounded-lg border border-emerald-100 bg-emerald-50/50 p-3 text-xs dark:border-emerald-900 dark:bg-emerald-950/20">
                                                    <span>
                                                        Contacts loaded:{' '}
                                                        <strong className="font-mono text-sm text-emerald-700 dark:text-emerald-400">
                                                            {recipients.length}
                                                        </strong>
                                                    </span>
                                                    <span className="font-medium text-muted-foreground">
                                                        Variables:{' '}
                                                        {recipients[0].variables
                                                            ?.length || 0}{' '}
                                                        columns
                                                    </span>
                                                </div>
                                            )}
                                            {errors.recipients && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.recipients}
                                                </span>
                                            )}
                                        </div>
                                    ) : (
                                        <div className="flex flex-col gap-1.5">
                                            <Label htmlFor="contact_group_id">
                                                Select Contact Group
                                            </Label>
                                            <Select
                                                value={data.contact_group_id}
                                                onValueChange={
                                                    handleGroupSelect
                                                }
                                            >
                                                <SelectTrigger>
                                                    <SelectValue
                                                        placeholder={
                                                            groups.length > 0
                                                                ? 'Select a Group'
                                                                : 'No groups created yet'
                                                        }
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {groups.map((group) => (
                                                        <SelectItem
                                                            key={group.id}
                                                            value={String(
                                                                group.id,
                                                            )}
                                                        >
                                                            {group.name} (
                                                            {
                                                                group.contacts_count
                                                            }{' '}
                                                            contacts)
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            {errors.contact_group_id && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.contact_group_id}
                                                </span>
                                            )}
                                            {errors.recipients && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.recipients}
                                                </span>
                                            )}
                                        </div>
                                    )}
                                </div>

                                {/* Scheduling */}
                                <div className="space-y-4 border-t pt-5">
                                    <div className="flex items-center justify-between">
                                        <h3 className="text-sm font-semibold">
                                            Schedule Broadcast
                                        </h3>
                                        <span className="text-xs text-muted-foreground">
                                            Leave the date empty to keep it
                                            manual.
                                        </span>
                                    </div>
                                    <div className="grid gap-4 md:grid-cols-2">
                                        <div className="flex flex-col gap-1.5">
                                            <Label htmlFor="scheduled_at">
                                                Dispatch Date & Time
                                            </Label>
                                            <div className="relative">
                                                <Calendar className="absolute top-3 left-3 h-4 w-4 text-muted-foreground" />
                                                <Input
                                                    id="scheduled_at"
                                                    type="datetime-local"
                                                    value={data.scheduled_at}
                                                    onChange={(e) =>
                                                        setData(
                                                            'scheduled_at',
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="pl-9"
                                                />
                                            </div>
                                            {errors.scheduled_at && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.scheduled_at}
                                                </span>
                                            )}
                                        </div>
                                        <div className="flex flex-col gap-1.5">
                                            <Label htmlFor="scheduled_timezone">
                                                Time Zone
                                            </Label>
                                            <Select
                                                value={data.scheduled_timezone}
                                                onValueChange={(value) =>
                                                    setData(
                                                        'scheduled_timezone',
                                                        value,
                                                    )
                                                }
                                            >
                                                <SelectTrigger id="scheduled_timezone">
                                                    <SelectValue placeholder="Select timezone" />
                                                </SelectTrigger>
                                                <SelectContent className="max-h-72">
                                                    {timezones.map(
                                                        (timezone) => (
                                                            <SelectItem
                                                                key={timezone}
                                                                value={timezone}
                                                            >
                                                                {timezone}
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                            {errors.scheduled_timezone && (
                                                <span className="text-xs text-rose-500">
                                                    {errors.scheduled_timezone}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="flex flex-wrap justify-end gap-2 border-t pt-4">
                                    <Button variant="outline" asChild>
                                        <Link href="/dashboard/campaigns">
                                            Cancel
                                        </Link>
                                    </Button>
                                    <Button
                                        type="submit"
                                        disabled={
                                            processing ||
                                            parsing ||
                                            (targetType !== 'group'
                                                ? recipients.length === 0
                                                : !data.contact_group_id) ||
                                            (messageType === 'template'
                                                ? !data.message_template_id
                                                : !data.direct_message_body.trim())
                                        }
                                    >
                                        {data.scheduled_at
                                            ? 'Schedule Campaign'
                                            : 'Create Campaign'}
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>

                    {/* Preview Sticky Bubble */}
                    <div className="min-w-0 lg:sticky lg:top-6 lg:col-span-2">
                        <Card>
                            <CardHeader>
                                <CardTitle>Recipient Message Mockup</CardTitle>
                                <CardDescription>
                                    Shows the exact message variables
                                    dynamically mapped to the first recipient in
                                    your CSV.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="flex justify-center p-4">
                                {messageType === 'direct' ? (
                                    <div className="w-full max-w-sm rounded-lg border bg-[#efeae2] p-4 shadow-sm">
                                        <div className="ml-auto max-w-[86%] rounded-lg bg-[#d9fdd3] px-3 py-2 text-sm shadow-sm">
                                            {imagePreview && (
                                                <img
                                                    src={imagePreview}
                                                    alt="Campaign image preview"
                                                    className="mb-2 w-full rounded object-cover"
                                                />
                                            )}
                                            <p className="break-words whitespace-pre-wrap text-zinc-900">
                                                {data.direct_message_body ||
                                                    'Write a direct message to preview it here.'}
                                            </p>
                                        </div>
                                    </div>
                                ) : templateSpecs ? (
                                    <div className="w-full space-y-3">
                                        {templateImagePreview && (
                                            <img
                                                src={templateImagePreview}
                                                alt="Template header image preview"
                                                className="w-full rounded-lg object-cover"
                                            />
                                        )}
                                        <TemplatePreview
                                            name={
                                                activeTemplate?.name ||
                                                'campaign_mockup'
                                            }
                                            category={activeTemplate?.category}
                                            language={activeTemplate?.language}
                                            headerType={
                                                templateSpecs.headerType
                                            }
                                            headerText={
                                                templateSpecs.headerText
                                            }
                                            bodyText={templateSpecs.bodyText}
                                            footerText={
                                                templateSpecs.footerText
                                            }
                                            buttons={templateSpecs.buttons}
                                            variables={firstRecipientVars}
                                        />
                                    </div>
                                ) : (
                                    <div className="py-24 text-center text-xs text-muted-foreground italic">
                                        Select a template to view the message
                                        preview.
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </div>
        </>
    );
}

CampaignCreate.layout = (page: any) => page;
