<?php
/*
 * The conversations: a new direct message (choose a person), the person's branches' channels, then their direct
 * conversations, the latest first; each with its last message, its time and how many are unread.
 * $list (Chat_store::list), $people (id => name), $open_key (the one open, b<loc> / d<person>)
 */
require_once __DIR__ . '/../lib/Chat_view.php';
$rpos_branches = array_values(array_filter($list, static fn (array $c): bool => $c['kind'] === 'location'));
$rpos_direct = array_values(array_filter($list, static fn (array $c): bool => $c['kind'] === 'direct'));
$rpos_item = static function (array $c) use ($open_key): string {
    $avatar = $c['kind'] === 'location'
        ? '<span class="rpos-chat-avatar is-branch" aria-hidden="true"><span class="glyphicon glyphicon-home"></span></span>'
        : '<span class="rpos-chat-avatar" style="--rpos-hue: ' . Chat_view::hue($c['other_id']) . '" aria-hidden="true">' . rpos_e(Chat_view::initials($c['title'])) . '</span>';
    $preview = $c['last_body'] !== '' ? ($c['last_mine'] ? \Radiance\Lang::line('rpos_chat_you') . ': ' : '') . $c['last_body'] : '';
    // someone mentioned the person in a message not read yet (#69)
    $at = !empty($c['mentioned']) ? '<span class="rpos-chat-at-mark" title="' . rpos_t('rpos_chat_mentioned_mark') . '" aria-label="' . rpos_t('rpos_chat_mentioned_mark') . '">@</span>' : '';
    $unread = $c['unread'] > 0 ? '<span class="rpos-chat-unread" aria-label="' . rpos_e(\Radiance\Lang::line('rpos_chat_unread', (string) $c['unread'])) . '">' . ($c['unread'] > 99 ? '99+' : (int) $c['unread']) . '</span>' : '';

    return '<li><button type="button" class="rpos-chat-item' . ($c['key'] === $open_key ? ' is-open' : '') . ($c['unread'] > 0 ? ' has-unread' : '') . '"'
        . ' data-rpos-chat-open="' . rpos_e($c['key']) . '" hx-get="' . rpos_e(rpos_url('chat/open_thread/' . $c['key'])) . '" hx-target="#rpos-chat-thread" hx-swap="innerHTML">'
        . $avatar
        . '<span class="rpos-chat-item-text"><strong>' . rpos_e($c['title']) . '</strong>'
        . '<span class="rpos-chat-preview">' . rpos_e(mb_strimwidth(str_replace("\n", ' ', $preview), 0, 80, '…')) . '</span></span>'
        . '<span class="rpos-chat-item-side"><time>' . rpos_e(Chat_view::when($c['last_at'])) . '</time><span class="rpos-chat-item-marks">' . $at . $unread . '</span></span>'
        . '</button></li>';
};
?>
<div class="rpos-chat-new">
    <label for="rpos-chat-new"><?php echo rpos_t('rpos_chat_new'); ?></label>
    <select id="rpos-chat-new" class="tw-input" data-rpos-chat-new>
        <option value=""><?php echo rpos_t('rpos_chat_pick_person'); ?></option>
        <?php foreach ($people as $rpos_pid => $rpos_pname) : ?>
        <option value="<?php echo (int) $rpos_pid; ?>"><?php echo rpos_e($rpos_pname); ?></option>
        <?php endforeach; ?>
    </select>
</div>
<h3 class="rpos-chat-section"><?php echo rpos_t('rpos_chat_branches'); ?></h3>
<?php if ($rpos_branches === []) : ?>
<p class="rpos-chat-none"><?php echo rpos_t('rpos_chat_no_branches'); ?></p>
<?php else : ?>
<ul class="rpos-chat-items"><?php foreach ($rpos_branches as $rpos_c) { echo $rpos_item($rpos_c); } ?></ul>
<?php endif; ?>
<h3 class="rpos-chat-section"><?php echo rpos_t('rpos_chat_direct'); ?></h3>
<?php if ($rpos_direct === []) : ?>
<p class="rpos-chat-none"><?php echo rpos_t('rpos_chat_no_direct'); ?></p>
<?php else : ?>
<ul class="rpos-chat-items"><?php foreach ($rpos_direct as $rpos_c) { echo $rpos_item($rpos_c); } ?></ul>
<?php endif; ?>
<p class="rpos-chat-keep"><?php echo rpos_e(\Radiance\Lang::line('rpos_chat_keep', (string) Chat_store::retention_months(\Radiance\AppConfig::get('rpos_chat_retention_months', '')))); ?></p>
