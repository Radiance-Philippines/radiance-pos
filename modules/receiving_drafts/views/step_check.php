<?php
/*
 * Step 3, the check against the goods: page by page, its printed Page Total and Running Total against what its lines
 * add up to, then every line as read, each with what it worked out to (qty x price = amount, the shop's units here,
 * the cost per unit) and its flag where something does not add up, to correct right there; its item (remembered from
 * the supplier's wording, or picked: the suggestions are only offered), how many shop units one DR piece is, and how
 * many DR units stay in this branch and how many are for other branches. One form: Save checks it all again.
 */
use Radiance\Lang;

$rpos_by_page = [];
foreach ($lines as $rpos_l) {
    $rpos_by_page[(int) $rpos_l['page']][] = $rpos_l;
}
$rpos_page_nos = array_values(array_unique(array_merge(array_map(static fn (array $p): int => (int) $p['page'], $pages), array_keys($rpos_by_page))));
sort($rpos_page_nos);
$rpos_totals = [];
foreach ($pages as $rpos_p) {
    $rpos_totals[(int) $rpos_p['page']] = $rpos_p;
}
$rpos_blocking = array_values(array_filter($checks['problems'], static fn (array $p): bool => isset($p['line_id']) || isset($p['page'])));
?>
<section class="rpos-drafts-card">
    <h2><?php echo rpos_icon('check'); ?><?php echo rpos_t('rpos_drafts_step_check'); ?></h2>
    <p class="rpos-drafts-help"><?php echo rpos_t('rpos_drafts_check_help'); ?></p>
    <ul class="rpos-drafts-stats">
        <li><strong><?php echo count($lines); ?></strong><span><?php echo rpos_t('rpos_drafts_lines'); ?></span></li>
        <li><strong><?php echo rpos_e(Draft_rules::money((int) $checks['total'])); ?></strong><span><?php echo rpos_t('rpos_drafts_total'); ?></span></li>
        <li class="<?php echo $rpos_blocking !== [] ? 'is-marked' : 'is-ok'; ?>"><strong><?php echo count($rpos_blocking); ?></strong><span><?php echo rpos_t('rpos_drafts_to_fix'); ?></span></li>
    </ul>

    <?php if ($lines === [] && $pages === []) : ?>
        <div class="rpos-drafts-empty">
            <p><?php echo rpos_t('rpos_drafts_no_lines'); ?></p>
            <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'lines')); ?>" class="tw-btn tw-btn-primary"><?php echo rpos_icon('eye-open'); ?><?php echo rpos_t('rpos_drafts_step_lines'); ?></a>
            <?php if ($attach !== null) : ?>
            <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'submit')); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('forward'); ?><?php echo rpos_t('rpos_drafts_attach_skip_lines'); ?></a>
            <?php endif; ?>
        </div>
    <?php else : ?>
    <form method="post" class="rpos-drafts-check" action="<?php echo rpos_e(rpos_url('receiving_drafts/save_lines/' . $rpos_id)); ?>" data-rpos-drafts-check>
        <?php echo rpos_csrf_field(); ?>
        <?php // Enter in a box saves and checks again (the form's first button), never a line's Remove ?>
        <button type="submit" name="go" value="" class="rpos-drafts-default" tabindex="-1" aria-hidden="true"><?php echo rpos_icon('refresh'); ?><?php echo rpos_t('rpos_drafts_check_again'); ?></button>
        <?php foreach ($rpos_page_nos as $rpos_pn) : $rpos_pc = $checks['pages'][$rpos_pn] ?? ['sum' => 0, 'page_total' => 0, 'running_total' => 0, 'sum_ok' => null, 'chain' => 0, 'chain_ok' => null]; ?>
        <fieldset class="rpos-drafts-check-page" id="rpos-page-<?php echo $rpos_pn; ?>">
            <legend><?php echo rpos_t('rpos_drafts_page_n', (string) $rpos_pn); ?></legend>
            <div class="rpos-drafts-page-totals">
                <label class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_page_total'); ?></span>
                    <input type="text" inputmode="decimal" name="page[<?php echo $rpos_pn; ?>][page_total]" class="tw-input" value="<?php echo (int) $rpos_pc['page_total'] > 0 ? rpos_e(Draft_rules::money_input((int) $rpos_pc['page_total'])) : ''; ?>">
                </label>
                <label class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_running_total'); ?></span>
                    <input type="text" inputmode="decimal" name="page[<?php echo $rpos_pn; ?>][running_total]" class="tw-input" value="<?php echo (int) $rpos_pc['running_total'] > 0 ? rpos_e(Draft_rules::money_input((int) $rpos_pc['running_total'])) : ''; ?>">
                </label>
                <p class="rpos-drafts-page-sum">
                    <span class="rpos-drafts-chip <?php echo $rpos_pc['sum_ok'] === null ? 'is-unknown' : ($rpos_pc['sum_ok'] ? 'is-ok' : 'is-bad'); ?>"><?php echo rpos_t($rpos_pc['sum_ok'] === null ? 'rpos_drafts_sum_unknown' : ($rpos_pc['sum_ok'] ? 'rpos_drafts_sum_ok' : 'rpos_drafts_sum_bad'), Draft_rules::money((int) $rpos_pc['sum'])); ?></span>
                    <?php if ($rpos_pc['chain_ok'] !== null) : ?>
                    <span class="rpos-drafts-chip <?php echo $rpos_pc['chain_ok'] ? 'is-ok' : 'is-bad'; ?>"><?php echo rpos_t($rpos_pc['chain_ok'] ? 'rpos_drafts_chain_ok' : 'rpos_drafts_chain_bad', Draft_rules::money((int) $rpos_pc['chain'])); ?></span>
                    <?php endif; ?>
                </p>
            </div>
            <?php $rpos_section = null; ?>
            <?php foreach ($rpos_by_page[$rpos_pn] ?? [] as $rpos_l) : $rpos_lid = (int) $rpos_l['line_id']; $rpos_c = $rpos_l['calc']; $rpos_f = $rpos_c['flags']; $rpos_pre = 'line[' . $rpos_lid . ']'; ?>
                <?php if ((string) $rpos_l['section'] !== '' && $rpos_l['section'] !== $rpos_section) : $rpos_section = (string) $rpos_l['section']; ?>
                <h4 class="rpos-drafts-section"><?php echo rpos_e($rpos_section); ?></h4>
                <?php endif; ?>
            <div class="rpos-drafts-line<?php echo array_intersect($rpos_f, Draft_rules::BLOCKING) !== [] ? ' is-bad' : (in_array('price', $rpos_f, true) ? ' is-warn' : ''); ?>" id="rpos-line-<?php echo $rpos_lid; ?>" data-rpos-drafts-line data-dr-qty="<?php echo (int) $rpos_c['dr_qty']; ?>">
                <input type="hidden" name="<?php echo $rpos_pre; ?>[n]" value="<?php echo (int) $rpos_l['line']; ?>">
                <div class="rpos-drafts-line-head">
                    <span class="rpos-drafts-line-n"><?php echo rpos_t('rpos_drafts_line_n', (string) (int) $rpos_l['line']); ?></span>
                    <?php foreach ($rpos_f as $rpos_flag) : ?>
                    <span class="rpos-drafts-chip <?php echo in_array($rpos_flag, Draft_rules::BLOCKING, true) ? 'is-bad' : 'is-warn'; ?>"><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_t('rpos_drafts_flag_' . $rpos_flag); ?></span>
                    <?php endforeach; ?>
                    <?php if ($rpos_f === []) : ?><span class="rpos-drafts-chip is-ok"><?php echo rpos_icon('ok'); ?><?php echo rpos_t('rpos_drafts_flag_none'); ?></span><?php endif; ?>
                    <button type="submit" name="go" value="remove:<?php echo $rpos_lid; ?>" class="tw-btn tw-btn-default tw-btn-sm rpos-drafts-line-remove" data-rpos-drafts-confirm="<?php echo rpos_t('rpos_drafts_line_remove_confirm', (string) (int) $rpos_l['line']); ?>"><?php echo rpos_icon('trash'); ?><?php echo rpos_t('rpos_drafts_remove'); ?></button>
                </div>
                <div class="rpos-drafts-line-grid">
                    <label class="rpos-drafts-field is-qty"><span><?php echo rpos_t('rpos_drafts_col_dr_qty_text'); ?></span><input type="text" name="<?php echo $rpos_pre; ?>[dr_qty_text]" class="tw-input" value="<?php echo rpos_e((string) $rpos_l['dr_qty_text']); ?>" autocapitalize="characters"></label>
                    <label class="rpos-drafts-field is-desc"><span><?php echo rpos_t('rpos_drafts_col_dr_text'); ?></span><input type="text" name="<?php echo $rpos_pre; ?>[dr_text]" class="tw-input" value="<?php echo rpos_e((string) $rpos_l['dr_text']); ?>" autocapitalize="characters"></label>
                    <label class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_col_lot'); ?></span><input type="text" name="<?php echo $rpos_pre; ?>[lot]" class="tw-input" value="<?php echo rpos_e((string) $rpos_l['lot']); ?>" autocapitalize="characters"></label>
                    <label class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_col_expiry'); ?></span><input type="text" name="<?php echo $rpos_pre; ?>[expiry]" class="tw-input" placeholder="2027/11" value="<?php echo rpos_e(Draft_rules::expiry_input((string) $rpos_l['expiry'])); ?>"></label>
                    <label class="rpos-drafts-field is-num"><span><?php echo rpos_t('rpos_drafts_col_price'); ?></span><input type="text" inputmode="decimal" name="<?php echo $rpos_pre; ?>[price]" class="tw-input" value="<?php echo (int) $rpos_l['price'] > 0 ? rpos_e(Draft_rules::money_input((int) $rpos_l['price'])) : ''; ?>"></label>
                    <label class="rpos-drafts-field is-num"><span><?php echo rpos_t('rpos_drafts_col_amount'); ?></span><input type="text" inputmode="decimal" name="<?php echo $rpos_pre; ?>[amount]" class="tw-input" value="<?php echo (int) $rpos_l['amount'] > 0 ? rpos_e(Draft_rules::money_input((int) $rpos_l['amount'])) : ''; ?>"></label>
                </div>
                <p class="rpos-drafts-line-math">
                    <?php if ($rpos_c['check']['ok']) : ?>
                        <?php echo rpos_t((int) $rpos_c['check']['per'] > 1 ? 'rpos_drafts_math_per' : 'rpos_drafts_math_ok', Draft_rules::qty_text((int) $rpos_c['dr_qty']), (string) $rpos_c['dr_unit'], Draft_rules::money((int) $rpos_l['price']), Draft_rules::money((int) $rpos_l['amount']), (string) (int) $rpos_c['check']['per']); ?>
                    <?php else : ?>
                        <?php echo rpos_t($rpos_c['check']['why'] === 'no_price' ? 'rpos_drafts_math_no_price' : 'rpos_drafts_math_bad', (string) $rpos_l['dr_qty_text'], Draft_rules::money((int) $rpos_l['price']), Draft_rules::money((int) $rpos_l['amount'])); ?>
                    <?php endif; ?>
                </p>
                <div class="rpos-drafts-line-grid is-goods">
                    <div class="rpos-drafts-field is-item">
                        <span><?php echo rpos_t('rpos_drafts_col_item'); ?><?php if ((string) $rpos_l['matched'] === 'alias') : ?> <small class="rpos-drafts-chip is-ok"><?php echo rpos_t('rpos_drafts_matched_alias'); ?></small><?php endif; ?></span>
                        <select name="<?php echo $rpos_pre; ?>[item_id]" class="tw-input" id="rpos-item-<?php echo $rpos_lid; ?>" aria-label="<?php echo rpos_t('rpos_drafts_col_item'); ?>">
                            <option value="0"><?php echo rpos_t('rpos_drafts_item_pick'); ?></option>
                            <?php if ((int) $rpos_l['item_id'] > 0) : ?>
                            <option value="<?php echo (int) $rpos_l['item_id']; ?>" selected><?php echo rpos_e((string) $rpos_l['item_name']); ?></option>
                            <?php endif; ?>
                            <?php foreach ($suggestions[$rpos_lid] ?? [] as $rpos_s) : ?>
                            <option value="<?php echo (int) $rpos_s['item_id']; ?>"><?php echo rpos_e($rpos_s['name']); ?> · <?php echo rpos_t($rpos_s['price_off'] ? 'rpos_drafts_suggest_price_off' : ($rpos_s['first'] ? 'rpos_drafts_suggest_best' : 'rpos_drafts_suggest'), (string) $rpos_s['score']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="search" class="tw-input tw-input-sm rpos-drafts-item-search" name="term" placeholder="<?php echo rpos_t('rpos_drafts_item_search'); ?>" aria-label="<?php echo rpos_t('rpos_drafts_item_search'); ?>" autocomplete="off"
                               hx-get="<?php echo rpos_e(rpos_url('receiving_drafts/items')); ?>" hx-trigger="input changed delay:300ms, search" hx-target="#rpos-item-<?php echo $rpos_lid; ?>" hx-swap="innerHTML" hx-sync="this:replace" hx-params="term" data-rpos-drafts-term>
                        <?php if (($suggestions[$rpos_lid] ?? []) !== [] && (int) $rpos_l['item_id'] === 0) : ?>
                        <small><?php echo rpos_t('rpos_drafts_suggest_help'); ?></small>
                        <?php endif; ?>
                    </div>
                    <label class="rpos-drafts-field is-num"><span><?php echo rpos_t('rpos_drafts_col_factor'); ?></span><input type="text" inputmode="decimal" name="<?php echo $rpos_pre; ?>[factor]" class="tw-input" value="<?php echo rpos_e(Draft_rules::qty_text((int) $rpos_c['factor'])); ?>"><small><?php echo rpos_t('rpos_drafts_factor_help', (string) $rpos_c['dr_unit'] !== '' ? (string) $rpos_c['dr_unit'] : Lang::line('rpos_drafts_piece'), Draft_rules::qty_text((int) $rpos_c['pack_factor'])); ?></small></label>
                    <label class="rpos-drafts-field is-num"><span><?php echo rpos_t('rpos_drafts_col_qty_here'); ?></span><input type="text" inputmode="decimal" name="<?php echo $rpos_pre; ?>[qty_here]" class="tw-input" value="<?php echo rpos_e(Draft_rules::qty_text((int) $rpos_c['qty_here'])); ?>" data-rpos-drafts-here></label>
                    <label class="rpos-drafts-field is-num"><span><?php echo rpos_t('rpos_drafts_col_qty_other'); ?></span><input type="text" inputmode="decimal" name="<?php echo $rpos_pre; ?>[qty_other]" class="tw-input" value="<?php echo rpos_e(Draft_rules::qty_text((int) $rpos_c['qty_other'])); ?>" data-rpos-drafts-other></label>
                    <p class="rpos-drafts-line-units"><?php echo rpos_t('rpos_drafts_units_here', Draft_rules::qty_text((int) $rpos_c['units_here']), Draft_rules::money((int) $rpos_c['cost'])); ?>
                        <?php if (in_array('price', $rpos_f, true)) : ?><br><span class="rpos-drafts-warn"><?php echo rpos_t('rpos_drafts_price_far', Draft_rules::money((int) $rpos_l['item_cost'])); ?></span><?php endif; ?>
                    </p>
                </div>
            </div>
            <?php endforeach; ?>
            <p class="rpos-drafts-page-add"><button type="submit" name="go" value="add:<?php echo $rpos_pn; ?>" class="tw-btn tw-btn-default tw-btn-sm"><?php echo rpos_icon('plus'); ?><?php echo rpos_t('rpos_drafts_line_add'); ?></button></p>
        </fieldset>
        <?php endforeach; ?>
        <div class="rpos-drafts-pager">
            <button type="submit" name="go" value="back" class="tw-btn tw-btn-default"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_drafts_back'); ?></button>
            <button type="submit" name="go" value="" class="tw-btn tw-btn-default"><?php echo rpos_icon('refresh'); ?><?php echo rpos_t('rpos_drafts_check_again'); ?></button>
            <button type="submit" name="go" value="next" class="tw-btn tw-btn-primary"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t($attach !== null ? 'rpos_drafts_next_attach' : 'rpos_drafts_next_submit'); ?></button>
        </div>
    </form>
    <?php endif; ?>
</section>
