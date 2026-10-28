<?php
/*
 * A Certified Radiance badge (#162): a soft round medal (amber, Sinag's colours; no points or rays) with the role's
 * icon, and its name. $rpos_badge_role: cashier | inventory | manager; $rpos_badge_small: true for a chip (people card,
 * chat, Employees).
 */
$rpos_badge_icons = ['cashier' => 'sales', 'inventory' => 'receivings', 'manager' => 'config'];
$rpos_badge_name = \Radiance\Lang::line('rpos_cert_badge', \Radiance\Lang::line('rpos_cert_role_' . $rpos_badge_role));
?>
<span class="rpos-cert-badge rpos-cert-badge-<?php echo rpos_e($rpos_badge_role); ?><?php echo !empty($rpos_badge_small) ? ' is-small' : ''; ?>" title="<?php echo rpos_e($rpos_badge_name); ?>">
    <span class="rpos-cert-medal" aria-hidden="true"><?php echo rpos_module_icon($rpos_badge_icons[$rpos_badge_role], ''); ?></span>
    <span class="rpos-cert-badge-name"><?php echo rpos_e($rpos_badge_name); ?></span>
</span>
