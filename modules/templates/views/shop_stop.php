<?php
/*
 * The page of a shop the admin has put on maintenance or closed (core/ShopMode; owner, 2026-10-25: maintenance "Full
 * stop, Radiance gets in", ban "Closed, data kept"), in the look of posv3's Not found page (deploy/site/not-found.html,
 * #60), in English and Tagalog as that page is. Radiance support gets in from admin.radianceph.com (modules/sso, #124):
 * nobody signs in here while it shows, but for the holder of an access key from the admin on the closed page (#213).
 * $stop: maintenance | ban, $company: the shop's name, $access_key: null (maintenance), else [] or the notice to show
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
// a closed shop: "Have an access key?" under the words and buttons above, which stay as they are (#213, core/AccessKey;
// $access_key: [] or the notice of a refused key / an ended session, from modules/guard). Closed until asked (opened with
// the reason); the key goes in the form's body to login/key, never in an address; English with Taglish under it, as
// the rest of this page
$key_css = '';
if ($stop === 'ban' && is_array($access_key ?? null)) {
    $en = static fn (string $key): string => rpos_e(\Radiance\Lang::in('en-US', 'rpos_access_key', $key));
    $tl = static fn (string $key): string => rpos_e(\Radiance\Lang::in('tl-PH', 'rpos_access_key', $key));
    $open = !empty($access_key['open']);
    $note = is_string($access_key['text'] ?? null) ? '<p class="nf-key-note nf-key-' . ($open ? 'error' : 'warning nf-key-out') . '" role="alert" data-rpos-access-key-note>' . rpos_e($access_key['text']) . '</p>' : '';
    // an ended session's reason stands above the closed "Have an access key?", a refused key's inside it, opened
    $body .= (!$open ? $note : '') . '<details class="nf-key" data-rpos-access-key' . ($open ? ' open' : '') . '>'
        . '<summary class="nf-key-link"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z"/><circle cx="16.5" cy="7.5" r=".5" fill="currentColor"/></svg>'
        . '<span>' . $en('rpos_access_key_have') . '<small lang="tl">' . $tl('rpos_access_key_have') . '</small></span></summary>'
        . '<form class="nf-key-form" method="post" action="' . rpos_e(rpos_url('login/key')) . '" accept-charset="utf-8" autocomplete="off">' . rpos_csrf_field()
        . '<p class="nf-key-lead">' . $en('rpos_access_key_lead') . '<span lang="tl">' . $tl('rpos_access_key_lead') . '</span></p>'
        . ($open ? $note : '')
        . '<label class="nf-key-label" for="rpos-access-key">' . $en('rpos_access_key_field') . '</label>'
        . '<input class="nf-key-input" id="rpos-access-key" name="access_key" type="text" autocomplete="off" autocapitalize="characters" autocorrect="off" spellcheck="false" maxlength="' . \Radiance\AccessKey::INPUT_MAX . '" placeholder="RAK-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX" required>'
        . '<button class="nf-btn nf-primary nf-key-go" type="submit"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg>'
        . '<span>' . $en('rpos_access_key_go') . '<small lang="tl">' . $tl('rpos_access_key_go') . '</small></span></button>'
        . '</form></details>'
        . '<script data-rpos-access-key>(function(){var d=document.querySelector("details[data-rpos-access-key]");if(!d){return;}var f=function(){if(d.open){d.querySelector("input[name=access_key]").focus();}};d.addEventListener("toggle",f);f();})();</script>';
    $key_css = '.nf-key{margin:1.5rem 0 0;padding-top:1.1rem;border-top:1px solid #e2e8f0;text-align:left}'
        . '.nf-key-link{display:flex;align-items:center;justify-content:center;gap:.45rem;margin:0 auto;width:fit-content;padding:.35rem .6rem;border-radius:.6rem;color:#0369a1;font-weight:600;font-size:.95rem;cursor:pointer;list-style:none}'
        . '.nf-key-link::-webkit-details-marker{display:none}.nf-key-link:hover{background:#f0f9ff}.nf-key-link:focus-visible{outline:3px solid #7dd3fc;outline-offset:2px}'
        . '.nf-key-link span{display:flex;flex-direction:column;align-items:flex-start;line-height:1.15}.nf-key-link small{font-weight:500;font-size:.75rem;color:#64748b}'
        . '.nf-key-form{display:flex;flex-direction:column;gap:.6rem;margin-top:.9rem}'
        . '.nf-key-lead{margin:0;color:#334155;font-size:.92rem;line-height:1.5}.nf-key-lead span{display:block;margin-top:.2rem;color:#64748b}'
        . '.nf-key-note{margin:0;padding:.6rem .8rem;border-radius:.6rem;font-size:.92rem;line-height:1.45}.nf-key-error{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}.nf-key-warning{background:#fffbeb;color:#92400e;border:1px solid #fde68a}.nf-key-out{margin-top:1.25rem;text-align:left}'
        . '.nf-key-label{font-weight:600;font-size:.9rem;color:#0f172a}.nf-key-label small{font-weight:500;color:#64748b}'
        . '.nf-key-input{width:100%;min-height:3rem;padding:.6rem .8rem;border:1px solid #cbd5e1;border-radius:.7rem;font:600 max(16px,1rem)/1.3 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;letter-spacing:.04em;text-transform:uppercase;color:#0f172a;background:#fff}'
        . '.nf-key-input::placeholder{color:#94a3b8;text-transform:none;font-weight:500}.nf-key-input:focus{outline:none;border-color:#0369a1;box-shadow:0 0 0 4px #e0f2fe}'
        . '.nf-key-go{align-self:stretch;border:0;cursor:pointer;font-family:inherit}';
}
if ($page === '') {
    echo '<!doctype html><meta charset="utf-8"><title>' . $title . '</title>' . $body;

    return;
}
$page = (string) preg_replace('#<!--\n.*?-->\n#s', '', $page, 1);
if ($key_css !== '') {
    $page = (string) preg_replace('#</style>#', $key_css . '</style>', $page, 1);
}
$page = (string) preg_replace('#<title>.*?</title>#s', '<title>' . $title . ' · ' . $name . '</title>', $page, 1);
// the card's words and buttons, the brand and the sun kept
$page = (string) preg_replace_callback('#<p class="nf-code">.*?</div>\n  </div>\n</main>#s', static fn (): string => $body . "\n  </div>\n</main>", $page, 1);
// the address the person opened is not shown here
echo (string) preg_replace('#<script>.*?</script>#s', '', $page, 1);
