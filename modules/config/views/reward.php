<?php
/*
 * Settings > Reward (RadOSPOS views/configs/reward_config.php + partial/customer_rewards.php): a package per row, its
 * name and its points percent. The rows are edited (and saved) only while customer rewards are on.
 */
use RposConfig\Form;

$enabled = $v('customer_reward_enable') === '1';
echo Form::open('save_rewards', 'reward_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('reward'); ?>

            <?php echo Form::checkbox_row('config_customer_reward_enable', 'customer_reward_enable', $enabled); ?>

            <?php $oob = false; require __DIR__ . '/reward_rows.php'; ?>

            <?php echo Form::submit('submit_reward'); ?>
        </fieldset>
    </div>
</form>
