<?php
/*
 * One conversation: its head (on a phone, the way back to the list), the messages (the latest 30, the earlier ones on
 * request), and the box to write in (Enter sends, Shift+Enter starts a new line). rpos-chat.js adds live messages
 * at the end and keeps the view at the bottom while the person is there.
 * $thread, $title, $count, $messages, $more, $me, $key
 */
require_once __DIR__ . '/../lib/Chat_view.php';
$rpos_id = (int) $thread['thread_id'];
$rpos_last = $messages !== [] ? end($messages)['message_id'] : 0;
$previous = null;
?>
<div class="rpos-chat-head">
    <button type="button" class="rpos-chat-back" data-rpos-chat-back aria-label="<?php echo rpos_t('rpos_chat_back'); ?>">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
    </button>
    <?php if ($thread['kind'] === 'location') : ?>
    <span class="rpos-chat-avatar is-branch" aria-hidden="true"><span class="glyphicon glyphicon-home"></span></span>
    <?php else : ?>
    <?php $rpos_other = (int) $thread['person_low'] === $me ? (int) $thread['person_high'] : (int) $thread['person_low']; ?>
    <span class="rpos-chat-avatar" style="--rpos-hue: <?php echo Chat_view::hue($rpos_other); ?>" aria-hidden="true"><?php echo rpos_e(Chat_view::initials($title)); ?></span>
    <?php endif; ?>
    <div class="rpos-chat-head-text">
        <strong><?php echo rpos_e($title); ?></strong>
        <span><?php echo $thread['kind'] === 'location' ? rpos_e(\Radiance\Lang::line('rpos_chat_people_count', (string) $count)) : rpos_t('rpos_chat_direct_label'); ?></span>
    </div>
</div>
<div class="rpos-chat-messages" id="rpos-chat-messages" data-thread="<?php echo $rpos_id; ?>" data-key="<?php echo rpos_e($key); ?>" data-last="<?php echo (int) $rpos_last; ?>"
     data-messages="<?php echo rpos_e(rpos_url('chat/messages/' . $rpos_id)); ?>" data-read="<?php echo rpos_e(rpos_url('chat/read_thread/' . $rpos_id)); ?>" role="log" aria-live="polite">
    <?php if ($more) : ?>
    <button type="button" class="rpos-chat-earlier" hx-get="<?php echo rpos_e(rpos_url('chat/earlier/' . $rpos_id) . '?before=' . $messages[0]['message_id']); ?>" hx-target="this" hx-swap="outerHTML"><?php echo rpos_t('rpos_chat_earlier'); ?></button>
    <?php endif; ?>
    <?php if ($messages === []) : ?>
    <p class="rpos-chat-empty" data-rpos-chat-empty><?php echo rpos_t('rpos_chat_empty_thread'); ?></p>
    <?php endif; ?>
    <?php require __DIR__ . '/message_rows.php'; ?>
</div>
<form class="rpos-chat-compose" action="<?php echo rpos_e(rpos_url('chat/send/' . $rpos_id)); ?>" method="post" data-rpos-chat-compose>
    <input type="hidden" name="after" value="<?php echo (int) $rpos_last; ?>" data-rpos-chat-after>
    <textarea name="body" rows="1" maxlength="<?php echo Chat_store::MAX_LENGTH; ?>" placeholder="<?php echo rpos_t('rpos_chat_placeholder'); ?>" aria-label="<?php echo rpos_t('rpos_chat_placeholder'); ?>" autocomplete="off" data-rpos-chat-body></textarea>
    <button type="submit" class="btn btn-primary rpos-chat-send" aria-label="<?php echo rpos_t('rpos_chat_send'); ?>" title="<?php echo rpos_t('rpos_chat_send'); ?>">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.54 21.69a.5.5 0 0 0 .93-.02l6.5-19a.5.5 0 0 0-.64-.64l-19 6.5a.5.5 0 0 0-.02.93l7.93 3.18a2 2 0 0 1 1.11 1.11z"/><path d="m21.85 2.15-10.94 10.94"/></svg>
    </button>
</form>
