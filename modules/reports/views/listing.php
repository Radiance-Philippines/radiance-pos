<?php
/*
 * The Reports page (RadOSPOS views/reports/listing.php, the same classes so the Radiance CSS draws it the same way):
 * Graphical Reports, Summary Reports, Detailed Reports and, with reports_inventory, Inventory Reports, each a card of
 * links (Report_catalog::listing). Tablets: two cards per row; phones: two 48 px links per row inside each card.
 * Under Detailed Reports, the BIR card (#74, owner 2026-10-25: "add BIR Forms"): the forms this person's report grants
 * open (Bir_catalog::listing), each a link into reports/bir.
 */
$col = 'tw-relative tw-min-h-px tw-px-[15px] md:tw-float-left md:tw-w-1/3 tablet:tw-w-1/2';
$links = 'tw-listgroup phone:tw-grid phone:tw-grid-cols-2 phone:[&>a]:tw-m-0 phone:[&>a]:tw-flex phone:[&>a]:tw-min-h-[48px] phone:[&>a]:tw-items-center phone:[&>a]:!tw-rounded-none phone:[&>a]:tw-border-0 phone:[&>a]:tw-border-b phone:[&>a]:tw-px-3 phone:[&>a]:tw-py-2 phone:[&>a]:tw-text-sm phone:[&>a]:tw-leading-tight phone:[&>a:nth-child(odd)]:tw-border-r';
$panel = 'tw-card phone:tw-overflow-hidden';
$head = 'tw-card-header tw-card-header-primary';
$card = static function (string $icon, string $title_key, array $items) use ($panel, $head, $links): string {
    $html = '<div class="' . $panel . '"><div class="' . $head . '"><h3 class="tw-card-title"><span class="glyphicon glyphicon-' . $icon . '">&nbsp;</span>' . rpos_t($title_key) . '</h3></div>'
        . '<div class="' . $links . '">';
    foreach ($items as [$report, $label]) {
        $html .= '<a class="tw-listgroup-item" href="' . rpos_e(rpos_url('reports/' . $report)) . '">' . rpos_e($label) . '</a>';
    }

    return $html . '</div></div>';
};
?>
<div class="tw-row mobile:tw-mx-0 tablet:tw-flex tablet:tw-flex-wrap tablet:before:tw-hidden tablet:after:tw-hidden" id="rpos-reports-listing">
    <div class="<?php echo $col; ?>">
        <?php echo $card('stats', 'reports_graphical_reports', $groups['graphical']); ?>
    </div>

    <div class="<?php echo $col; ?>">
        <?php echo $card('list', 'reports_summary_reports', $groups['summary']); ?>
    </div>

    <div class="<?php echo $col; ?>">
        <?php echo $card('list-alt', 'reports_detailed_reports', $groups['detailed']); ?>
        <?php if ($groups['inventory'] !== null) : ?>
            <?php echo $card('book', 'reports_inventory_reports', $groups['inventory']); ?>
        <?php endif; ?>
        <?php if (!empty($bir)) : ?>
            <div class="<?php echo $panel; ?>" id="rpos-reports-bir"><div class="<?php echo $head; ?>"><h3 class="tw-card-title"><span class="glyphicon glyphicon-file">&nbsp;</span><?php echo rpos_t('rpos_bir_reports'); ?></h3></div>
                <div class="<?php echo $links; ?>">
                    <?php foreach ($bir as [$path, $key]) : ?>
                        <a class="tw-listgroup-item" href="<?php echo rpos_e(rpos_url('reports/' . $path)); ?>"><?php echo rpos_t($key); ?></a>
                    <?php endforeach; ?>
                    <?php if (!empty($activity_log)) : /* BIR's printed audit trail (#97): the Settings grant or "super" */ ?>
                        <a class="tw-listgroup-item" href="<?php echo rpos_e(rpos_url('activity_log')); ?>" id="rpos-reports-activity"><?php echo rpos_t('rpos_activity_title'); ?></a>
                    <?php endif; ?>
                </div>
            </div>
        <?php elseif (!empty($activity_log)) : ?>
            <div class="<?php echo $panel; ?>"><div class="<?php echo $head; ?>"><h3 class="tw-card-title"><span class="glyphicon glyphicon-lock">&nbsp;</span><?php echo rpos_t('rpos_activity_title'); ?></h3></div>
                <div class="<?php echo $links; ?>"><a class="tw-listgroup-item" href="<?php echo rpos_e(rpos_url('activity_log')); ?>" id="rpos-reports-activity"><?php echo rpos_t('rpos_activity_title'); ?></a></div>
            </div>
        <?php endif; ?>
    </div>
</div>
