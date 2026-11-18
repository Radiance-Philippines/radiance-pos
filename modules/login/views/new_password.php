<?php
/*
 * A new password, its plain page (login/new_password, core/NewPassword; owner, 2026-11-10; the layout's modal asks for it
 * after signing in since #331, and links here without a script): a shop's admin still on the password the shop was made
 * with. The sign-in page's card: who is signed in, why (the password given when the shop was made should be replaced),
 * the current password, the new one twice, and signing out under it. No script: a plain
 * form that posts to itself (the CSRF token in it); sign-out is its own form, as everywhere (a POST, never a link).
 * @var string $name the person signed in
 * @var string $error what to fix, '' nothing
 * @var string $logo
 * @var string $company
 */
$field_input = 'tw-peer tw-block tw-w-full tw-h-[58px] tw-px-3.5 tw-pt-[26px] tw-pb-[10px] tw-text-base tw-leading-tight tw-text-slate-900 tw-bg-white tw-border tw-border-solid tw-border-slate-300 tw-rounded-xl tw-shadow-sm tw-transition placeholder:tw-text-transparent placeholder-shown:tw-py-4 focus:tw-pt-[26px] focus:tw-pb-[10px] focus:tw-border-sky-600 focus:tw-outline-none focus:tw-ring-4 focus:tw-ring-sky-100';
$field_label = 'tw-pointer-events-none tw-absolute tw-left-0 tw-top-0 tw-m-0 tw-block tw-h-full tw-origin-[0_0] tw-border tw-border-solid tw-border-transparent tw-px-3.5 tw-py-4 tw-font-medium tw-text-slate-500 tw-translate-x-[2.04px] -tw-translate-y-[6.8px] tw-scale-[.85] tw-transition tw-duration-100 tw-ease-in-out peer-placeholder-shown:tw-translate-x-0 peer-placeholder-shown:tw-translate-y-0 peer-placeholder-shown:tw-scale-100 peer-focus:tw-translate-x-[2.04px] peer-focus:-tw-translate-y-[6.8px] peer-focus:tw-scale-[.85] peer-focus:tw-text-sky-700';
?><!doctype html>
<html lang="<?php echo rpos_e(\Radiance\AppConfig::get('language_code', 'en-US')); ?>" id="rpos">
<head>
    <?php require APPPATH . 'modules/templates/views/theme_boot.php'; ?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title><?php echo rpos_e($company) . '&nbsp;|&nbsp;' . rpos_t('rpos_new_password_title'); ?></title>
    <link rel="icon" type="image/svg+xml" href="<?php echo rpos_asset('images/favicon.svg'); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght;500;600;700&display=swap">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/radiance-base.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-icons.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/login.min.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/tailwind.css'); ?>">
    <link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-brand.css'); ?>">
</head>
<body class="radiance-login tw-flex tw-flex-col tw-bg-slate-50">
  <main class="tw-flex tw-grow tw-items-center tw-justify-around">
    <div class="container-login radiance-login-card tw-m-4 tw-flex tw-w-full tw-max-w-md tw-flex-col tw-overflow-hidden tw-rounded-[28px] tw-bg-white tw-shadow-[0_24px_64px_-16px_rgba(15,23,42,.35)] tw-ring-1 tw-ring-slate-900/5">
      <section class="box-login tw-flex tw-flex-col tw-items-center tw-justify-center tw-px-6 tw-py-8 sm:tw-px-10 sm:tw-py-10">
        <form method="post" action="<?php echo rpos_url('login/new_password'); ?>" accept-charset="utf-8" autocomplete="off" data-rpos-new-password>
          <?php echo rpos_csrf_field(); ?>
          <?php if ($logo !== '') : ?>
            <img class="radiance-login-shop-logo" src="<?php echo rpos_e(rpos_url('uploads/' . rawurlencode($logo))); ?>" alt="<?php echo rpos_e($company); ?>">
          <?php endif; ?>
          <p class="tw-m-0 tw-text-center tw-text-xs tw-font-semibold tw-uppercase tw-tracking-wider tw-text-sky-700"><?php echo rpos_e($company); ?></p>
          <h3 class="tw-m-0 tw-mt-1 tw-text-center tw-text-2xl tw-font-bold tw-tracking-tight tw-text-slate-900"><?php echo rpos_t('rpos_new_password_title'); ?></h3>
          <p class="tw-mt-3 tw-text-center tw-text-sm tw-text-slate-600"><?php echo rpos_t('rpos_new_password_lead', $name); ?></p>
          <?php if ($error !== '') : ?>
            <div class="tw-alert tw-mb-4 tw-mt-4 tw-rounded-xl tw-p-4 tw-alert-danger" role="alert" data-rpos-new-password-error><?php echo rpos_e($error); ?></div>
          <?php endif; ?>
          <div class="tw-relative focus-within:tw-z-[2] tw-mt-6">
            <input class="<?php echo $field_input; ?>" id="input-current-password" name="current_password" type="password" autocomplete="current-password" placeholder="<?php echo rpos_t('rpos_new_password_current'); ?>" required autofocus>
            <label class="<?php echo $field_label; ?>" for="input-current-password"><?php echo rpos_t('rpos_new_password_current'); ?></label>
          </div>
          <div class="tw-relative focus-within:tw-z-[2] tw-mt-3">
            <input class="<?php echo $field_input; ?>" id="input-new-password" name="password" type="password" autocomplete="new-password" placeholder="<?php echo rpos_t('rpos_new_password_password'); ?>" required>
            <label class="<?php echo $field_label; ?>" for="input-new-password"><?php echo rpos_t('rpos_new_password_password'); ?></label>
          </div>
          <div class="tw-relative focus-within:tw-z-[2] tw-mb-3 tw-mt-3">
            <input class="<?php echo $field_input; ?>" id="input-repeat-password" name="repeat_password" type="password" autocomplete="new-password" placeholder="<?php echo rpos_t('rpos_new_password_repeat'); ?>" required>
            <label class="<?php echo $field_label; ?>" for="input-repeat-password"><?php echo rpos_t('rpos_new_password_repeat'); ?></label>
          </div>
          <p class="tw-mb-5 tw-text-sm tw-text-slate-600" role="note"><?php echo rpos_t('rpos_new_password_note'); ?></p>
          <div class="tw-grid">
            <button class="tw-btn tw-btn-primary tw-h-12 tw-rounded-xl tw-px-4 tw-text-base tw-font-bold touch:tw-min-h-touch" type="submit"><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_new_password_save'); ?></button>
          </div>
        </form>
        <form class="tw-mt-4" method="post" action="<?php echo rpos_url('login/logout'); ?>" accept-charset="utf-8" data-rpos-new-password-out>
          <?php echo rpos_csrf_field(); ?>
          <button class="tw-btn tw-btn-link tw-text-sm" type="submit"><?php echo rpos_icon('log-out'); ?><?php echo rpos_t('rpos_new_password_sign_out'); ?></button>
        </form>
      </section>
    </div>
  </main>
</body>
</html>
