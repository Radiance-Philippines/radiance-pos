<?php
/*
 * The reward package rows: customer_reward[<id>] (name) and reward_points[<id>] (points percent); an added row posts
 * customer_reward_new[] / reward_points_new[]. Disabled while customer rewards are off. Redrawn after a save ($oob).
 */
use RposConfig\Form;

$rpos_rows = 'customer_reward';
$rpos_list = $rewards === [] ? ['' => ['name' => '', 'points' => '']] : $rewards;
$rpos_i = 0;
?>
<div id="customer_rewards" data-rpos-rows="customer_reward" data-rpos-label="<?php echo rpos_t('config_customer_reward'); ?>" data-rpos-min="1" data-rpos-enabled-by="customer_reward_enable"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <?php foreach ($rpos_list as $rpos_id => $rpos_reward) : ?>
        <?php
        $rpos_i++;
        $rpos_new = $rpos_id === '';
        $rpos_points = is_float($rpos_reward['points']) ? rtrim(rtrim(number_format($rpos_reward['points'], 4, '.', ''), '0'), '.') : (string) $rpos_reward['points'];
        ?>
        <div class="<?php echo Form::ROW; ?>" data-rpos-row>
            <label for="<?php echo $rpos_new ? 'customer_reward_new_0' : 'customer_reward_' . (int) $rpos_id; ?>" class="required tw-form-label tw-col-2"><?php echo rpos_t('config_customer_reward') . ' ' . $rpos_i; ?></label>
            <div class="tw-col-2">
                <?php echo Form::input($rpos_new ? 'customer_reward_new[]' : 'customer_reward[' . (int) $rpos_id . ']', $rpos_reward['name'], ['id' => $rpos_new ? 'customer_reward_new_0' : 'customer_reward_' . (int) $rpos_id, 'class' => 'customer_reward valid_chars tw-input tw-input-sm required', 'disabled' => !$enabled]); ?>
            </div>
            <div class="tw-col-2">
                <?php echo Form::input($rpos_new ? 'reward_points_new[]' : 'reward_points[' . (int) $rpos_id . ']', $rpos_points, ['id' => $rpos_new ? 'customer_reward_new_0_points' : 'customer_reward_' . (int) $rpos_id . '_points', 'class' => 'customer_reward valid_chars tw-input tw-input-sm required', 'inputmode' => 'decimal', 'aria-label' => \Radiance\Lang::line('config_customer_reward') . ' ' . $rpos_i . ' %', 'disabled' => !$enabled]); ?>
            </div>
            <?php require __DIR__ . '/row_buttons.php'; ?>
        </div>
    <?php endforeach; ?>
</div>
