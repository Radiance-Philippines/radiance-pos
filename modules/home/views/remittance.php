<?php
/*
 * My Remittance (RadOSPOS views/home/remittance.php): the person's name, today's total per branch (Remittance), and
 * today's sales one payment row each (Recent Sales: the receipt link "POS 123", Amount Due, Amount Tendered, Change
 * Due). The same markup and classes; the two tables get ids of their own (RadOSPOS gave both id="table" inside
 * id="table_holder", which a list page behind the dialog also uses).
 * $person first/last name, $branches (Home_remittance::branches), $sales (Home_remittance::sales), amounts in centavos.
 */
use Radiance\Money;

?>
<div class="tab-content" data-rpos-home="remittance">
    <div class="tab-pane fade in active" id="dashboard_view">
        <fieldset>
            <div class="form-group tw-form-stack form-group-sm tw-form-group-sm">
                <label for="name" class="tw-col-2"><?= rpos_t('radiance_remittance_name') ?></label>
                <div class="tw-col-10">
                    <div class="input-group tw-input-group">
                        <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-user"></span></span>
                        <input type="text" name="name" value="<?= rpos_e($person['first_name'] . ' ' . $person['last_name']) ?>" id="name" class="tw-input tw-input-sm" readonly>
                    </div>
                </div>
            </div>
        </fieldset>
        <fieldset>
            <div class="form-group tw-form-stack form-group-sm tw-form-group-sm">
                <div class="tw-col-12">
                    <div id="remittance_branches_holder">
                        <table id="remittance_branches" class="tw-data-table tw-data-table-striped">
                            <caption><?= rpos_t('radiance_remittance') ?></caption>
                            <tr>
                                <th><?= rpos_t('radiance_remittance_branch') ?></th>
                                <th><?= rpos_t('radiance_remittance_amount') ?></th>
                            </tr>
                            <?php if ($branches === []) : /* an empty table says so (owner, 2026-10-23) */ ?>
                            <tr class="radiance-empty-row"><td colspan="2"><?= rpos_t('radiance_no_records') ?></td></tr>
                            <?php endif; ?>
                            <?php foreach ($branches as $rpos_branch) : ?>
                            <tr>
                                <td><?= rpos_e($rpos_branch['location_name']) ?></td>
                                <td><?= rpos_e(Money::format($rpos_branch['sale_price'])) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
            </div>
        </fieldset>
        <fieldset>
            <div class="form-group tw-form-stack form-group-sm tw-form-group-sm">
                <div class="tw-col-12">
                    <div id="remittance_sales_holder">
                        <table id="remittance_sales" class="tw-data-table tw-data-table-striped">
                            <caption><?= rpos_t('radiance_recent_sales') ?></caption>
                            <tr>
                                <th>ID</th>
                                <th><?= rpos_t('sales_amount_due') ?></th>
                                <th><?= rpos_t('sales_amount_tendered') ?></th>
                                <th><?= rpos_t('sales_change_due') ?></th>
                            </tr>
                            <?php if ($sales === []) : ?>
                            <tr class="radiance-empty-row"><td colspan="4"><?= rpos_t('radiance_no_records') ?></td></tr>
                            <?php endif; ?>
                            <?php foreach ($sales as $rpos_sale) : ?>
                            <tr>
                                <td><a href="<?= rpos_e(rpos_url('sales/receipt/' . $rpos_sale['sale_id'])) ?>">POS <?= (int) $rpos_sale['sale_id'] ?></a></td>
                                <td><?= rpos_e(Money::format($rpos_sale['amount_due'])) ?></td>
                                <td><?= rpos_e(Money::format($rpos_sale['amount_tendered'])) ?></td>
                                <td><?= rpos_e(Money::format($rpos_sale['change_due'])) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
            </div>
        </fieldset>
    </div>
</div>
