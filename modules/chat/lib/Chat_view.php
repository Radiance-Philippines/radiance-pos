<?php
use Radiance\AppConfig;
use Radiance\Lang;

/**
 * The chat's small display rules (modules/chat/views): a message's time in the shop's time format without seconds,
 * the day line (Today, Yesterday, else the shop's date format), a person's initials and the hue of their circle.
 */
final class Chat_view
{
    /** 10:31 AM (the shop's time format, seconds left out) */
    public static function time(string $at): string
    {
        $t = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at);
        if ($t === false) {
            return '';
        }
        $format = trim((string) preg_replace('/[:.]s\b/', '', AppConfig::get('timeformat', 'h:i A'))) ?: 'h:i A';

        return $t->format($format);
    }

    public static function day(string $at): string
    {
        return substr($at, 0, 10);
    }

    /** Today / Yesterday / 10/22/2026 */
    public static function day_label(string $at, ?string $today = null): string
    {
        $today ??= date('Y-m-d');
        $day = self::day($at);
        if ($day === $today) {
            return Lang::line('rpos_chat_today');
        }
        if ($day === date('Y-m-d', strtotime($today . ' -1 day'))) {
            return Lang::line('rpos_chat_yesterday');
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $d ? $d->format(AppConfig::get('dateformat', 'm/d/Y')) : $day;
    }

    /** The list's time: today's messages by time, older ones by date */
    public static function when(?string $at): string
    {
        if ($at === null || $at === '') {
            return '';
        }

        return self::day($at) === date('Y-m-d') ? self::time($at) : self::day_label($at);
    }

    /** "RS" for Rosemarie Saba */
    public static function initials(string $name): string
    {
        $out = '';
        foreach (preg_split('/\s+/u', trim($name)) ?: [] as $part) {
            if ($part !== '' && mb_strlen($out) < 2) {
                $out .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }

        return $out !== '' ? $out : '?';
    }

    /** A steady hue per person for their circle (0-359) */
    public static function hue(int $id): int
    {
        return ($id * 47) % 360;
    }

    /** The message as HTML: escaped, line breaks kept */
    public static function body(string $body): string
    {
        return nl2br(rpos_e($body), false);
    }
}
