<?php
/*
 * The new password's modal (#331; owner, 2026-11-12: "akala ko ba makakalogin paren sila tapos modal lang yung mag palit
 * ng password and remind me later?", his choice "Modal + Remind me later"; core/NewPassword): after the sign-in of a shop's
 * admin still on the password the shop was made with, on every whole page of that session until it is saved or put off.
 * Printed by the layout outside the page (#rpos-page), so a page swap never brings it back; a native <dialog> that opens
 * itself once Sinag's start is over (its own top layer: the page under it waits, the toasts show above it).
 * - Why, the current password, then the new one twice (Profile's rules: modules/login new_password);
 * - Save posts to login/new_password (from=modal): saved, back to this page with the toast; a problem, back to this page
 *   with the modal open again and what to fix;
 * - "Remind me later" posts to login/new_password_later: the session's mark gone, so no page shows it again until the next
 *   sign-in (the shop file still asks). Esc is the same. Its script asks for JSON and closes the modal in place; without
 *   it the form posts and comes back to this page;
 * - "Don't ask me again" (#358; owner, 2026-11-16) posts to login/new_password_decline, after "Remind me later": the
 *   shop file stops asking this person for good (core/NewPassword::decline); its script is the same as "Remind me later"'s;
 * - signing out stays under them, a form of its own (a POST, never a link);
 * - no script at all: a line with the link to the plain page (login/new_password).
 * @var array{name: string, error: string, back: string} $rpos_new_password
 */
\Radiance\Lang::load('rpos_new_password');
$rpos_np = $rpos_new_password;
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-new-password.css'); ?>">
<noscript><p class="rpos-np-noscript" role="alert"><?php echo rpos_t('rpos_new_password_title'); ?> · <a href="<?php echo rpos_e(rpos_url('login/new_password')); ?>"><?php echo rpos_t('rpos_new_password_open_page'); ?></a></p></noscript>
<dialog id="rpos-new-password" class="rpos-np" aria-labelledby="rpos-np-title" aria-describedby="rpos-np-lead" data-rpos-new-password-modal>
    <form class="rpos-np-form" method="post" action="<?php echo rpos_e(rpos_url('login/new_password')); ?>" accept-charset="utf-8" autocomplete="off" data-rpos-new-password-save>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="from" value="modal">
        <input type="hidden" name="back" value="<?php echo rpos_e($rpos_np['back']); ?>">
        <div class="rpos-np-head">
            <span class="rpos-np-mark" aria-hidden="true"><?php echo rpos_icon('lock'); ?></span>
            <h2 class="rpos-np-title" id="rpos-np-title"><?php echo rpos_t('rpos_new_password_title'); ?></h2>
        </div>
        <p class="rpos-np-lead" id="rpos-np-lead"><?php echo rpos_t('rpos_new_password_lead', $rpos_np['name']); ?></p>
        <?php if ($rpos_np['error'] !== '') : ?>
        <p class="rpos-np-error" role="alert" data-rpos-new-password-error><?php echo rpos_icon('circle-alert'); ?><span><?php echo rpos_e($rpos_np['error']); ?></span></p>
        <?php endif; ?>
        <div class="rpos-np-field">
            <label for="rpos-np-current"><?php echo rpos_t('rpos_new_password_current'); ?></label>
            <input id="rpos-np-current" name="current_password" type="password" autocomplete="current-password" required autofocus>
        </div>
        <div class="rpos-np-field">
            <label for="rpos-np-password"><?php echo rpos_t('rpos_new_password_password'); ?></label>
            <input id="rpos-np-password" name="password" type="password" autocomplete="new-password" required>
        </div>
        <div class="rpos-np-field">
            <label for="rpos-np-repeat"><?php echo rpos_t('rpos_new_password_repeat'); ?></label>
            <input id="rpos-np-repeat" name="repeat_password" type="password" autocomplete="new-password" required>
        </div>
        <p class="rpos-np-note" role="note"><?php echo rpos_t('rpos_new_password_note'); ?></p>
        <div class="rpos-np-actions">
            <button class="tw-btn tw-btn-default rpos-np-later" type="submit" form="rpos-np-later" formnovalidate data-rpos-new-password-later><?php echo rpos_icon('time'); ?><?php echo rpos_t('rpos_new_password_later'); ?></button>
            <button class="tw-btn tw-btn-default rpos-np-decline" type="submit" form="rpos-np-decline" formnovalidate data-rpos-new-password-decline><?php echo rpos_icon('ban'); ?><?php echo rpos_t('rpos_new_password_decline'); ?></button>
            <button class="tw-btn tw-btn-primary rpos-np-save" type="submit"><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_new_password_modal_save'); ?></button>
        </div>
    </form>
    <form id="rpos-np-later" method="post" action="<?php echo rpos_e(rpos_url('login/new_password_later')); ?>" accept-charset="utf-8" hidden>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="back" value="<?php echo rpos_e($rpos_np['back']); ?>">
    </form>
    <form id="rpos-np-decline" method="post" action="<?php echo rpos_e(rpos_url('login/new_password_decline')); ?>" accept-charset="utf-8" hidden>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="back" value="<?php echo rpos_e($rpos_np['back']); ?>">
    </form>
    <form class="rpos-np-out" method="post" action="<?php echo rpos_e(rpos_url('login/logout')); ?>" accept-charset="utf-8" data-rpos-new-password-out>
        <?php echo rpos_csrf_field(); ?>
        <button class="rpos-np-out-btn" type="submit"><?php echo rpos_icon('log-out'); ?><?php echo rpos_t('rpos_new_password_sign_out'); ?></button>
    </form>
</dialog>
<script>
(function () {
    var dialog = document.querySelector('[data-rpos-new-password-modal]');
    if (!dialog || typeof dialog.showModal !== 'function') { return; }
    var later = document.getElementById('rpos-np-later');
    var decline = document.getElementById('rpos-np-decline');
    var put_off = false;
    // "Remind me later" (the session's mark gone) and "Don't ask me again" (the shop file stops asking): JSON, the modal
    // closes here with the toast; a failure posts the form
    [later, decline].forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.fetch || put_off) { return; }
            event.preventDefault();
            put_off = true;
            fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
                .then(function (answer) {
                    dialog.close();
                    dialog.parentNode.removeChild(dialog);
                    if (answer && answer.message && window.rposToast) { window.rposToast(answer.message, 'info'); }
                })
                .catch(function () { form.submit(); });
        });
    });
    // Esc is "Remind me later" too
    dialog.addEventListener('cancel', function (event) {
        event.preventDefault();
        if (typeof later.requestSubmit === 'function') { later.requestSubmit(); } else { later.dispatchEvent(new Event('submit', { cancelable: true })); }
    });
    // after Sinag's start (#222), never over it
    var open = function () {
        if (document.querySelector('[data-rpos-opening]')) { setTimeout(open, 120); return; }
        if (!dialog.open) { dialog.showModal(); }
        var field = dialog.querySelector('[autofocus]');
        if (field) { try { field.focus({ preventScroll: true }); } catch (e) {} }
    };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', open, { once: true }); } else { open(); }
})();
</script>
