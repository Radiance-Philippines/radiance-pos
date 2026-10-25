<?php
use Radiance\AppConfig;
use Radiance\Lang;

require_once __DIR__ . '/Chat_presence.php';

/**
 * The chat's small display rules (modules/chat/views): a message's time in the shop's time format without seconds,
 * the day line (Today, Yesterday, else the shop's date format), a person's initials and the hue of their circle (with
 * the green dot while they are online, and their "Active 5 min ago" words, #105), and the message's text with the
 * people it mentions marked (#69).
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

    /**
     * A person's circle (their initials in their hue) with the green dot while they are online (#105); marked
     * [data-rpos-presence] so public/js/rpos-presence.js moves the dot as they come and go
     * @param array{state: string, text: string}|null $presence Chat_presence::visible()[$id]
     */
    public static function avatar(int $id, string $name, ?array $presence = null, string $class = ''): string
    {
        $online = ($presence['state'] ?? '') === Chat_presence::ON;

        return '<span class="rpos-chat-avatar' . ($online ? ' is-online' : '') . ($class !== '' ? ' ' . $class : '') . '" style="--rpos-hue: ' . self::hue($id) . '"'
            . ' data-rpos-presence="' . $id . '" aria-hidden="true">' . rpos_e(self::initials($name)) . '</span>';
    }

    /**
     * A person's online / active words ("Online", "Active 5 min ago", "Last seen yesterday"), empty and hidden when
     * they were never seen, or $none in its place (a direct conversation's head: "Direct message"); kept current by
     * public/js/rpos-presence.js ([data-rpos-presence-text])
     * @param array{state: string, text: string}|null $presence
     */
    public static function presence_text(int $id, ?array $presence, string $class = '', string $tag = 'span', string $none = ''): string
    {
        $text = $presence['text'] ?? $none;
        $online = ($presence['state'] ?? '') === Chat_presence::ON;
        $classes = trim('rpos-chat-presence' . ($online ? ' is-online' : '') . ' ' . $class);

        return '<' . $tag . ' class="' . $classes . '" data-rpos-presence-text="' . $id . '"' . ($none !== '' ? ' data-rpos-presence-none="' . rpos_e($none) . '"' : '')
            . ($text === '' ? ' hidden' : '') . '>' . rpos_e($text) . '</' . $tag . '>';
    }

    /**
     * The message as HTML: escaped, line breaks kept; the people it mentions (#69, person id => name as sent) marked
     * where the text says "@Name" (the person's own name stronger), each a [data-rpos-person] name (their card, #73)
     * @param array<int, string> $people
     */
    public static function body(string $body, array $people = [], int $me = 0): string
    {
        $html = rpos_e($body);
        if ($people !== []) {
            $by_name = [];
            foreach ($people as $id => $name) {
                $by_name[mb_strtolower(rpos_e($name))] ??= (int) $id;
            }
            // the longest names first, so "@Ana Cruz" is not marked as "@Ana"
            $names = array_keys($by_name);
            usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $pattern = '/(?<![\p{L}\p{N}@])@(' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $names)) . ')(?![\p{L}\p{N}])/iu';
            $html = (string) preg_replace_callback($pattern, static function (array $m) use ($by_name, $me): string {
                $id = $by_name[mb_strtolower($m[1])] ?? -1;
                if ($id === Chat_store::EVERYONE) {
                    // "@everyone" names the reader too; it has no person card
                    return '<span class="rpos-chat-at is-me is-everyone">@' . $m[1] . '</span>';
                }

                return '<span class="rpos-chat-at' . ($id === $me ? ' is-me' : '') . '" data-rpos-person="' . $id . '">@' . $m[1] . '</span>';
            }, $html);
        }

        return nl2br($html, false);
    }
}
