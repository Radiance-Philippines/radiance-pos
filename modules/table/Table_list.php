<?php
use Radiance\Lang;
/**
 * A list screen's table, drawn on the server: bootstrap-table's markup and classes, so the built Radiance CSS draws
 * them.
 * HTMX asks for the rows (search, sort, page, page size, filters); ts/rpos-table.ts adds what has to run in
 * the browser (column chooser, select-all, sticky header, phone cards, dropdowns, date range). modules/table/README.md
 * has the API.
 */
final class Table_list
{
    /** The export menu, in its order and wording (bootstrap-table export's TYPE_NAME, the same in every language) */
    public const EXPORT_TYPES = ['json' => 'JSON', 'xml' => 'XML', 'csv' => 'CSV', 'txt' => 'TXT', 'sql' => 'SQL', 'excel' => 'MS-Excel', 'pdf' => 'PDF'];

    private string $id;
    private string $url;
    private Table_query $query;
    private string $key;
    /** @var array<string, array<string, mixed>> */
    private array $columns;
    /** @var callable|null */
    private $card_line;
    /** @var callable|null */
    private $prepare;
    private bool $selectable;
    /** a phone card is the name and one scan line (card_line), its actions in a bottom sheet (ts/rpos-table.ts) */
    private bool $compact_cards;
    private string $no_rows;
    /** the request narrows the list (a filter, a tab, dates, a branch): empty means "nothing matches", never "none yet" */
    private bool $filtered;
    /** the next step when there is nothing yet (#156): the module's buttons (New, Import) and its tutorial */
    private string $next;
    private string $clear_url;
    private int $page_size;
    private string $storage_key;
    private string $export_name;

    /** @param array<string, mixed> $definition see modules/table/README.md */
    public function __construct(array $definition)
    {
        $this->id = (string) ($definition['id'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $this->id)) {
            throw new InvalidArgumentException('radiance-pos: a list id is lowercase letters, digits and _');
        }
        if (!($definition['query'] ?? null) instanceof Table_query) {
            throw new InvalidArgumentException('radiance-pos: a list needs its Table_query');
        }
        $this->url = (string) ($definition['url'] ?? '');
        $this->query = $definition['query'];
        $this->key = (string) ($definition['key'] ?? 'id');
        $this->card_line = $definition['card_line'] ?? null;
        $this->prepare = $definition['prepare'] ?? null;
        $this->selectable = (bool) ($definition['selectable'] ?? true);
        $this->compact_cards = (bool) ($definition['compact_cards'] ?? false);
        $this->no_rows = (string) ($definition['no_rows'] ?? '');
        $this->filtered = (bool) ($definition['filtered'] ?? false);
        $this->next = (string) ($definition['next'] ?? '');
        $this->clear_url = (string) ($definition['clear_url'] ?? preg_replace('#/search$#', '', $this->url));
        $this->page_size = (int) ($definition['page_size'] ?? 25);
        $this->storage_key = (string) ($definition['storage_key'] ?? '');
        $this->export_name = (string) ($definition['export_name'] ?? '');
        $this->columns = [];
        foreach ($definition['columns'] ?? [] as $field => $column) {
            $title = (string) ($column['title'] ?? '');
            $column['title'] = $title;
            $column['action'] = (bool) ($column['action'] ?? ($title === ''));
            $column['sortable'] = !$column['action'] && ($column['sortable'] ?? $this->query->is_sortable((string) $field)) && $this->query->is_sortable((string) $field);
            $column['switchable'] = (bool) ($column['switchable'] ?? !$column['action']);
            $column['card'] = $column['card'] ?? ($column['action'] ? 'action' : null);
            $column['class'] = (string) ($column['class'] ?? ($column['action'] ? 'print_hide' : ''));
            if (!isset($column['value'])) {
                $source = (string) ($column['field'] ?? $field);
                $column['value'] = static fn (array $row): string => rpos_e(isset($row[$source]) ? (string) $row[$source] : '');
            }
            $this->columns[(string) $field] = $column;
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * The rows for a request: the state (clamped into the result), one page of rows, the number matching
     * @param object $db modules/db Db
     * @return array{state: array{sort: string, order: string, search: string, limit: int, offset: int, page: int}, rows: list<array<string, mixed>>, total: int}
     */
    public function fetch(object $db, array $get): array
    {
        $state = $this->query->state($get, $this->page_size);
        [$count_sql, $count_params] = $this->query->count_sql($state);
        $total = (int) $db->value($count_sql, $count_params);
        $state = Table_query::clamp($state, $total);
        $rows = [];
        if ($total > 0) {
            [$sql, $params] = $this->query->rows_sql($state);
            $rows = $db->select($sql, $params);
            if ($this->prepare !== null) {
                $rows = ($this->prepare)($rows);
            }
        }

        return ['state' => $state, 'rows' => $rows, 'total' => $total];
    }

    /**
     * The whole list: toolbar (the module's own #toolbar, the columns and export menus, the search box), the table and
     * its pagination. $toolbar is the module's HTML (buttons, filters), drawn inside the list's form so every filter
     * is sent with every request.
     */
    public function render(string $toolbar, array $result): string
    {
        $id = $this->id;
        $state = $result['state'];
        ob_start(); ?>
<div class="bootstrap-table bootstrap3 rpos-table" id="<?= $id ?>-table" data-rpos-table="<?= $id ?>" data-storage-key="<?= rpos_e($this->storage_key) ?>">
    <form class="fixed-table-toolbar" id="<?= $id ?>-query" action="<?= rpos_e($this->url) ?>" method="get"<?= $this->hx([], false) ?> hx-trigger="change[!target.dataset.rposLocal], rpos-table-refresh from:body" data-rpos-table-form autocomplete="off">
        <div class="bs-bars pull-left"><?= $toolbar ?></div>
        <div class="columns columns-right btn-group pull-right">
            <div class="keep-open btn-group" title="<?= rpos_t('tables_columns') ?>">
                <button class="btn btn-default btn-sm dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="<?= rpos_t('tables_columns') ?>" title="<?= rpos_t('tables_columns') ?>">
                    <i class="glyphicon glyphicon-th icon-th"></i>
                    <span class="caret"></span>
                </button>
                <ul class="dropdown-menu" role="menu">
                    <?php $n = 0; foreach ($this->columns as $field => $column) : $n++; if (!$column['switchable']) { continue; } ?>
                    <li class="dropdown-item-marker" role="menuitem"><label><input type="checkbox" data-field="<?= rpos_e($field) ?>" data-rpos-local="1" value="<?= $n ?>" checked="checked"> <span><?= rpos_e($column['title']) ?></span></label></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php if ($this->export_name !== '') : ?>
            <?php /* bootstrap-table's export button: the page's rows, made in the browser (ts/rpos-export.ts) */ ?>
            <div class="export btn-group" data-rpos-export-name="<?= rpos_e($this->export_name) ?>">
                <button class="btn btn-default btn-sm dropdown-toggle" aria-label="<?= rpos_t('rpos_table_export') ?>" data-toggle="dropdown" type="button" title="<?= rpos_t('rpos_table_export_data') ?>" aria-haspopup="true" aria-expanded="false">
                    <i class="glyphicon glyphicon-export icon-share"></i>
                    <span class="caret"></span>
                </button>
                <ul class="dropdown-menu" role="menu">
                    <?php foreach (self::EXPORT_TYPES as $type => $label) : ?>
                    <li role="menuitem" data-type="<?= $type ?>"><a href="#" data-rpos-export-type="<?= $type ?>"><?= $label ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
        </div>
        <div class="pull-right search input-group">
            <input class="form-control input-sm search-input" type="search" name="search" value="<?= rpos_e($state['search']) ?>" placeholder="<?= rpos_t('common_search') ?>" aria-label="<?= rpos_t('common_search') ?>" autocomplete="off" spellcheck="false" data-rpos-local="1"
               <?= $this->hx(['offset' => '0'], true) ?> hx-trigger="input changed delay:300ms">
        </div>
        <?= $this->state_inputs($state, false) ?>
    </form>
    <?= $this->body($result) ?>
    <div class="clearfix"></div>
</div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * The attributes of every request the list makes: GET its url, replace its body, one request at a time (a newer
     * one cancels the one still running), the loading veil on the table; $vals override the form's own values
     * @param array<string, string> $vals
     */
    private function hx(array $vals, bool $include_form): string
    {
        $id = $this->id;

        return ' hx-get="' . rpos_e($this->url) . '" hx-target="#' . $id . '-body" hx-swap="outerHTML"'
            . ' hx-sync="#' . $id . '-table:replace" hx-indicator="#' . $id . '-table"'
            . ($include_form ? ' hx-include="#' . $id . '-query"' : '')
            . ($vals !== [] ? ' hx-vals="' . rpos_e((string) json_encode($vals)) . '"' : '');
    }

    /**
     * A row action or a button that opens a record dialog (class="modal-dlg" links): GET $url into the
     * slide-over dialog (ts/rpos-dialog.ts), titled $title; $buttons are the footer buttons
     * (['submit' => label, 'new' => label]; none = a Close button), as data-btn-* attributes.
     * $inner is HTML (an icon, or the button's text). $loading names the skeleton the dialog shows while it loads when
     * it is not a form's fields: rows (a table), board (the Notice board), tables (My Remittance), or two of them one
     * under the other ("fields+rows": the stock card); ts/rpos-motion.ts
     * @param array<string, string> $buttons
     */
    /**
     * An empty list says what to do next (#156; found by the sweep #151, the owner's dialog 2026-10-28): narrowed by a
     * search or a filter, "Nothing matches" with a way back to the whole list (never "No X yet" when a filter is what
     * returned nothing); with nothing there yet, the list's own words and its next step (New, Import, its tutorial)
     */
    private function empty_html(array $state): string
    {
        if ($this->filtered || trim((string) ($state['search'] ?? '')) !== '') {
            return '<div class="rpos-table-empty"><span>' . rpos_t('rpos_table_nothing_matches') . '</span>'
                . ($this->clear_url !== '' ? '<a class="tw-btn tw-btn-default tw-btn-sm" href="' . rpos_e($this->clear_url) . '">' . rpos_icon('remove') . rpos_t('rpos_table_clear') . '</a>' : '') . '</div>';
        }

        return '<div class="rpos-table-empty"><span>' . rpos_e($this->no_rows) . '</span>' . $this->next . '</div>';
    }

    /**
     * An empty list's next steps (#156): a button for each [url, label, dialog title or null for a page link], then the
     * first tutorial about the page the person may watch (core/Tutorials::on_page); '' when there is none
     * @param list<array{0: string, 1: string, 2: ?string}> $actions
     */
    public static function next(array $actions, object $db, int $person_id, string $module): string
    {
        $html = '';
        foreach ($actions as [$url, $label, $dialog]) {
            $icon = rpos_icon(str_contains($url, 'import') ? 'import' : ($dialog === null ? 'arrow-right' : 'plus'));
            $html .= $dialog !== null
                ? self::dialog_link($url, $dialog, $icon . rpos_e($label), ['submit' => \Radiance\Lang::line('common_submit')], 'a', 'modal-dlg tw-btn tw-btn-primary tw-btn-sm')
                : '<a class="tw-btn tw-btn-primary tw-btn-sm" href="' . rpos_e($url) . '">' . $icon . rpos_e($label) . '</a>';
        }
        foreach (\Radiance\Tutorials::on_page($db, $person_id, $module) as $id) {
            \Radiance\Lang::load('rpos_tutorials');
            $title = \Radiance\Lang::line(\Radiance\Tutorials::key($id) . '_title');
            $html .= self::dialog_link(rpos_url('tutorials/show/' . $id), $title, rpos_icon('play') . rpos_e($title), [], 'a', 'modal-dlg tw-btn tw-btn-default tw-btn-sm');
            break;
        }

        return $html;
    }

    public static function dialog_link(string $url, string $title, string $inner, array $buttons = [], string $tag = 'a', string $class = 'modal-dlg', string $loading = ''): string
    {
        $attributes = ' class="' . rpos_e($class) . '" title="' . rpos_e($title) . '" data-rpos-dialog'
            . ' hx-get="' . rpos_e($url) . '" hx-target="#rpos-dialog-message" hx-swap="innerHTML" hx-indicator="this"'
            . (preg_match('/^(fields|rows|cards|board|tables)(\+(fields|rows|cards|board|tables))?$/', $loading) === 1 ? ' data-rpos-loading="' . $loading . '"' : '');
        foreach ($buttons as $name => $label) {
            $attributes .= ' data-btn-' . preg_replace('/[^a-z]/', '', (string) $name) . '="' . rpos_e($label) . '"';
        }

        return $tag === 'a'
            ? '<a href="' . rpos_e($url) . '"' . $attributes . '>' . $inner . '</a>'
            : '<button type="button"' . $attributes . '>' . $inner . '</button>';
    }

    /**
     * bootstrap-table's loading overlay over a list's or a report's rows while HTMX fetches a page, a sort or a
     * search: grey shimmering bars shaped like the table (phones: like the cards) instead of the bare "Loading,
     * please wait..." (owner, 2026-10-24: skeletons for lists, reports and dialogs). The text stays for screen readers.
     */
    public static function loading_overlay(int $rows = 8): string
    {
        $widths = [[10, 34, 18, 14, 12], [8, 42, 14, 18, 10], [12, 28, 20, 12, 16], [9, 38, 16, 16, 12]];
        $bars = static function (array $row): string {
            $out = '';
            foreach ($row as $width) {
                $out .= '<span class="rpos-skeleton-bar" style="width: ' . $width . '%"></span>';
            }

            return $out;
        };
        $html = '<div class="fixed-table-loading table table-bordered table-hover" aria-hidden="true"><div class="rpos-skeleton">'
            . '<div class="rpos-skeleton-head">' . $bars([8, 20, 14, 12, 10]) . '</div>';
        for ($i = 0; $i < $rows; $i++) {
            $html .= '<div class="rpos-skeleton-row">' . $bars($widths[$i % count($widths)]) . '</div>';
        }

        return $html . '</div><span class="loading-wrap"><span class="loading-text">' . rpos_t('tables_loading') . '</span>'
            . '<span class="animation-wrap"><span class="animation-dot"></span></span></span></div>';
    }

    /**
     * A toolbar date range: bootstrap-daterangepicker 2.1.27 (alwaysShowCalendars): the "01/01/2010 - 10/21/2026" field opens the preset ranges with Apply / Cancel under
     * them, and beside them the start and end boxes over two linked month calendars (2010-01-01 to today; a shop
     * reporting by date and time also gets the hour / minute / second selects). ts/rpos-table.ts draws the
     * calendars with the plugin's own markup and classes, so its CSS (public/css/lib/daterangepicker.css) and the
     * Radiance rules in tailwind.css style them. Sends start_date and end_date (YYYY-MM-DD, or with
     * $time_format "YYYY-MM-DD HH:MM:SS") with the list's requests.
     * @param array<string, array{0: string, 1: string}> $ranges label (already in the person's language) => [from, to]
     * @param array{local?: bool, aria?: string, width?: string|null} $options local: the hidden start / end do not refresh a
     *        list by themselves (the reports page reloads instead); aria: the field's label; width: the field's CSS width (180px; null for none)
     */
    public static function date_range(string $start, string $end, array $ranges, string $date_format, string $time_format = '', array $options = []): string
    {
        $with_time = $time_format !== '';
        $show = static function (string $value) use ($date_format, $time_format, $with_time): string {
            $date = DateTimeImmutable::createFromFormat($with_time ? '!Y-m-d H:i:s' : '!Y-m-d', $value);

            return $date ? $date->format($with_time ? $date_format . ' ' . $time_format : $date_format) : $value;
        };
        $local = !empty($options['local']) ? ' data-rpos-local="1"' : '';
        $width_value = array_key_exists('width', $options) ? $options['width'] : '180px';
        $width = $width_value !== null ? ' style="width: ' . rpos_e($width_value) . ';"' : '';
        // the calendar's names are English in every language
        $months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $days = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];
        $html = '<div class="rpos-daterange dropdown" data-rpos-daterange data-format="' . rpos_e($date_format) . '"'
            . ($with_time ? ' data-time-format="' . rpos_e($time_format) . '"' : '')
            . ' data-min="2010-01-01" data-max="' . date('Y-m-d') . '" data-first-day="' . (int) Lang::line('datepicker_weekstart') . '"'
            . ' data-months="' . rpos_e(json_encode($months)) . '" data-days="' . rpos_e(json_encode($days)) . '">'
            . '<input type="text" name="daterangepicker" value="' . rpos_e($show($start) . ' - ' . $show($end)) . '" class="tw-input tw-input-sm" id="daterangepicker"' . $width . ' readonly data-toggle="dropdown" data-rpos-local="1" aria-haspopup="true" aria-expanded="false" aria-label="' . rpos_e($options['aria'] ?? Lang::line('rpos_table_date_range')) . '">'
            . '<input type="hidden" name="start_date" value="' . rpos_e($start) . '" data-rpos-start' . $local . '>'
            . '<input type="hidden" name="end_date" value="' . rpos_e($end) . '" data-rpos-end' . $local . '>'
            . '<div class="dropdown-menu daterangepicker rpos-daterange-menu ltr show-calendar opensright"><div class="ranges"><ul class="rpos-daterange-ranges">';
        foreach ($ranges as $label => [$from, $to]) {
            $active = $from === $start && $to === $end ? ' class="active"' : '';
            $html .= '<li' . $active . '><button type="button" data-start="' . rpos_e($from) . '" data-end="' . rpos_e($to) . '" data-label="' . rpos_e($show($from) . ' - ' . $show($to)) . '">' . rpos_e($label) . '</button></li>';
        }
        $html .= '<li><button type="button" data-rpos-custom>' . rpos_t('datepicker_custom') . '</button></li></ul>'
            . '<div class="range_inputs"><button type="button" class="applyBtn btn tw-btn tw-btn-sm tw-btn-success" disabled data-rpos-apply>' . rpos_icon('ok') . rpos_t('datepicker_apply') . '</button> '
            . '<button type="button" class="cancelBtn btn tw-btn tw-btn-sm tw-btn-default" data-rpos-cancel>' . rpos_icon('remove') . rpos_t('datepicker_cancel') . '</button></div></div>';
        foreach (['left' => 'datepicker_from', 'right' => 'datepicker_to'] as $side => $label) {
            $html .= '<div class="calendar ' . $side . '" data-rpos-side="' . $side . '"><div class="daterangepicker_input">'
                . '<input class="input-mini form-control tw-input" type="text" value="" autocomplete="off" data-rpos-local="1" data-rpos-box="' . $side . '" aria-label="' . rpos_t($label) . '">'
                . '<i class="glyphicon glyphicon-calendar" aria-hidden="true"></i>'
                . ($with_time ? '<div class="calendar-time"><div data-rpos-time="' . $side . '"></div><i class="glyphicon glyphicon-time" aria-hidden="true"></i></div>' : '')
                . '</div><div class="calendar-table"></div></div>';
        }

        return $html . '</div></div>';
    }

    /**
     * A toolbar multi-select (bootstrap-select's "[Select]" with show-tick, "count > 1"): ticks posted as
     * $name[] with the list's requests
     * @param array<string, string> $options value => label
     * @param list<string> $selected
     */
    /** A list's record status (the owner's table standard; 2026-11-08: "yung mga deleted na checkbox pa tanggal paki gaya ng
     * soft deletes mechanism"): Active (not deleted, the default), Archived (deleted: Delete moves a row there, Restore
     * brings it back) or All. Nothing is ever deleted for good; the deleted column is as it always was. */
    public const STATUSES = ['active', 'archived', 'all'];

    /** The status a request asks for, Active when none or unknown */
    public static function status(array $get): string
    {
        $status = $get['status'] ?? 'active';

        return is_string($status) && in_array($status, self::STATUSES, true) ? $status : 'active';
    }

    /** The WHERE part of a status on a table's deleted column; null for All */
    public static function status_where(string $status, string $column): ?string
    {
        return match ($status) {
            'archived' => $column . ' = 1',
            'all' => null,
            default => $column . ' = 0',
        };
    }

    /**
     * The Active / Archived / All control of a list's toolbar: radios inside the list's form, so a change reloads the list
     * (rpos-table.css shows Delete on Active rows, Restore on Archived ones: [data-rpos-archive], [data-rpos-restore])
     */
    public static function status_control(string $status): string
    {
        $html = '<div class="rpos-status" role="radiogroup" aria-label="' . rpos_e(\Radiance\Lang::line('rpos_table_status')) . '" data-rpos-status>';
        foreach (self::STATUSES as $s) {
            $html .= '<label class="rpos-status-option"><input type="radio" name="status" value="' . $s . '"' . ($s === $status ? ' checked' : '') . '>'
                . '<span>' . rpos_e(\Radiance\Lang::line('rpos_table_status_' . $s)) . '</span></label>';
        }

        return $html . '</div>';
    }

    public static function multiselect(string $name, string $id, array $options, array $selected, string $none_text): string
    {
        $chosen = array_values(array_filter(array_keys($options), static fn ($v): bool => in_array((string) $v, $selected, true)));
        $label = count($chosen) === 0 ? $none_text : (count($chosen) === 1 ? $options[$chosen[0]] : str_replace('{0}', (string) count($chosen), \Radiance\Lang::line('rpos_table_selected_count')));
        $html = '<div class="dropdown bootstrap-select show-tick show-menu-arrow bs3 fit-width rpos-multiselect" data-rpos-multiselect data-none="' . rpos_e($none_text) . '" data-count="' . rpos_e(\Radiance\Lang::line('rpos_table_selected_count')) . '">'
            . '<button type="button" class="btn dropdown-toggle btn-default btn-sm' . ($chosen === [] ? ' bs-placeholder' : '') . '" data-toggle="dropdown" aria-haspopup="listbox" aria-expanded="false" data-id="' . rpos_e($id) . '" title="' . rpos_e($label) . '">'
            . '<div class="filter-option"><div class="filter-option-inner"><div class="filter-option-inner-inner">' . rpos_e($label) . '</div></div></div><span class="bs-caret"><span class="caret"></span></span></button>'
            . '<div class="dropdown-menu"><ul class="dropdown-menu inner" role="listbox" aria-multiselectable="true" id="' . rpos_e($id) . '">';
        foreach ($options as $value => $text) {
            $on = in_array((string) $value, $selected, true);
            // bootstrap-select's option: the tick (glyphicon-ok) before the text, shown on a chosen line only
            $html .= '<li class="' . ($on ? 'selected' : '') . '"><label class="rpos-option"><input type="checkbox" name="' . rpos_e($name) . '[]" value="' . rpos_e((string) $value) . '"' . ($on ? ' checked' : '') . '><span class="glyphicon glyphicon-ok check-mark" aria-hidden="true"></span><span class="text">' . rpos_e($text) . '</span></label></li>';
        }

        return $html . '</ul></div></div>';
    }

    /** The hidden sort / order / page size / offset the next request sends (replaced after each one) */
    public function state_inputs(array $state, bool $oob): string
    {
        $id = $this->id;

        return '<div id="' . $id . '-state" hidden' . ($oob ? ' hx-swap-oob="true"' : '') . '>'
            . '<input type="hidden" name="sort" value="' . rpos_e(!empty($state['sorted']) ? $state['sort'] : '') . '">'
            . '<input type="hidden" name="order" value="' . rpos_e($state['order']) . '">'
            . '<input type="hidden" name="limit" value="' . (int) $state['limit'] . '">'
            . '<input type="hidden" name="offset" value="' . (int) $state['offset'] . '">'
            . '</div>';
    }

    /** The part a request replaces: the table, its pagination, and (out of band) the state the form keeps */
    public function body(array $result, bool $with_state = false): string
    {
        $id = $this->id;
        $state = $result['state'];
        $rows = $result['rows'];
        $total = $result['total'];
        $visible_columns = count($this->columns) + ($this->selectable ? 1 : 0);
        ob_start(); ?>
<div id="<?= $id ?>-body" class="rpos-table-body" data-total="<?= (int) $total ?>">
    <div class="fixed-table-container" style="padding-bottom: 0px;">
        <div class="fixed-table-body">
            <?= self::loading_overlay() ?>
            <table id="<?= $id ?>-grid" class="table-striped table-bordered table table-hover" data-rpos-grid<?= $this->compact_cards ? ' data-rpos-compact' : '' ?>>
                <thead>
                    <tr>
                        <?php if ($this->selectable) : ?>
                        <th class="bs-checkbox print_hide" style="width: 36px; " data-field="checkbox"><div class="th-inner "><label><input name="btSelectAll" type="checkbox" data-rpos-select-all aria-label="<?= rpos_t('tables_all') ?>"><span></span></label></div><div class="fht-cell"></div></th>
                        <?php endif; ?>
                        <?php foreach ($this->columns as $field => $column) : ?>
                        <?= $this->header_cell($field, $column, $state) ?>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                    <tr class="no-records-found"><td colspan="<?= $visible_columns ?>"><?= $this->empty_html($state) ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $index => $row) : ?>
                    <?php $key = rpos_e((string) ($row[$this->key] ?? '')); ?>
                    <tr data-index="<?= (int) $index ?>" data-uniqueid="<?= $key ?>">
                        <?php if ($this->selectable) : ?>
                        <td class="bs-checkbox print_hide" style="width: 36px; " data-card="select"><label><input data-index="<?= (int) $index ?>" name="ids[]" value="<?= $key ?>" type="checkbox" aria-label="<?= $key ?>"><span></span></label></td>
                        <?php endif; ?>
                        <?php foreach ($this->columns as $field => $column) : ?>
                        <td class="<?= rpos_e($column['class']) ?>" data-col="<?= rpos_e($field) ?>"<?= $column['card'] !== null ? ' data-card="' . rpos_e((string) $column['card']) . '"' : ' data-label="' . rpos_e($column['title']) . '"' ?>><?= ($column['value'])($row) ?></td>
                        <?php endforeach; ?>
                        <?php if ($this->card_line !== null) : ?>
                        <td class="rpos-card-line" data-card="line" aria-hidden="true"><?= ($this->card_line)($row) ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?= $this->pagination($state, $total) ?>
</div>
<?= $with_state ? $this->state_inputs($state, true) : '' ?>
        <?php

        return (string) ob_get_clean();
    }

    private function header_cell(string $field, array $column, array $state): string
    {
        $classes = 'th-inner ' . ($column['sortable'] ? 'sortable both' : '');
        $aria = '';
        $attributes = '';
        if ($column['sortable']) {
            $current = !empty($state['sorted']) && $state['sort'] === $field;
            if ($current) {
                $classes .= ' ' . $state['order'];
                $aria = ' aria-sort="' . ($state['order'] === 'desc' ? 'descending' : 'ascending') . '"';
            }
            // the first click sorts ascending, the next one flips it (bootstrap-table's sortOrder)
            $next = $current && $state['order'] === 'asc' ? 'desc' : 'asc';
            $attributes = ' role="button" tabindex="0"' . $this->hx(['sort' => $field, 'order' => $next, 'offset' => '0'], true) . ' hx-trigger="click, keydown[key==\'Enter\'||key==\' \']"';
        }

        return '<th class="' . rpos_e($column['class']) . '" data-field="' . rpos_e($field) . '" data-col="' . rpos_e($field) . '"' . $aria . '>'
            . '<div class="' . rpos_e(trim($classes)) . '"' . $attributes . '>' . rpos_e($column['title']) . '</div><div class="fht-cell"></div></th>';
    }

    /**
     * "Showing 1 to 25 of 1444 rows", the page size menu, the page links (bootstrap-table's own layout); hidden under a
     * list with no rows, as bootstrap-table hides it ("when data is empty, hide the pagination")
     */
    public function pagination(array $state, int $total): string
    {
        return self::pager($state, $total, fn (int $offset, string $extra = ''): string => ' href="#"' . $this->hx(['offset' => (string) $offset] + ($extra !== '' ? ['limit' => $extra] : []), true));
    }

    /**
     * pagination()'s bar for a screen that is not a Table_list (the stock card, Orders > Low stock: #119): the same
     * markup, sizes and page links; $link(offset, limit or '') gives a link's attributes (its href and how it loads)
     * @param array{limit: int, offset: int, page: int} $state Table_query::clamp()'s
     * @param callable(int, string): string $link
     */
    public static function pager(array $state, int $total, callable $link): string
    {
        $limit = max(1, (int) $state['limit']);
        $page = (int) $state['page'];
        $pages = max(1, (int) ceil($total / $limit));
        $from = $total === 0 ? 0 : $state['offset'] + 1;
        $to = min($total, $state['offset'] + $limit);
        $info = str_replace(['{0}', '{1}', '{2}'], [(string) $from, (string) $to, (string) $total], \Radiance\Lang::line('tables_page_from_to'));
        [$before, $after] = array_pad(explode('{0}', \Radiance\Lang::line('tables_rows_per_page'), 2), 2, '');
        $sizes = self::page_sizes($limit, $total);
        ob_start(); ?>
    <?php /* no display of its own under rows: the one its CSS gives (widgets.css stacks
             it in a centred column on a phone) */ ?>
    <div class="fixed-table-pagination"<?= $total === 0 ? ' style="display: none;"' : '' ?>>
        <div class="pull-left pagination-detail">
            <span class="pagination-info"><?= rpos_e($info) ?></span>
            <?php /* the page-size button always shows (even "25 rows per page" with 4 rows); its menu only
                     offers the sizes the rows need */ ?>
            <div class="page-list"><?= rpos_e($before) ?><div class="btn-group dropdown dropup">
                <button class="btn btn-default btn-sm dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                    <span class="page-size"><?= $limit ?></span>
                    <span class="caret"></span>
                </button>
                <ul class="dropdown-menu" role="menu">
                    <?php foreach ($sizes as $size) : ?>
                    <li role="menuitem" class="<?= $size === $limit ? 'active' : '' ?>"><a<?= $link(0, (string) $size) ?>><?= $size ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div><?= rpos_e($after) ?></div>
        </div>
        <?php if ($pages > 1) : ?>
        <div class="pull-right pagination">
            <ul class="pagination pagination-sm">
                <?php /* paginationLoop: the previous page of the first page is the last one, and the other way round */ ?>
                <li class="page-item page-pre"><a class="page-link" aria-label="previous page"<?= $link((($page - 2 + $pages) % $pages) * $limit) ?>>‹</a></li>
                <?php foreach (self::pages($page, $pages) as $i => $item) : ?>
                    <?php if ($item === '...') : ?>
                <li class="page-item <?= $i < array_search($page, self::pages($page, $pages), true) ? 'page-first-separator' : 'page-last-separator' ?> disabled"><a class="page-link" aria-label="" href="#" tabindex="-1">...</a></li>
                    <?php else : ?>
                <li class="page-item<?= $item === $page ? ' active' : '' ?>"><a class="page-link" aria-label="to page <?= $item ?>"<?= $item === $page ? ' aria-current="page"' : '' ?><?= $link(($item - 1) * $limit) ?>><?= $item ?></a></li>
                    <?php endif; ?>
                <?php endforeach; ?>
                <li class="page-item page-next"><a class="page-link" aria-label="next page"<?= $link(($page % $pages) * $limit) ?>>›</a></li>
            </ul>
        </div>
        <?php endif; ?>
    </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * The page size menu: 10 / 25 / 50 / 100 (and the shop's lines_per_page when it is another number), cut as
     * bootstrap-table's smartDisplay cuts its pageList: a size shows when it is the first, or the one before it is
     * smaller than the number of rows (4 rows: 10; 30 rows: 10 25 50; 1444 rows: all four)
     * @return list<int>
     */
    public static function page_sizes(int $limit, int $total): array
    {
        $sizes = Table_query::PAGE_SIZES;
        if (!in_array($limit, $sizes, true)) {
            $sizes[] = $limit;
            sort($sizes);
        }
        $shown = [];
        foreach ($sizes as $i => $size) {
            if ($i === 0 || $sizes[$i - 1] < $total) {
                $shown[] = $size;
            }
        }

        return $shown;
    }

    /**
     * The page links bootstrap-table draws (initPagination with paginationSuccessivelySize 5,
     * paginationPagesBySide 1): page 1 of 58 is 1 2 3 4 5 ... 58; page 30 is 1 ... 29 30 31 ... 58
     * @return list<int|string> page numbers, '...' for a gap
     */
    public static function pages(int $page, int $total_pages, int $successive = 5, int $by_side = 1): array
    {
        $page = max(1, min($page, max(1, $total_pages)));
        if ($total_pages < $successive) {
            $from = 1;
            $to = $total_pages;
        } else {
            $from = $page - $by_side;
            $to = $from + ($by_side * 2);
        }
        if ($page < ($successive - 1)) {
            $to = $successive;
        }
        if ($successive > $total_pages - $from) {
            $from = $from - ($successive - ($total_pages - $from)) + 1;
        }
        $from = max(1, $from);
        $to = min($total_pages, $to);
        $items = [];
        if ($from > 1) {
            $max = $by_side >= $from ? $from - 1 : $by_side;
            for ($i = 1; $i <= $max; $i++) {
                $items[] = $i;
            }
            if (($from - 1) === $max + 1) {
                $items[] = $from - 1;
            } elseif (($from - 1) > $max) {
                $items[] = '...';
            }
        }
        for ($i = $from; $i <= $to; $i++) {
            $items[] = $i;
        }
        if ($total_pages > $to) {
            $min = $total_pages - ($by_side - 1);
            if ($to >= $min) {
                $min = $to + 1;
            }
            if (($to + 1) === $min - 1) {
                $items[] = $to + 1;
            } elseif ($min > ($to + 1)) {
                $items[] = '...';
            }
            for ($i = $min; $i <= $total_pages; $i++) {
                $items[] = $i;
            }
        }

        return $items;
    }
}
