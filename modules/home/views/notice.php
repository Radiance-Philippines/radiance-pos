<?php
/*
 * The Notice board (RadOSPOS views/home/notice.php, release 15024df): a search box and a category filter above the
 * person's own notices, 20 at a time, newest first. The search (300 ms after typing stops: one request per typed
 * burst, paste included), the filter and "Show more" ask home/notice_list for cards; a new search or filter replaces
 * an older one still on its way (hx-sync). Under the filters: how long Update notices are kept (Settings > General,
 * removed nightly; the other categories stay, #107).
 */
$rpos_list = rpos_url('home/notice_list');
$rpos_categories = ['employee', 'memo', 'system', 'update', 'warning'];
?>
<div class="tab-content" data-rpos-home="notice">
    <div class="tab-pane fade in active" id="notice_view">
        <div id="panel_holder">
            <div class="tw-row" id="notice_filters" hx-get="<?= rpos_e($rpos_list) ?>" hx-trigger="input changed delay:300ms from:#notice_search, change from:#category_filter" hx-include="#notice_search, #category_filter" hx-target="#notice_list" hx-swap="innerHTML" hx-sync="#notice_list:replace">
                <div class="tw-col-8">
                    <label for="notice_search"><?= rpos_t('radiance_notice_search') ?></label>
                    <input type="text" id="notice_search" name="search" class="tw-input" placeholder="<?= rpos_t('radiance_notice_search_placeholder') ?>" autocomplete="off" />
                </div>
                <div class="tw-col-4">
                    <label for="category_filter"><?= rpos_t('radiance_notice_filter') ?></label>
                    <select id="category_filter" name="category" class="tw-input">
                        <option value=""><?= rpos_t('radiance_notice_all_categories') ?></option>
                        <?php foreach ($rpos_categories as $rpos_category) : ?>
                        <option value="<?= $rpos_category ?>"><?= rpos_t('radiance_notice_category_' . $rpos_category) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <p class="rpos-notice-keep"><?= rpos_e(\Radiance\Lang::line('rpos_home_notice_update_keep', (string) Notice_store::update_retention_months(\Radiance\AppConfig::get(Notice_store::UPDATE_RETENTION_SETTING, '')))) ?></p>
            <hr>
            <div id="notice_list"><?php require __DIR__ . '/notice_cards.php'; ?></div>
        </div>
    </div>
</div>
