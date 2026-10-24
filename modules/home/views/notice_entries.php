<?php
/*
 * An inventory, SRP or receiving notice as cards (#61): one card per line, the item as the chat shows it (name,
 * number, price, stock now; the card opens the item for people with Items) and what changed: before, the change,
 * after, where. Comments
 * are shown only when one was typed. A receiving with many lines shows the first five, the rest behind "Show all".
 * $rpos_parsed (Notice_entries::parse), $notice_items (Notice_entries::items), $notice_can
 */
require_once dirname(__DIR__, 2) . '/chat/lib/Chat_mentions.php';
$rpos_rows = $rpos_parsed['entries'];
$rpos_first = array_slice($rpos_rows, 0, 5);
$rpos_rest = array_slice($rpos_rows, 5);
$rpos_delta = static function (string $change): array {
    if (preg_match('/^-?\d+(\.\d+)?$/', $change) !== 1) {
        return [$change, 'is-same'];
    }
    $n = (float) $change;

    return $n > 0 ? ['+' . $change, 'is-up'] : ($n < 0 ? ['−' . ltrim($change, '-'), 'is-down'] : ['0', 'is-same']);
};
$rpos_price = static fn (string $text): float => (float) preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $text));
$rpos_row = static function (array $e) use ($notice_items, $notice_can, $rpos_delta, $rpos_price): void {
    $item = $notice_items[$e['item_id']] ?? null;
    $name = $item['name'] ?? $e['name'];
    $open = $item !== null && !empty($notice_can['items']);
    if ($item !== null) {
        $sub = \Radiance\Money::format($item['unit_price']) . ' · ' . \Radiance\Lang::line('rpos_home_notice_stock', \Radiance\Money::format_quantity($item['stock']));
        $sub = $item['item_number'] !== '' ? $item['item_number'] . ' · ' . $sub : $sub;
    } else {
        $sub = \Radiance\Lang::line('rpos_home_notice_item_gone');
    }
    $tag = $open ? 'a' : 'span';
    ?>
    <<?= $tag ?> class="rpos-nc-row is-<?= rpos_e($e['kind']) ?>"<?php if ($open) : ?> href="<?= rpos_e(Chat_mentions::url('item', $e['item_id'], $name)) ?>" target="_blank" rel="noopener"<?php endif; ?>>
        <span class="rpos-chat-ref-icon rpos-nc-icon" aria-hidden="true">#</span>
        <span class="rpos-nc-body">
        <strong class="rpos-nc-name"><?= rpos_e($name) ?></strong>
        <span class="rpos-nc-sub"><?= rpos_e($sub) ?></span>
        <span class="rpos-nc-change">
            <?php /* every chip the same: a small label over the value (owner, 2026-10-25: "the badges or cards are not same height???") */ ?>
            <?php if ($e['kind'] === 'stock') : ?>
                <?php [$d, $dir] = $rpos_delta($e['change']); ?>
                <span class="rpos-nc-chip"><small><?= rpos_t('rpos_home_notice_before') ?></small><b><?= rpos_e($e['before']) ?></b></span>
                <span class="rpos-nc-chip rpos-nc-delta <?= $dir ?>"><small><?= rpos_t('rpos_home_notice_change') ?></small><b><?= rpos_e($d) ?></b></span>
                <span class="rpos-nc-arrow" aria-hidden="true">→</span>
                <span class="rpos-nc-chip is-after"><small><?= rpos_t('rpos_home_notice_after') ?></small><b><?= rpos_e($e['after']) ?></b></span>
            <?php endif; ?>
            <?php if (isset($e['from'], $e['to'])) : ?>
                <?php $up = $rpos_price($e['to']) >= $rpos_price($e['from']); ?>
                <span class="rpos-nc-chip rpos-nc-srp <?= $up ? 'is-up' : 'is-down' ?>"><small>SRP</small><b><span class="rpos-nc-was"><?= rpos_e($e['from']) ?></span> <span class="rpos-nc-arrow" aria-hidden="true">→</span> <?= rpos_e($e['to']) ?></b></span>
            <?php endif; ?>
            <?php if (isset($e['received'])) : ?>
                <?php [$d, $dir] = $rpos_delta($e['received']); ?>
                <span class="rpos-nc-chip rpos-nc-delta <?= $dir ?>"><small><?= rpos_t('rpos_home_notice_received_label') ?></small><b><?= rpos_e($d) ?></b></span>
            <?php endif; ?>
            <?php if (($e['location'] ?? null) !== null) : ?>
                <span class="rpos-nc-chip rpos-nc-loc"><small><?= rpos_t('rpos_home_notice_location') ?></small><b><svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg><?= rpos_e($e['location']) ?></b></span>
            <?php endif; ?>
        </span>
        </span>
        <?php if ($open) : ?><svg class="rpos-nc-open" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg><?php endif; ?>
    </<?= $tag ?>>
    <?php
};
?>
<div class="rpos-nc">
    <?php foreach ($rpos_first as $rpos_e) {
        $rpos_row($rpos_e);
    } ?>
    <?php if ($rpos_rest !== []) : ?>
    <details class="rpos-nc-more">
        <summary><?= rpos_t('rpos_home_notice_show_all', number_format(count($rpos_rows))) ?></summary>
        <?php foreach ($rpos_rest as $rpos_e) {
            $rpos_row($rpos_e);
        } ?>
    </details>
    <?php endif; ?>
    <?php if (($rpos_parsed['acknowledged_by'] ?? null) !== null) : ?>
    <p class="rpos-nc-ack"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><?= rpos_t('rpos_home_notice_acknowledged_by', $rpos_parsed['acknowledged_by']) ?></p>
    <?php endif; ?>
    <?php if ($rpos_parsed['comment'] !== null) : ?>
    <p class="rpos-nc-comment"><small><?= rpos_t('rpos_home_notice_comment') ?></small><?= nl2br(rpos_e($rpos_parsed['comment'])) ?></p>
    <?php endif; ?>
</div>
