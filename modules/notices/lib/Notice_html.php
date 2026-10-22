<?php
/**
 * Notices as safe HTML: RadOSPOS helpers/radiance_html_helper.php (release 850e450, C-112), ported as it is.
 * A notice's title and message were printed as they were saved, so anyone who can write a notice (or an item name,
 * which receiving notices copy) could put a script on every employee's notice board. Everything is escaped first
 * and only the formatting the notices on the 23 client databases actually use is given back, rebuilt without
 * attributes:
 *   b strong i em u small p h3 h4 h5 blockquote ul ol li br hr, span class="badge" (the acknowledgement),
 *   a href = http(s) / mailto / a path (the receiving notice's link), target="_blank" rel="noopener noreferrer"
 *   (and its data-receiving-id when it is a number)
 * Anything else stays visible as text. Tags left open are closed and stray closing tags dropped, so a notice cannot
 * change the rest of the page. Saved notices are not changed (old data is never touched).
 * Unit-tested: tests/NoticesHtmlTest.php.
 */
final class Notice_html
{
    /** The tags a notice may use; br and hr have no closing tag */
    public const TAGS = ['b', 'strong', 'i', 'em', 'u', 'small', 'p', 'h3', 'h4', 'h5', 'blockquote', 'ul', 'ol', 'li', 'span', 'a', 'br', 'hr'];

    /** radiance_notice_html(): the notice text as safe HTML */
    public static function html(?string $html): string
    {
        $text = htmlspecialchars((string) $html, ENT_QUOTES, 'UTF-8', false);
        $open = [];

        $safe = preg_replace_callback('#&lt;(/?)([a-zA-Z][a-zA-Z0-9]*)((?:(?!&gt;).)*?)/?&gt;#s', static function (array $m) use (&$open): string {
            $tag = strtolower($m[2]);
            if (!in_array($tag, self::TAGS, true)) {
                return $m[0];
            }
            if ($tag === 'br' || $tag === 'hr') {
                return $m[1] === '/' ? '' : "<$tag>";
            }
            if ($m[1] === '/') {
                $at = array_search($tag, array_reverse($open, true), true);
                if ($at === false) {
                    return '';
                }
                $closing = '';
                while (count($open) > $at) {
                    $closing .= '</' . array_pop($open) . '>';
                }

                return $closing;
            }
            $open[] = $tag;

            return self::open_tag($tag, html_entity_decode($m[3], ENT_QUOTES, 'UTF-8'));
        }, $text);

        while ($open) {
            $safe .= '</' . array_pop($open) . '>';
        }

        return (string) $safe;
    }

    /** The plain text of a notice title (the list's CSV, a toast): its tags removed, entities decoded */
    public static function text(?string $html): string
    {
        return trim(html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** radiance_notice_open_tag(): an allowed opening tag rebuilt from its parsed attributes */
    private static function open_tag(string $tag, string $attributes): string
    {
        preg_match_all('#([a-zA-Z-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))#', $attributes, $found, PREG_SET_ORDER);
        $attr = [];
        foreach ($found as $a) {
            $attr[strtolower($a[1])] = trim(isset($a[4]) ? $a[4] : (isset($a[3]) && $a[3] !== '' ? $a[3] : $a[2]));
        }

        if ($tag === 'span') {
            return isset($attr['class']) && $attr['class'] === 'badge' ? '<span class="badge">' : '<span>';
        }
        if ($tag !== 'a') {
            return "<$tag>";
        }

        $href = $attr['href'] ?? '';
        if (!preg_match('#^(https?://|mailto:|/)[^\s<>"\'`]*$#i', $href)) {
            return '<a>';
        }
        $link = '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"';
        if (stripos($href, 'mailto:') !== 0) {
            $link .= ' target="_blank" rel="noopener noreferrer"';
        }
        if (isset($attr['data-receiving-id']) && ctype_digit($attr['data-receiving-id'])) {
            $link .= ' data-receiving-id="' . $attr['data-receiving-id'] . '"';
        }

        return $link . '>';
    }
}
