<?php
/*
 * The conversations: a new direct message (choose a person: a list with each one's circle, their green dot when they
 * are online and "Active 5 min ago", found by typing a name), the person's branches' channels, then their direct
 * conversations, the latest first; each with its last message, its time and how many are unread.
 * $list (Chat_store::list), $people (id => name), $open_key (the one open, b<loc> / d<person>),
 * $presence (Chat_presence::visible: who is online, #105; public/js/rpos-presence.js keeps it current)
 */
require_once __DIR__ . '/../lib/Chat_view.php';
$presence ??= [];
$rpos_branches = array_values(array_filter($list, static fn (array $c): bool => $c['kind'] === 'location'));
$rpos_direct = array_values(array_filter($list, static fn (array $c): bool => $c['kind'] === 'direct'));
$rpos_item = static function (array $c) use ($open_key, $presence): string {
    $avatar = $c['kind'] === 'location'
        ? '<span class="rpos-chat-avatar is-branch" aria-hidden="true"><span class="glyphicon glyphicon-home"></span></span>'
        : Chat_view::avatar($c['other_id'], $c['title'], $presence[$c['other_id']] ?? null);
    $preview = $c['last_body'] !== '' ? ($c['last_mine'] ? \Radiance\Lang::line('rpos_chat_you') . ': ' : '') . $c['last_body'] : '';
    // someone mentioned the person in a message not read yet (#69)
    $at = !empty($c['mentioned']) ? '<span class="rpos-chat-at-mark" title="' . rpos_t('rpos_chat_mentioned_mark') . '" aria-label="' . rpos_t('rpos_chat_mentioned_mark') . '">@</span>' : '';
    $unread = $c['unread'] > 0 ? '<span class="rpos-chat-unread" aria-label="' . rpos_e(\Radiance\Lang::line('rpos_chat_unread', (string) $c['unread'])) . '">' . ($c['unread'] > 99 ? '99+' : (int) $c['unread']) . '</span>' : '';
    // the other person's online / active words, for a screen reader (the dot is on the circle)
    $seen = $c['kind'] === 'direct' ? Chat_view::presence_text($c['other_id'], $presence[$c['other_id']] ?? null, 'tw-sr-only') : '';

    return '<li><button type="button" class="rpos-chat-item' . ($c['key'] === $open_key ? ' is-open' : '') . ($c['unread'] > 0 ? ' has-unread' : '') . '"'
        . ' data-rpos-chat-open="' . rpos_e($c['key']) . '" hx-get="' . rpos_e(rpos_url('chat/open_thread/' . $c['key'])) . '" hx-target="#rpos-chat-thread" hx-swap="innerHTML">'
        . $avatar
        . '<span class="rpos-chat-item-text"><strong>' . rpos_e($c['title']) . '</strong>' . $seen
        . '<span class="rpos-chat-preview">' . rpos_e(mb_strimwidth(str_replace("\n", ' ', $preview), 0, 80, '…')) . '</span></span>'
        . '<span class="rpos-chat-item-side"><time>' . rpos_e(Chat_view::when($c['last_at'])) . '</time><span class="rpos-chat-item-marks">' . $at . $unread . '</span></span>'
        . '</button></li>';
};
?>
<div class="rpos-chat-new" data-rpos-chat-people>
    <label for="rpos-chat-new"><?php echo rpos_t('rpos_chat_new'); ?></label>
    <input type="search" id="rpos-chat-new" class="tw-input" placeholder="<?php echo rpos_t('rpos_chat_pick_person'); ?>" autocomplete="off" spellcheck="false" enterkeyhint="go"
           role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="rpos-chat-people" data-rpos-chat-new>
    <ul class="rpos-chat-people" id="rpos-chat-people" role="listbox" aria-label="<?php echo rpos_t('rpos_chat_new'); ?>" hidden>
        <?php foreach ($people as $rpos_pid => $rpos_pname) : ?>
        <li class="rpos-chat-person" id="rpos-chat-person-<?php echo (int) $rpos_pid; ?>" role="option" aria-selected="false" data-rpos-chat-person="<?php echo (int) $rpos_pid; ?>" data-name="<?php echo rpos_e(mb_strtolower($rpos_pname)); ?>">
            <?php echo Chat_view::avatar((int) $rpos_pid, $rpos_pname, $presence[$rpos_pid] ?? null); ?>
            <span class="rpos-chat-person-text"><strong><?php echo rpos_e($rpos_pname); ?></strong><?php echo Chat_view::presence_text((int) $rpos_pid, $presence[$rpos_pid] ?? null, '', 'small'); ?></span>
        </li>
        <?php endforeach; ?>
        <li class="rpos-chat-people-none" role="presentation" data-rpos-chat-people-none<?php echo $people !== [] ? ' hidden' : ''; ?>><?php echo rpos_t('rpos_chat_share_none'); ?></li>
    </ul>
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
