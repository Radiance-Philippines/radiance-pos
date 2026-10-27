<?php
/*
 * The Chat dialog (the top bar's Chat button): the conversations beside the open one; on a phone the list first, a
 * conversation over it once chosen (.is-thread). public/js/rpos-chat.js runs it (live messages, Enter to send, the
 * list's numbers). $list, $people, $thread_html, $open_key
 */
?>
<div class="rpos-chat<?php echo $thread_html !== '' ? ' is-thread' : ''; ?>" data-rpos-chat data-list="<?php echo rpos_e(rpos_url('chat/list')); ?>" data-open-base="<?php echo rpos_e(rpos_url('chat/open_thread/')); ?>" data-me="<?php echo (int) ($_SESSION['rpos_person_id'] ?? 0); ?>" data-close="<?php echo rpos_t('rpos_chat_close_viewer'); ?>" data-download="<?php echo rpos_t('rpos_chat_download'); ?>" data-print="<?php echo rpos_t('rpos_chat_print'); ?>">
    <aside class="rpos-chat-side" id="rpos-chat-side" aria-label="<?php echo rpos_t('rpos_chat_title'); ?>">
        <?php require __DIR__ . '/list.php'; ?>
    </aside>
    <section class="rpos-chat-main" id="rpos-chat-thread">
        <?php if ($thread_html !== '') : ?>
        <?php echo $thread_html; ?>
        <?php else : ?>
        <div class="rpos-chat-pick">
            <svg viewBox="0 0 24 24" width="40" height="40" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg>
            <p><?php echo rpos_t('rpos_chat_pick_thread'); ?></p>
        </div>
        <?php endif; ?>
    </section>
</div>
