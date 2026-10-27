<?php
/*
 * Messages as rows (thread, messages, earlier): a day line where the day changes, then each message, the person's
 * own on the right. In a branch's channel the writer's name shows above a run of their messages (rpos-chat.js hides
 * it on the messages of the same run); its pictures, files and mentioned records (cards). $messages, $me, $thread,
 * $previous (the message before the first, or null), $can (the kinds this person may open)
 */
require_once __DIR__ . '/../lib/Chat_view.php';
require_once __DIR__ . '/../lib/Chat_files.php';
require_once __DIR__ . '/../lib/Chat_mentions.php';
$can ??= [];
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
        <?php
        $rpos_pics = array_values(array_filter($rpos_m['files'] ?? [], static fn (array $f): bool => $f['kind'] === 'image'));
        $rpos_docs = array_values(array_filter($rpos_m['files'] ?? [], static fn (array $f): bool => $f['kind'] !== 'image'));
        ?>
        <?php if ($rpos_pics !== []) : ?>
        <div class="rpos-chat-pics is-<?php echo min(count($rpos_pics), 3); ?>">
            <?php foreach ($rpos_pics as $rpos_f) : ?>
            <?php $rpos_url = rpos_url('chat/file/' . $rpos_f['file_id']); ?>
            <a class="rpos-chat-pic" href="<?php echo rpos_e($rpos_url); ?>" target="_blank" rel="noopener" data-rpos-chat-pic>
                <img src="<?php echo rpos_e($rpos_url . ($rpos_f['thumb'] ? '?thumb=1' : '')); ?>" alt="<?php echo rpos_e($rpos_f['name']); ?>" loading="lazy" decoding="async"<?php
                if ($rpos_f['width'] && $rpos_f['height']) {
                    $rpos_s = min(1, Chat_files::THUMB_EDGE / max($rpos_f['width'], $rpos_f['height']));
                    echo ' width="' . (int) round($rpos_f['width'] * $rpos_s) . '" height="' . (int) round($rpos_f['height'] * $rpos_s) . '"';
                } ?>>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php foreach ($rpos_docs as $rpos_f) : ?>
        <?php
        $rpos_ext = strtoupper(pathinfo($rpos_f['name'], PATHINFO_EXTENSION));
        // a click opens its preview in the chat (#125, rpos-chat.js); the arrow, a Ctrl-click or no script downloads it
        $rpos_preview = Chat_files::preview($rpos_f) !== null;
        ?>
        <a class="rpos-chat-doc" href="<?php echo rpos_e(rpos_url('chat/file/' . $rpos_f['file_id'])); ?>" target="_blank" rel="noopener" title="<?php echo rpos_t($rpos_preview ? 'rpos_chat_preview' : 'rpos_chat_download'); ?>"<?php if ($rpos_preview) : ?> data-rpos-chat-preview="<?php echo rpos_e(rpos_url('chat/preview/' . $rpos_f['file_id'])); ?>" data-name="<?php echo rpos_e($rpos_f['name']); ?>"<?php endif; ?>>
            <span class="rpos-chat-doc-icon is-<?php echo rpos_e(strtolower($rpos_ext)); ?>" aria-hidden="true"><?php echo rpos_e($rpos_ext); ?></span>
            <span class="rpos-chat-doc-text"><strong><?php echo rpos_e($rpos_f['name']); ?></strong><span><?php echo rpos_e(Chat_files::size_label($rpos_f['size'])); ?></span></span>
            <span class="rpos-chat-doc-get" data-rpos-chat-doc-download title="<?php echo rpos_t('rpos_chat_download'); ?>"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/></svg></span>
        </a>
        <?php endforeach; ?>
        <?php if ($rpos_m['body'] !== '') : ?>
        <div class="rpos-chat-bubble<?php echo isset(($rpos_m['people'] ?? [])[$me]) ? ' is-mentioned' : ''; ?>"><?php echo Chat_view::body($rpos_m['body'], $rpos_m['people'] ?? [], $me); ?></div>
        <?php endif; ?>
        <?php foreach ($rpos_m['mentions'] ?? [] as $rpos_x) : ?>
        <?php
        // a card opens (a new tab) only for the people who may open that kind; the record's page checks again
        $rpos_open = !empty($can[$rpos_x['kind']]);
        $rpos_tag = $rpos_open ? 'a' : 'span';
        $rpos_icon = ['item' => '#', 'sale' => 'POS', 'receiving' => 'RECV'][$rpos_x['kind']] ?? '#';
        ?>
        <<?php echo $rpos_tag; ?> class="rpos-chat-ref is-<?php echo rpos_e($rpos_x['kind']); ?>"<?php if ($rpos_open) : ?> href="<?php echo rpos_e(Chat_mentions::url($rpos_x['kind'], $rpos_x['ref_id'], $rpos_x['label'])); ?>" target="_blank" rel="noopener"<?php endif; ?>>
            <span class="rpos-chat-ref-icon" aria-hidden="true"><?php echo $rpos_icon; ?></span>
            <span class="rpos-chat-ref-text"><strong><?php echo rpos_e($rpos_x['label']); ?></strong><?php if ($rpos_x['sub'] !== '') : ?><span><?php echo rpos_e($rpos_x['sub']); ?></span><?php endif; ?></span>
            <?php if ($rpos_open) : ?><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg><?php endif; ?>
        </<?php echo $rpos_tag; ?>>
        <?php endforeach; ?>
        <time class="rpos-chat-time" datetime="<?php echo rpos_e(str_replace(' ', 'T', $rpos_m['created_at'])); ?>"><?php echo rpos_e(Chat_view::time($rpos_m['created_at'])); ?></time>
    </div>
    <?php
    $rpos_day = $rpos_d;
    $rpos_by = $rpos_m['person_id'];
endforeach;
