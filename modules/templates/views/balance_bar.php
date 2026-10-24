<?php
/*
 * The unpaid balance bar (core/ShopMode, owner 2026-10-25: "pay balance" mode with "number 1 + mop and qr"): on every
 * page and on the sign-in page while the admin has the shop on "balance": the amount, the due date, how to pay (the
 * ways the admin wrote, the payment QR). Past the due date it says new sign-ins are closed (core/Auth).
 * $rpos_mode (ShopMode::current())
 */
use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Money;
use Radiance\ShopMode;

if (($rpos_mode['mode'] ?? 'normal') !== 'balance') {
    return;
}
$rpos_overdue = ShopMode::overdue($rpos_mode, date('Y-m-d'));
$rpos_due = $rpos_mode['due'] !== null ? date(AppConfig::get('dateformat', 'm/d/Y'), (int) strtotime($rpos_mode['due'])) : '';
$rpos_title = $rpos_mode['amount'] !== null ? Lang::line('rpos_mode_balance_amount', Money::format($rpos_mode['amount'])) : Lang::line('rpos_mode_balance_title');
$rpos_line = $rpos_overdue ? Lang::line('rpos_mode_balance_overdue', $rpos_due) : ($rpos_due !== '' ? Lang::line('rpos_mode_balance_due', $rpos_due) . ' ' : '') . Lang::line('rpos_mode_balance_settle');
$rpos_qr = defined('RPOS_TENANT_DIR') && ShopMode::qr_path(ShopMode::home(RPOS_TENANT_DIR), $rpos_mode) !== null;
?>
<style>
.rpos-balance-bar{position:relative;z-index:5;display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;margin:0;padding:10px 16px;font-size:14px;line-height:1.4;color:#7c2d12;background:#fff7ed;border-bottom:1px solid #fdba74}
.rpos-balance-bar.is-overdue{color:#fff;background:#b91c1c;border-color:#991b1b}
.rpos-balance-bar .rpos-balance-icon{display:inline-flex;align-items:center;justify-content:center;flex:none;width:24px;height:24px;font-weight:800;color:#fff;background:#ea580c;border-radius:999px}
.rpos-balance-bar.is-overdue .rpos-balance-icon{color:#b91c1c;background:#fff}
.rpos-balance-bar .rpos-balance-text{flex:1 1 280px;min-width:0}
.rpos-balance-bar details{flex:none}
.rpos-balance-bar summary{display:inline-flex;align-items:center;min-height:36px;padding:0 14px;font-weight:700;cursor:pointer;list-style:none;color:inherit;border:1px solid currentColor;border-radius:999px}
.rpos-balance-bar summary::-webkit-details-marker{display:none}
.rpos-balance-pay{position:absolute;right:12px;top:calc(100% + 6px);display:grid;gap:10px;width:min(320px,calc(100vw - 24px));padding:16px;color:#1c1917;background:#fff;border:1px solid #e7e5e4;border-radius:14px;box-shadow:0 18px 40px -12px rgba(0,0,0,.3)}
.rpos-balance-pay p{margin:0;white-space:pre-wrap;font-size:14px}
.rpos-balance-pay img{display:block;width:100%;max-width:260px;height:auto;margin:0 auto;border-radius:10px;background:#fff}
#ospos[data-mode=dark] .rpos-balance-bar:not(.is-overdue){color:#fed7aa;background:#431407;border-color:#7c2d12}
#ospos[data-mode=dark] .rpos-balance-pay{color:#fafaf9;background:#1c1917;border-color:#44403c}
@media print{.rpos-balance-bar{display:none}}
</style>
<div class="rpos-balance-bar<?php echo $rpos_overdue ? ' is-overdue' : ''; ?>" role="status" data-rpos-balance>
    <span class="rpos-balance-icon" aria-hidden="true">!</span>
    <span class="rpos-balance-text"><strong><?php echo rpos_e($rpos_title); ?></strong> · <?php echo rpos_e($rpos_line); ?></span>
    <?php if ($rpos_mode['mop'] !== '' || $rpos_qr) : ?>
    <details>
        <summary><?php echo rpos_t('rpos_mode_balance_how'); ?></summary>
        <div class="rpos-balance-pay">
            <?php if ($rpos_mode['mop'] !== '') : ?><p><?php echo rpos_e($rpos_mode['mop']); ?></p><?php endif; ?>
            <?php if ($rpos_qr) : ?><img src="<?php echo rpos_e(rpos_url('login/pay_qr')); ?>" alt="<?php echo rpos_t('rpos_mode_balance_qr'); ?>" loading="lazy" decoding="async"><?php endif; ?>
        </div>
    </details>
    <?php endif; ?>
</div>
