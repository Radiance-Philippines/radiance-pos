<?php
/*
 * Messages as rows (thread, messages, earlier): a day line where the day changes, then each message, the person's
 * own on the right. In a branch's channel the writer's name shows above a run of their messages (rpos-chat.js hides
 * it on the messages of the same run). $messages, $me, $thread, $previous (the message before the first, or null)
 */
require_once __DIR__ . '/../lib/Chat_view.php';
$rpos_day = $previous !== null ? Chat_view::day($previous['created_at']) : '';
$rpos_by = $previous !== null ? (int) $previous['person_id'] : 0;
foreach ($messages as $rpos_m) :
    $rpos_mine = $rpos_m['person_id'] === $me;
    $rpos_d = Chat_view::day($rpos_m['created_at']);
    if ($rpos_d !== $rpos_day) :
        $rpos_by = 0; ?>
    <div class="rpos-chat-day" data-day="<?php echo rpos_e($rpos_d); ?>"><span><?php echo rpos_e(Chat_view::day_label($rpos_m['created_at'])); ?></span></div>
    <?php endif; ?>
    <div class="rpos-chat-msg <?php echo $rpos_mine ? 'is-mine' : 'is-theirs'; ?><?php echo $rpos_by === $rpos_m['person_id'] ? ' is-cont' : ''; ?>" data-id="<?php echo (int) $rpos_m['message_id']; ?>" data-by="<?php echo (int) $rpos_m['person_id']; ?>" data-day="<?php echo rpos_e($rpos_d); ?>">
        <?php if (!$rpos_mine && $thread['kind'] === 'location') : ?>
        <span class="rpos-chat-name"><?php echo rpos_e($rpos_m['name']); ?></span>
        <?php endif; ?>
        <div class="rpos-chat-bubble"><?php echo Chat_view::body($rpos_m['body']); ?></div>
        <time class="rpos-chat-time" datetime="<?php echo rpos_e(str_replace(' ', 'T', $rpos_m['created_at'])); ?>"><?php echo rpos_e(Chat_view::time($rpos_m['created_at'])); ?></time>
    </div>
    <?php
    $rpos_day = $rpos_d;
    $rpos_by = $rpos_m['person_id'];
endforeach;
