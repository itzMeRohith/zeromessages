import { Head, router } from '@inertiajs/react';
import {
    MessageSquare,
    Send,
    Smartphone,
    Search,
    Check,
    CheckCheck,
    Clock,
    ShieldAlert,
    Phone,
    Calendar,
    Info,
    X,
    BarChart3,
    ArrowLeft,
    Database,
    Paperclip,
} from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import {
    index,
    media as chatMedia,
    messages as chatMessages,
    send,
} from '@/routes/client/inbox';

interface Account {
    id: number;
    phone_number: string;
    display_name: string | null;
}

interface Chat {
    id: number;
    customer_phone: string;
    customer_name: string | null;
    last_message_at: string | null;
    session_remaining?: number | null;
    is_session_open?: boolean;
}

interface Message {
    id: number;
    direction: 'inbound' | 'outbound';
    message_type: string;
    body: string | null;
    has_media: boolean;
    media_filename: string | null;
    status: string;
    sent_at: string | null;
    created_at: string;
}

interface MessageTemplate {
    id: number;
    name: string;
    language: string;
    category: string;
    components: any[];
}

interface InboxProps {
    accounts: Account[];
    chats: Chat[];
    selectedAccountId: number;
    selectedChatId: number | null;
    templates: MessageTemplate[];
}

const acceptedAttachments =
    '.jpg,.jpeg,.png,.mp4,.3gp,.aac,.amr,.mp3,.m4a,.ogg,.opus,.txt,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx';

function MessageAttachment({ message }: { message: Message }) {
    const url = chatMedia.url(message.id);
    const label = message.media_filename || message.message_type;

    return (
        <div className="mb-1 flex flex-col gap-1.5">
            {(message.message_type === 'image' ||
                message.message_type === 'sticker') && (
                <img
                    src={url}
                    alt={label}
                    loading="lazy"
                    className="max-h-56 max-w-full rounded-md object-contain"
                />
            )}
            {message.message_type === 'audio' && (
                <audio
                    controls
                    preload="none"
                    src={url}
                    className="max-w-full"
                />
            )}
            {message.message_type === 'video' && (
                <video
                    controls
                    preload="none"
                    src={url}
                    className="max-h-64 max-w-full rounded-md"
                />
            )}
            <a
                href={url}
                download={message.media_filename || true}
                className="inline-flex items-center gap-1.5 underline"
            >
                <Paperclip className="size-3.5 shrink-0" />
                <span className="wrap-anywhere">Download {label}</span>
            </a>
        </div>
    );
}

// Live relative time formatter
function formatRelativeTime(dateStr: string | null) {
    if (!dateStr) {
        return '';
    }

    const date = new Date(dateStr);

    if (isNaN(date.getTime())) {
        return dateStr;
    }

    const now = new Date();
    const diffMs = now.getTime() - date.getTime();

    if (diffMs < 0) {
        return 'Just now';
    }

    const diffSecs = Math.floor(diffMs / 1000);

    if (diffSecs < 60) {
        return `${diffSecs}s ago`;
    }

    const diffMins = Math.floor(diffSecs / 60);

    if (diffMins < 60) {
        return `${diffMins}m ago`;
    }

    const diffHours = Math.floor(diffMins / 60);

    if (diffHours < 24) {
        return `${diffHours}h ago`;
    }

    const diffDays = Math.floor(diffHours / 24);

    return `${diffDays}d ago`;
}

function LiveTime({ date }: { date: string | null }) {
    const [timeStr, setTimeStr] = React.useState('');

    React.useEffect(() => {
        const update = () => setTimeStr(formatRelativeTime(date));
        update();
        const interval = setInterval(update, 10000); // update every 10 seconds

        return () => clearInterval(interval);
    }, [date]);

    return <>{timeStr}</>;
}

function formatSessionTime(seconds: number | null | undefined) {
    if (seconds === null || seconds === undefined) {
        return 'No active session';
    }

    if (seconds <= 0) {
        return 'Expired';
    }

    const hours = Math.floor(seconds / 3600);
    const mins = Math.floor((seconds % 3600) / 60);

    return `${hours}h ${mins}m left`;
}

function getTemplateVariables(template: any): string[] {
    if (!template) {
        return [];
    }

    let components = template.components;

    if (typeof components === 'string') {
        try {
            components = JSON.parse(components);
        } catch {
            return [];
        }
    }

    if (!components) {
        return [];
    }

    // Convert components to an array if it's an object (e.g. serialized PHP associative array)
    if (!Array.isArray(components)) {
        if (typeof components === 'object') {
            components = Object.values(components);
        } else {
            return [];
        }
    }

    const bodyComp = components.find(
        (c: any) =>
            c &&
            c.type &&
            typeof c.type === 'string' &&
            c.type.toUpperCase() === 'BODY',
    );

    if (!bodyComp || !bodyComp.text || typeof bodyComp.text !== 'string') {
        return [];
    }

    // Match any variable format like {{variable_name}} or {{1}}
    const matches = bodyComp.text.match(/\{\{\s*([^}]+)\s*\}\}/g);

    if (!matches) {
        return [];
    }

    // Clean brackets and return variable names
    return matches.map((m: string) =>
        m
            .replace(/\{\{\s*/, '')
            .replace(/\s*\}\}/, '')
            .trim(),
    );
}

export default function InboxIndex({
    accounts,
    chats,
    selectedAccountId,
    selectedChatId,
    templates = [],
}: InboxProps) {
    const [selectedChat, setSelectedChat] = React.useState<Chat | null>(
        () => chats.find((chat) => chat.id === selectedChatId) ?? null,
    );
    const [sessionRemaining, setSessionRemaining] = React.useState(
        selectedChat?.session_remaining ?? 0,
    );
    const sessionOpen = sessionRemaining > 0;
    const [messages, setMessages] = React.useState<Message[]>([]);
    const [newMessage, setNewMessage] = React.useState('');
    const [attachment, setAttachment] = React.useState<File | null>(null);
    const attachmentInput = React.useRef<HTMLInputElement>(null);
    const isAudioAttachment = attachment?.type.startsWith('audio/') ?? false;
    const [searchQuery, setSearchQuery] = React.useState('');
    const [chatFilter, setChatFilter] = React.useState<
        'all' | 'named' | 'active'
    >('all');
    const [sending, setSending] = React.useState(false);
    const [loadingMessages, setLoadingMessages] =
        React.useState(!!selectedChat);
    const [showDetailPanel, setShowDetailPanel] = React.useState(true);

    const [mode, setMode] = React.useState<'text' | 'template'>(
        selectedChat?.is_session_open ? 'text' : 'template',
    );
    const [selectedTemplateId, setSelectedTemplateId] = React.useState<
        number | ''
    >('');
    const [templateVars, setTemplateVars] = React.useState<string[]>([]);

    /* eslint-disable react-hooks/purity */
    const oneDayAgo = React.useMemo(
        () => new Date(Date.now() - 24 * 60 * 60 * 1000),
        [],
    );
    /* eslint-enable react-hooks/purity */

    const handleSelectChat = (chat: Chat) => {
        if (selectedChat?.id === chat.id) {
            return;
        }

        setMessages([]);
        setNewMessage('');
        setAttachment(null);
        setSelectedChat(chat);
        setSessionRemaining(chat.session_remaining ?? 0);
        setMode(chat.is_session_open ? 'text' : 'template');
        setSelectedTemplateId('');
        setTemplateVars([]);
        setLoadingMessages(true);
    };

    const handleAccountChange = (accountId: number) => {
        router.visit(index({ query: { whatsapp_account_id: accountId } }), {
            replace: true,
        });
    };

    const fetchMessages = React.useCallback(
        async (chatId: number, signal: AbortSignal) => {
            try {
                const res = await fetch(chatMessages.url(chatId), { signal });

                if (!res.ok) {
                    return;
                }

                const data = await res.json();

                if (signal.aborted) {
                    return;
                }

                setMessages(data);
                const remaining = Number(
                    res.headers.get('X-Session-Remaining'),
                );

                if (remaining > 0 && !sessionOpen) {
                    setMode('text');
                } else if (remaining <= 0) {
                    setMode('template');
                }

                setSessionRemaining(remaining);
            } catch {
                if (!signal.aborted) {
                    toast.error('An error occurred. Please try again.');
                }
            } finally {
                if (!signal.aborted) {
                    setLoadingMessages(false);
                }
            }
        },
        [sessionOpen],
    );

    // Load messages when selectedChat changes
    React.useEffect(() => {
        if (!selectedChat) {
            return;
        }

        const controller = new AbortController();
        // The fetch updates state asynchronously after the response arrives.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        fetchMessages(selectedChat.id, controller.signal);

        // Poll for new messages every 5 seconds
        const interval = setInterval(() => {
            fetchMessages(selectedChat.id, controller.signal);
        }, 5000);

        return () => {
            controller.abort();
            clearInterval(interval);
        };
    }, [selectedChat, fetchMessages]);

    const handleSendMessage = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!selectedChat || sending || (mode === 'text' && !sessionOpen)) {
            return;
        }

        if (mode === 'text' && !attachment && !newMessage.trim()) {
            return;
        }

        if (mode === 'template' && !selectedTemplateId) {
            toast.error('Please select a template');

            return;
        }

        setSending(true);

        try {
            const payload =
                mode === 'text'
                    ? { type: 'text', body: newMessage }
                    : {
                          type: 'template',
                          template_id: selectedTemplateId,
                          variables: templateVars,
                      };

            let body: BodyInit = JSON.stringify(payload);

            if (mode === 'text' && attachment) {
                const formData = new FormData();
                formData.append('type', 'media');
                formData.append('attachment', attachment);

                if (!isAudioAttachment && newMessage.trim()) {
                    formData.append('body', newMessage);
                }

                body = formData;
            }

            const res = await fetch(send.url(selectedChat.id), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    ...(typeof body === 'string' && {
                        'Content-Type': 'application/json',
                    }),
                    'X-CSRF-TOKEN':
                        document.querySelector<HTMLMetaElement>(
                            'meta[name="csrf-token"]',
                        )?.content || '',
                },
                body,
            });

            if (res.ok) {
                const msg = await res.json();
                setMessages((prev) =>
                    prev.some((message) => message.id === msg.id)
                        ? prev
                        : [...prev, msg],
                );

                if (mode === 'text') {
                    if (!isAudioAttachment) {
                        setNewMessage('');
                    }

                    setAttachment(null);
                } else {
                    setTemplateVars([]);
                    setSelectedTemplateId('');
                }
            } else {
                const errorData = await res.json().catch(() => null);

                if (res.status === 403 && mode === 'text') {
                    setSessionRemaining(0);
                    setMode('template');
                }

                toast.error(
                    errorData?.errors?.attachment?.[0] ||
                        errorData?.errors?.body?.[0] ||
                        errorData?.error ||
                        (res.status === 413
                            ? 'The attachment exceeds the server upload limit.'
                            : 'Failed to send message.'),
                );
            }
        } catch {
            toast.error('An error occurred. Please try again.');
        } finally {
            setSending(false);
        }
    };

    const filteredChats = chats.filter((chat) => {
        const matchesSearch =
            (chat.customer_name || '')
                .toLowerCase()
                .includes(searchQuery.toLowerCase()) ||
            chat.customer_phone.includes(searchQuery);

        if (!matchesSearch) {
            return false;
        }

        if (chatFilter === 'named') {
            return !!chat.customer_name;
        }

        if (chatFilter === 'active') {
            if (!chat.last_message_at) {
                return false;
            }

            const date = new Date(chat.last_message_at);

            if (isNaN(date.getTime())) {
                return true;
            }

            return date >= oneDayAgo;
        }

        return true;
    });

    const inboxRef = React.useRef<HTMLDivElement>(null);
    const historyRef = React.useRef<HTMLDivElement>(null);
    const latestMessageId = messages.at(-1)?.id;

    React.useEffect(() => {
        const viewport = window.visualViewport;
        const inbox = inboxRef.current;

        if (!viewport || !inbox) {
            return;
        }

        const updateHeight = () => {
            if (viewport.scale !== 1) {
                return;
            }

            inbox.style.setProperty('--inbox-viewport', viewport.height + 'px');
        };

        updateHeight();
        viewport.addEventListener('resize', updateHeight);

        return () => viewport.removeEventListener('resize', updateHeight);
    }, []);

    React.useEffect(() => {
        const history = historyRef.current;

        if (history && latestMessageId !== undefined) {
            history.scrollTop = history.scrollHeight;
        }
    }, [latestMessageId]);

    const getInitials = (name: string) => {
        return name
            .split(' ')
            .map((n) => n[0])
            .slice(0, 2)
            .join('')
            .toUpperCase();
    };

    const renderMessageStatus = (status: string) => {
        const lower = status.toLowerCase();

        if (lower === 'read') {
            return (
                <CheckCheck className="h-3.5 w-3.5 font-bold text-sky-400" />
            );
        } else if (lower === 'delivered') {
            return <CheckCheck className="h-3.5 w-3.5 text-zinc-300" />;
        } else if (lower === 'sent') {
            return <Check className="h-3.5 w-3.5 text-zinc-300" />;
        } else if (lower === 'failed') {
            return <ShieldAlert className="h-3.5 w-3.5 text-rose-500" />;
        }

        return <Clock className="h-3 w-3 text-zinc-400" />;
    };

    return (
        <>
            <Head title="WhatsApp Inbox" />
            <div
                ref={inboxRef}
                className="@container flex h-[calc(var(--inbox-viewport,100dvh)-var(--app-header-height,3.5rem)-var(--inbox-bottom))] w-full overflow-hidden border-y border-border/60 bg-card [--inbox-bottom:0px] sm:rounded-xl sm:border sm:shadow-sm sm:[--inbox-bottom:1.5rem]"
            >
                {/* 1. Left Pane: Accounts & Conversations List */}
                <div
                    className={cn(
                        'w-full shrink-0 flex-col bg-slate-50/40 @2xl:flex @2xl:w-64 @2xl:border-r dark:bg-zinc-950/20',
                        selectedChat ? 'hidden' : 'flex',
                    )}
                >
                    {/* Account Switcher Header */}
                    <div className="flex flex-col gap-2 border-b p-4">
                        <label
                            htmlFor="inbox-account"
                            className="flex items-center justify-between text-xs font-semibold text-muted-foreground"
                        >
                            <span className="flex items-center gap-1">
                                <Smartphone className="h-3 w-3 text-primary" />
                                <span>WhatsApp Sender</span>
                            </span>
                            <span className="rounded bg-primary/10 px-1.5 py-0.5 font-mono text-[9px] font-bold text-primary">
                                {chats.length} chats
                            </span>
                        </label>
                        <select
                            id="inbox-account"
                            value={selectedAccountId}
                            onChange={(e) =>
                                handleAccountChange(Number(e.target.value))
                            }
                            className="h-11 w-full cursor-pointer rounded-lg border border-border bg-background px-3 text-base font-semibold text-foreground focus:ring-1 focus:ring-primary focus:outline-none @2xl:h-9 @2xl:text-sm"
                        >
                            {accounts.map((acc) => (
                                <option key={acc.id} value={acc.id}>
                                    {acc.display_name || acc.phone_number}
                                </option>
                            ))}
                        </select>
                    </div>

                    {/* Search Field */}
                    <div className="relative border-b p-3">
                        <Search className="pointer-events-none absolute top-1/2 left-6 size-4 -translate-y-1/2 text-muted-foreground/70" />
                        <Input
                            type="search"
                            aria-label="Search conversations"
                            placeholder="Search conversations"
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                            className="border-border/80 bg-background pl-9 text-base focus:border-primary @2xl:h-9 @2xl:text-sm"
                        />
                    </div>

                    {/* Chat Filters */}
                    <div className="flex gap-1.5 border-b bg-slate-50/20 px-3 py-2 select-none dark:bg-zinc-950/5">
                        <button
                            onClick={() => setChatFilter('all')}
                            className={`min-h-10 flex-1 rounded-md px-2 py-1.5 text-center text-xs font-semibold transition-all @2xl:min-h-8 ${
                                chatFilter === 'all'
                                    ? 'border border-primary/20 bg-primary/10 text-primary'
                                    : 'border border-transparent text-muted-foreground hover:bg-zinc-100 dark:hover:bg-zinc-900'
                            }`}
                        >
                            All
                        </button>
                        <button
                            onClick={() => setChatFilter('named')}
                            className={`min-h-10 flex-1 rounded-md px-2 py-1.5 text-center text-xs font-semibold transition-all @2xl:min-h-8 ${
                                chatFilter === 'named'
                                    ? 'border border-primary/20 bg-primary/10 text-primary'
                                    : 'border border-transparent text-muted-foreground hover:bg-zinc-100 dark:hover:bg-zinc-900'
                            }`}
                        >
                            Customers
                        </button>
                        <button
                            onClick={() => setChatFilter('active')}
                            className={`min-h-10 flex-1 rounded-md px-2 py-1.5 text-center text-xs font-semibold transition-all @2xl:min-h-8 ${
                                chatFilter === 'active'
                                    ? 'border border-primary/20 bg-primary/10 text-primary'
                                    : 'border border-transparent text-muted-foreground hover:bg-zinc-100 dark:hover:bg-zinc-900'
                            }`}
                        >
                            Active (24h)
                        </button>
                    </div>

                    {/* Conversations List */}
                    <div className="min-h-0 flex-1 divide-y divide-border/30 overflow-y-auto overscroll-contain">
                        {filteredChats.length > 0 ? (
                            filteredChats.map((chat) => {
                                const isSelected = selectedChat?.id === chat.id;
                                const initials = getInitials(
                                    chat.customer_name || 'Customer',
                                );

                                return (
                                    <button
                                        key={chat.id}
                                        onClick={() => handleSelectChat(chat)}
                                        disabled={sending}
                                        className={`flex w-full items-start gap-3 border-l-4 p-4 text-left transition-all duration-200 ${
                                            isSelected
                                                ? 'border-l-primary bg-primary/5 dark:bg-primary/10'
                                                : 'border-l-transparent hover:bg-zinc-50/50 dark:hover:bg-zinc-900/30'
                                        }`}
                                    >
                                        <div
                                            className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-xs font-bold ${
                                                isSelected
                                                    ? 'bg-primary text-white'
                                                    : 'bg-zinc-200 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300'
                                            }`}
                                        >
                                            {initials}
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <div className="mb-0.5 flex items-baseline justify-between gap-2">
                                                <span className="truncate text-sm font-semibold text-foreground">
                                                    {chat.customer_name ||
                                                        chat.customer_phone}
                                                </span>
                                                {chat.last_message_at && (
                                                    <span className="shrink-0 text-xs whitespace-nowrap text-muted-foreground">
                                                        <LiveTime
                                                            date={
                                                                chat.last_message_at
                                                            }
                                                        />
                                                    </span>
                                                )}
                                            </div>
                                            <p className="truncate text-xs text-muted-foreground">
                                                {chat.customer_phone}
                                            </p>
                                        </div>
                                    </button>
                                );
                            })
                        ) : (
                            <div className="space-y-2 p-12 text-center text-xs text-muted-foreground">
                                <MessageSquare className="mx-auto h-8 w-8 text-muted-foreground opacity-30" />
                                <p className="font-semibold">
                                    No discussions found
                                </p>
                                <p className="mx-auto max-w-[200px] text-[10px] leading-relaxed text-muted-foreground/80">
                                    No active incoming messages or linked chats
                                    for this phone number.
                                </p>
                            </div>
                        )}
                    </div>
                </div>

                {/* 2. Middle Pane: Live Chat Feed */}
                <div
                    className={cn(
                        'relative min-h-0 min-w-0 flex-1 flex-col bg-background @2xl:flex @5xl:border-r @5xl:border-border/40',
                        selectedChat ? 'flex' : 'hidden',
                    )}
                >
                    {selectedChat ? (
                        <>
                            {/* Chat Toolbar Header */}
                            <div className="flex shrink-0 items-center justify-between gap-1 border-b bg-slate-50/30 px-2 py-2 @2xl:px-4 dark:bg-zinc-950/10">
                                <div className="flex min-w-0 items-center gap-2 @2xl:gap-3">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label="Back to conversations"
                                        disabled={sending}
                                        onClick={() => setSelectedChat(null)}
                                        className="size-11 shrink-0 @2xl:hidden"
                                    >
                                        <ArrowLeft className="size-4" />
                                    </Button>
                                    <div className="grid size-9 shrink-0 place-items-center rounded-full bg-primary/10 text-xs font-bold text-primary">
                                        {getInitials(
                                            selectedChat.customer_name ||
                                                'Customer',
                                        )}
                                    </div>
                                    <div className="min-w-0">
                                        <h4 className="truncate text-sm font-semibold text-foreground">
                                            {selectedChat.customer_name ||
                                                selectedChat.customer_phone}
                                        </h4>
                                        <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <span className="truncate text-xs text-muted-foreground">
                                                {selectedChat.customer_phone}
                                            </span>
                                            {sessionOpen ? (
                                                <span className="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2 py-0.5 text-[9px] font-bold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">
                                                    <Clock className="h-2.5 w-2.5" />
                                                    <span>
                                                        {formatSessionTime(
                                                            sessionRemaining,
                                                        )}
                                                    </span>
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[9px] font-bold text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                                                    <ShieldAlert className="h-2.5 w-2.5 text-amber-600 dark:text-amber-400" />
                                                    <span>Session Closed</span>
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                </div>
                                <div className="flex shrink-0 items-center">
                                    <Sheet>
                                        <SheetTrigger asChild>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label="Contact info"
                                                className="size-11 @5xl:hidden"
                                            >
                                                <Info className="size-4" />
                                            </Button>
                                        </SheetTrigger>
                                        <SheetContent
                                            side="right"
                                            className="w-[min(22rem,calc(100vw-1rem))] overflow-y-auto"
                                        >
                                            <SheetHeader className="pr-12">
                                                <SheetTitle>
                                                    Contact info
                                                </SheetTitle>
                                                <SheetDescription className="wrap-anywhere">
                                                    {selectedChat.customer_name ||
                                                        'WhatsApp customer'}
                                                </SheetDescription>
                                            </SheetHeader>
                                            <dl className="grid gap-4 px-4 text-sm">
                                                <div>
                                                    <dt className="text-muted-foreground">
                                                        Phone number
                                                    </dt>
                                                    <dd>
                                                        {
                                                            selectedChat.customer_phone
                                                        }
                                                    </dd>
                                                </div>
                                                <div>
                                                    <dt className="text-muted-foreground">
                                                        Reply window
                                                    </dt>
                                                    <dd>
                                                        {sessionOpen
                                                            ? formatSessionTime(
                                                                  sessionRemaining,
                                                              )
                                                            : 'Closed'}
                                                    </dd>
                                                </div>
                                                {selectedChat.last_message_at && (
                                                    <div>
                                                        <dt className="text-muted-foreground">
                                                            Last message
                                                        </dt>
                                                        <dd>
                                                            <LiveTime
                                                                date={
                                                                    selectedChat.last_message_at
                                                                }
                                                            />
                                                        </dd>
                                                    </div>
                                                )}
                                            </dl>
                                        </SheetContent>
                                    </Sheet>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className={`hidden size-9 @5xl:inline-flex ${showDetailPanel ? 'bg-primary/5 text-primary' : 'text-muted-foreground'}`}
                                        onClick={() =>
                                            setShowDetailPanel(!showDetailPanel)
                                        }
                                        title="Toggle Contact Info"
                                    >
                                        <Info className="h-4 w-4" />
                                    </Button>
                                </div>
                            </div>

                            {/* Live Message History */}
                            <div
                                ref={historyRef}
                                className="min-h-0 flex-1 space-y-3 overflow-y-auto overscroll-contain bg-slate-50/20 p-3 @2xl:space-y-4 @2xl:p-6 dark:bg-zinc-950/5"
                            >
                                {loadingMessages ? (
                                    <div className="flex h-full items-center justify-center text-xs text-muted-foreground">
                                        Loading chat transcripts...
                                    </div>
                                ) : messages.length > 0 ? (
                                    messages.map((msg) => {
                                        const isOutbound =
                                            msg.direction === 'outbound';

                                        return (
                                            <div
                                                key={msg.id}
                                                className={`flex ${isOutbound ? 'justify-end' : 'justify-start'}`}
                                            >
                                                <div
                                                    className={`relative max-w-[88%] min-w-0 rounded-2xl px-3 py-2 text-sm leading-relaxed shadow-sm @2xl:max-w-[75%] ${
                                                        isOutbound
                                                            ? 'rounded-tr-none bg-primary text-white'
                                                            : 'rounded-tl-none border border-border/20 bg-zinc-100 text-foreground dark:bg-zinc-800'
                                                    }`}
                                                >
                                                    {msg.has_media && (
                                                        <MessageAttachment
                                                            message={msg}
                                                        />
                                                    )}
                                                    {msg.body && (
                                                        <p className="font-sans wrap-anywhere whitespace-pre-wrap">
                                                            {msg.body}
                                                        </p>
                                                    )}

                                                    {/* Time & Delivery Badge */}
                                                    <div className="mt-1.5 flex items-center justify-end gap-1 text-[8px] opacity-70">
                                                        <span>
                                                            {msg.sent_at
                                                                ? new Date(
                                                                      msg.sent_at,
                                                                  ).toLocaleTimeString(
                                                                      [],
                                                                      {
                                                                          hour: '2-digit',
                                                                          minute: '2-digit',
                                                                      },
                                                                  )
                                                                : new Date(
                                                                      msg.created_at,
                                                                  ).toLocaleTimeString(
                                                                      [],
                                                                      {
                                                                          hour: '2-digit',
                                                                          minute: '2-digit',
                                                                      },
                                                                  )}
                                                        </span>
                                                        {isOutbound &&
                                                            renderMessageStatus(
                                                                msg.status,
                                                            )}
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })
                                ) : (
                                    <div className="flex h-full flex-col items-center justify-center space-y-2 p-8 text-center text-xs text-muted-foreground">
                                        <MessageSquare className="h-8 w-8 text-primary opacity-30" />
                                        <p className="font-semibold text-foreground">
                                            Empty Chat Log
                                        </p>
                                        <p className="max-w-xs text-[10px] leading-relaxed">
                                            Send a template or text response
                                            below to reply to this customer
                                            within the standard 24-hour Meta
                                            service window.
                                        </p>
                                    </div>
                                )}
                            </div>

                            {/* Outbound Messaging Form */}
                            <form
                                onSubmit={handleSendMessage}
                                className="flex max-h-[65%] shrink-0 flex-col gap-2 overflow-y-auto overscroll-contain border-t bg-background px-2 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] @2xl:max-h-[75%] @2xl:p-4"
                            >
                                {/* Warning Alert if session is closed */}
                                {!sessionOpen && (
                                    <div className="mx-1 mb-2 flex items-start gap-2.5 rounded-lg border border-amber-200 bg-amber-50 p-3 dark:border-amber-900/50 dark:bg-amber-950/20">
                                        <ShieldAlert className="mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400" />
                                        <div className="flex-1 text-left text-[11px] leading-normal text-amber-800 dark:text-amber-300">
                                            <span className="font-bold">
                                                24-Hour Session Closed:
                                            </span>{' '}
                                            You can only reply with an approved
                                            template. When the customer replies,
                                            you can send text and attachments.
                                        </div>
                                    </div>
                                )}

                                {/* Mode selector buttons if session is open */}
                                {sessionOpen && (
                                    <div className="mb-2 flex gap-2 border-b px-1 pb-2 select-none">
                                        <button
                                            type="button"
                                            onClick={() => setMode('text')}
                                            className={`min-h-9 rounded-md px-3 py-1.5 text-xs font-semibold transition ${
                                                mode === 'text'
                                                    ? 'border border-primary/20 bg-primary/10 text-primary'
                                                    : 'text-muted-foreground hover:bg-zinc-100 dark:hover:bg-zinc-900'
                                            }`}
                                        >
                                            Reply
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setMode('template')}
                                            className={`min-h-9 rounded-md px-3 py-1.5 text-xs font-semibold transition ${
                                                mode === 'template'
                                                    ? 'border border-primary/20 bg-primary/10 text-primary'
                                                    : 'text-muted-foreground hover:bg-zinc-100 dark:hover:bg-zinc-900'
                                            }`}
                                        >
                                            Official Template
                                        </button>
                                    </div>
                                )}

                                {mode === 'text' ? (
                                    <div className="flex flex-col gap-2">
                                        {attachment && (
                                            <div className="flex min-w-0 items-center gap-2 rounded-md border px-2 py-1 text-xs">
                                                <Paperclip className="size-3.5 shrink-0" />
                                                <span
                                                    className="min-w-0 flex-1 truncate"
                                                    title={attachment.name}
                                                >
                                                    {attachment.name}
                                                </span>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label="Remove attachment"
                                                    disabled={sending}
                                                    onClick={() =>
                                                        setAttachment(null)
                                                    }
                                                >
                                                    <X className="size-4" />
                                                </Button>
                                            </div>
                                        )}
                                        <div className="flex items-end gap-2">
                                            <input
                                                type="file"
                                                ref={attachmentInput}
                                                accept={acceptedAttachments}
                                                className="hidden"
                                                onChange={(event) => {
                                                    const file =
                                                        event.currentTarget
                                                            .files?.[0];

                                                    if (file) {
                                                        setAttachment(file);
                                                    }

                                                    event.currentTarget.value =
                                                        '';
                                                }}
                                            />
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="icon"
                                                aria-label="Attach file"
                                                className="size-11 shrink-0"
                                                disabled={
                                                    sending || !sessionOpen
                                                }
                                                onClick={() =>
                                                    attachmentInput.current?.click()
                                                }
                                            >
                                                <Paperclip className="size-4" />
                                            </Button>
                                            {!isAudioAttachment && (
                                                <Textarea
                                                    value={newMessage}
                                                    onChange={(event) =>
                                                        setNewMessage(
                                                            event.target.value,
                                                        )
                                                    }
                                                    onKeyDown={(event) => {
                                                        if (
                                                            event.key ===
                                                                'Enter' &&
                                                            !event.shiftKey &&
                                                            !event.nativeEvent
                                                                .isComposing
                                                        ) {
                                                            event.preventDefault();
                                                            event.currentTarget.form?.requestSubmit();
                                                        }
                                                    }}
                                                    aria-label={
                                                        attachment
                                                            ? 'Caption'
                                                            : 'Message'
                                                    }
                                                    placeholder={
                                                        attachment
                                                            ? 'Add a caption…'
                                                            : 'Type a message…'
                                                    }
                                                    rows={1}
                                                    maxLength={
                                                        attachment ? 1024 : 4096
                                                    }
                                                    className="max-h-32 min-h-11 min-w-0 flex-1 resize-none px-3 py-2 text-base @2xl:resize-y @2xl:text-sm"
                                                    disabled={
                                                        sending || !sessionOpen
                                                    }
                                                />
                                            )}
                                            <Button
                                                type="submit"
                                                disabled={
                                                    (!attachment &&
                                                        !newMessage.trim()) ||
                                                    sending ||
                                                    !sessionOpen
                                                }
                                                aria-label="Send message"
                                                className="h-11 min-w-11 shrink-0 gap-1.5 bg-primary px-2 text-white shadow-sm hover:bg-primary/95 @2xl:px-4"
                                            >
                                                <Send className="h-3.5 w-3.5" />
                                                <span className="hidden text-xs min-[360px]:inline">
                                                    {sending
                                                        ? 'Sending...'
                                                        : 'Send'}
                                                </span>
                                            </Button>
                                        </div>
                                    </div>
                                ) : (
                                    <div className="flex flex-col gap-3 p-1 text-left">
                                        <div className="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-end gap-x-2 gap-y-1">
                                            <label
                                                htmlFor="inbox-template"
                                                className="col-span-full text-xs font-semibold text-muted-foreground"
                                            >
                                                Approved template
                                            </label>
                                            <select
                                                id="inbox-template"
                                                value={selectedTemplateId}
                                                onChange={(e) => {
                                                    setSelectedTemplateId(
                                                        Number(
                                                            e.target.value,
                                                        ) || '',
                                                    );
                                                    setTemplateVars([]);
                                                }}
                                                className="h-11 w-full min-w-0 cursor-pointer rounded-lg border border-border bg-background px-2 text-base font-semibold text-foreground focus:ring-1 focus:ring-primary focus:outline-none @2xl:text-sm"
                                            >
                                                <option value="">
                                                    Choose template
                                                </option>
                                                {templates.map((t) => (
                                                    <option
                                                        key={t.id}
                                                        value={t.id}
                                                    >
                                                        {t.name} ({t.language})
                                                    </option>
                                                ))}
                                            </select>
                                            <Button
                                                type="submit"
                                                disabled={
                                                    !selectedTemplateId ||
                                                    sending
                                                }
                                                className="h-11 gap-1.5 bg-primary px-3 text-white shadow-sm hover:bg-primary/95"
                                            >
                                                <Send className="h-3.5 w-3.5" />
                                                <span className="text-xs">
                                                    {sending
                                                        ? 'Sending...'
                                                        : 'Send Template'}
                                                </span>
                                            </Button>
                                        </div>

                                        {selectedTemplateId && (
                                            <div className="flex flex-col gap-2.5 rounded-lg border bg-slate-50/50 p-3 dark:bg-zinc-950/20">
                                                <span className="text-[10px] font-extrabold tracking-wider text-muted-foreground uppercase">
                                                    Template Variables:
                                                </span>
                                                {(() => {
                                                    const selectedTemplate =
                                                        templates.find(
                                                            (t) =>
                                                                t.id ===
                                                                selectedTemplateId,
                                                        );
                                                    const vars =
                                                        getTemplateVariables(
                                                            selectedTemplate,
                                                        );

                                                    if (vars.length === 0) {
                                                        return (
                                                            <span className="text-xs text-muted-foreground italic">
                                                                No variables
                                                                required for
                                                                this template.
                                                            </span>
                                                        );
                                                    }

                                                    return vars.map(
                                                        (varName, idx) => (
                                                            <div
                                                                key={idx}
                                                                className="flex items-center gap-2"
                                                            >
                                                                <span
                                                                    className="max-w-[120px] min-w-[70px] shrink-0 truncate font-mono text-[10px] font-bold text-muted-foreground"
                                                                    title={`{{${varName}}}`}
                                                                >
                                                                    {'{{'}
                                                                    {varName}
                                                                    {'}}'}
                                                                </span>
                                                                <Input
                                                                    placeholder={`Enter value for ${varName}...`}
                                                                    value={
                                                                        templateVars[
                                                                            idx
                                                                        ] || ''
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) => {
                                                                        const val =
                                                                            e
                                                                                .target
                                                                                .value;
                                                                        setTemplateVars(
                                                                            (
                                                                                prev,
                                                                            ) => {
                                                                                const copy =
                                                                                    [
                                                                                        ...prev,
                                                                                    ];
                                                                                copy[
                                                                                    idx
                                                                                ] =
                                                                                    val;

                                                                                return copy;
                                                                            },
                                                                        );
                                                                    }}
                                                                    className="min-w-0 flex-1 text-base @2xl:text-sm"
                                                                />
                                                            </div>
                                                        ),
                                                    );
                                                })()}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </form>
                        </>
                    ) : (
                        <div className="flex flex-1 flex-col items-center justify-center space-y-4 p-12 text-center">
                            <div className="rounded-full bg-primary/10 p-4 text-primary">
                                <MessageSquare className="h-8 w-8" />
                            </div>
                            <h3 className="text-lg font-bold text-foreground">
                                WhatsApp Conversation Hub
                            </h3>
                            <p className="max-w-md text-xs leading-relaxed text-muted-foreground">
                                Select a contact conversation from the sidebar
                                list to retrieve chat threads, deliver service
                                templates, or start messaging in real-time.
                            </p>
                        </div>
                    )}
                </div>

                {/* 3. Right Pane: Customer Details Side Panel */}
                {selectedChat && showDetailPanel && (
                    <div className="relative hidden w-64 shrink-0 flex-col bg-slate-50/20 p-6 @5xl:flex dark:bg-zinc-950/10">
                        <button
                            onClick={() => setShowDetailPanel(false)}
                            className="absolute top-4 right-4 rounded-md p-1 text-muted-foreground hover:bg-zinc-200 dark:hover:bg-zinc-800"
                        >
                            <X className="h-4 w-4" />
                        </button>

                        <div className="mt-4 flex flex-col items-center border-b border-border/40 pb-6 text-center">
                            <div className="relative">
                                <div className="mb-3 flex h-16 w-16 items-center justify-center rounded-full bg-primary/15 text-xl font-bold text-primary shadow-inner">
                                    {getInitials(
                                        selectedChat.customer_name ||
                                            'Customer',
                                    )}
                                </div>
                                <span className="absolute right-1 bottom-2 h-3.5 w-3.5 animate-pulse rounded-full border-2 border-background bg-emerald-500"></span>
                            </div>
                            <h4 className="text-sm font-bold text-foreground">
                                {selectedChat.customer_name ||
                                    'WhatsApp Customer'}
                            </h4>
                            <span className="mt-1.5 inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-[9px] font-semibold text-primary">
                                Active Chat
                            </span>
                        </div>

                        <div className="flex-1 space-y-5 overflow-y-auto py-6 text-left">
                            <div>
                                <span className="text-[10px] font-bold tracking-wider text-muted-foreground uppercase">
                                    Phone Number
                                </span>
                                <div className="mt-1 flex items-center gap-2 font-mono text-xs font-semibold text-foreground">
                                    <Phone className="h-3.5 w-3.5 text-primary" />
                                    <span>{selectedChat.customer_phone}</span>
                                </div>
                            </div>

                            {selectedChat.last_message_at && (
                                <div>
                                    <span className="text-[10px] font-bold tracking-wider text-muted-foreground uppercase">
                                        Last Message Time
                                    </span>
                                    <div className="mt-1 flex items-center gap-2 text-xs font-semibold text-foreground">
                                        <Calendar className="h-3.5 w-3.5 text-primary" />
                                        <span>
                                            <LiveTime
                                                date={
                                                    selectedChat.last_message_at
                                                }
                                            />
                                        </span>
                                    </div>
                                </div>
                            )}

                            <div className="border-t border-border/30 pt-4">
                                <span className="block-title mb-2 block flex items-center gap-1 text-[10px] font-bold tracking-wider text-muted-foreground uppercase">
                                    <BarChart3 className="h-3.5 w-3.5 text-primary" />
                                    <span>Chat Performance</span>
                                </span>
                                <div className="space-y-2 rounded-lg border border-border/50 bg-background p-3 text-[10px] text-muted-foreground">
                                    <div className="flex justify-between">
                                        <span>Transmitted Count:</span>
                                        <span className="font-semibold text-foreground">
                                            {messages.length} messages
                                        </span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span>Inbound messages:</span>
                                        <span className="font-semibold text-foreground">
                                            {
                                                messages.filter(
                                                    (m) =>
                                                        m.direction ===
                                                        'inbound',
                                                ).length
                                            }
                                        </span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span>Outbound responses:</span>
                                        <span className="font-semibold text-foreground">
                                            {
                                                messages.filter(
                                                    (m) =>
                                                        m.direction ===
                                                        'outbound',
                                                ).length
                                            }
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <div className="border-t border-border/30 pt-4">
                                <span className="block-title mb-2 block flex items-center gap-1 text-[10px] font-bold tracking-wider text-muted-foreground uppercase">
                                    <Database className="h-3.5 w-3.5 text-primary" />
                                    <span>Meta Session Info</span>
                                </span>
                                <div className="space-y-2 rounded-lg border border-border/50 bg-background p-3 text-[10px] text-muted-foreground">
                                    <div className="flex justify-between">
                                        <span>Channel:</span>
                                        <span className="font-semibold text-foreground">
                                            WhatsApp API
                                        </span>
                                    </div>
                                    <div className="flex justify-between">
                                        <span>Session window:</span>
                                        <span className="font-semibold text-foreground">
                                            {sessionOpen
                                                ? 'Open (24h)'
                                                : 'Closed'}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}

InboxIndex.layout = { flushOnMobile: true };
