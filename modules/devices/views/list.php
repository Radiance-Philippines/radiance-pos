<?php
/*
 * The devices (modules/devices): Pair a PC and, once pressed, the code to type on the PC (shown once, 10 minutes); then
 * each device: its name and kind, where it says its key is (TPM or software: what the device declares, never shown as
 * proven), paired when and by whom, its last sync or "not synced since …" in red after 3 days, its last problem, the
 * sales POS v3 worked out differently, and Unpair; the unpaired ones last, greyed. Above them, when the PCs' copies of
 * the shop reached the cap on its disk, the warning. What Pair a PC and Unpair answer with too. $devices, $code (the new
 * code, grouped, or null), $failed, $copies_full ([MB used, MB allowed] or null).
 */
$rpos_when = static function (?string $at): string {
    $d = is_string($at) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) : false;

    return $d === false ? '' : $d->format(str_replace(':s', '', \Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i A')));
};
$code = $code ?? null;
$copies_full = $copies_full ?? null;
?>
<?php if ($copies_full !== null) : ?>
<p class="rpos-devices-problem" role="alert" data-rpos-devices-copies-full><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_t('rpos_devices_copies_full', $copies_full[0], $copies_full[1]); ?></p>
<?php endif; ?>
<div class="rpos-devices-pair">
    <button type="button" class="tw-btn tw-btn-primary" hx-post="<?php echo rpos_e(rpos_url('devices/pair')); ?>" hx-target="#rpos-devices-list" hx-swap="innerHTML" data-rpos-devices-pair>
        <span class="glyphicon glyphicon-link" aria-hidden="true"></span> <?php echo rpos_t('rpos_devices_pair'); ?>
    </button>
    <?php if (!empty($failed)) : ?>
    <p class="rpos-note" role="alert"><?php echo rpos_t('rpos_devices_failed'); ?></p>
    <?php endif; ?>
</div>
<?php if ($code !== null) : ?>
<section class="rpos-devices-code" data-rpos-devices-code>
    <h2><?php echo rpos_t('rpos_devices_code_title'); ?></h2>
    <p class="rpos-devices-code-text" data-rpos-devices-code-text><?php echo rpos_e($code); ?></p>
    <p><?php echo rpos_t('rpos_devices_code_help', \Radiance\Sync\Devices::LINK_MINUTES); ?></p>
    <p class="rpos-devices-code-note"><?php echo rpos_t('rpos_devices_code_once'); ?></p>
</section>
<?php endif; ?>
<?php if ($devices === []) : ?>
<p class="rpos-devices-none" data-rpos-devices-none><?php echo rpos_t('rpos_devices_none'); ?></p>
<?php else : ?>
<ul class="rpos-phones-list">
    <?php foreach ($devices as $rpos_d) : ?>
    <?php $rpos_revoked = $rpos_d['revoked_at'] !== null; ?>
    <li class="rpos-phones-person rpos-devices-device<?php echo $rpos_revoked ? ' is-revoked' : ''; ?><?php echo $rpos_d['stale'] ? ' is-stale' : ''; ?>" data-rpos-device="<?php echo (int) $rpos_d['device_id']; ?>">
        <div class="rpos-phones-who">
            <b><?php echo rpos_e((string) $rpos_d['name'] !== '' ? (string) $rpos_d['name'] : \Radiance\Lang::line('rpos_devices_unnamed', (int) $rpos_d['device_id'])); ?></b>
            <small><?php echo rpos_t(match ((string) $rpos_d['platform']) {
                'windows' => 'rpos_devices_platform_windows',
                'android' => 'rpos_devices_platform_android',
                default => 'rpos_devices_platform_other',
            }); ?><?php if ((string) $rpos_d['app_version'] !== '') : ?> · <?php echo rpos_e((string) $rpos_d['app_version']); ?><?php endif; ?></small>
        </div>
        <div class="rpos-phones-state">
            <?php if ($rpos_revoked) : ?>
                <span class="rpos-phones-chip" data-rpos-device-revoked><?php echo rpos_t('rpos_devices_revoked_chip', $rpos_when($rpos_d['revoked_at'])); ?></span>
            <?php else : ?>
                <span class="rpos-phones-chip rpos-devices-key-declared" data-rpos-device-key="<?php echo rpos_e((string) $rpos_d['key_store']); ?>" data-rpos-device-key-declared>
                    <?php // what the device says its key is kept in (core/Sync/Devices::KEY_STORES): a PC's TPM, an Android phone's
                    // StrongBox chip or its TEE (secure hardware), else software; never proven by the shop ?>
                    <?php echo rpos_t(['tpm' => 'rpos_devices_key_tpm', 'strongbox' => 'rpos_devices_key_strongbox', 'tee' => 'rpos_devices_key_tee'][(string) $rpos_d['key_store']] ?? 'rpos_devices_key_software'); ?>
                </span>
                <?php if ($rpos_d['stale']) : ?>
                <span class="rpos-phones-chip rpos-devices-stale" data-rpos-device-stale><?php echo rpos_icon('warning-sign'); ?><?php echo $rpos_d['synced_at'] !== null ? rpos_t('rpos_devices_stale', $rpos_when($rpos_d['synced_at'])) : rpos_t('rpos_devices_never_synced'); ?></span>
                <?php endif; ?>
            <?php endif; ?>
            <small>
                <?php echo rpos_e(\Radiance\Lang::line('rpos_devices_paired_on', $rpos_when($rpos_d['paired_at']), $rpos_d['paired_by_name'] !== '' ? $rpos_d['paired_by_name'] : '?')); ?>
                <?php if (!$rpos_d['stale'] && !$rpos_revoked) : ?> · <?php echo $rpos_d['synced_at'] !== null ? rpos_t('rpos_devices_synced', $rpos_when($rpos_d['synced_at'])) : rpos_t('rpos_devices_never_synced'); ?><?php endif; ?>
                <?php if ((int) $rpos_d['checked'] > 0) : ?> · <?php echo rpos_t('rpos_devices_checked', (int) $rpos_d['checked']); ?><?php endif; ?>
            </small>
            <?php if ((int) $rpos_d['mismatches'] > 0) : ?>
            <p class="rpos-devices-problem" data-rpos-device-mismatches="<?php echo (int) $rpos_d['mismatches']; ?>"><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_t('rpos_devices_mismatch', (int) $rpos_d['mismatches']); ?></p>
            <?php endif; ?>
            <?php if ((string) $rpos_d['last_error'] !== '' && !$rpos_revoked) : ?>
            <p class="rpos-devices-problem" data-rpos-device-problem><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_e(\Radiance\Lang::line('rpos_devices_problem', $rpos_when($rpos_d['last_error_at']), (string) $rpos_d['last_error'])); ?></p>
            <?php endif; ?>
        </div>
        <div class="rpos-phones-actions">
            <?php if (!$rpos_revoked) : ?>
            <?php $rpos_unlock = (int) ($rpos_d['platform_unlock'] ?? 0) === 1; /* fingerprint unlock (the owner's answer: phones on, PCs off) */ ?>
            <span class="rpos-phones-chip<?php echo $rpos_unlock ? ' is-proven' : ''; ?>" data-rpos-device-unlock="<?php echo $rpos_unlock ? 'on' : 'off'; ?>"><?php echo rpos_icon('fingerprint'); ?><?php echo rpos_t($rpos_unlock ? 'rpos_devices_unlock_on' : 'rpos_devices_unlock_off'); ?></span>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('devices/unlock/' . (int) $rpos_d['device_id'])); ?>" hx-vals="<?php echo rpos_e((string) json_encode(['on' => $rpos_unlock ? '0' : '1'])); ?>" hx-target="#rpos-devices-list" hx-swap="innerHTML">
                <?php echo rpos_t($rpos_unlock ? 'rpos_devices_unlock_turn_off' : 'rpos_devices_unlock_turn_on'); ?>
            </button>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('devices/revoke/' . (int) $rpos_d['device_id'])); ?>" hx-target="#rpos-devices-list" hx-swap="innerHTML" hx-confirm="<?php echo rpos_e(\Radiance\Lang::line('rpos_devices_revoke_confirm', (string) $rpos_d['name'])); ?>">
                <span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?php echo rpos_t('rpos_devices_revoke'); ?>
            </button>
            <?php endif; ?>
        </div>
    </li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>
