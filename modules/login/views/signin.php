<?php
/*
 * The sign-in page (owner 2026-10-21): radianceph.com's news on the white
 * half (plain text on desktop, a frosted wash when stacked), one portrait card: the shop's own logo above its name,
 * or Radiance's R mark when the shop has no logo; floating-label fields; reCAPTCHA when the shop turned it on;
 * the subscription notice while it is unpaid. On the PC the owner or an admin set as a branch's time clock (#430) the time clock's
 * QR is its own card under the sign-in card, in the same column, and the news stays on the white half (#208, owner
 * 2026-11-01: "pede ba sa baba nalang ng login page", "pero hindi same card"); on a phone or tablet the sign-in card,
 * the QR, then the news (public/css/rpos-clock.css).
 */
$company = \Radiance\AppConfig::get('company');
$field_input = 'tw-peer tw-block tw-w-full tw-h-[58px] tw-px-3.5 tw-pt-[26px] tw-pb-[10px] tw-text-base tw-leading-tight tw-text-slate-900 tw-bg-white tw-border tw-border-solid tw-border-slate-300 tw-rounded-xl tw-shadow-sm tw-transition placeholder:tw-text-transparent placeholder-shown:tw-py-4 autofill:tw-pt-[26px] autofill:tw-pb-[10px] hover:tw-border-slate-400 focus:tw-pt-[26px] focus:tw-pb-[10px] focus:tw-border-sky-600 focus:tw-outline-none focus:tw-ring-4 focus:tw-ring-sky-100';
$field_label = 'tw-pointer-events-none tw-absolute tw-left-0 tw-top-0 tw-m-0 tw-block tw-h-full tw-origin-[0_0] tw-border tw-border-solid tw-border-transparent tw-px-3.5 tw-py-4 tw-font-medium tw-text-slate-500 tw-translate-x-[2.04px] -tw-translate-y-[6.8px] tw-scale-[.85] tw-transition tw-duration-100 tw-ease-in-out peer-placeholder-shown:tw-translate-x-0 peer-placeholder-shown:tw-translate-y-0 peer-placeholder-shown:tw-scale-100 peer-autofill:tw-translate-x-[2.04px] peer-autofill:-tw-translate-y-[6.8px] peer-autofill:tw-scale-[.85] peer-focus:tw-translate-x-[2.04px] peer-focus:-tw-translate-y-[6.8px] peer-focus:tw-scale-[.85] peer-focus:tw-text-sky-700';
?><!doctype html>
<html lang="<?php echo rpos_e(\Radiance\AppConfig::get('language_code', 'en-US')); ?>" id="rpos">
<head>
    <?php require APPPATH . 'modules/templates/views/theme_boot.php'; ?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <?php // "<shop> | POS | Login", joined by no-break spaces ?>
    <title><?php echo rpos_e($company) . '&nbsp;|&nbsp;' . rpos_t('common_software_short') . '&nbsp;|&nbsp;' . rpos_t('login_login'); ?></title>
    <?php // the R mark (#220, radianceph.com's): the SVG (dark, or light on a dark tab bar), then a PNG, then the .ico for an old browser ?>
    <link rel="icon" type="image/svg+xml" href="<?php echo rpos_asset('images/favicon.svg'); ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?php echo rpos_asset('images/favicon-32.png'); ?>">
    <link rel="icon" type="image/x-icon" sizes="16x16 32x32" href="<?php echo rpos_asset('images/favicon.ico'); ?>">
    <link rel="apple-touch-icon" href="<?php echo rpos_asset('images/apple-touch-icon.png'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/radiance-base.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-icons.css'); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/login.min.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/tailwind.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-brand.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-badge.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-demo.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-help.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-access-key.css'); ?>">
    <?php // Sinag's update notice (#129) here too: a release while this page is open shows on it as on every other page ?>
    <meta name="rpos-update" content="<?php echo rpos_e(json_encode(Templates::update_meta(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?>">
    <?php // Sinag stands still here (#220; owner, 2026-11-07: nothing moves on the login page): its layout, no motion CSS or JS ?>
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sinag.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-toast.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-update.css'); ?>">
    <script src="<?php echo rpos_asset('js/rpos-update.js'); ?>" defer></script>
    <?php if (!empty($clock)) : ?>
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-clock.css'); ?>">
    <script src="<?php echo rpos_asset('js/lib/qrcode.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-qr.js'); ?>" defer></script>
    <script src="<?php echo rpos_asset('js/rpos-clock.js'); ?>" defer></script>
    <?php endif; ?>
    <script src="<?php echo rpos_asset('js/rpos-passkey.js'); ?>" defer></script>
</head>
<body class="radiance-login tw-flex tw-flex-col tw-bg-slate-50">
  <?php require dirname(__DIR__, 2) . '/templates/views/staging_ribbon.php'; ?>
  <?php $rpos_mode = \Radiance\ShopMode::current(); require dirname(__DIR__, 2) . '/templates/views/balance_bar.php'; ?>
  <?php if (\Radiance\ShopMode::stop($rpos_mode) !== null) : ?>
  <div class="tw-alert tw-alert-warning tw-m-0 tw-rounded-none tw-text-center" role="status"><?php echo rpos_t('rpos_mode_signin_note'); ?></div>
  <?php endif; ?>
  <main class="tw-flex tw-grow tw-items-center tw-justify-around">
    <div class="radiance-login-layout<?php echo !empty($clock) ? ' has-clock' : ''; ?>">
      <aside class="radiance-news" aria-labelledby="radiance-news-title">
        <p class="radiance-news-eyebrow"><?php echo rpos_t('radiance_news_from'); ?></p>
        <h2 id="radiance-news-title" class="radiance-news-heading"><?php echo rpos_t('radiance_news_heading'); ?></h2>
        <ul class="radiance-news-list">
          <?php foreach ($news as $post) : ?>
            <li class="radiance-news-item">
              <?php if ($post['date'] !== '') : ?><p class="radiance-news-date"><?php echo rpos_e($post['date']); ?></p><?php endif; ?>
              <h3 class="radiance-news-title"><?php echo rpos_e($post['title']); ?></h3>
              <?php if ($post['summary'] !== '') : ?><p class="radiance-news-summary"><?php echo rpos_e($post['summary']); ?></p><?php endif; ?>
              <a class="radiance-news-more" href="<?php echo rpos_e($post['url']); ?>" target="_blank" rel="noopener"><?php echo rpos_t('radiance_news_read_more'); ?><span class="tw-sr-only">: <?php echo rpos_e($post['title']); ?></span> &rarr;</a>
            </li>
          <?php endforeach; ?>
        </ul>
      </aside>
      <?php // the time clock's QR, its own card (#202, #208): first in the stack after the news, so on a phone or tablet
            // (the stack reversed) it stands under the sign-in card and above the news; under the card on a laptop ?>
      <?php if (!empty($clock)) : $rpos_clock = $clock; ?>
      <aside class="rpos-clock-aside" aria-label="<?php echo rpos_t('rpos_clock_title'); ?>" data-rpos-signin-clock>
        <?php require APPPATH . 'modules/clock/views/card.php'; ?>
      </aside>
      <?php endif; ?>

      <div class="container-login radiance-login-card tw-m-4 tw-flex tw-w-full tw-flex-col tw-overflow-hidden tw-rounded-[28px] tw-bg-white tw-shadow-[0_24px_64px_-16px_rgba(15,23,42,.35)] tw-ring-1 tw-ring-slate-900/5">
        <section class="box-login tw-flex tw-flex-col tw-items-center tw-justify-center tw-px-6 tw-py-8 sm:tw-px-10 sm:tw-py-10">
          <form method="post" action="<?php echo rpos_url('login/submit'); ?>" accept-charset="utf-8">
            <?php echo rpos_csrf_field(); ?>
            <?php if ($logo !== '') : ?>
              <img class="radiance-login-shop-logo" src="<?php echo rpos_e(rpos_url('uploads/' . rawurlencode($logo))); ?>" alt="<?php echo rpos_e($company); ?>">
            <?php else : ?>
              <div class="radiance-login-brand">
                <?php // Radiance's lockup: the R mark is the name's first letter, "adiance ..." after its beam (owner, 2026-10-25,
                      // radianceph.com's logo: "remove the R the brand icon will be the r so you will start in a") ?>
                <span class="radiance-brand radiance-brand-lockup radiance-brand-icon-mark" role="img" aria-label="Radiance Innovation Centers in the Philippines">
                  <svg class="radiance-brand-r" viewBox="0 0 32 32" aria-hidden="true">
                    <defs><linearGradient id="radiance-beam-1" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#F38A35"/><stop offset="1" stop-color="#F38A35" stop-opacity="0.35"/></linearGradient></defs>
                    <path fill="currentColor" fill-rule="evenodd" d="M5 4.3A1.3 1.3 0 0 1 6.3 3h10.5a7.6 7.6 0 0 1 0 15.2h-6.6v9.5A1.3 1.3 0 0 1 8.9 29H6.3A1.3 1.3 0 0 1 5 27.7zm5.2 3.6v5.4h6.6a2.7 2.7 0 0 0 0-5.4z"/>
                    <path d="M12.6 18.2h3.9L29.5 29H18.2z" fill="url(#radiance-beam-1)"/>
                  </svg>
                  <span class="radiance-brand-name" aria-hidden="true"><span class="radiance-brand-title">adiance Innovation Centers</span><span class="radiance-brand-sub">in the Philippines</span></span>
                </span>
              </div>
            <?php endif; ?>
            <p class="tw-m-0 tw-text-center tw-text-xs tw-font-semibold tw-uppercase tw-tracking-wider tw-text-sky-700"><?php echo rpos_e($company); ?></p>
            <h3 class="tw-m-0 tw-mt-1 tw-text-center tw-text-2xl tw-font-bold tw-tracking-tight tw-text-slate-900"><?php echo rpos_t('login_welcome'); ?></h3>

            <?php
            // a local test copy (ENV=local and DEV_SIGNIN=user:password in its .env, opened on this computer) shows its
            // test sign-in and fills it in with one tap; a shop's site (ENV=live) never does (owner, 2026-10-24: "if you
            // are going to display this locally please allow dev login or atleast show the creds")
            $rpos_dev = ENV === 'local' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) ? (string) ($GLOBALS['rpos_env']['DEV_SIGNIN'] ?? '') : '';
            [$rpos_dev_user, $rpos_dev_pass] = array_pad(explode(':', $rpos_dev, 2), 2, '');
            ?>
            <?php if ($rpos_dev_user !== '') : ?>
              <div class="tw-alert tw-mb-0 tw-mt-4 tw-rounded-xl tw-p-3 tw-alert-info tw-text-sm" role="note">
                Local test copy: <b><?php echo rpos_e($rpos_dev_user); ?></b> / <b><?php echo rpos_e($rpos_dev_pass); ?></b>
                <button type="button" class="tw-btn tw-btn-info tw-btn-sm tw-ml-2" onclick="var f=this.form;f.username.value=<?php echo rpos_e(json_encode($rpos_dev_user)); ?>;f.password.value=<?php echo rpos_e(json_encode($rpos_dev_pass)); ?>;f.submit();"><?php echo rpos_icon('log-in'); ?>Sign in</button>
              </div>
            <?php endif; ?>

            <?php
            // the demo shop (#169, core/Demo): its sign-ins shown, one tap each (owner, 2026-10-29: "show the username and
            // passsowrd in the login screen. its a demo site. its expected")
            $rpos_demo = \Radiance\Demo::on() ? \Radiance\Demo::signins() : [];
            $rpos_demo_pass = \Radiance\Demo::password();
            ?>
            <?php if ($rpos_demo !== [] && $rpos_demo_pass !== '') : ?>
              <?php // one button that opens the sign-ins (#223; owner, 2026-11-07: "pede ba button nalang tas may mag pop-up???
                    // ang lakas kumain sa space"); it opens and closes without motion, as nothing moves on this page (#220) ?>
              <div class="rpos-demo-signin" role="note">
                <button type="button" class="rpos-demo-signin-open" id="rpos-demo-signin-open" aria-haspopup="true" aria-expanded="false" aria-controls="rpos-demo-signin-menu" data-rpos-demo-open>
                  <?php echo rpos_icon('users'); ?><span><?php echo rpos_e(\Radiance\Demo::line('rpos_demo_signin_title')); ?></span><?php echo rpos_icon('chevron-down'); ?>
                </button>
                <div class="rpos-demo-signin-menu" id="rpos-demo-signin-menu" role="menu" aria-labelledby="rpos-demo-signin-open" hidden data-rpos-demo-menu>
                  <div class="rpos-demo-signin-list">
                    <?php foreach ($rpos_demo as $rpos_s) : ?>
                      <button type="button" class="rpos-demo-signin-btn" role="menuitem" data-rpos-demo-user="<?php echo rpos_e($rpos_s['username']); ?>">
                        <b><?php echo rpos_icon('log-in'); ?><?php echo rpos_e(\Radiance\Demo::line(\Radiance\Demo::ROLES[$rpos_s['role']])); ?></b>
                        <small><?php echo rpos_e($rpos_s['username']); ?></small>
                      </button>
                    <?php endforeach; ?>
                  </div>
                  <p class="rpos-demo-signin-pass"><?php echo rpos_e(\Radiance\Demo::line('rpos_demo_signin_password', $rpos_demo_pass)); ?> · <?php echo rpos_e(\Radiance\Demo::line('rpos_demo_signin_wiped')); ?></p>
                </div>
              </div>
              <script>
                (function () {
                  var open = document.querySelector('[data-rpos-demo-open]');
                  var menu = document.querySelector('[data-rpos-demo-menu]');
                  if (!open || !menu) { return; }
                  var show = function (on) {
                    menu.hidden = !on;
                    open.setAttribute('aria-expanded', on ? 'true' : 'false');
                    if (on) { var first = menu.querySelector('[data-rpos-demo-user]'); if (first) { first.focus(); } }
                  };
                  open.addEventListener('click', function () { show(menu.hidden); });
                  document.addEventListener('click', function (event) {
                    var button = event.target.closest ? event.target.closest('[data-rpos-demo-user]') : null;
                    if (button) {
                      var form = button.closest('form');
                      form.username.value = button.getAttribute('data-rpos-demo-user');
                      form.password.value = <?php echo json_encode($rpos_demo_pass, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
                      form.submit();
                      return;
                    }
                    // a click anywhere else closes it
                    if (!menu.hidden && !menu.contains(event.target) && !open.contains(event.target)) { show(false); }
                  });
                  document.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && !menu.hidden) { show(false); open.focus(); }
                  });
                })();
              </script>
            <?php endif; ?>

            <?php if (!empty($error)) : ?>
              <div class="tw-alert tw-mb-4 tw-mt-4 tw-rounded-xl tw-p-4 tw-alert-danger" role="alert"><div class="error"><?php echo rpos_e($error); ?></div></div>
            <?php endif; ?>
            <?php // an access key's session that ended (#213): why, where it is seen first ?>
            <?php if (!empty($access_key) && empty($access_key['open'])) : ?>
              <div class="tw-alert tw-mb-4 tw-mt-4 tw-rounded-xl tw-p-4 tw-alert-warning" role="alert" data-rpos-access-key-ended><?php echo rpos_e($access_key['text']); ?></div>
            <?php endif; ?>

            <div class="tw-relative focus-within:tw-z-[2] tw-mt-6">
              <input class="<?php echo $field_input; ?>" id="input-username" name="username" type="text" autocomplete="username" autocapitalize="none" placeholder="<?php echo rpos_t('login_username'); ?>">
              <label class="<?php echo $field_label; ?>" for="input-username"><?php echo rpos_t('login_username'); ?></label>
            </div>
            <div class="tw-relative focus-within:tw-z-[2] tw-mb-5 tw-mt-3">
              <input class="<?php echo $field_input; ?>" id="input-password" name="password" type="password" autocomplete="current-password" placeholder="<?php echo rpos_t('login_password'); ?>">
              <label class="<?php echo $field_label; ?>" for="input-password"><?php echo rpos_t('login_password'); ?></label>
            </div>

            <?php if (\Radiance\AppConfig::enabled('turnstile_enable')) : ?>
              <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
              <div class="cf-turnstile tw-mb-4 tw-flex tw-justify-center" data-sitekey="<?php echo rpos_e(\Radiance\AppConfig::get('turnstile_site_key')); ?>" data-action="login"></div>
            <?php endif; ?>

            <div class="tw-grid">
              <button class="tw-btn tw-btn-primary tw-h-12 tw-rounded-xl tw-px-4 tw-text-base tw-font-bold tw-shadow-[0_8px_20px_-8px_rgba(2,132,199,.6)] touch:tw-min-h-touch" name="login-button" type="submit"><?php echo rpos_icon('log-in'); ?><?php echo rpos_t('login_go'); ?></button>
            </div>
            <?php /* a passkey (owner, 2026-11-09: "Username, then fingerprint"): shown by rpos-passkey.js where the browser can use one */ ?>
            <div class="tw-grid tw-mt-3" data-rpos-passkey-signin hidden
                 data-rpos-passkey-options="<?php echo rpos_e(rpos_url('login/passkey_options')); ?>" data-rpos-passkey-go="<?php echo rpos_e(rpos_url('login/passkey')); ?>"
                 data-rpos-passkey-need="<?php echo rpos_t('rpos_passkey_need_username'); ?>" data-rpos-passkey-failed="<?php echo rpos_t('rpos_passkey_signin_failed'); ?>">
              <button class="tw-btn tw-btn-default tw-h-12 tw-rounded-xl tw-px-4 tw-text-base tw-font-bold touch:tw-min-h-touch" type="button" data-rpos-passkey-use><?php echo rpos_icon('fingerprint'); ?><?php echo rpos_t('rpos_passkey_use'); ?></button>
              <p class="tw-mt-2 tw-text-sm tw-text-center" role="alert" data-rpos-passkey-message hidden></p>
            </div>
            <?php // Google (core/Google; the owner's answers): while the shop takes it, in a browser its person marked as their own
            // device in Profile; and a forgotten password set again after a fresh Google sign-in ?>
            <?php if (!empty($google)) : ?>
            <div class="tw-grid tw-mt-3" data-rpos-google-signin>
              <a class="tw-btn tw-btn-default tw-h-12 tw-rounded-xl tw-px-4 tw-text-base tw-font-bold touch:tw-min-h-touch tw-gap-2" href="<?php echo rpos_e(rpos_url('login/google')); ?>" rel="nofollow" data-rpos-google-use>
                <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>
                <?php echo rpos_t('rpos_google_use'); ?>
              </a>
              <a class="tw-mt-2 tw-text-sm tw-text-center" href="<?php echo rpos_e(rpos_url('login/google?for=reset')); ?>" rel="nofollow" data-rpos-google-forgot><?php echo rpos_t('rpos_google_forgot'); ?></a>
            </div>
            <?php endif; ?>

            <?php if (\Radiance\AppConfig::get('application_status', '1') == '0' && \Radiance\AppConfig::get('application_notice') !== '') : ?>
              <div class="tw-alert tw-mb-4 tw-mt-4 tw-rounded-xl tw-p-4 tw-alert-warning tw-mb-0" role="alert"><?php echo rpos_e(html_entity_decode(strip_tags(\Radiance\AppConfig::get('application_notice')))); ?></div>
            <?php endif; ?>
            <?php // no "BIR Compliant" badge here (#251; owner, 2026-11-08: "wag ipakita ang bir compliance badge sa login page"): it stays
            // in the footer, Settings and the setup checks inside the POS ?>
          </form>
          <?php
          // "Have an access key?" (#213, core/AccessKey): a key from Radiance signs its holder in by itself, as the key's
          // label with the owner's rights. Closed until asked, so the form above stays first; opened with the reason after
          // a refused key. Its own form, posting the key in its body to login/key (never in an address)
          $rpos_key_open = !empty($access_key['open']);
          // with "Can't sign in?" on one line, as plain links (#240; owner, 2026-11-07: "sa login pede bang one line nalang
          // access key and cant sign in instead na button parang link lang sila"); the one opened takes the line under them
          ?>
          <div class="rpos-signin-links">
          <details class="rpos-access-key" data-rpos-access-key<?php echo $rpos_key_open ? ' open' : ''; ?>>
            <summary><?php echo rpos_icon('key-round'); ?><?php echo rpos_t('rpos_access_key_have'); ?></summary>
            <form method="post" action="<?php echo rpos_url('login/key'); ?>" accept-charset="utf-8" autocomplete="off">
              <?php echo rpos_csrf_field(); ?>
              <p class="rpos-access-key-lead"><?php echo rpos_t('rpos_access_key_lead'); ?></p>
              <?php if ($rpos_key_open && !empty($access_key['text'])) : ?>
                <div class="tw-alert tw-mb-0 tw-mt-3 tw-rounded-xl tw-p-3 tw-alert-danger" role="alert"><?php echo rpos_e($access_key['text']); ?></div>
              <?php endif; ?>
              <div class="tw-relative focus-within:tw-z-[2] tw-mt-3">
                <input class="<?php echo $field_input; ?> rpos-access-key-input" id="input-access-key" name="access_key" type="text" autocomplete="off" autocapitalize="characters" autocorrect="off" spellcheck="false" maxlength="<?php echo \Radiance\AccessKey::INPUT_MAX; ?>" placeholder="RAK-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX" required<?php echo $rpos_key_open ? ' autofocus' : ''; ?>>
                <label class="<?php echo $field_label; ?>" for="input-access-key"><?php echo rpos_t('rpos_access_key_field'); ?></label>
              </div>
              <div class="tw-grid tw-mt-3">
                <button class="tw-btn tw-btn-primary tw-h-12 tw-rounded-xl tw-px-4 tw-text-base tw-font-bold touch:tw-min-h-touch" type="submit" data-rpos-access-key-go><?php echo rpos_icon('log-in'); ?><?php echo rpos_t('rpos_access_key_go'); ?></button>
              </div>
            </form>
          </details>
          <script>
            (function () {
              var d = document.querySelector('details[data-rpos-access-key]');
              if (d) { d.addEventListener('toggle', function () { if (d.open) { d.querySelector('input[name=access_key]').focus(); } }); }
            })();
          </script>
          <?php
          // Help for whoever cannot sign in yet (#170, core/Help::SIGNIN; owner's dialog: "forgot my password, my account
          // is locked, I opened the wrong shop's link"): closed until asked, so the form stays first; "Radiance", never
          // "Radiance support" here (a refused sign-in says nothing of it, tests/SupportSsoHttpTest)
          \Radiance\Lang::load('rpos_help');
          ?>
          <details class="rpos-signin-help" data-rpos-signin-help>
            <summary><span class="glyphicon glyphicon-question-sign" aria-hidden="true"></span> <?php echo rpos_t('rpos_help_signin_title'); ?></summary>
            <p class="rpos-signin-help-here"><?php echo rpos_e(\Radiance\Lang::line('rpos_help_signin_here', $company)); ?></p>
            <dl>
              <?php foreach (\Radiance\Help::SIGNIN as $rpos_id) : $rpos_key = \Radiance\Help::signin_key($rpos_id); ?>
              <dt><?php echo rpos_t($rpos_key . '_q'); ?></dt>
              <dd><?php foreach (\Radiance\Help::paragraphs(\Radiance\Lang::line($rpos_key . '_a')) as $rpos_p) : ?><p><?php echo rpos_e($rpos_p); ?></p><?php endforeach; ?></dd>
              <?php endforeach; ?>
            </dl>
            <p class="rpos-signin-help-mail"><?php echo rpos_t('rpos_help_signin_mail'); ?> <a href="mailto:support@radianceph.com">support@radianceph.com</a></p>
          </details>
          </div>
        </section>
      </div>
    </div>
  </main>
  <template id="rpos-update-sinag"><?php $rpos_sinag = ['face' => 'info', 'class' => 'rpos-update-sinag', 'size' => 240, 'still' => true]; require APPPATH . 'modules/templates/views/sinag.php'; ?></template>
</body>
</html>
