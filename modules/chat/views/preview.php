<?php
/*
 * The chat's document preview page (#125, Chat::preview) inside the chat's sandboxed frame: the libraries this kind
 * of document needs (Chat_files::PREVIEWS) and ts/rpos-chat-preview.ts, which waits for the file from the chat
 * (rpos-chat.js) and draws it. $nonce, $kind, $libs, $name. Its styles are here: the frame has its own origin, so it
 * takes no stylesheet from the POS.
 */
$rpos_conf = [
    'kind' => $kind,
    'rows' => 1000,
    'pages' => 300,
    // the POS's own origin: the frame posts only to it and takes messages only from it (frame-ancestors 'self')
    'origin' => (static function (): string {
        $parts = parse_url(BASE_URL);

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    })(),
    'labels' => [
        'loading' => \Radiance\Lang::line('rpos_chat_preview_loading'),
        'failed' => \Radiance\Lang::line('rpos_chat_preview_failed'),
        'empty' => \Radiance\Lang::line('rpos_chat_preview_empty'),
        'rows' => \Radiance\Lang::line('rpos_chat_preview_rows', '%1'),
        'pages' => \Radiance\Lang::line('rpos_chat_preview_pages', '%1'),
    ],
];
?><!doctype html>
<html lang="<?php echo rpos_e(\Radiance\Lang::code()); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo rpos_e($name); ?></title>
<style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body { margin: 0; min-height: 100%; background: #e7e5e4; color: #1c1917; font: 14px/1.55 "Segoe UI", Roboto, Helvetica, Arial, sans-serif; -webkit-text-size-adjust: 100%; }
    #rpos-preview-root { padding: 12px; }
    .rpos-note { margin: 48px auto; max-width: 420px; color: #57534e; text-align: center; }
    .rpos-note.is-loading::before { content: ""; display: block; width: 28px; height: 28px; margin: 0 auto 12px; border: 3px solid #d6d3d1; border-top-color: #d97706; border-radius: 50%; animation: rpos-spin .8s linear infinite; }
    .rpos-note.is-error { color: #9a3412; }
    .rpos-cap { margin: 0 auto 10px; max-width: 900px; padding: 8px 12px; color: #78350f; font-size: 12px; background: #fef3c7; border: 1px solid #fcd34d; border-radius: 8px; }
    @keyframes rpos-spin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .rpos-note.is-loading::before { animation: none; } }
    .rpos-paper { margin: 0 auto; max-width: 900px; padding: 24px 28px; background: #fff; border-radius: 10px; box-shadow: 0 1px 3px rgb(0 0 0 / .12); overflow-wrap: anywhere; }
    pre.rpos-paper { white-space: pre-wrap; font: 13px/1.6 ui-monospace, Consolas, "Courier New", monospace; }
    .rpos-paper h1, .rpos-paper h2, .rpos-paper h3 { margin: 1.2em 0 .5em; line-height: 1.25; }
    .rpos-paper h1:first-child, .rpos-paper h2:first-child, .rpos-paper h3:first-child { margin-top: 0; }
    .rpos-paper table { border-collapse: collapse; margin: 1em 0; }
    .rpos-paper th, .rpos-paper td { padding: 6px 10px; border: 1px solid #d6d3d1; text-align: left; vertical-align: top; }
    .rpos-paper code { padding: 1px 4px; font: 12.5px ui-monospace, Consolas, monospace; background: #f5f5f4; border-radius: 4px; }
    .rpos-paper pre code { display: block; padding: 10px 12px; overflow-x: auto; }
    .rpos-paper blockquote { margin: 1em 0; padding: 2px 14px; color: #57534e; border-left: 3px solid #d97706; }
    .rpos-paper img { max-width: 100%; }
    .rpos-link { color: #b45309; text-decoration: underline; cursor: default; }
    .rpos-tabs { display: flex; gap: 6px; margin: 0 0 10px; overflow-x: auto; }
    .rpos-tabs button { flex: none; padding: 6px 12px; font: inherit; font-size: 13px; color: #44403c; background: #fff; border: 1px solid #d6d3d1; border-radius: 999px; cursor: pointer; }
    .rpos-tabs button[aria-selected="true"] { color: #fff; background: #b45309; border-color: #b45309; }
    .rpos-sheet { max-height: calc(100vh - 80px); overflow: auto; background: #fff; border: 1px solid #d6d3d1; border-radius: 8px; }
    .rpos-sheet table { border-collapse: separate; border-spacing: 0; font-size: 13px; }
    .rpos-sheet th, .rpos-sheet td { padding: 4px 8px; max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; border-right: 1px solid #e7e5e4; border-bottom: 1px solid #e7e5e4; }
    .rpos-sheet thead th { position: sticky; top: 0; z-index: 1; color: #57534e; font-weight: 600; text-align: center; background: #f5f5f4; }
    .rpos-sheet tbody th { position: sticky; left: 0; color: #78716c; font-weight: 500; text-align: right; background: #fafaf9; }
    .rpos-sheet thead th:first-child { left: 0; z-index: 2; }
    .rpos-pages { display: flex; flex-direction: column; align-items: center; gap: 12px; }
    .rpos-page { position: relative; background: #fff; box-shadow: 0 1px 3px rgb(0 0 0 / .18); }
    .rpos-page canvas { display: block; width: 100%; height: 100%; }
    .docx-wrapper { background: transparent !important; padding: 0 !important; }
    .docx-wrapper > section.docx { margin-bottom: 12px !important; box-shadow: 0 1px 3px rgb(0 0 0 / .18) !important; }
    /* a phone: the words flow to its width, the page's own margins made small */
    .is-narrow .docx-wrapper > section.docx { width: auto !important; min-height: 0 !important; padding: 20px 16px !important; overflow-wrap: anywhere; }
    .is-narrow .docx-wrapper table { width: 100% !important; }
    /* on paper (Print): the document only, at its own size; Word and PDF pages carry their own margins */
    @page { margin: <?php echo in_array($kind, ['docx', 'pdf'], true) ? '0' : '12mm'; ?>; }
    @media print {
        html, body { background: #fff; }
        #rpos-preview-root { padding: 0; }
        .rpos-cap, .rpos-tabs, .rpos-note { display: none; }
        .rpos-paper { max-width: none; padding: 0; border-radius: 0; box-shadow: none; }
        .rpos-sheet { max-height: none; overflow: visible; border: 0; border-radius: 0; }
        .rpos-sheet th, .rpos-sheet td { max-width: none; white-space: normal; }
        .rpos-sheet thead th, .rpos-sheet tbody th { position: static; }
        .rpos-pages { display: block; }
        .rpos-page { width: auto !important; height: auto !important; box-shadow: none; break-after: page; }
        .rpos-page:last-child { break-after: auto; }
        .rpos-page canvas { width: 100%; height: auto; }
        .docx-wrapper { zoom: 1 !important; }
        .docx-wrapper > section.docx { min-height: 0 !important; margin: 0 !important; box-shadow: none !important; break-after: page; }
        .docx-wrapper > section.docx:last-child { break-after: auto; }
    }
</style>
<script type="application/json" id="rpos-preview"><?php echo json_encode($rpos_conf, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
<?php foreach ($libs as $rpos_lib) : ?>
<script nonce="<?php echo rpos_e($nonce); ?>" src="<?php echo rpos_e(rpos_asset('js/lib/preview/' . $rpos_lib)); ?>"></script>
<?php endforeach; ?>
<script nonce="<?php echo rpos_e($nonce); ?>" src="<?php echo rpos_e(rpos_asset('js/rpos-chat-preview.js')); ?>" defer></script>
</head>
<body>
<main id="rpos-preview-root" aria-live="polite"></main>
</body>
</html>
