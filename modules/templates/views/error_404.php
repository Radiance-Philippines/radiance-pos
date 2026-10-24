<?php
/*
 * A shop's Not found page: the site's own (deploy/site/not-found.html, #60), with the way back to this shop's home
 * in place of the link to radianceph.com.
 */
$page = (string) @file_get_contents(dirname(__DIR__, 3) . '/deploy/site/not-found.html');
$home = '<a class="nf-btn nf-primary" href="' . rpos_e(rpos_url()) . '"><span>Back to the shop\'s home<small lang="tl">Bumalik sa home ng tindahan</small></span></a>';
$page = (string) preg_replace_callback('#<!--primary-->.*?<!--/primary-->#s', static fn (): string => $home, $page, 1);
// the comment for maintainers stays in the file, not in the shop's page
echo $page !== '' ? (string) preg_replace('#<!--\n.*?-->\n#s', '', $page, 1) : '<!doctype html><title>Not found</title><p>This page does not exist. <a href="' . rpos_e(rpos_url()) . '">Back to the home page</a></p>';
