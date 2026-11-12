<?php
/*
 * The people and their phones (modules/phones): the page's list, and what Approve / Reject / Unlink answer with.
 * Whoever has a phone waiting for approval comes first (#194): the waiting phone, when it was asked, and Approve /
 * Reject (not for the signed-in person's own phone: another owner or admin approves it). Then the approved phone, with
 * Send a test alert and Unlink. Nobody links a phone here: each person does it in their own Profile. The person a
 * notice's button opened the page for (#207, phones?focus=) is ringed (rpos-focus, data-rpos-focus). $people, $me, $focus
 * Radiance Kasama retired (#344, core/Phones::RETIRED): no Approve; a waiting phone, anyone's, may only be rejected,
 * and every phone unlinked.
 */
$rpos_when = static function (?string $at): string {
    $d = is_string($at) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) : false;

    return $d === false ? '' : $d->format(str_replace(':s', '', \Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i A')));
};
$me = (int) ($me ?? 0);
$focus = (int) ($focus ?? 0);
$rpos_retired = \Radiance\Phones::RETIRED;
?>
<ul class="rpos-phones-list">
    <?php foreach ($people as $rpos_p) : ?>
    <?php $rpos_phone = $rpos_p['phone']; $rpos_wait = $rpos_p['waiting'] ?? null; $rpos_focus = $focus > 0 && $focus === (int) $rpos_p['person_id']; ?>
    <li class="rpos-phones-person<?php echo $rpos_wait !== null ? ' is-waiting' : ''; ?><?php echo $rpos_focus ? ' rpos-focus' : ''; ?>" data-rpos-phones-person="<?php echo (int) $rpos_p['person_id']; ?>"<?php echo $rpos_focus ? ' data-rpos-focus tabindex="-1"' : ''; ?>>
        <div class="rpos-phones-who">
            <b><?php echo rpos_e($rpos_p['name']); ?></b>
            <small><?php echo rpos_e($rpos_p['username']); ?></small>
        </div>
        <div class="rpos-phones-state">
            <?php if ($rpos_wait !== null) : ?>
                <span class="rpos-phones-chip is-waiting" data-rpos-phones-waiting="<?php echo (int) $rpos_wait['phone_id']; ?>"><?php echo rpos_icon('hourglass'); ?><?php echo rpos_t('rpos_phones_waiting'); ?></span>
                <small><?php echo rpos_e(trim((string) $rpos_wait['model'] . ' · ' . \Radiance\Lang::line('rpos_phones_asked_on', $rpos_when($rpos_wait['linked_at'])), ' ·')); ?> · <?php echo rpos_t($rpos_wait['attested'] !== '' ? 'rpos_phones_proven' : 'rpos_phones_scan_only'); ?></small>
            <?php endif; ?>
            <?php if ($rpos_phone === null && $rpos_wait === null) : ?>
                <span class="rpos-phones-chip"><?php echo rpos_t('rpos_phones_none'); ?></span>
            <?php elseif ($rpos_phone !== null) : ?>
                <span class="rpos-phones-chip <?php echo $rpos_phone['attested'] !== '' ? 'is-proven' : 'is-scan-only'; ?>" data-rpos-phones-attested="<?php echo rpos_e((string) $rpos_phone['attested']); ?>">
                    <?php echo rpos_t($rpos_phone['attested'] !== '' ? 'rpos_phones_proven' : 'rpos_phones_scan_only'); ?>
                </span>
                <small><?php echo rpos_e(trim((string) $rpos_phone['model'] . ' · ' . \Radiance\Lang::line('rpos_phones_linked_on', $rpos_when($rpos_phone['linked_at'])), ' ·')); ?><?php if (!empty($rpos_phone['last_seen_at'])) : ?> · <?php echo rpos_t('rpos_phones_seen', $rpos_when($rpos_phone['last_seen_at'])); ?><?php endif; ?><?php if (!empty($rpos_phone['alerts']) || !$rpos_retired) : /* "open the app once": not while Kasama is retired (#344) */ ?> · <?php echo rpos_t(!empty($rpos_phone['alerts']) ? 'rpos_phones_alerts_on' : 'rpos_phones_alerts_off'); ?><?php endif; ?></small>
            <?php endif; ?>
        </div>
        <div class="rpos-phones-actions">
            <?php if ($rpos_wait !== null && ((int) $rpos_p['person_id'] !== $me || $rpos_retired)) : ?>
            <?php if (!$rpos_retired) : ?>
            <button type="button" class="tw-btn tw-btn-primary tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('phones/approve/' . (int) $rpos_wait['phone_id'])); ?>" hx-target="#rpos-phones-list" hx-swap="innerHTML">
                <span class="glyphicon glyphicon-user-check" aria-hidden="true"></span> <?php echo rpos_t('rpos_phones_approve'); ?>
            </button>
            <?php endif; ?>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('phones/reject/' . (int) $rpos_wait['phone_id'])); ?>" hx-target="#rpos-phones-list" hx-swap="innerHTML" hx-confirm="<?php echo rpos_t('rpos_phones_reject_confirm', $rpos_p['name']); ?>">
                <span class="glyphicon glyphicon-ban" aria-hidden="true"></span> <?php echo rpos_t('rpos_phones_reject'); ?>
            </button>
            <?php elseif ($rpos_wait !== null) : ?>
            <small class="rpos-phones-own"><?php echo rpos_t('rpos_phones_own_waiting'); ?></small>
            <?php endif; ?>
            <?php if ($rpos_phone !== null && !empty($rpos_phone['alerts'])) : ?>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('phones/test/' . (int) $rpos_phone['phone_id'])); ?>" hx-target="#rpos-phones-note-<?php echo (int) $rpos_p['person_id']; ?>" hx-swap="innerHTML">
                <span class="glyphicon glyphicon-bell" aria-hidden="true"></span> <?php echo rpos_t('rpos_phones_test'); ?>
            </button>
            <?php endif; ?>
            <?php if ($rpos_phone !== null) : ?>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('phones/unlink/' . (int) $rpos_phone['phone_id'])); ?>" hx-target="#rpos-phones-list" hx-swap="innerHTML" hx-confirm="<?php echo rpos_t('rpos_phones_unlink_confirm', $rpos_p['name']); ?>">
                <span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?php echo rpos_t('rpos_phones_unlink'); ?>
            </button>
            <?php endif; ?>
        </div>
        <div class="rpos-phones-link" id="rpos-phones-note-<?php echo (int) $rpos_p['person_id']; ?>" aria-live="polite"></div>
    </li>
    <?php endforeach; ?>
</ul>
