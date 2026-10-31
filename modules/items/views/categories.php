<?php
/*
 * Items > Categories (#99): which special discounts cover each category's items. Above the list, in plain words, what
 * the law covers for each code; the list has a switch per code on every category (saved at once), Cover all / Cover
 * none, and a filter. Every category starts covered (as every sale was rung before), so a manager only unticks what the
 * law does not cover; an item can differ from its category in its own form. Reads $rows_html, $count, $ready.
 */
$rpos_L = static fn (string $key, string ...$args): string => \Radiance\Lang::line($key, ...$args);
$rpos_law = [
    ['rpos_items_cover_code_sc', 'rpos_items_cover_law_sc', 'rpos_items_cover_vat_exempt'],
    ['rpos_items_cover_code_pwd', 'rpos_items_cover_law_pwd', 'rpos_items_cover_vat_exempt'],
    ['rpos_items_cover_code_naac', 'rpos_items_cover_law_naac', 'rpos_items_cover_vat_kept'],
    ['rpos_items_cover_code_sp', 'rpos_items_cover_law_sp', 'rpos_items_cover_vat_exempt'],
];
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-coverage.css')) ?>">
<script src="<?= rpos_e(rpos_asset('js/rpos-coverage.js')) ?>" defer></script>
<div id="rpos-cover" class="rpos-cover">
    <header class="rpos-cover-head">
        <a class="rpos-cover-back" href="<?= rpos_e(rpos_url('items')) ?>"><span class="glyphicon glyphicon-chevron-left" aria-hidden="true"></span> <?= rpos_e($rpos_L('rpos_items_cover_back')) ?></a>
        <h1 class="rpos-cover-h1"><?= rpos_e($rpos_L('rpos_items_cover_title')) ?></h1>
        <p class="rpos-cover-intro"><?= rpos_e($rpos_L('rpos_items_cover_intro')) ?></p>
    </header>

    <?php if (!$ready) : ?>
    <p class="rpos-cover-note is-warn" role="status"><?= rpos_e($rpos_L('rpos_items_cover_not_ready')) ?></p>
    <?php else : ?>
    <ul class="rpos-cover-law" aria-label="<?= rpos_e($rpos_L('rpos_items_cover_law_title')) ?>">
        <?php foreach ($rpos_law as [$rpos_code, $rpos_text, $rpos_vat]) : ?>
        <li class="rpos-cover-law-card">
            <strong><?= rpos_e($rpos_L($rpos_code)) ?></strong>
            <span><?= rpos_e($rpos_L($rpos_text)) ?></span>
            <em><?= rpos_e($rpos_L($rpos_vat)) ?></em>
        </li>
        <?php endforeach; ?>
    </ul>

    <div class="rpos-cover-tools">
        <label class="rpos-cover-filter">
            <span class="glyphicon glyphicon-search" aria-hidden="true"></span>
            <input type="search" class="tw-input tw-input-sm" placeholder="<?= rpos_e($rpos_L('rpos_items_cover_filter')) ?>" aria-label="<?= rpos_e($rpos_L('rpos_items_cover_filter')) ?>" data-rpos-cover-filter autocomplete="off">
        </label>
        <span class="rpos-cover-count"><?= rpos_e($rpos_L('rpos_items_cover_count', number_format($count))) ?></span>
        <?php /* #158: the owner checked and every category is right as it is: Home's setup list stops asking */ ?>
        <?php if (($reviewed ?? '') === '') : ?>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?= rpos_e(rpos_url('items/cover_reviewed')) ?>" hx-swap="outerHTML"><?= rpos_icon('check-check') ?><?= rpos_e($rpos_L('rpos_items_cover_reviewed')) ?></button>
        <?php endif; ?>
    </div>

    <?php if ($count === 0) : ?>
    <p class="rpos-cover-note"><?= rpos_e($rpos_L('rpos_items_cover_empty')) ?></p>
    <?php else : ?>
    <div class="rpos-cover-scroll">
        <table class="rpos-cover-table">
            <thead>
                <tr>
                    <th scope="col"><?= rpos_e($rpos_L('rpos_items_cover_category')) ?></th>
                    <th scope="col" class="rpos-cover-items"><?= rpos_e($rpos_L('rpos_items_cover_items')) ?></th>
                    <th scope="col" class="rpos-cover-code">SC</th>
                    <th scope="col" class="rpos-cover-code">PWD</th>
                    <th scope="col" class="rpos-cover-code">NAAC</th>
                    <th scope="col" class="rpos-cover-code">Solo Parent</th>
                    <th scope="col"><span class="rpos-cover-sr"><?= rpos_e($rpos_L('rpos_items_cover_all')) ?></span></th>
                </tr>
            </thead>
            <tbody id="rpos-cover-rows"><?= $rows_html ?></tbody>
        </table>
        <p class="rpos-cover-nothing" hidden data-rpos-cover-nothing><?= rpos_e($rpos_L('rpos_items_cover_no_match')) ?></p>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>
