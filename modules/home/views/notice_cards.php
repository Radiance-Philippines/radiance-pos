<?php
/*
 * One page of the notice board's cards (Home::notice draws the first page, Home::notice_list the search, the
 * category filter and "Show more"), newest first.
 * Titles and messages print as safe HTML (Notice_html: C-112), line breaks kept.
 * A receiving notice not yet acknowledged has an Acknowledge button (notices/acknowledged: the receiving comes from
 * the notice's own title on the server). "Show more" replaces itself with the next page and its own button.
 * Inventory, SRP and receiving notices are cards with the item as it is now (notice_entries.php, #61); every card
 * names who made it, the notice's author (#68). A notice that says where to go has a button in its footer that opens
 * that place, or the reason this person may not open it (rpos_go: Notice_links::buttons, #207).
 * $notices, $notice_total, $notice_offset, $notice_shown, $notice_items, $notice_can
 */
require_once dirname(__DIR__, 2) . '/chat/lib/Chat_view.php';
$rpos_badges = [
    'EMPLOYEE' => 'badge-primary',
    'MEMO' => 'badge-warning',
    'SYSTEM' => 'badge-dark',
    'UPDATE' => 'badge-success',
    'WARNING' => 'badge-danger',
];
?>
<?php if ($notices === [] && $notice_offset === 0) : ?>
    <div class="tw-alert tw-text-center"><?= rpos_t('notices_no_notices_to_display') ?></div>
<?php else : ?>
    <?php foreach ($notices as $rpos_notice) : ?>
        <?php
        $rpos_date = DateTime::createFromFormat('Y-m-d H:i:s', (string) $rpos_notice['created_at']);
        $rpos_when = $rpos_date ? $rpos_date->format('F j, Y, g:i A') : \Radiance\Lang::line('radiance_notice_invalid_date');
        $rpos_category = strtoupper((string) $rpos_notice['category']);
        $rpos_category_key = 'radiance_notice_category_' . strtolower($rpos_category);
        $rpos_category_label = \Radiance\Lang::line($rpos_category_key);
        $rpos_id = (int) $rpos_notice['notice_id'];
        ?>
    <div id="<?= $rpos_id ?>" class="tw-card notice-item" data-title="<?= rpos_e(strtolower(strip_tags((string) $rpos_notice['title']))) ?>" data-category="<?= rpos_e(strtolower($rpos_category)) ?>">
        <div class="tw-card-header" style="display: flex; justify-content: space-between; align-items: center;">
            <h2 class="tw-card-title" style="flex-grow: 1;">
                <?php if (($rpos_recv = $rpos_notice['rpos_receiving'] ?? null) !== null) : ?>
                <?php /* the stored link may point at an address that is gone: this shop's own receipt (#61) */ ?>
                <b><?php if (!empty($notice_can['receivings'])) : ?><a href="<?= rpos_e(rpos_url('receivings/receipt/' . $rpos_recv['receiving_id'])) ?>" target="_blank" rel="noopener noreferrer" data-receiving-id="<?= (int) $rpos_recv['receiving_id'] ?>"><?= rpos_e($rpos_recv['text']) ?></a><?php else : ?><?= rpos_e($rpos_recv['text']) ?><?php endif; ?></b>
                <?php else : ?>
                <b><?= Notice_html::html((string) $rpos_notice['title']) ?></b>
                <?php endif; ?>
            </h2>
            <?php if (!empty($rpos_notice['acknowledgeable']) && empty($rpos_notice['isAcknowledged'])) : ?>
                <button type="button"
                    class="tw-btn tw-btn-primary tw-btn-sm acknowledge-btn"
                    data-id="<?= $rpos_id ?>"
                    data-receiving-id="<?= Notice_store::receiving_id((string) $rpos_notice['title']) ?: '' ?>"
                    style="margin-left: auto;"
                    hx-post="<?= rpos_e(rpos_url('notices/acknowledged/' . $rpos_id)) ?>"
                    hx-confirm="<?= rpos_t('radiance_notice_acknowledge_confirm') ?>"
                    hx-swap="none"
                    hx-sync="this:drop"
                >
                    <?= rpos_t('radiance_notice_acknowledge') ?>
                </button>
            <?php endif; ?>
        </div>
        <div class="tw-card-body">
            <?php if (($rpos_parsed = $rpos_notice['rpos_entries'] ?? null) !== null) : ?>
                <?php require __DIR__ . '/notice_entries.php'; ?>
            <?php else : ?>
            <p><?= nl2br(Notice_html::html((string) $rpos_notice['message'])) ?></p>
            <?php endif; ?>
        </div>
        <div class="tw-card-footer rpos-nc-foot" style="display: flex; justify-content: space-between; align-items: center;">
            <small class="tw-text-theme-muted rpos-nc-footer" style="flex-grow: 1;">
                <?php $rpos_by = trim((string) ($rpos_notice['author_first'] ?? '') . ' ' . (string) ($rpos_notice['author_last'] ?? '')); ?>
                <?php if ($rpos_by !== '') : /* who made it (#68): the chat's avatar for the same person */ ?>
                <span class="rpos-nc-actor" data-rpos-person="<?= (int) $rpos_notice['author_id'] ?>" title="<?= rpos_t('rpos_home_notice_by', $rpos_by) ?>"><span class="rpos-nc-avatar" style="--rpos-hue: <?= Chat_view::hue((int) $rpos_notice['author_id']) ?>" aria-hidden="true"><?= rpos_e(Chat_view::initials($rpos_by)) ?></span><span class="rpos-nc-actor-name"><?= rpos_e($rpos_by) ?></span></span>
                <?php endif; ?>
                <span><?= rpos_e($rpos_when) ?></span>
            </small>
            <?php if (($rpos_go = $rpos_notice['rpos_go'] ?? null) !== null) : ?>
                <?php if ($rpos_go['url'] !== null) : /* the place the notice is about, straight there (#207) */ ?>
                <a class="tw-btn tw-btn-primary tw-btn-sm rpos-nc-go" href="<?= rpos_e($rpos_go['url']) ?>" data-rpos-notice-go="<?= rpos_e($rpos_go['route']) ?>"><?= rpos_icon($rpos_go['icon']) ?><span><?= rpos_e($rpos_go['label']) ?></span></a>
                <?php else : /* never a button that goes nowhere: why this person may not open it */ ?>
                <span class="rpos-nc-go is-denied" role="note" data-rpos-notice-go="<?= rpos_e($rpos_go['route']) ?>"><?= rpos_icon('lock') ?><span><?= rpos_e((string) $rpos_go['denied']) ?></span></span>
                <?php endif; ?>
            <?php endif; ?>
            <span class="tw-badge <?= $rpos_badges[$rpos_category] ?? 'badge-secondary' ?>">
                <?= rpos_e($rpos_category_label !== $rpos_category_key ? $rpos_category_label : (string) $rpos_notice['category']) ?>
            </span>
        </div>
    </div>
    <?php endforeach; ?>
<?php endif; ?>
<?php if ($notice_shown < $notice_total) : ?>
<div class="tw-text-center radiance-notice-more-wrap">
    <button type="button" class="tw-btn tw-btn-default radiance-notice-more"
        hx-get="<?= rpos_e(rpos_url('home/notice_list')) ?>" hx-vals="<?= rpos_e(json_encode(['offset' => (string) $notice_shown])) ?>"
        hx-include="#notice_search, #category_filter" hx-target="closest .radiance-notice-more-wrap" hx-swap="outerHTML"
        hx-sync="#notice_list:replace" hx-disabled-elt="this"><?= rpos_t('rpos_home_notice_show_more', number_format($notice_total - $notice_shown)) ?></button>
</div>
<?php endif; ?>
