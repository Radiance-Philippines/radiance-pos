<?php
/* The page before the oldest shown, in place of the "earlier" button (and a new button when there are more). $messages, $me, $thread, $more */
$previous = null;
if ($more) : ?>
    <button type="button" class="rpos-chat-earlier" hx-get="<?php echo rpos_e(rpos_url('chat/earlier/' . (int) $thread['thread_id']) . '?before=' . $messages[0]['message_id']); ?>" hx-target="this" hx-swap="outerHTML"><?php echo rpos_icon('arrow-up'); ?><?php echo rpos_t('rpos_chat_earlier'); ?></button>
<?php endif;
require __DIR__ . '/message_rows.php';
