<?php
/*
 * A shop's Not found page: the site's own (deploy/site/not-found.html, #60), with the way back to this shop's home
 * in place of the link to radianceph.com.
 */
$page = (string) @file_get_contents(dirname(__DIR__, 3) . '/deploy/site/not-found.html');
$home = '<a class="nf-btn nf-primary" href="' . rpos_e(rpos_url()) . '"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-6a2 2 0 0 1 2.582 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg><span>Back to the shop\'s home<small lang="tl">Bumalik sa home ng tindahan</small></span></a>';
$page = (string) preg_replace_callback('#<!--primary-->.*?<!--/primary-->#s', static fn (): string => $home, $page, 1);
// the comment for maintainers stays in the file, not in the shop's page
echo $page !== '' ? (string) preg_replace('#<!--\n.*?-->\n#s', '', $page, 1) : '<!doctype html><title>Not found</title><p>This page does not exist. <a href="' . rpos_e(rpos_url()) . '">Back to the home page</a></p>';
