<?php

namespace App\Services\WhatsApp;

final class MessageMedia
{
    private const TYPES = [
        'image' => ['image/jpeg', 'image/png'],
        'video' => ['video/mp4', 'video/3gpp'],
        'audio' => ['audio/aac', 'audio/amr', 'audio/mpeg', 'audio/mp4', 'audio/ogg'],
        'document' => [
            'text/plain', 'application/pdf', 'application/msword', 'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ],
    ];

    public static function uploadType(?string $mimeType): ?string
    {
        foreach (self::TYPES as $type => $mimeTypes) {
            if (in_array($mimeType, $mimeTypes, true)) {
                return $type;
            }
        }

        return null;
    }

    public static function isMediaType(string $type): bool
    {
        return isset(self::TYPES[$type]) || $type === 'sticker';
    }

    public static function maxUploadMegabytes(string $type): int
    {
        return match ($type) {
            'image' => 5,
            'document' => 100,
            default => 16,
        };
    }

    public static function canPreview(string $type, string $mimeType): bool
    {
        return match ($type) {
            'image', 'audio', 'video' => self::uploadType($mimeType) === $type,
            'sticker' => $mimeType === 'image/webp',
            default => false,
        };
    }

    public static function filename(string $name): string
    {
        $name = preg_replace('~[\x00-\x1F\x7F/\\\\]+~u', '_', $name) ?? '';
        $name = trim($name, '. ');

        return $name === '' ? 'attachment' : mb_substr($name, 0, 255);
    }
}
