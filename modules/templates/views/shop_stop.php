<?php
/*
 * The page of a shop the admin has put on maintenance or closed (core/ShopMode; owner, 2026-10-25: maintenance "Full
 * stop, Radiance gets in", ban "Closed, data kept"), in the look of posv3's Not found page (deploy/site/not-found.html,
 * #60), in English and Tagalog as that page is. Radiance support gets in from admin.radianceph.com (modules/sso, #124):
 * nobody signs in here while it shows.
 * $stop: maintenance | ban, $company: the shop's name
 */
$page = (string) @file_get_contents(dirname(__DIR__, 3) . '/deploy/site/not-found.html');
$name = rpos_e($company !== '' ? $company : 'This shop');
if ($stop === 'maintenance') {
    $title = 'Maintenance';
    $body = '<p class="nf-code">Maintenance</p>'
        . '<h1>We\'ll be right back.</h1><p class="nf-tl" lang="tl">Babalik kami agad.</p>'
        . '<p class="nf-text">' . $name . ' is being updated by Radiance. Please try again in a few minutes; nothing of the shop is lost.</p>'
        . '<p class="nf-text" lang="tl">Inaayos ng Radiance ang ' . $name . '. Pakisubukan ulit pagkalipas ng ilang minuto; walang nawawala sa tindahan.</p>'
        . '<div class="nf-actions"><a class="nf-btn nf-primary" href="' . rpos_e(rpos_url()) . '"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/></svg><span>Try again<small lang="tl">Subukan ulit</small></span></a></div>';
} else {
    $title = 'Account closed';
    $body = '<p class="nf-code">Account closed</p>'
        . '<h1>This shop\'s account is closed.</h1><p class="nf-tl" lang="tl">Sarado na ang account ng tindahang ito.</p>'
        . '<p class="nf-text">' . $name . ' can no longer be used. Please contact Radiance Innovation Centers in the Philippines.</p>'
        . '<p class="nf-text" lang="tl">Hindi na magagamit ang ' . $name . '. Makipag-ugnayan po sa Radiance Innovation Centers in the Philippines.</p>'
        . '<div class="nf-actions"><a class="nf-btn nf-primary" href="mailto:support@radianceph.com"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg><span>Contact Radiance<small lang="tl">Makipag-ugnayan</small></span></a></div>';
}
if ($page === '') {
    echo '<!doctype html><meta charset="utf-8"><title>' . $title . '</title>' . $body;

    return;
}
$page = (string) preg_replace('#<!--\n.*?-->\n#s', '', $page, 1);
$page = (string) preg_replace('#<title>.*?</title>#s', '<title>' . $title . ' · ' . $name . '</title>', $page, 1);
// the card's words and buttons, the brand and the sun kept
$page = (string) preg_replace_callback('#<p class="nf-code">.*?</div>\n  </div>\n</main>#s', static fn (): string => $body . "\n  </div>\n</main>", $page, 1);
// the address the person opened is not shown here
echo (string) preg_replace('#<script>.*?</script>#s', '', $page, 1);
