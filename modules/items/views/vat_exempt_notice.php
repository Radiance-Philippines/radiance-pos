<?php
/*
 * The item dialog's VAT-exempt notice (#101), above the item form (views/form.php draws it with one line). Modes:
 *   suggest    the item looks VAT-exempt by law and is charged 12% VAT now: what the law says, the list entry it
 *              matched and its RMC, "Make it VAT-exempt" and "Not this one";
 *   ask        the one question after the button: keep the shelf price (no VAT inside it now) or lower it by the VAT
 *              inside it, both figures shown; then the change, or Cancel;
 *   dismissed  "Not this one" was chosen: one quiet line, and the suggestion can come back;
 *   exempted   made VAT-exempt with the button and no VAT charged now: the legal basis that was recorded.
 * Every button is an HTMX request inside this section (the dialog's own Submit still saves the form below); the change
 * comes back as the whole item form, read again. Reads $mode, $item, $match, $prices, $state, $who, $destination,
 * $category, $can_change, $error, $list.
 */
$L = static fn (string $key, string ...$args): string => \Radiance\Lang::line($key, ...$args);
$rpos_id = (int) $item['item_id'];
$rpos_money = static fn (int $c): string => \Radiance\Money::format($c);
$rpos_group = static fn (string $section): string => $L('rpos_vat_exempt_group_' . (Vat_exempt::list()['groups'][$section][0] ?? 'other'));
$rpos_entry = static function (array $e) use ($rpos_group): string {
    return trim($e[2] . ' · ' . $e[3] . ($e[4] !== '' ? ' · ' . $e[4] : '')) . ' (' . $rpos_group($e[0]) . ', ' . \Radiance\Lang::line('rpos_vat_exempt_entry_no', $e[0] . '.' . $e[1]) . ')';
};
$rpos_source = $list['source'] ?? [];
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-vat-exempt.css')) ?>">
<section id="rpos_vat_exempt" class="rpos-vatx rpos-vatx-<?= rpos_e($mode) ?>" aria-labelledby="rpos_vat_exempt_title" data-rpos-vat-exempt="<?= rpos_e($mode) ?>">
<?php if ($mode === 'suggest' || $mode === 'ask') : ?>
    <div class="rpos-vatx-head">
        <span class="rpos-vatx-chip" aria-hidden="true"><?= rpos_t('rpos_vat_exempt_chip') ?></span>
        <h3 class="rpos-vatx-title" id="rpos_vat_exempt_title"><?= rpos_t($mode === 'ask' ? 'rpos_vat_exempt_ask_title' : 'rpos_vat_exempt_title') ?></h3>
    </div>
    <?php if ($mode === 'suggest') : ?>
    <p class="rpos-vatx-law"><?= rpos_t('rpos_vat_exempt_law') ?></p>
    <dl class="rpos-vatx-facts">
        <div>
            <dt><?= rpos_t('rpos_vat_exempt_matched') ?></dt>
            <dd>
                <?php foreach (array_slice($match['entries'], 0, 2) as $rpos_e) : ?>
                <span class="rpos-vatx-entry"><?= rpos_e($rpos_entry($rpos_e)) ?></span>
                <?php endforeach; ?>
                <?php if (count($match['entries']) > 2) : ?>
                <span class="rpos-vatx-muted"><?= rpos_t('rpos_vat_exempt_more_entries', (string) (count($match['entries']) - 2)) ?></span>
                <?php endif; ?>
                <?php if ($match['level'] === 'generic') : ?>
                <span class="rpos-vatx-muted"><?= rpos_t('rpos_vat_exempt_no_strength') ?></span>
                <?php endif; ?>
            </dd>
        </div>
        <div>
            <dt><?= rpos_t('rpos_vat_exempt_list') ?></dt>
            <dd><?= rpos_t('rpos_vat_exempt_source', (string) ($rpos_source['rmc'] ?? ''), (string) ($rpos_source['fda_letter_text'] ?? '')) ?>
                <a href="<?= rpos_e((string) ($rpos_source['annex_url'] ?? '')) ?>" target="_blank" rel="noopener"><?= rpos_t('rpos_vat_exempt_open_list') ?></a></dd>
        </div>
        <div>
            <dt><?= rpos_t('rpos_vat_exempt_now') ?></dt>
            <dd><?= $prices['inside'] > 0 ? rpos_t('rpos_vat_exempt_now_inside', $rpos_money($prices['price']), $rpos_money($prices['inside'])) : rpos_t('rpos_vat_exempt_now_on_top', $rpos_money($prices['price']), $rpos_money($prices['on_top'])) ?></dd>
        </div>
    </dl>
    <p class="rpos-vatx-hint"><?= rpos_t('rpos_vat_exempt_hint') ?></p>
    <?php if ($can_change) : ?>
    <div class="rpos-vatx-actions">
        <button type="button" class="tw-btn tw-btn-primary tw-btn-sm rpos-vatx-go" hx-get="<?= rpos_e(rpos_url('items/vat_exempt/' . $rpos_id)) ?>" hx-target="#rpos_vat_exempt" hx-swap="outerHTML" hx-indicator="this"><?= rpos_icon('percent') ?><?= rpos_t('rpos_vat_exempt_cta') ?></button>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm rpos-vatx-no" hx-post="<?= rpos_e(rpos_url('items/vat_exempt_dismiss/' . $rpos_id)) ?>" hx-target="#rpos_vat_exempt" hx-swap="outerHTML" hx-indicator="this"><?= rpos_icon('remove') ?><?= rpos_t('rpos_vat_exempt_dismiss') ?></button>
    </div>
    <?php else : ?>
    <p class="rpos-vatx-muted"><?= rpos_t('rpos_vat_exempt_linked') ?></p>
    <?php endif; ?>
    <?php else : ?>
    <?php // the one question: keep the shelf price, or lower it by the VAT inside it ?>
    <fieldset class="rpos-vatx-choices">
        <legend class="rpos-vatx-sr"><?= rpos_t('rpos_vat_exempt_ask_title') ?></legend>
        <label class="rpos-vatx-choice">
            <input type="radio" name="vat_exempt_price" value="keep"<?= $prices['inside'] === 0 ? ' checked' : '' ?>>
            <span><strong><?= rpos_t('rpos_vat_exempt_keep', $rpos_money($prices['price'])) ?></strong>
                <span class="rpos-vatx-muted"><?= $prices['inside'] > 0 ? rpos_t('rpos_vat_exempt_keep_inside', $rpos_money($prices['inside'])) : rpos_t('rpos_vat_exempt_keep_on_top', $rpos_money($prices['on_top'])) ?></span></span>
        </label>
        <?php if ($prices['inside'] > 0) : ?>
        <label class="rpos-vatx-choice">
            <input type="radio" name="vat_exempt_price" value="lower">
            <span><strong><?= rpos_t('rpos_vat_exempt_lower', $rpos_money($prices['lower'])) ?></strong>
                <span class="rpos-vatx-muted"><?= rpos_t('rpos_vat_exempt_lower_inside', $rpos_money($prices['inside'])) ?></span></span>
        </label>
        <?php endif; ?>
    </fieldset>
    <?php if ($error !== '') : ?>
    <p class="rpos-vatx-error" role="alert"><?= rpos_t($error) ?></p>
    <?php endif; ?>
    <p class="rpos-vatx-hint"><?= $destination ? rpos_t('rpos_vat_exempt_does_category', $category) : rpos_t('rpos_vat_exempt_does_taxes') ?> <?= rpos_t('rpos_vat_exempt_unsaved') ?></p>
    <div class="rpos-vatx-actions">
        <button type="button" class="tw-btn tw-btn-primary tw-btn-sm rpos-vatx-go" hx-post="<?= rpos_e(rpos_url('items/vat_exempt_save/' . $rpos_id)) ?>" hx-include="#rpos_vat_exempt" hx-target="#item_form_wrap" hx-swap="outerHTML" hx-indicator="this"><?= rpos_icon('percent') ?><?= rpos_t('rpos_vat_exempt_cta') ?></button>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-get="<?= rpos_e(rpos_url('items/vat_exempt_notice/' . $rpos_id)) ?>" hx-target="#rpos_vat_exempt" hx-swap="outerHTML"><?= rpos_icon('remove') ?><?= rpos_t('rpos_vat_exempt_cancel') ?></button>
    </div>
    <?php endif; ?>
<?php elseif ($mode === 'dismissed') : ?>
    <p class="rpos-vatx-quiet" id="rpos_vat_exempt_title"><?= rpos_t('rpos_vat_exempt_dismissed', $who, (string) ($state['changed_at'] ?? '')) ?>
        <?php if ($can_change) : ?>
        <button type="button" class="tw-btn tw-btn-link tw-btn-sm" hx-post="<?= rpos_e(rpos_url('items/vat_exempt_restore/' . $rpos_id)) ?>" hx-target="#rpos_vat_exempt" hx-swap="outerHTML"><?= rpos_icon('archive-restore') ?><?= rpos_t('rpos_vat_exempt_restore') ?></button>
        <?php endif; ?>
    </p>
<?php elseif ($mode === 'exempted') : ?>
    <p class="rpos-vatx-done" id="rpos_vat_exempt_title"><span class="glyphicon glyphicon-ok" aria-hidden="true"></span>
        <?= rpos_t('rpos_vat_exempt_exempted', (string) ($state['entry'] ?? ''), (string) ($state['source'] ?? ''), $who, (string) ($state['changed_at'] ?? '')) ?></p>
<?php endif; ?>
</section>
