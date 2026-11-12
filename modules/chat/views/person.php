<?php
/*
 * A co-worker's card (#73), shown when their name is hovered (tapped on a phone; ts/rpos-person.ts): the chat's
 * avatar, their name and branches, their sales today (only for people with Reports; a co-worker's only for people who
 * see the whole shop's sales, #96), and Send message (their direct
 * conversation in the chat dialog; not on your own card).
 * $person {id, name}, $branches (names), $sales {total, count}|null, $me, $presence (#105: their green dot and
 * "Online" / "Active 5 min ago" / "Last seen …", as the chat lets the person see them; null: nothing)
 */
$presence ??= null;
require_once __DIR__ . '/../lib/Chat_view.php';
require_once dirname(__DIR__, 2) . '/table/Table_list.php';
?>
<div class="rpos-person-card" role="group" aria-label="<?php echo rpos_e($person['name']); ?>">
    <div class="rpos-person-head">
        <?php echo Chat_view::avatar((int) $person['id'], $person['name'], $presence); ?>
        <span class="rpos-person-name">
            <strong><?php echo rpos_e($person['name']); ?></strong>
            <?php if ($branches !== []) : ?><span><?php echo rpos_e(implode(' · ', $branches)); ?></span><?php endif; ?>
            <?php echo Chat_view::presence_text((int) $person['id'], $presence, 'rpos-person-presence'); ?>
        </span>
    </div>
    <?php if (!empty($certified) || !empty($referrer)) : /* Certified Radiance (#162), the Referrer badge (#171) */ ?>
    <?php \Radiance\Lang::load('rpos_cert'); \Radiance\Lang::load('rpos_refer'); ?>
    <div class="rpos-cert-badges rpos-person-cert">
        <?php foreach ($certified ?? [] as $rpos_badge_role) : $rpos_badge_small = true; require dirname(__DIR__, 2) . '/certification/views/badge.php'; endforeach; ?>
        <?php if (!empty($referrer)) : $rpos_badge_level = $referrer; $rpos_badge_small = true; require dirname(__DIR__, 2) . '/refer/views/badge.php'; endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($sales !== null) : ?>
    <div class="rpos-person-sales">
        <small><?php echo rpos_t('rpos_chat_person_sales_today'); ?></small>
        <b><?php echo rpos_e(\Radiance\Money::format((int) $sales['total'])); ?></b>
        <span><?php echo rpos_e($sales['count'] === 1 ? \Radiance\Lang::line('rpos_chat_person_one_sale') : \Radiance\Lang::line('rpos_chat_person_sales', number_format($sales['count']))); ?></span>
    </div>
    <?php endif; ?>
    <?php if ($person['id'] !== $me && \Radiance\Features::on('chat')) : /* Message: only while the admin has the chat on (#326) */ ?>
    <?php echo str_replace(' data-rpos-dialog', ' data-rpos-dialog-width="980" data-rpos-dialog', Table_list::dialog_link(
        rpos_url('chat') . '?open=d' . (int) $person['id'],
        \Radiance\Lang::line('rpos_chat_title'),
        '<span class="glyphicon glyphicon-comment" aria-hidden="true"></span>' . rpos_t('rpos_chat_person_message'),
        [],
        'button',
        'tw-btn tw-btn-primary tw-btn-sm rpos-person-message',
        'cards'
    )); ?>
    <?php endif; ?>
</div>
