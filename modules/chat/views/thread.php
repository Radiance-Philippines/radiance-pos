<?php
/*
 * One conversation: its head (on a phone, the way back to the list), the messages (the latest 30, the earlier ones on
 * request), and the box to write in (Enter sends, Shift+Enter starts a new line). rpos-chat.js adds live messages
 * at the end and keeps the view at the bottom while the person is there.
 * $thread, $title, $count, $messages, $more, $me, $key, $mentionable (who "@" finds here: id => name, #69),
 * $members (the conversation's people), $presence (Chat_presence::visible, #105): the other person's green dot and
 * "Active 5 min ago" in a direct conversation's head (else "Direct message"), "6 people · 3 online" in a branch's, the
 * dot and words in the "@" list; public/js/rpos-presence.js keeps them current
 */
$presence ??= [];
$members ??= [];
require_once __DIR__ . '/../lib/Chat_view.php';
require_once __DIR__ . '/../lib/Chat_files.php';
require_once __DIR__ . '/../lib/Chat_mentions.php';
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
    <?php echo Chat_view::avatar($rpos_other, $title, $presence[$rpos_other] ?? null); ?>
    <?php endif; ?>
    <div class="rpos-chat-head-text">
        <strong><?php echo rpos_e($title); ?></strong>
        <?php if ($thread['kind'] === 'location') : ?>
        <?php
        // "6 people · 3 online": the branch's people who are online now (the person themself too)
        $rpos_total = \Radiance\Lang::line('rpos_chat_people_count', (string) $count);
        $rpos_online = Chat_presence::online_count($members, $presence);
        ?>
        <span data-rpos-presence-count data-members="<?php echo rpos_e(implode(',', array_map('intval', $members))); ?>" data-total="<?php echo rpos_e($rpos_total); ?>" data-online="<?php echo rpos_e(\Radiance\Lang::line('rpos_chat_online_count')); ?>"><?php echo rpos_e($rpos_total . ($rpos_online > 0 ? ' · ' . \Radiance\Lang::line('rpos_chat_online_count', (string) $rpos_online) : '')); ?></span>
        <?php else : ?>
        <?php echo Chat_view::presence_text($rpos_other, $presence[$rpos_other] ?? null, '', 'span', \Radiance\Lang::line('rpos_chat_direct_label')); ?>
        <?php endif; ?>
    </div>
</div>
<div class="rpos-chat-messages" id="rpos-chat-messages" data-thread="<?php echo $rpos_id; ?>" data-key="<?php echo rpos_e($key); ?>" data-last="<?php echo (int) $rpos_last; ?>"
     data-messages="<?php echo rpos_e(rpos_url('chat/messages/' . $rpos_id)); ?>" data-read="<?php echo rpos_e(rpos_url('chat/read_thread/' . $rpos_id)); ?>" role="log" aria-live="polite">
    <?php if ($more) : ?>
    <button type="button" class="rpos-chat-earlier" hx-get="<?php echo rpos_e(rpos_url('chat/earlier/' . $rpos_id) . '?before=' . $messages[0]['message_id']); ?>" hx-target="this" hx-swap="outerHTML"><?php echo rpos_icon('arrow-up'); ?><?php echo rpos_t('rpos_chat_earlier'); ?></button>
    <?php endif; ?>
    <?php if ($messages === []) : ?>
    <p class="rpos-chat-empty" data-rpos-chat-empty><?php echo rpos_t('rpos_chat_empty_thread'); ?></p>
    <?php endif; ?>
    <?php require __DIR__ . '/message_rows.php'; ?>
</div>
<form class="rpos-chat-compose" action="<?php echo rpos_e(rpos_url('chat/send/' . $rpos_id)); ?>" method="post" enctype="multipart/form-data" data-rpos-chat-compose
      data-ext="<?php echo rpos_e(implode(',', array_keys(Chat_files::TYPES))); ?>" data-max-bytes="<?php echo Chat_files::MAX_BYTES; ?>" data-max-files="<?php echo Chat_files::MAX_FILES; ?>"
      data-msg-type="<?php echo rpos_t('rpos_chat_file_type'); ?>" data-msg-size="<?php echo rpos_e(\Radiance\Lang::line('rpos_chat_file_too_big', '10 MB')); ?>"
      data-msg-count="<?php echo rpos_e(\Radiance\Lang::line('rpos_chat_file_count', (string) Chat_files::MAX_FILES)); ?>" data-msg-remove="<?php echo rpos_t('rpos_chat_remove_file'); ?>"
      data-mention-url="<?php echo rpos_e(rpos_url('chat/mention')); ?>" data-msg-mentions="<?php echo rpos_e(\Radiance\Lang::line('rpos_chat_mention_count', (string) Chat_mentions::MAX)); ?>"
      data-people="<?php echo rpos_e(json_encode(array_merge(
          // a branch's channel: "@everyone" first (also found as "@lahat"), then each person
          $thread['kind'] === 'location' && !empty($mentionable) ? [['id' => Chat_store::EVERYONE, 'name' => Chat_store::EVERYONE_NAME, 'alias' => 'lahat', 'sub' => \Radiance\Lang::line('rpos_chat_everyone_sub', (string) count($mentionable))]] : [],
          // each with their online / active words (#105): "on" for the green dot, "seen" under the name
          array_map(static fn (int $id, string $name): array => ['id' => $id, 'name' => $name] + (isset($presence[$id]) ? ['on' => $presence[$id]['state'] === Chat_presence::ON, 'seen' => $presence[$id]['text']] : []), array_keys($mentionable ?? []), array_values($mentionable ?? []))
      ), JSON_UNESCAPED_UNICODE)); ?>"
      data-people-group="<?php echo rpos_t('rpos_chat_people_group'); ?>" data-people-none="<?php echo rpos_t('rpos_chat_at_none'); ?>">
    <div class="rpos-chat-mention" data-rpos-chat-mention role="listbox" hidden data-none="<?php echo rpos_t('rpos_chat_mention_none'); ?>" data-hint="<?php echo rpos_t(array_filter($can) ? 'rpos_chat_mention_hint' : 'rpos_chat_mention_nothing'); ?>"></div>
    <div class="rpos-chat-progress" data-rpos-chat-progress hidden><span></span></div>
    <div class="rpos-chat-tray" data-rpos-chat-tray hidden></div>
    <div class="rpos-chat-compose-row">
    <input type="hidden" name="after" value="<?php echo (int) $rpos_last; ?>" data-rpos-chat-after>
    <label class="rpos-chat-attach" title="<?php echo rpos_t('rpos_chat_attach'); ?>">
        <input type="file" multiple accept="<?php echo rpos_e(Chat_files::accept_attribute()); ?>,image/jpeg,image/png,image/webp" data-rpos-chat-pick>
        <span class="tw-sr-only"><?php echo rpos_t('rpos_chat_attach'); ?></span>
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
    </label>
    <?php if (($mentionable ?? []) !== []) : ?>
    <button type="button" class="rpos-chat-hash rpos-chat-at-btn" data-rpos-chat-at title="<?php echo rpos_t('rpos_chat_at'); ?>" aria-label="<?php echo rpos_t('rpos_chat_at'); ?>">@</button>
    <?php endif; ?>
    <?php if (array_filter($can)) : ?>
    <button type="button" class="rpos-chat-hash" data-rpos-chat-hash title="<?php echo rpos_t('rpos_chat_mention'); ?>" aria-label="<?php echo rpos_t('rpos_chat_mention'); ?>">#</button>
    <?php endif; ?>
    <textarea name="body" rows="1" maxlength="<?php echo Chat_store::MAX_LENGTH; ?>" placeholder="<?php echo rpos_t('rpos_chat_placeholder'); ?>" aria-label="<?php echo rpos_t('rpos_chat_placeholder'); ?>" autocomplete="off" data-rpos-chat-body></textarea>
    <button type="submit" class="btn btn-primary rpos-chat-send" aria-label="<?php echo rpos_t('rpos_chat_send'); ?>" title="<?php echo rpos_t('rpos_chat_send'); ?>">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.54 21.69a.5.5 0 0 0 .93-.02l6.5-19a.5.5 0 0 0-.64-.64l-19 6.5a.5.5 0 0 0-.02.93l7.93 3.18a2 2 0 0 1 1.11 1.11z"/><path d="m21.85 2.15-10.94 10.94"/></svg>
    </button>
    </div>
</form>
