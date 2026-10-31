<?php
/* The people and their phones (modules/phones): the page's list, and what Unlink answers with. $people */
$rpos_when = static function (?string $at): string {
    $d = is_string($at) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) : false;

    return $d === false ? '' : $d->format(str_replace(':s', '', \Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i A')));
};
?>
<ul class="rpos-phones-list">
    <?php foreach ($people as $rpos_p) : ?>
    <?php $rpos_phone = $rpos_p['phone']; ?>
    <li class="rpos-phones-person" data-rpos-phones-person="<?php echo (int) $rpos_p['person_id']; ?>">
        <div class="rpos-phones-who">
            <b><?php echo rpos_e($rpos_p['name']); ?></b>
            <small><?php echo rpos_e($rpos_p['username']); ?></small>
        </div>
        <div class="rpos-phones-state">
            <?php if ($rpos_phone === null) : ?>
                <span class="rpos-phones-chip"><?php echo rpos_t('rpos_phones_none'); ?></span>
            <?php else : ?>
                <span class="rpos-phones-chip <?php echo $rpos_phone['attested'] !== '' ? 'is-proven' : 'is-scan-only'; ?>" data-rpos-phones-attested="<?php echo rpos_e((string) $rpos_phone['attested']); ?>">
                    <?php echo rpos_t($rpos_phone['attested'] !== '' ? 'rpos_phones_proven' : 'rpos_phones_scan_only'); ?>
                </span>
                <small><?php echo rpos_e(trim((string) $rpos_phone['model'] . ' · ' . \Radiance\Lang::line('rpos_phones_linked_on', $rpos_when($rpos_phone['linked_at'])), ' ·')); ?><?php if (!empty($rpos_phone['last_seen_at'])) : ?> · <?php echo rpos_t('rpos_phones_seen', $rpos_when($rpos_phone['last_seen_at'])); ?><?php endif; ?> · <?php echo rpos_t(!empty($rpos_phone['alerts']) ? 'rpos_phones_alerts_on' : 'rpos_phones_alerts_off'); ?></small>
            <?php endif; ?>
        </div>
        <div class="rpos-phones-actions">
            <button type="button" class="tw-btn tw-btn-primary tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('phones/link/' . (int) $rpos_p['person_id'])); ?>" hx-target="#rpos-phones-link-<?php echo (int) $rpos_p['person_id']; ?>" hx-swap="innerHTML">
                <span class="glyphicon glyphicon-phone" aria-hidden="true"></span> <?php echo rpos_t($rpos_phone === null ? 'rpos_phones_link' : 'rpos_phones_link_another'); ?>
            </button>
            <?php if ($rpos_phone !== null && !empty($rpos_phone['alerts'])) : ?>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('phones/test/' . (int) $rpos_phone['phone_id'])); ?>" hx-target="#rpos-phones-link-<?php echo (int) $rpos_p['person_id']; ?>" hx-swap="innerHTML">
                <span class="glyphicon glyphicon-bell" aria-hidden="true"></span> <?php echo rpos_t('rpos_phones_test'); ?>
            </button>
            <?php endif; ?>
            <?php if ($rpos_phone !== null) : ?>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('phones/unlink/' . (int) $rpos_phone['phone_id'])); ?>" hx-target="#rpos-phones-list" hx-swap="innerHTML" hx-confirm="<?php echo rpos_t('rpos_phones_unlink_confirm', $rpos_p['name']); ?>">
                <span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?php echo rpos_t('rpos_phones_unlink'); ?>
            </button>
            <?php endif; ?>
        </div>
        <div class="rpos-phones-link" id="rpos-phones-link-<?php echo (int) $rpos_p['person_id']; ?>" aria-live="polite"></div>
    </li>
    <?php endforeach; ?>
</ul>
