<?php
/*
 * RPOS_STAGING=1 (core/Staging): a soft, rounded "STAGING" pill with a flask icon on every page and on sign-in, so
 * nobody mistakes the staging copy for a live shop. Inline style: it needs no built CSS and shows even if a stylesheet fails.
 */
if (!\Radiance\Staging::on()) {
    return;
}
?>
<div id="rpos-staging-ribbon" role="status" title="Staging: a test copy of a shop (sanitized, nothing goes out). Not a live shop."
     style="position:fixed;left:12px;bottom:12px;z-index:2147483000;display:inline-flex;align-items:center;gap:8px;padding:8px 16px 8px 12px;border-radius:999px;background:#fde68a;color:#78350f;border:2px solid #f59e0b;box-shadow:0 4px 14px rgba(0,0,0,.18);font:700 14px/1 system-ui,sans-serif;letter-spacing:.06em;pointer-events:none">
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 3h6"/><path d="M10 3v6.2L5.6 17a2.6 2.6 0 0 0 2.3 3.9h8.2a2.6 2.6 0 0 0 2.3-3.9L14 9.2V3"/><path d="M7.5 14h9"/></svg>
    <span>STAGING</span>
</div>
