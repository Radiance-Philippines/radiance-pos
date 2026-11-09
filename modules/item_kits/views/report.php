<?php
/*
 * The shop's Kits v2 conversion report (#256 W2; Item_kits::report, lib/Kit_report): whether kits_v2 is on, the counts,
 * then a row a kit (what it is today, the list's and the register's price for one kit, its price with Kits v2, the
 * change, why) and the old kit items. Read-only: nothing here changes the shop. $report (Kit_report::build), $display.
 */
use Radiance\Pos\Num;

$rpos_money = static fn (?string $amount): string => $amount === null ? '—' : rpos_e($display->currency(Num::of($amount)));
$rpos_price_option = [0 => 'item_kits_kit_and_components', 1 => 'item_kits_kit_only', 2 => 'item_kits_kit_and_stock'];
$rpos_print_option = [0 => 'item_kits_all', 1 => 'item_kits_priced_only', 2 => 'item_kits_kit_only'];
$rpos_counts = $report['counts'];
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-item-kits.css')) ?>">
<section class="rpos-kits-report" aria-labelledby="rpos-kits-report-title">
    <h1 id="rpos-kits-report-title"><?= rpos_t('rpos_kits_report_title') ?></h1>
    <p class="rpos-kits-report-lead"><?= rpos_t('rpos_kits_report_lead') ?></p>
    <p class="rpos-note<?= $report['switch'] ? ' rpos-note-ok' : '' ?>" role="status"><?= rpos_t($report['switch'] ? 'rpos_kits_report_switch_on' : 'rpos_kits_report_switch_off') ?></p>
    <?php if ($report['kits'] === []) : ?>
    <p><?= rpos_t('rpos_kits_report_none') ?></p>
    <?php else : ?>
    <p class="rpos-kits-report-counts"><?= rpos_t('rpos_kits_report_counts', (string) $rpos_counts['kits'], (string) $rpos_counts['same'], (string) $rpos_counts['changed'], (string) $rpos_counts['check_price'], (string) $rpos_counts['not_rung']) ?></p>
    <div class="rpos-kits-report-scroll">
    <table class="table table-striped rpos-kits-report-table">
        <thead>
            <tr>
                <th scope="col"><?= rpos_t('rpos_kits_report_kit') ?></th>
                <th scope="col"><?= rpos_t('rpos_kits_report_today') ?></th>
                <th scope="col" class="is-money"><?= rpos_t('rpos_kits_report_list') ?></th>
                <th scope="col" class="is-money"><?= rpos_t('rpos_kits_report_register') ?></th>
                <th scope="col" class="is-money"><?= rpos_t('rpos_kits_report_new') ?></th>
                <th scope="col" class="is-money"><?= rpos_t('rpos_kits_report_change') ?></th>
                <th scope="col"><?= rpos_t('rpos_kits_report_why') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($report['kits'] as $rpos_kit) : ?>
            <?php $rpos_old = $rpos_kit['old']; $rpos_new = $rpos_kit['new']; ?>
            <tr data-rpos-kit="<?= (int) $rpos_kit['item_kit_id'] ?>"<?= $rpos_kit['not_rung'] ? ' class="is-not-rung"' : '' ?>>
                <th scope="row">
                    <b><?= rpos_e($rpos_kit['name']) ?></b> <small>KIT <?= (int) $rpos_kit['item_kit_id'] ?></small>
                    <ul class="rpos-kits-report-items">
                        <?php foreach ($rpos_kit['items'] as $rpos_item) : ?>
                        <li><?= rpos_e($rpos_item['quantity']) ?> × <?= rpos_e($rpos_item['name']) ?> <span class="is-money"><?= $rpos_money($rpos_item['price']) ?></span><?= $rpos_item['deleted'] ? ' <em>(' . rpos_t('rpos_kits_report_deleted') . ')</em>' : '' ?></li>
                        <?php endforeach; ?>
                    </ul>
                </th>
                <td>
                    <?= rpos_t('item_kits_price_option') ?>: <?= rpos_t($rpos_price_option[$rpos_old['price_option']] ?? 'item_kits_kit_and_components') ?><br>
                    <?= rpos_t('item_kits_print_option') ?>: <?= rpos_t($rpos_print_option[$rpos_old['print_option']] ?? 'item_kits_all') ?><br>
                    <?= rpos_t($rpos_old['discount_type'] === 'percent' ? 'item_kits_discount_percent' : 'item_kits_discount_fixed') ?>: <?= rpos_e($rpos_old['discount_type'] === 'percent' ? $rpos_old['discount'] . '%' : $display->currency(Num::of($rpos_old['discount']))) ?>
                    <?php if ($rpos_old['kit_item'] !== null) : ?>
                    <br><?= rpos_t('rpos_kits_report_kit_item') ?>: <?= rpos_e($rpos_old['kit_item']['name']) ?> <?= $rpos_money($rpos_old['kit_item']['price']) ?><?= $rpos_old['kit_item']['deleted'] ? ' <em>(' . rpos_t('rpos_kits_report_deleted') . ')</em>' : '' ?>
                    <?php endif; ?>
                </td>
                <td class="is-money"><?= $rpos_money($rpos_old['list']) ?></td>
                <td class="is-money"><?= $rpos_money($rpos_old['register']) ?></td>
                <td class="is-money">
                    <b><?= $rpos_money($rpos_new['price']) ?></b><br>
                    <small><?= rpos_t($rpos_new['pricing'] === 'own' ? 'rpos_kits_report_own_price' : 'rpos_kits_report_items_price') ?></small>
                    <?php if ($rpos_new['check_price']) : ?><br><span class="rpos-kits-report-flag is-check"><?= rpos_t('rpos_kits_report_check') ?></span><?php endif; ?>
                    <?php if ($rpos_kit['not_rung']) : ?><br><span class="rpos-kits-report-flag is-stop"><?= rpos_t('rpos_kits_report_not_rung') ?></span><?php endif; ?>
                    <?php if ($rpos_new['under'] !== null) : ?><br><small><?= rpos_t('rpos_kits_report_under', $display->currency(Num::of($rpos_new['under']))) ?></small><?php endif; ?>
                    <?php if ($rpos_new['error'] !== null) : ?><br><small><?= rpos_t($rpos_new['error']) ?></small><?php endif; ?>
                </td>
                <td class="is-money"><?= $rpos_money($rpos_kit['change']) ?></td>
                <td>
                    <ul class="rpos-kits-report-why">
                        <?php foreach ($rpos_kit['reasons'] as $rpos_reason) : ?>
                        <li><?= rpos_t($rpos_reason) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>

    <?php if ($report['kit_items'] !== []) : ?>
    <h2><?= rpos_t('rpos_kits_report_kit_items_title') ?></h2>
    <p><?= rpos_t('rpos_kits_report_kit_items_lead') ?></p>
    <ul class="rpos-kits-report-kit-items">
        <?php foreach ($report['kit_items'] as $rpos_item) : ?>
        <li><?= rpos_e($rpos_item['name']) ?> · <?= rpos_t('rpos_kits_report_kit_items_used', (string) $rpos_item['kits']) ?><?= $rpos_item['deleted'] ? ' <em>(' . rpos_t('rpos_kits_report_deleted') . ')</em>' : '' ?></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <p class="rpos-kits-report-made"><small><?= rpos_t('rpos_kits_report_made', $report['made_at']) ?></small></p>
</section>
