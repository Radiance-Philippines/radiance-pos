<?php
/*
 * The activity log's toolbar (#97), inside the list's form so each field goes with every request: the dates (today at
 * first), who, what kind of action.
 * @var array $filters  @var array $ranges  @var array<int, string> $people  @var string $date_format
 * @var array<string, string> $groups the kinds offered (Activity_list::GROUPS; the e-wallets' only once used, #212)
 */
?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline rpos-activity-toolbar" role="toolbar">
        <?php echo Table_list::date_range($filters['start_date'], $filters['end_date'], $ranges, $date_format); ?>
        <label class="rpos-sr" for="rpos-activity-person"><?php echo rpos_t('rpos_activity_person'); ?></label>
        <select name="person" id="rpos-activity-person" class="tw-input tw-input-sm rpos-activity-select">
            <option value=""><?php echo rpos_t('rpos_activity_filter_person'); ?></option>
            <option value="0"<?php echo $filters['person'] === 0 ? ' selected' : ''; ?>><?php echo rpos_t('rpos_activity_nobody'); ?></option>
            <?php foreach ($people as $id => $name) : ?>
                <option value="<?php echo (int) $id; ?>"<?php echo $filters['person'] === (int) $id ? ' selected' : ''; ?>><?php echo rpos_e($name); ?></option>
            <?php endforeach; ?>
        </select>
        <label class="rpos-sr" for="rpos-activity-group"><?php echo rpos_t('rpos_activity_action'); ?></label>
        <select name="group" id="rpos-activity-group" class="tw-input tw-input-sm rpos-activity-select">
            <option value=""><?php echo rpos_t('rpos_activity_filter_group'); ?></option>
            <?php foreach ($groups ?? Activity_list::GROUPS as $group => $key) : ?>
                <option value="<?php echo rpos_e($group); ?>"<?php echo $filters['group'] === $group ? ' selected' : ''; ?>><?php echo rpos_t($key); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
</div>
