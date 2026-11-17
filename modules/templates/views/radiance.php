<?php
/*
 * The Radiance page (the structure and classes the built
 * Radiance CSS draws): the top bar (clock, dark mode, the signed-in employee's Profile,
 * My Remittance, Notice, Logout, the shop's name), the module menu (the shop's grants, home or office group), the
 * page, the aurora footer, the back-to-top button, and the slide-over dialog the top bar's buttons open (once per page).
 * HTMX sends this session's CSRF token on every request (hx-headers on <body>; modules/guard checks it).
 */
$rpos_name = trim(($rpos_user['first_name'] ?? '') . ' ' . ($rpos_user['last_name'] ?? ''));
?><!doctype html>
<html lang="<?php echo rpos_e(\Radiance\Lang::code()); ?>" id="rpos">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo rpos_e(rpos_csrf_token()); ?>">
    <?php // the shop's address, for the page swaps (#222, ts/rpos-boost.ts) ?>
    <meta name="rpos-base" content="<?php echo rpos_e(BASE_URL); ?>">
    <?php if (!empty($rpos_live)) : ?><meta name="rpos-live" content="<?php echo rpos_e(json_encode($rpos_live, JSON_UNESCAPED_SLASHES)); ?>"><?php endif; ?>
    <?php if (!empty($rpos_person_card)) : ?><meta name="rpos-person-card" content="<?php echo rpos_e($rpos_person_card); ?>"><?php endif; ?>
    <?php // Sinag's update notice (#129): this page's release and where its line's state is read (ts/rpos-update.ts) ?>
    <?php if (!empty($rpos_update)) : ?><meta name="rpos-update" content="<?php echo rpos_e(json_encode($rpos_update, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?>"><?php endif; ?>
    <?php require __DIR__ . '/theme_boot.php'; ?>
    <?php // every page: "<shop> | <product> <version>" from app_config (C-059), never the page's name ?>
    <title><?php echo rpos_e($rpos_company . ' | ' . rpos_product() . ' V' . explode('.', RPOS_VERSION)[0]); ?></title>
    <?php // the R mark (#220, radianceph.com's): the SVG (dark, or light on a dark tab bar), then a PNG, then the .ico for an old browser ?>
    <link rel="icon" type="image/svg+xml" href="<?php echo rpos_asset('images/favicon.svg'); ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?php echo rpos_asset('images/favicon-32.png'); ?>">
    <link rel="icon" type="image/x-icon" sizes="16x16 32x32" href="<?php echo rpos_asset('images/favicon.ico'); ?>">
    <link rel="apple-touch-icon" href="<?php echo rpos_asset('images/apple-touch-icon.png'); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700&display=swap">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/radiance-base.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-icons.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-layout.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/lib/daterangepicker.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/tailwind.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/widgets.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-table.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-forms.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-home.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-module-icons.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-footer.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-motion.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sinag.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sinag-motion.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-toast.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-chat.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-cert.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-iam-ban.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-notices.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-badge.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-dark.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-update.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-topbar.css'); ?>">
    <?php // first and not deferred (#222): rposPage, which every page script starts through, before any of them ?>
    <script src="<?php echo rpos_asset('js/rpos-boost.js'); ?>"></script>
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-boost.css'); ?>">
    <?php // every loading state is Sinag (#241): the shapes he takes the place of, and the server's own placeholders ?>
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-loading.css'); ?>">
    <script src="<?php echo rpos_asset('js/rpos-loading.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/lib/htmx.min.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-motion.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-table.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-export.js'); ?>" defer data-jspdf="<?php echo rpos_asset('js/lib/jspdf.min.js'); ?>" data-autotable="<?php echo rpos_asset('js/lib/jspdf.plugin.autotable.js'); ?>"></script>
    <script src="<?php echo rpos_asset('js/rpos-toast.js'); ?>" defer></script>
    <?php // Profile > Passkeys opens in the dialog, whose HTML runs no script of its own ?>
    <script src="<?php echo rpos_asset('js/rpos-passkey.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-dialog.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-home.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-footer.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-sinag.js'); ?>" defer></script>
    <?php if (!empty($rpos_clock)) : /* the time clock on this PC (#202): the top bar's Time clock dialog */ ?>
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-clock.css'); ?>">
    <script src="<?php echo rpos_asset('js/lib/qrcode.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-qr.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-clock.js'); ?>" defer></script>
    <?php endif; ?>
    <script src="<?php echo rpos_asset('js/rpos-live.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-chat.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-presence.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-person.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-update.js'); ?>" defer></script>
</head>
<body hx-headers='<?php echo rpos_e(json_encode(['X-CSRF-Token' => rpos_csrf_token()])); ?>'>
    <?php require __DIR__ . '/staging_ribbon.php'; ?>
    <?php if (!empty($rpos_page_toast['message'])) : /* once, after a round away (Google linked, a new password: modules/login) */ ?>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        if (window.rposToast) { window.rposToast(<?php echo json_encode((string) $rpos_page_toast['message'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, <?php echo json_encode(in_array($rpos_page_toast['type'] ?? '', ['success', 'info', 'warning', 'danger'], true) ? $rpos_page_toast['type'] : 'info'); ?>); }
    });
    </script>
    <?php endif; ?>
    <?php if (!empty($rpos_start)) : /* once a sign-in (#222; as the Windows app starts): Sinag rises while Home loads, then the page opens from the centre */ ?>
    <div class="rpos-opening" data-rpos-opening aria-hidden="true">
        <div class="rpos-opening-sun"><?php $rpos_sinag = ['size' => 168, 'class' => 'rpos-opening-sinag']; require __DIR__ . '/sinag.php'; ?></div>
        <p class="rpos-opening-name"><?php echo rpos_e(rpos_product()); ?></p>
    </div>
    <script>
    (function () {
        // less motion asked for: no start at all; else it stays at least 900 ms, then opens (a click opens it at once)
        var start = document.querySelector('[data-rpos-opening]');
        if (!start) { return; }
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { start.parentNode.removeChild(start); return; }
        var shown = Date.now();
        var opened = false;
        var open = function () {
            if (opened) { return; }
            opened = true;
            start.classList.add('is-open');
            setTimeout(function () { if (start.parentNode) { start.parentNode.removeChild(start); } }, 420);
        };
        start.addEventListener('click', open);
        var whenLoaded = function () { setTimeout(open, Math.max(0, 900 - (Date.now() - shown))); };
        if (document.readyState === 'complete') { whenLoaded(); } else { window.addEventListener('load', whenLoaded, { once: true }); }
        setTimeout(open, 6000);
    })();
    </script>
    <?php endif; ?>
    <div class="wrapper">
        <?php /* the top bar and the module menu stay on screen while the page scrolls (owner, 2026-10-22) */ ?>
        <div class="radiance-header" id="radiance_header">
        <div class="radiance-topbar print:tw-hidden">
            <div class="tw-container radiance-topbar-inner">
                <?php require APPPATH . 'modules/clock/views/topbar.php'; /* the top bar's clock; the Time clock on a branch's PC (#202) */ ?>

                <button type="button" class="radiance-topbar-btn radiance-topbar-theme" data-theme-toggle aria-pressed="false" title="<?php echo rpos_t('radiance_dark_mode'); ?>" aria-label="<?php echo rpos_t('radiance_dark_mode'); ?>">
                    <svg class="radiance-theme-icon radiance-theme-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
                    <svg class="radiance-theme-icon radiance-theme-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                </button>

                <div class="radiance-topbar-actions">
                    <?php
                    // the cashier's own actions as pill buttons: Profile (the name), My Remittance
                    // and Notice open their dialog, titled with their names (the two with the time the page was drawn); Logout
                    // stays a POST. Phones: the four share one line (44 px targets, tailwind.css)
                    echo Table_list::dialog_link(
                        rpos_url('home/profile'),
                        \Radiance\Lang::line('radiance_profile'),
                        '<span class="radiance-topbar-avatar"><span class="glyphicon glyphicon-user" aria-hidden="true"></span></span><span class="radiance-topbar-label">' . rpos_e($rpos_name) . '</span>',
                        ['submit' => \Radiance\Lang::line('common_submit')],
                        'a',
                        'modal-dlg radiance-topbar-btn radiance-topbar-user'
                    );
                    echo Table_list::dialog_link(
                        rpos_url('home/remittance'),
                        \Radiance\Lang::line('radiance_my_remittance_title', $rpos_now),
                        '<span class="glyphicon glyphicon-piggy-bank" aria-hidden="true"></span><span class="radiance-topbar-label">' . rpos_t('radiance_my_remittance') . '</span>',
                        [],
                        'a',
                        'modal-dlg radiance-topbar-btn',
                        'tables'
                    );
                    // the Notice and Chat counts (core/Badges): drawn now, kept current by the live stream (rpos-live.js)
                    $rpos_badge = static fn (string $kind): string => '<span class="radiance-topbar-count" data-rpos-badge="' . $kind . '"' . (($rpos_badges[$kind] ?? 0) > 0 ? '' : ' hidden') . '>'
                        . (($rpos_badges[$kind] ?? 0) > 99 ? '99+' : (int) ($rpos_badges[$kind] ?? 0)) . '</span>';
                    // the Notice board and the chat: only while the admin has them on for the shop (#326, core/Features)
                    if (!empty($rpos_has['notices'])) {
                        echo Table_list::dialog_link(
                            rpos_url('home/notice'),
                            \Radiance\Lang::line('rpos_notice_board_title'),
                            '<span class="glyphicon glyphicon-bell" aria-hidden="true"></span><span class="radiance-topbar-label">' . rpos_t('radiance_notice') . '</span>' . $rpos_badge('notice'),
                            [],
                            'a',
                            'modal-dlg radiance-topbar-btn rpos-notice-link',
                            'board'
                        );
                    }
                    // staff chat (#32): every signed-in employee, as the Notice board
                    \Radiance\Lang::load('rpos_chat');
                    if (!empty($rpos_has['chat'])) {
                        echo str_replace(' data-rpos-dialog', ' data-rpos-dialog-width="980" data-rpos-dialog', Table_list::dialog_link(
                            rpos_url('chat'),
                            \Radiance\Lang::line('rpos_chat_title'),
                            '<span class="glyphicon glyphicon-comment" aria-hidden="true"></span><span class="radiance-topbar-label">' . rpos_t('rpos_chat_title') . '</span>' . $rpos_badge('chat'),
                            [],
                            'a',
                            'modal-dlg radiance-topbar-btn rpos-chat-link',
                            'cards'
                        ));
                    }
                    // Help / FAQ (#170): the person's questions, on a page of its own
                    \Radiance\Lang::load('rpos_help');
                    // with Radiance Academy on (core/AcademyPass: its key on this host, never on the demo): that page's questions
                    // there, in a new tab
                    $rpos_help_inner = '<span class="glyphicon glyphicon-question-sign" aria-hidden="true"></span><span class="radiance-topbar-label">' . rpos_t('rpos_help_title') . '</span>';
                    echo \Radiance\AcademyPass::on()
                        ? \Radiance\AcademyPass::link(in_array((string) $rpos_current, ['', 'help', 'home'], true) ? 'help' : 'help/' . $rpos_current, $rpos_help_inner, 'radiance-topbar-btn rpos-help-link')
                        : '<a class="radiance-topbar-btn rpos-help-link" href="' . rpos_e(rpos_url('help')) . '"' . ($rpos_current === 'help' ? ' aria-current="page"' : '') . '>' . $rpos_help_inner . '</a>';
                    ?>
                    <form method="post" action="<?php echo rpos_url('login/logout'); ?>" class="tw-m-0">
                        <?php echo rpos_csrf_field(); ?>
                        <button type="submit" class="radiance-topbar-btn radiance-topbar-logout" title="<?php echo rpos_t('login_logout'); ?>">
                            <span class="glyphicon glyphicon-log-out" aria-hidden="true"></span><span class="radiance-topbar-label"><?php echo rpos_t('login_logout'); ?></span>
                        </button>
                    </form>
                </div>

                <div class="radiance-topbar-company">
                    <strong><?php echo rpos_e($rpos_company); ?></strong>
                </div>
            </div>
        </div>

        <div class="tw-navbar radiance-nav print:tw-hidden" role="navigation">
            <div class="tw-container radiance-nav-inner">
                <div class="radiance-nav-head">
                    <button type="button" class="tw-navbar-toggle collapsed radiance-nav-toggle" data-rpos-toggle="#navbar-collapse" aria-controls="navbar-collapse" aria-expanded="false">
                        <span class="tw-sr-only"><?php echo rpos_t('radiance_toggle_navigation'); ?></span>
                        <span class="tw-icon-bar"></span>
                        <span class="tw-icon-bar"></span>
                        <span class="tw-icon-bar"></span>
                    </button>
                    <a class="tw-navbar-brand radiance-brand" href="<?php echo rpos_url(); ?>"><span class="radiance-brand-mark" aria-hidden="true"></span><?php echo rpos_t('radiance_point_of_sales'); ?></a>
                </div>

                <div class="collapse radiance-nav-collapse" id="navbar-collapse">
                    <ul class="radiance-modules">
                        <?php foreach ($rpos_menu as $module) : ?>
                            <?php $rpos_is_current = $module['module_id'] === ($rpos_menu_current ?? $rpos_current); ?>
                            <li>
                                <a href="<?php echo rpos_url($module['module_id']); ?>" title="<?php echo rpos_t('module_' . $module['module_id']); ?>"<?php echo $rpos_is_current ? ' aria-current="page"' : ''; ?> class="tw-nav-link<?php echo $rpos_is_current ? ' tw-nav-link-active' : ''; ?> radiance-module">
                                    <?php echo rpos_module_icon($module['module_id'], '', 'radiance-module-icon'); /* the module's squircle tile (#115) */ ?><br/>
                                    <span class="radiance-module-label"><?php echo rpos_t('module_' . $module['module_id']); ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
        <?php if (\Radiance\Demo::on()) : /* the demo shop (#169, core/Demo): on every page, when its changes are wiped next */ ?>
        <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-demo.css'); ?>">
        <div class="rpos-demo-bar" role="status" data-rpos-demo><?php echo rpos_e(\Radiance\Demo::line('rpos_demo_bar', date('h:i A', \Radiance\Demo::next_reset(time())))); ?></div>
        <?php endif; ?>
        <?php if (!empty($rpos_support) || !empty($rpos_viewing)) : /* Radiance support's session (#124, core/Support): on every page, in the sticky header; viewing as an employee (#130) on it too */ ?>
        <style>
        .rpos-support-bar{display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:4px 10px;margin:0;padding:6px 16px;font-size:14px;line-height:1.35;color:#fff;background:#4338ca;border-bottom:1px solid #3730a3;text-align:center}
        .rpos-support-bar svg{flex:none;width:18px;height:18px}
        .rpos-support-bar .rpos-support-who{opacity:.9;overflow-wrap:anywhere}
        .rpos-support-bar.is-viewing{background:#b45309;border-color:#92400e}
        .rpos-support-bar form{display:inline;margin:0}
        .rpos-support-act{display:inline-flex;align-items:center;min-height:30px;padding:0 12px;font:inherit;font-size:13px;font-weight:600;color:#fff;text-decoration:none;background:rgba(255,255,255,.16);border:0;border-radius:999px;cursor:pointer}
        .rpos-support-act:hover,.rpos-support-act:focus{color:#fff;text-decoration:none;background:rgba(255,255,255,.28)}
        #rpos[data-mode=dark] .rpos-support-bar{background:#3730a3;border-color:#312e81}
        #rpos[data-mode=dark] .rpos-support-bar.is-viewing{background:#92400e;border-color:#78350f}
        @media screen and (max-width:767px),screen and (pointer:coarse){.rpos-support-act{min-height:40px}}
        @media print{.rpos-support-bar{display:none}}
        </style>
        <?php $rpos_leave = '<form method="post" action="' . rpos_e(rpos_url('sso/leave')) . '"><input type="hidden" name="csrf_token" value="' . rpos_e(rpos_csrf_token()) . '"><button type="submit" class="rpos-support-act" data-rpos-support-leave>' . rpos_t('rpos_support_back_admin') . '</button></form>'; ?>
        <?php if (!empty($rpos_viewing)) : ?>
        <div class="rpos-support-bar is-viewing" role="status" data-rpos-support data-rpos-viewing>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.06 12.35a1 1 0 0 1 0-.7C3.42 8.1 7.4 5 12 5s8.58 3.1 9.94 6.65a1 1 0 0 1 0 .7C20.58 15.9 16.6 19 12 19s-8.58-3.1-9.94-6.65"/><circle cx="12" cy="12" r="3"/></svg>
            <strong><?php echo rpos_t('rpos_support_viewing'); ?> <?php echo rpos_e($rpos_viewing['name']); ?></strong>
            <span class="rpos-support-who"><?php echo rpos_t('rpos_support_viewing_note'); ?> · <?php echo rpos_e((string) $rpos_viewing['email']); ?></span>
            <form method="post" action="<?php echo rpos_e(rpos_url('sso/stop_view')); ?>"><input type="hidden" name="csrf_token" value="<?php echo rpos_e(rpos_csrf_token()); ?>"><button type="submit" class="rpos-support-act" data-rpos-support-stop><?php echo rpos_t('rpos_support_stop_view'); ?></button></form>
            <?php echo $rpos_leave; ?>
        </div>
        <?php else : ?>
        <div class="rpos-support-bar" role="status" data-rpos-support>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
            <strong><?php echo rpos_t('rpos_support_banner'); ?></strong>
            <span class="rpos-support-who"><?php echo rpos_e($rpos_support); ?></span>
            <?php echo Table_list::dialog_link(rpos_url('sso/view_as'), \Radiance\Lang::line('rpos_support_view_as'), rpos_t('rpos_support_view_as') . '…', [], 'a', 'rpos-support-act'); ?>
            <?php echo $rpos_leave; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($rpos_access_key)) : /* an access key's session (#213, core/AccessKey): on every page, in the sticky header, whose key it is and when the access ends; at the end the page reloads, which signs the holder out with the reason */ ?>
        <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-access-key.css'); ?>">
        <div class="rpos-key-bar<?php echo $rpos_access_key['soon'] ? ' is-soon' : ''; ?>" role="status" data-rpos-access-key-bar data-rpos-access-key-until="<?php echo (int) $rpos_access_key['until']; ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z"/><circle cx="16.5" cy="7.5" r=".5" fill="currentColor"/></svg>
            <span><?php echo rpos_t('rpos_access_key_banner'); ?> <strong class="rpos-key-who"><?php echo rpos_e($rpos_access_key['label']); ?></strong></span>
            <span class="rpos-key-until"><span class="rpos-key-when"><?php echo rpos_e(\Radiance\Lang::line('rpos_access_key_until', $rpos_access_key['when'])); ?></span> <span class="rpos-key-left">(<span data-rpos-access-key-left><?php echo rpos_e($rpos_access_key['left']); ?></span>)</span></span>
            <form method="post" action="<?php echo rpos_e(rpos_url('login/logout')); ?>"><input type="hidden" name="csrf_token" value="<?php echo rpos_e(rpos_csrf_token()); ?>"><button type="submit" class="rpos-key-act" data-rpos-access-key-out><?php echo rpos_icon('log-out'); ?><?php echo rpos_t('rpos_access_key_sign_out'); ?></button></form>
        </div>
        <script>
        (function () {
            var bar = document.querySelector('[data-rpos-access-key-bar]');
            var until = bar ? parseInt(bar.getAttribute('data-rpos-access-key-until'), 10) * 1000 : 0;
            if (!until) { return; }
            var tick = function () {
                if (Date.now() >= until) { window.location.reload(); return; }
                window.setTimeout(tick, Math.min(60000, Math.max(1000, until - Date.now())));
            };
            window.setTimeout(tick, Math.min(60000, Math.max(1000, until - Date.now())));
        })();
        </script>
        <?php endif; ?>
        </div>
        <script>
        // Sticky header: on a phone only the menu bar stays (the header sticks at minus the top bar's height). The list
        // table's own sticky header sits under it (rpos-table.js reads radiance_sticky_offset) and scrolling to a field
        // clears it (--radiance-sticky-h, scroll-padding-top).
        (function () {
            var header = document.getElementById('radiance_header');
            var topbar = header.querySelector('.radiance-topbar');
            var phone = window.matchMedia('(max-width: 767px)');
            var offset = function () {
                var away = phone.matches && topbar ? topbar.offsetHeight : 0;
                header.style.top = -away + 'px';
                return header.offsetHeight - away;
            };
            var set = function () {
                document.documentElement.style.setProperty('--radiance-sticky-h', offset() + 'px');
            };
            window.radiance_sticky_offset = offset;
            set();
            window.addEventListener('resize', set);
            window.addEventListener('load', set);
        })();
        </script>

        <?php // Sinag's small loader (#222): shown after 200 ms while a page or a panel loads (ts/rpos-boost.ts) ?>
        <div class="rpos-loader" aria-hidden="true"><?php $rpos_sinag = ['size' => 36, 'class' => 'rpos-loader-sinag']; require __DIR__ . '/sinag.php'; ?></div>
        <?php // the page: what a page swap replaces (#222); the header above, the footer below and the dialogs stay ?>
        <div id="rpos-page" data-rpos-page="<?php echo rpos_e((string) ($rpos_current ?? '')); ?>">
        <?php $rpos_mode = \Radiance\ShopMode::current(); require __DIR__ . '/balance_bar.php'; /* an unpaid balance (core/ShopMode) */ ?>
        <?php if (!empty($rpos_check_banner)) { require dirname(__DIR__, 2) . '/setup/views/banner.php'; } /* the setup check (#95) */ ?>
        <?php if (!empty($rpos_tutorials) && empty($rpos_tutorials_here)) { require dirname(__DIR__, 2) . '/tutorials/views/offer.php'; } /* Sinag offers the page's tutorials (#103); Home shows its own in its "For you" band (#179) */ ?>
        <?php if (!empty($rpos_linked)) : ?>
            <div class="tw-alert tw-alert-info tw-text-center radiance-linked-notice">
                <?php echo rpos_t('rpos_radiance_linked_notice'); ?>
            </div>
        <?php endif; ?>

        <div class="tw-container">
            <div class="tw-row">
                <?php display($data); ?>
            </div>
        </div>
        </div>
    </div>

    <?php require __DIR__ . '/footer.php'; ?>

    <?php // long pages (owner 2026-10-21: "for long pages add a back to top"): appears after about one screen of scrolling ?>
    <button type="button" class="radiance-to-top" data-to-top aria-label="<?php echo rpos_t('radiance_back_to_top'); ?>" title="<?php echo rpos_t('radiance_back_to_top'); ?>" tabindex="-1">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 7-7 7 7"/><path d="M12 19V5"/></svg>
    </button>
    <script>
    (function () {
        var button = document.querySelector('[data-to-top]');
        var footer = document.getElementById('footer');
        var footerInView = false;
        var update = function () {
            // hidden once the footer shows: at the end of a page the form's own Submit sits at the bottom right
            var on = window.scrollY > Math.max(600, window.innerHeight) && !footerInView;
            button.classList.toggle('is-visible', on);
            button.tabIndex = on ? 0 : -1;
        };
        if (footer && 'IntersectionObserver' in window) {
            new IntersectionObserver(function (entries) {
                footerInView = entries[0].isIntersecting;
                update();
            }).observe(footer);
        }
        window.addEventListener('scroll', update, { passive: true });
        update();
        button.addEventListener('click', function () {
            var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
        });
    })();
    </script>
    <?php if (!empty($rpos_clock)) : require APPPATH . 'modules/clock/views/dialog.php'; endif; /* the top bar's Time clock (#202) */ ?>
    <?php if (!empty($rpos_new_password)) : require APPPATH . 'modules/login/views/new_password_modal.php'; endif; /* a new password, asked after signing in (#331, core/NewPassword) */ ?>
    <?php // the slide-over dialog and the toasts, unless the page printed them already (Table::dialog(): once per request) ?>
    <?php echo $this->table->dialog(); ?>
    <?php // Sinag for the update notice (#129, ts/rpos-update.ts): drawn only when a release runs ?>
    <?php // Sinag while something loads (#241, ts/rpos-loading.ts, rpos-motion.js skeleton()): a big one for a list, a
    // tab, a dialog or a card, a small one for a suggestion list or a line; his rays turn at 14°/s, still for less motion ?>
    <template id="rpos-loading-sinag"><?php $rpos_sinag = ['size' => 44, 'class' => 'rpos-loading-sinag']; require __DIR__ . '/sinag.php'; ?></template>
    <template id="rpos-loading-sinag-sm"><?php $rpos_sinag = ['size' => 22, 'class' => 'rpos-loading-sinag']; require __DIR__ . '/sinag.php'; ?></template>
    <template id="rpos-update-sinag"><?php $rpos_sinag = ['face' => 'info', 'class' => 'rpos-update-sinag', 'size' => 240]; require __DIR__ . '/sinag.php'; ?></template>
</body>
</html>
