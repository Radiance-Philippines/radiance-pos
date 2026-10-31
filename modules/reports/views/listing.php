<?php
/*
 * The Reports page by subject (#187; owner, 2026-10-31: "its hard to navigate the reports"; his choice in the dialog:
 * "By subject"): a "Find a report" box, then a tile per subject (Sales, Items & stock, People, Money out, Taxes & BIR,
 * Report_catalog::subjects), each report ONCE as a row with a chip for each view it has (Graph, Table, Detail, each with
 * its icon); a row with one view is itself the link. The links are the ones Report_catalog::listing gives this person,
 * so nothing opens here that did not open before. Taxes & BIR also holds the BIR forms (#74, Bir_catalog::listing) and
 * the activity log BIR may ask to see (#97, "BIR records (not filed)" and its line). A tile with nothing this person may
 * open is not drawn; nothing at all: why, and who turns reports on.
 * Bento (Report_catalog::bento, public/css/rpos-reports.css 7.): the whole width, laptop three columns, tablet two,
 * phone one, rows 48 px and more on a phone. The search hides the rows (and tiles) without every typed word, in this
 * language or in English, 300 ms after the last key; Escape clears it (public/js/rpos-reports.js).
 * A person who sees only their own sales (#96, $own_only) reads why first.
 */
use Radiance\Lang;

$icons = ['graph' => 'chart-column', 'table' => 'th', 'detail' => 'list'];
$words = ['graph' => 'rpos_reports_view_graph', 'table' => 'rpos_reports_view_table', 'detail' => 'rpos_reports_view_detail'];
// a line in English too (the search finds a report by its English name in any language)
$english = static function (string $key): string {
    foreach (['rpos_reports', 'reports', 'rpos_bir', 'rpos_activity'] as $file) {
        if (($text = Lang::in('en-US', $file, $key)) !== $key) {
            return $text;
        }
    }

    return '';
};
// what the search box matches a row by: its names (and the subject's) in this language and in English
$find = static function (array $keys, array $texts = []) use ($english): string {
    $all = $texts;
    foreach ($keys as $key) {
        if ($key === '') {
            continue;
        }
        $line = Lang::line($key);
        $all[] = $line === $key ? '' : $line;
        $all[] = $english($key);
    }

    return implode(' | ', array_values(array_unique(array_filter($all, static fn (string $t): bool => $t !== ''))));
};
$label = static fn (array $row): string => $row['label'] !== '' && Lang::line($row['label']) !== $row['label'] ? Lang::line($row['label']) : $row['text'];
// a view's chip: a link, or (a row with one view, itself the link) its mark
$chip = static function (string $view, int $at, string $name, ?string $href) use ($icons, $words): string {
    $face = rpos_icon($icons[$view]) . '<span class="rpos-rx-chip-word">' . rpos_t($words[$view]) . '</span>';
    if ($href === null) {
        return '<span class="rpos-rx-chip rpos-rx-chip-' . $view . ' rpos-rx-at-' . $at . '">' . $face . '</span>';
    }

    return '<a class="rpos-rx-chip rpos-rx-chip-' . $view . ' rpos-rx-at-' . $at . '" href="' . rpos_e($href) . '">'
        . '<span class="tw-sr-only">' . rpos_e($name) . ': </span>' . $face . '</a>';
};
$any = $subjects !== [];
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-reports.css'); ?>">
<div class="rpos-rx" id="rpos-reports-listing" data-rpos-rx>
    <?php if (!empty($own_only)) : ?>
    <p class="tw-alert tw-alert-info rpos-reports-own rpos-rx-note" role="note"><?php echo rpos_icon('info-sign') . rpos_t('rpos_reports_own_sales_note'); ?></p>
    <?php endif; ?>

    <?php if ($any) : ?>
    <div class="rpos-rx-top">
        <div class="rpos-rx-find" role="search">
            <label class="tw-sr-only" for="rpos-reports-find"><?php echo rpos_t('rpos_reports_find'); ?></label>
            <span class="glyphicon glyphicon-search" aria-hidden="true"></span>
            <input type="search" id="rpos-reports-find" class="tw-input" autocomplete="off" spellcheck="false" placeholder="<?php echo rpos_t('rpos_reports_find'); ?>"
                aria-controls="rpos-rx-grid" aria-describedby="rpos-rx-found" data-rpos-rx-find>
            <button type="button" class="rpos-rx-clear" data-rpos-rx-clear hidden aria-label="<?php echo rpos_t('rpos_reports_find_clear'); ?>" title="<?php echo rpos_t('rpos_reports_find_clear'); ?>"><?php echo rpos_icon('x'); ?></button>
        </div>
        <p class="tw-sr-only" id="rpos-rx-found" aria-live="polite" data-rpos-rx-found data-one="<?php echo rpos_t('rpos_reports_find_one'); ?>" data-many="<?php echo rpos_t('rpos_reports_find_many', '%n'); ?>"></p>
    </div>

    <div class="rpos-rx-grid" id="rpos-rx-grid" data-rpos-rx-grid>
        <?php foreach ($subjects as $tile) :
            $subject = $tile['subject'];
            $title = Lang::line($tile['title']);
            $slots = array_flip($tile['slots']);
            $classes = implode(' ', ['rpos-rx-tile', 'rpos-rx-tile-' . $subject, ...($bento[$subject] ?? [])]);
            ?>
        <section class="<?php echo $classes; ?>" id="rpos-reports-<?php echo $subject; ?>" aria-labelledby="rpos-rx-t-<?php echo $subject; ?>"
            data-rpos-rx-tile data-find="<?php echo rpos_e($find([$tile['title']])); ?>" style="--rx-slots: <?php echo max(1, count($slots)); ?>">
            <header class="rpos-rx-head">
                <?php echo rpos_module_icon($tile['icon'], '', 'rpos-rx-mark'); ?>
                <h2 class="rpos-rx-title" id="rpos-rx-t-<?php echo $subject; ?>"><?php echo rpos_e($title); ?></h2>
            </header>

            <?php if ($tile['rows'] !== []) : ?>
            <ul class="rpos-rx-rows" style="--rx-cols: <?php echo count($tile['rows']); ?>">
                <?php foreach ($tile['rows'] as $row) :
                    $name = $label($row);
                    $hint = $row['hint'] !== '' && Lang::line($row['hint']) !== $row['hint'] ? Lang::line($row['hint']) : '';
                    $data = rpos_e($find([$row['label'], ...$row['aliases']], [$name]));
                    $one = count($row['views']) === 1;
                    $text = '<span class="rpos-rx-name"><span class="rpos-rx-label">' . rpos_e($name) . '</span>'
                        . ($hint !== '' ? '<span class="rpos-rx-hint">' . rpos_e($hint) . '</span>' : '') . '</span>';
                    $chips = '';
                    foreach ($row['views'] as $view => $report) {
                        $chips .= $chip($view, $slots[$view] + 1, $name, $one ? null : rpos_url('reports/' . $report));
                    }
                    ?>
                <?php if ($one) : ?>
                <li class="rpos-rx-row is-link" data-rpos-rx-row data-find="<?php echo $data; ?>"><a class="rpos-rx-link" href="<?php echo rpos_e(rpos_url('reports/' . reset($row['views']))); ?>"><?php echo $text; ?><span class="rpos-rx-chips" aria-hidden="true"><?php echo $chips; ?></span></a></li>
                <?php else : ?>
                <li class="rpos-rx-row" data-rpos-rx-row data-find="<?php echo $data; ?>"><?php echo $text; ?><span class="rpos-rx-chips"><?php echo $chips; ?></span></li>
                <?php endif; ?>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if ($tile['bir'] !== []) : /* the BIR forms (#74, owner 2026-10-25: "add BIR Forms"), each a link into reports/bir */ ?>
            <div class="rpos-rx-part" id="rpos-reports-bir" data-rpos-rx-part>
                <h3 class="rpos-rx-sub"><?php echo rpos_icon('file-text') . rpos_t('rpos_reports_bir_forms'); ?></h3>
                <ul class="rpos-rx-rows" style="--rx-cols: <?php echo count($tile['bir']); ?>">
                    <?php foreach ($tile['bir'] as [$path, $key]) : ?>
                    <li class="rpos-rx-row is-link" data-rpos-rx-row data-find="<?php echo rpos_e($find([$key, 'rpos_reports_bir_forms'])); ?>"><a class="rpos-rx-link" href="<?php echo rpos_e(rpos_url('reports/' . $path)); ?>"><span class="rpos-rx-name"><span class="rpos-rx-label"><?php echo rpos_t($key); ?></span></span><?php echo rpos_icon('chevron-right'); ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <?php if ($tile['records']) : /* the audit trail BIR may ask to see (#97), apart from the forms that are filed (owner, 2026-10-26: "yes seperate"); the Settings grant or "super" */ ?>
            <div class="rpos-rx-part" id="rpos-reports-bir-records" data-rpos-rx-part>
                <h3 class="rpos-rx-sub"><?php echo rpos_icon('lock') . rpos_t('rpos_bir_records'); ?></h3>
                <ul class="rpos-rx-rows" style="--rx-cols: 1">
                    <li class="rpos-rx-row is-link has-hint" data-rpos-rx-row data-find="<?php echo rpos_e($find(['rpos_activity_title', 'rpos_bir_records'])); ?>"><a class="rpos-rx-link" href="<?php echo rpos_e(rpos_url('activity_log')); ?>" id="rpos-reports-activity"><span class="rpos-rx-name"><span class="rpos-rx-label"><?php echo rpos_t('rpos_activity_title'); ?></span><span class="rpos-rx-hint"><?php echo rpos_t('rpos_bir_records_help'); ?></span></span><?php echo rpos_icon('chevron-right'); ?></a></li>
                </ul>
            </div>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
    </div>

    <div class="rpos-rx-state rpos-rx-nomatch" data-rpos-rx-nomatch hidden>
        <span class="rpos-rx-state-mark" aria-hidden="true"><?php echo rpos_icon('search'); ?></span>
        <p class="rpos-rx-state-title" data-rpos-rx-nomatch-title data-line="<?php echo rpos_t('rpos_reports_find_none', '%s'); ?>"></p>
        <p class="rpos-rx-state-text"><?php echo rpos_t('rpos_reports_find_none_help'); ?></p>
        <button type="button" class="rpos-rx-btn rpos-rx-state-action" data-rpos-rx-clear><?php echo rpos_icon('rotate-ccw') . rpos_t('rpos_reports_find_all'); ?></button>
    </div>
    <?php else : /* nothing this person may open: why, and who turns reports on (the owner, or themselves in Employees) */ ?>
    <div class="rpos-rx-state rpos-rx-empty" role="status">
        <span class="rpos-rx-state-mark" aria-hidden="true"><?php echo rpos_icon('lock'); ?></span>
        <p class="rpos-rx-state-title"><?php echo rpos_t('rpos_reports_none_title'); ?></p>
        <p class="rpos-rx-state-text"><?php echo rpos_t('rpos_reports_none_text') . ' ' . rpos_e($who); ?></p>
        <?php if (!empty($employees)) : ?>
        <a class="tw-btn tw-btn-primary rpos-rx-state-action" href="<?php echo rpos_e(rpos_url('employees')); ?>"><?php echo rpos_icon('users') . rpos_t('rpos_reports_none_employees'); ?></a>
        <?php else : ?>
        <a class="rpos-rx-btn rpos-rx-state-action" href="<?php echo rpos_e(rpos_url('home')); ?>"><?php echo rpos_icon('home') . rpos_t('rpos_reports_none_home'); ?></a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<script src="<?php echo rpos_asset('js/rpos-reports.js'); ?>" defer></script>
