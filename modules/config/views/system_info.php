<?php
/*
 * Settings > Setup & Conf > Setup & Conf (RadOSPOS views/configs/system_info.php, register C-068): what to send when
 * reporting a problem, and the shop's own folders checked against the permissions this host needs
 * (modules/config/lib/SystemInfo.php). The labels on the left, the details on the right; "Copy Info" copies the
 * details (public/js/rpos-system-info.js), the browser's time zone is compared with the shop's.
 * Paths are never shown in full, setting values never. Kept from RadOSPOS: green ✓ / red ✗ per line, the
 * security warning with one line of advice per problem.
 *
 * $info  Config::system_info()
 */
use RposConfig\SystemInfo;

$rpos_good = static fn (string $text): string => '<span class="rpos-sysinfo-ok" style="color: var(--r-success-dark, #047857)">' . $text . ' &#x2713;</span>';
$rpos_bad = static fn (string $text): string => '<span class="rpos-sysinfo-bad" style="color: var(--r-danger, #e11d48)">' . $text . ' &#x2717;</span>';
$rpos_state = static fn (bool $ok, string $yes, string $no): string => $ok ? $rpos_good(rpos_t($yes)) : $rpos_bad(rpos_t($no));
$rpos_db = $info['database'];
$rpos_problems = array_values(array_filter($info['checks'], static fn (array $c): bool => $c['problem'] !== null));
$rpos_section = 'style="font-weight: 700; margin: 0 0 6px"';
?>
<script src="<?php echo rpos_e(rpos_asset('js/rpos-system-info.js')); ?>" defer></script>
<div id="config_wrapper" class="tw-col-sm-12 rpos-sysinfo" data-rpos-sysinfo data-rpos-timezone="<?php echo rpos_e($info['timezone']); ?>" data-rpos-copied="<?php echo rpos_t('rpos_sysinfo_copied'); ?>">
    <?php echo rpos_t('config_server_notice'); ?>
    <div class="tw-container mobile:tw-w-auto" id="issuetemplate">
        <div class="tw-row">
            <div class="tw-col-sm-2" align="left"><br><p <?php echo $rpos_section; ?>><?php echo rpos_t('rpos_sysinfo_general'); ?></p></div>
            <div class="tw-col-sm-8" align="left" data-rpos-copy-part><br>
                <?php echo rpos_t('config_ospos_info'); ?>: <?php echo rpos_e($info['ospos_version']); ?><br>
                <?php echo rpos_t('rpos_sysinfo_version'); ?>: <?php echo rpos_e($info['version'] . ($info['build'] !== null ? ' (' . $info['build'] . ')' : '')); ?><br>
                <?php echo rpos_t('rpos_sysinfo_language_code'); ?>: <?php echo rpos_e($info['language_code']); ?><br><br>
                <div id="TimeError" hidden>
                    <span style="color: var(--r-danger, #e11d48)"><?php echo rpos_t('config_timezone_error'); ?></span><br><br>
                    <?php echo rpos_t('config_user_timezone'); ?><div id="timezoneE" style="font-weight:600;"></div><br>
                    <?php echo rpos_t('config_os_timezone'); ?><div id="ostimezoneE" style="font-weight:600;"><?php echo rpos_e($info['timezone']); ?></div><br>
                </div>
                <?php echo rpos_t('rpos_sysinfo_extensions'); ?>:<br>
                <?php foreach ($info['extensions'] as $rpos_name => $rpos_loaded) : ?>
                &#187; <?php echo rpos_e($rpos_name); ?>: <?php echo $rpos_state($rpos_loaded, 'rpos_sysinfo_enabled', 'rpos_sysinfo_disabled'); ?><br>
                <?php endforeach; ?>
                <br>
            </div>
        </div>
        <div class="tw-row">
            <div class="tw-col-sm-2" align="left"><p <?php echo $rpos_section; ?>><?php echo rpos_t('rpos_sysinfo_user_setup'); ?></p></div>
            <div class="tw-col-sm-8" align="left" data-rpos-copy-part>
                <?php echo rpos_t('rpos_sysinfo_user_configuration'); ?>:<br>
                .<?php echo rpos_t('rpos_sysinfo_browser'); ?>: <?php echo rpos_e($info['browser']); ?><br>
                .<?php echo rpos_t('rpos_sysinfo_server_software'); ?>: <?php echo rpos_e($info['server_software']); ?><br>
                .<?php echo rpos_t('rpos_sysinfo_php_version'); ?>: <?php echo rpos_e($info['php_version']); ?><br>
                .<?php echo rpos_t('rpos_sysinfo_db_version'); ?>: <?php echo rpos_e($info['db_version']); ?><br>
                .<?php echo rpos_t('rpos_sysinfo_server_port'); ?>: <?php echo rpos_e($info['server_port']); ?><br>
                .<?php echo rpos_t('rpos_sysinfo_os'); ?>: <?php echo rpos_e($info['os']); ?><br><br>
            </div>
        </div>
        <?php if ($rpos_db !== null) : ?>
        <div class="tw-row">
            <div class="tw-col-sm-2" align="left"><p <?php echo $rpos_section; ?>><?php echo rpos_t('rpos_sysinfo_database'); ?></p></div>
            <div class="tw-col-sm-8" align="left" data-rpos-copy-part>
                <?php echo rpos_t('rpos_sysinfo_shop_file'); ?>: <?php echo rpos_e($rpos_db['file'] !== null ? basename($rpos_db['file']) : '-'); ?><br>
                &#187; <?php echo rpos_t('rpos_sysinfo_size'); ?>: <?php echo rpos_e($rpos_db['size'] !== null ? SystemInfo::size($rpos_db['size']) : '-'); ?><?php if ($rpos_db['wal_size'] !== null) : ?> (WAL: <?php echo rpos_e(SystemInfo::size($rpos_db['wal_size'])); ?>)<?php endif; ?><br>
                &#187; <?php echo rpos_t('rpos_sysinfo_journal_mode'); ?>: <?php echo $rpos_db['settings']['journal_mode'] === 'WAL' ? $rpos_good('WAL') : $rpos_bad(rpos_e($rpos_db['settings']['journal_mode'])); ?><br>
                &#187; <?php echo rpos_t('rpos_sysinfo_connection'); ?>: <?php $rpos_settings = 'synchronous ' . $rpos_db['settings']['synchronous'] . ', foreign_keys ' . $rpos_db['settings']['foreign_keys'] . ', busy_timeout ' . $rpos_db['settings']['busy_timeout'] . ' ms'; echo $rpos_db['settings_ok'] ? $rpos_good(rpos_e($rpos_settings)) : $rpos_bad(rpos_e($rpos_settings)); ?><br>
                &#187; <?php echo rpos_t('rpos_sysinfo_quick_check'); ?>: <span class="rpos-skeleton-inline" hx-get="<?php echo rpos_e(rpos_url('config/system_quick_check')); ?>" hx-trigger="load" hx-swap="outerHTML" aria-busy="true"><span class="rpos-sr">&#8230;</span></span><br><br>
            </div>
        </div>
        <?php endif; ?>
        <div class="tw-row">
            <div class="tw-col-sm-2" align="left"><p <?php echo $rpos_section; ?>><?php echo rpos_t('rpos_sysinfo_permissions'); ?></p></div>
            <div class="tw-col-sm-8" align="left" data-rpos-copy-part>
                <?php echo rpos_t('rpos_sysinfo_file_permissions'); ?>:<br>
                <?php foreach ($info['checks'] as $rpos_check) : ?>
                &#187; [<?php echo rpos_e($rpos_check['label']); ?>:] - <?php echo $rpos_check['mode'] === null ? rpos_t('rpos_sysinfo_missing') : sprintf('%04o', $rpos_check['mode']); ?> |
                <?php echo $rpos_check['need'] === 'writable' ? $rpos_state($rpos_check['ok'], 'rpos_sysinfo_writable', 'rpos_sysinfo_not_writable') : $rpos_state($rpos_check['ok'], 'rpos_sysinfo_readable', 'rpos_sysinfo_not_readable'); ?>
                | <?php echo $rpos_check['secure'] ? $rpos_good(rpos_t('rpos_sysinfo_secure')) : $rpos_bad(rpos_t('rpos_sysinfo_insecure')); ?><br>
                <?php endforeach; ?>
                <?php if ($rpos_problems !== []) : ?>
                <br><span style="color: var(--r-danger, #e11d48)"><strong><?php echo rpos_t('config_security_issue'); ?></strong><br><?php echo rpos_t('config_perm_risk'); ?></span><br>
                <?php foreach ($rpos_problems as $rpos_check) : ?>
                <br><span style="color: var(--r-danger, #e11d48)"> &#187; [<?php echo rpos_e($rpos_check['label']); ?>:] <?php echo rpos_t($rpos_check['problem']); ?></span>
                <?php endforeach; ?>
                <br>
                <?php else : ?>
                <br><span style="color: var(--r-success-dark, #047857)"><?php echo rpos_t('config_no_risk'); ?></span><br>
                <?php endif; ?>
                <br>
                <div id="timezone" style="font-weight:600;"></div><br>
            </div>
        </div>
    </div>
</div>
<div align="center" class="rpos-sysinfo-actions">
    <a href="#issuetemplate" role="button" data-rpos-copy="#issuetemplate"><?php echo rpos_icon('copy'); ?><?php echo rpos_t('rpos_sysinfo_copy'); ?></a> | <a href="https://github.com/opensourcepos/opensourcepos/issues/new" target="_blank" rel="noopener"><?php echo rpos_icon('new-window'); ?><?php echo rpos_t('config_report_an_issue'); ?></a>
</div>
