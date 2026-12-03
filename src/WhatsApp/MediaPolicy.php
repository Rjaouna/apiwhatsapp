<?php

namespace App\WhatsApp;

final class MediaPolicy
{
    private const array TYPES = [
        'image/jpeg' => ['image', 5], 'image/png' => ['image', 5],
        'video/mp4' => ['video', 16], 'video/3gpp' => ['video', 16],
        'audio/aac' => ['audio', 16], 'audio/amr' => ['audio', 16], 'audio/mpeg' => ['audio', 16],
        'audio/mp4' => ['audio', 16], 'audio/ogg' => ['audio', 16], 'application/ogg' => ['audio', 16],
        'image/webp' => ['sticker', 1], 'application/pdf' => ['document', 25],
        'text/plain' => ['document', 25], 'application/msword' => ['document', 25],
        'application/vnd.ms-excel' => ['document', 25], 'application/vnd.ms-powerpoint' => ['document', 25],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['document', 25],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['document', 25],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['document', 25],
    ];

    public static function identify(string $mime, int $size): ?string
    {
        $type = self::TYPES[$mime] ?? null;

        return $type !== null && $size > 0 && $size <= $type[1] * 1024 * 1024 ? $type[0] : null;
    }

    public static function filename(string $name): string
    {
        $clean = trim(preg_replace('/[^\pL\pN._ -]/u', '_', $name) ?? '', ". \t\n\r");

        return $clean === '' ? 'piece-jointe' : mb_substr($clean, 0, 100);
    }
}

