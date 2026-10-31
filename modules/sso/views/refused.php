<?php
/*
 * A Radiance support pass that was refused (#124, modules/sso): 403, in the look of posv3's Not found page
 * (deploy/site/not-found.html, #60), in English and Tagalog as that page is. It never says why (that is in the logs).
 */
$page = (string) @file_get_contents(dirname(__DIR__, 3) . '/deploy/site/not-found.html');
$title = 'Sign-in refused';
$body = '<p class="nf-code">403</p>'
    . '<h1>This sign-in link did not work.</h1><p class="nf-tl" lang="tl">Hindi gumana ang link na ito.</p>'
    . '<p class="nf-text">Open the shop again from admin.radianceph.com for a new one.</p>'
    . '<p class="nf-text" lang="tl">Buksan ulit ang tindahan mula sa admin.radianceph.com para sa bago.</p>'
    . '<div class="nf-actions"><a class="nf-btn nf-primary" href="' . rpos_e(rpos_url('login')) . '"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg><span>Go to the sign-in page<small lang="tl">Pumunta sa sign-in</small></span></a></div>';
if ($page === '') {
    echo '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>' . $title . '</title>' . $body;

    return;
}
$page = (string) preg_replace('#<!--\n.*?-->\n#s', '', $page, 1);
$page = (string) preg_replace('#<title>.*?</title>#s', '<title>' . $title . '</title>', $page, 1);
$page = (string) preg_replace_callback('#<p class="nf-code">.*?</div>\n  </div>\n</main>#s', static fn (): string => $body . "\n  </div>\n</main>", $page, 1);
// the address opened (it holds the pass) is not shown here
echo (string) preg_replace('#<script>.*?</script>#s', '', $page, 1);
