<?php
/*
 * Settings > Tax, BIR forms: the shop's BIR machines (#86, modules/reports/bir/Bir_machines), one card each: its MIN,
 * serial number and PTU, its counters, and Edit, "Use on this device" / "Stop using", Remove. Add and Edit open the
 * machine's form in the slide-over (views/machine_form.php). It sits inside the Tax form, so its buttons post nothing
 * of that form (hx-params="none") and save nothing of it; each answers a toast and this list again ($oob). A shop
 * without a machine sells as before, its BIR readings worked out from the sales.
 * @var array<int, array<string, mixed>> $machines (not removed)
 * @var int|null $device_machine this device's machine
 * @var bool $can_sign the shop's .env has an ENCRYPTION_KEY (a device can be set)
 * @var bool $machines_ready the shop file has migration 0010
 * @var bool $system who saves the Tax tab: Add, Edit and Remove are Radiance support's (core/SettingsTabs); "Use on this
 *                   device" / "Stop using" are anyone's with Settings (owner's dialog, 2026-11-09)
 */
use Radiance\Lang;

$rpos_money = static fn (int $centavos): string => Bir_format::amount($centavos);
$rpos_button = 'tw-btn tw-btn-sm rpos-machine-btn';
$rpos_system = $system ?? true;
?>
<?php // inside the Tax form: none of its htmx settings (its Submit's hx-disabled-elt) reach these buttons ?>
<section id="rpos-machines" class="rpos-machines" aria-labelledby="rpos-machines-title" hx-disabled-elt="unset"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <h5 id="rpos-machines-title" class="rpos-machines-title"><?php echo rpos_t('rpos_bir_machines_heading'); ?></h5>
    <p class="rpos-config-bir-help"><?php echo rpos_t('rpos_bir_machines_help'); ?></p>
    <?php if (!$machines_ready) : ?>
        <p class="tw-alert tw-alert-warning rpos-machines-note" role="alert"><?php echo rpos_t('rpos_bir_machines_not_ready'); ?></p>
    <?php else : ?>
        <?php if (!$can_sign) : ?>
            <p class="tw-alert tw-alert-warning rpos-machines-note" role="alert"><?php echo rpos_t('rpos_bir_machine_no_key'); ?></p>
        <?php endif; ?>
        <?php if ($machines === []) : ?>
            <p class="rpos-machines-empty"><?php echo rpos_t('rpos_bir_machines_none'); ?></p>
        <?php else : ?>
            <ul class="rpos-machines-list" role="list">
                <?php foreach ($machines as $rpos_id => $rpos_m) : ?>
                    <?php $rpos_here = $device_machine === (int) $rpos_id; ?>
                    <li class="rpos-machine<?php echo $rpos_here ? ' is-device' : ''; ?>" data-rpos-machine="<?php echo (int) $rpos_id; ?>">
                        <div class="rpos-machine-head">
                            <span class="glyphicon glyphicon-print rpos-machine-icon" aria-hidden="true"></span>
                            <strong class="rpos-machine-name"><?php echo rpos_e((string) $rpos_m['name']); ?></strong>
                            <?php if ($rpos_here) : ?>
                                <span class="rpos-machine-badge is-device"><?php echo rpos_t('rpos_bir_machine_this_device'); ?></span>
                            <?php elseif ($rpos_m['device_token'] !== null) : ?>
                                <span class="rpos-machine-badge" title="<?php echo rpos_e(Lang::line('rpos_bir_machine_other_device_since', Bir_format::date_time((string) $rpos_m['device_set_at']))); ?>"><?php echo rpos_t('rpos_bir_machine_other_device'); ?></span>
                            <?php endif; ?>
                        </div>
                        <dl class="rpos-machine-facts">
                            <div><dt><?php echo rpos_t('rpos_bir_machine_location'); ?></dt><dd><?php echo rpos_e((string) $rpos_m['location_name']); ?></dd></div>
                            <?php foreach (['min' => 'rpos_bir_machine_min', 'serial_no' => 'rpos_bir_machine_serial_no', 'ptu_no' => 'rpos_bir_machine_ptu_no', 'ptu_date' => 'rpos_bir_machine_ptu_date'] as $rpos_field => $rpos_label) : ?>
                                <?php $rpos_value = (string) $rpos_m[$rpos_field]; ?>
                                <div><dt><?php echo rpos_t($rpos_label); ?></dt><dd<?php echo $rpos_value === '' ? ' class="rpos-machine-missing"' : ''; ?>><?php echo rpos_e($rpos_value === '' ? Lang::line('rpos_bir_not_set') : ($rpos_field === 'ptu_date' ? Bir_format::date($rpos_value) : $rpos_value)); ?></dd></div>
                            <?php endforeach; ?>
                        </dl>
                        <?php // each counter on its own, never broken across lines ?>
                        <p class="rpos-machine-counters">
                            <?php foreach (explode(' · ', Lang::line('rpos_bir_machine_counters', $rpos_m['last_invoice'] > 0 ? Bir_machines::number((int) $rpos_m['last_invoice']) : '—', $rpos_money((int) $rpos_m['grand_total']), (string) $rpos_m['reset_count'], (string) $rpos_m['z_count'])) as $rpos_part) : ?>
                                <span><?php echo rpos_e($rpos_part); ?></span>
                            <?php endforeach; ?>
                        </p>
                        <div class="rpos-machine-actions">
                            <?php if ($rpos_system) : ?>
                            <?php echo Table_list::dialog_link(rpos_url('config/machine/' . (int) $rpos_id), Lang::line('rpos_bir_machine_edit_title', (string) $rpos_m['name']),
                                '<span class="glyphicon glyphicon-edit" aria-hidden="true"></span> ' . rpos_t('rpos_bir_machine_edit'), ['submit' => Lang::line('common_submit')], 'button', $rpos_button . ' modal-dlg'); ?>
                            <?php endif; ?>
                            <?php if ($rpos_here) : ?>
                                <button type="button" class="<?php echo $rpos_button; ?>" hx-post="<?php echo rpos_e(rpos_url('config/stop_machine')); ?>" hx-params="none" hx-swap="none" hx-disabled-elt="this"
                                        hx-confirm="<?php echo rpos_e(Lang::line('rpos_bir_machine_stop_confirm', (string) $rpos_m['name'])); ?>"><span class="glyphicon glyphicon-remove-sign" aria-hidden="true"></span> <?php echo rpos_t('rpos_bir_machine_stop'); ?></button>
                            <?php elseif ($can_sign) : ?>
                                <button type="button" class="<?php echo $rpos_button; ?> tw-btn-primary" hx-post="<?php echo rpos_e(rpos_url('config/use_machine/' . (int) $rpos_id)); ?>" hx-params="none" hx-swap="none" hx-disabled-elt="this"
                                        hx-confirm="<?php echo rpos_e(Lang::line($rpos_m['device_token'] !== null ? 'rpos_bir_machine_use_confirm_moved' : 'rpos_bir_machine_use_confirm', (string) $rpos_m['name'])); ?>"><span class="glyphicon glyphicon-ok-sign" aria-hidden="true"></span> <?php echo rpos_t('rpos_bir_machine_use'); ?></button>
                            <?php endif; ?>
                            <?php if ($rpos_system) : ?>
                            <button type="button" class="<?php echo $rpos_button; ?> rpos-machine-remove" hx-post="<?php echo rpos_e(rpos_url('config/remove_machine/' . (int) $rpos_id)); ?>" hx-params="none" hx-swap="none" hx-disabled-elt="this"
                                    hx-confirm="<?php echo rpos_e(Lang::line($rpos_m['issued'] ? 'rpos_bir_machine_remove_confirm_kept' : 'rpos_bir_machine_remove_confirm', (string) $rpos_m['name'])); ?>"><span class="glyphicon glyphicon-trash" aria-hidden="true"></span> <?php echo rpos_t('rpos_bir_machine_remove'); ?></button>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <div class="rpos-machines-add">
            <?php if ($rpos_system) : ?>
            <?php echo Table_list::dialog_link(rpos_url('config/machine/0'), Lang::line('rpos_bir_machine_add'), '<span class="glyphicon glyphicon-plus" aria-hidden="true"></span> ' . rpos_t('rpos_bir_machine_add'),
                ['submit' => Lang::line('common_submit')], 'button', 'tw-btn tw-btn-sm tw-btn-info modal-dlg'); ?>
            <?php endif; ?>
            <?php if ($machines !== [] && $device_machine === null) : ?>
                <span class="rpos-machines-device-none"><?php echo rpos_t('rpos_bir_machine_device_none'); ?></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
