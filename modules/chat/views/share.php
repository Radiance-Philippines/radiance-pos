<?php
/*
 * Share in chat (#62): the record's card as the conversation will show it, the conversations it can go to (the
 * person's branches, their direct conversations, then everyone else), and a note. The dialog's Send posts it
 * (chat/share_send); only the people of that conversation see it, and each opens it only with their own permission.
 * $ref (item:12 / sale:5 / receiving:3), $card (Chat_mentions::resolve), $list (Chat_store::list), $people (id => name)
 */
require_once __DIR__ . '/../lib/Chat_view.php';
$rpos_branches = array_values(array_filter($list, static fn (array $c): bool => $c['kind'] === 'location'));
$rpos_direct = array_values(array_filter($list, static fn (array $c): bool => $c['kind'] === 'direct'));
$rpos_known = array_flip(array_column($rpos_direct, 'other_id'));
$rpos_others = array_filter($people, static fn (string $name, int $id): bool => !isset($rpos_known[$id]), ARRAY_FILTER_USE_BOTH);
$rpos_icon = ['item' => '#', 'sale' => 'POS', 'receiving' => 'RECV'][$card['kind']] ?? '#';
$rpos_choice = static function (string $key, string $title, string $avatar, string $sub = ''): string {
    return '<label class="rpos-share-choice" data-rpos-share-name="' . rpos_e(mb_strtolower($title)) . '">'
        . $avatar
        . '<span class="rpos-share-choice-text"><strong>' . rpos_e($title) . '</strong>' . ($sub !== '' ? '<span>' . rpos_e($sub) . '</span>' : '') . '</span>'
        . '<input type="radio" name="to" value="' . rpos_e($key) . '" required>'
        . '</label>';
};
$rpos_person = static fn (int $id, string $name): string => '<span class="rpos-chat-avatar" style="--rpos-hue: ' . Chat_view::hue($id) . '" aria-hidden="true">' . rpos_e(Chat_view::initials($name)) . '</span>';
$rpos_branch = '<span class="rpos-chat-avatar is-branch" aria-hidden="true"><span class="glyphicon glyphicon-home"></span></span>';
?>
<form class="rpos-share" data-rpos-dialog-form data-rpos-share hx-post="<?php echo rpos_e(rpos_url('chat/share_send')); ?>" hx-swap="none" autocomplete="off">
    <input type="hidden" name="ref" value="<?php echo rpos_e($ref); ?>">
    <p class="rpos-share-lead"><?php echo rpos_t('rpos_chat_share_lead'); ?></p>
    <div class="rpos-chat-ref is-<?php echo rpos_e($card['kind']); ?> rpos-share-card">
        <span class="rpos-chat-ref-icon" aria-hidden="true"><?php echo $rpos_icon; ?></span>
        <span class="rpos-chat-ref-text"><strong><?php echo rpos_e($card['label']); ?></strong><?php if ($card['sub'] !== '') : ?><span><?php echo rpos_e($card['sub']); ?></span><?php endif; ?></span>
    </div>

    <div class="tw-form-group rpos-share-find">
        <label for="rpos-share-find"><?php echo rpos_t('rpos_chat_share_to'); ?></label>
        <input type="search" id="rpos-share-find" class="tw-input" placeholder="<?php echo rpos_t('rpos_chat_share_find'); ?>" data-rpos-share-find>
    </div>
    <div class="rpos-share-choices" role="radiogroup" aria-label="<?php echo rpos_t('rpos_chat_share_to'); ?>">
        <?php if ($rpos_branches !== []) : ?>
        <h3 class="rpos-chat-section"><?php echo rpos_t('rpos_chat_branches'); ?></h3>
        <?php foreach ($rpos_branches as $rpos_c) { echo $rpos_choice($rpos_c['key'], $rpos_c['title'], $rpos_branch); } ?>
        <?php endif; ?>
        <?php if ($rpos_direct !== []) : ?>
        <h3 class="rpos-chat-section"><?php echo rpos_t('rpos_chat_direct'); ?></h3>
        <?php foreach ($rpos_direct as $rpos_c) { echo $rpos_choice($rpos_c['key'], $rpos_c['title'], $rpos_person($rpos_c['other_id'], $rpos_c['title'])); } ?>
        <?php endif; ?>
        <?php if ($rpos_others !== []) : ?>
        <h3 class="rpos-chat-section"><?php echo rpos_t('rpos_chat_share_people'); ?></h3>
        <?php foreach ($rpos_others as $rpos_id => $rpos_name) { echo $rpos_choice('d' . (int) $rpos_id, $rpos_name, $rpos_person((int) $rpos_id, $rpos_name)); } ?>
        <?php endif; ?>
        <?php if ($rpos_branches === [] && $rpos_direct === [] && $rpos_others === []) : ?>
        <p class="rpos-chat-none"><?php echo rpos_t('rpos_chat_share_nobody'); ?></p>
        <?php else : ?>
        <p class="rpos-chat-none" data-rpos-share-none hidden><?php echo rpos_t('rpos_chat_share_none'); ?></p>
        <?php endif; ?>
    </div>

    <div class="tw-form-group rpos-share-note">
        <label for="rpos-share-note"><?php echo rpos_t('rpos_chat_share_note'); ?></label>
        <textarea id="rpos-share-note" name="body" class="tw-input" rows="2" maxlength="<?php echo (int) Chat_store::MAX_LENGTH; ?>" placeholder="<?php echo rpos_t('rpos_chat_share_note_hint'); ?>"></textarea>
    </div>
</form>
