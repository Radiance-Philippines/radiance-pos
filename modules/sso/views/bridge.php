<?php
/*
 * GET sso/support (#124, modules/sso): hands Radiance support's pass to POST sso/support. The admin puts it after "#"
 * (never sent to the server); an older link's "?pass=" is read here in the browser as well. The address loses the pass
 * before the form is sent, so it stays in no history entry. $nonce: this response's script nonce; $token: the session's
 * form token.
 */
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex">
<meta name="referrer" content="no-referrer">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Radiance support</title>
</head>
<body style="font-family: system-ui, sans-serif; padding: 2rem;">
<form id="rpos-support-pass" method="post" action="<?= rpos_e(rpos_url('sso/support')) ?>">
<input type="hidden" name="csrf_token" value="<?= rpos_e($token) ?>">
<input type="hidden" name="pass" value="">
<noscript><p>Turn on JavaScript to sign in as Radiance support.</p></noscript>
</form>
<p role="status">Signing in…</p>
<script nonce="<?= rpos_e($nonce) ?>">
(function () {
    var read = function (text) { return new URLSearchParams(text).get('pass') || ''; };
    var pass = read(location.hash.slice(1)) || read(location.search.slice(1));
    history.replaceState(null, '', location.pathname);
    var form = document.getElementById('rpos-support-pass');
    form.elements.pass.value = pass;
    form.submit();
})();
</script>
</body>
</html>
