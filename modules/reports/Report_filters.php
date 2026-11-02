<?php
/**
 * A report's inputs (ae31a81, C-044): which inputs a report has
 * (its kind), the order its URL carries them in, which of them the page shows, the defaults a bare link opens with
 * (today, the first choice of every list), and the URL of a report with given values. The URLs are the ones
 * the shops know: reports/summary_sales/2025-03-01/2025-03-31/complete/all/0.
 * values() reads a request's segments and checks each one; engine_params() turns them into the engine's params
 * (reports/README.md) as each Reports controller method passed them to its model. Plain PHP, unit-tested.
 */
final class Report_filters
{
    /** report_filter_layout(): the URL segments after the report name */
    public const LAYOUTS = [
        'date_only' => ['start', 'end', 'type', 'location', 'discount_type'],
        'sales' => ['start', 'end', 'type', 'location', 'discount_type'],
        'discounts' => ['start', 'end', 'type', 'location', 'discount_type'],
        'receivings' => ['start', 'end', 'type', 'location', 'discount_type'],
        'specific' => ['start', 'end', 'entity', 'type', 'discount_type'],
        'specific_discount' => ['start', 'end', 'entity', 'type', 'discount_type'],
        'customer' => ['start', 'end', 'entity', 'type', 'payment_type'],
        'inventory' => ['location', 'item_count'],
    ];

    /** report_filter_visible(): the inputs a person sees (the rest of the layout is carried as it is) */
    public const VISIBLE = [
        'date_only' => ['dates'],
        'sales' => ['dates', 'type', 'location'],
        'discounts' => ['dates', 'type', 'discount_type', 'location'],
        'receivings' => ['dates', 'type', 'location'],
        'specific' => ['dates', 'entity', 'type'],
        'specific_discount' => ['dates', 'entity', 'type', 'discount_type'],
        'customer' => ['dates', 'entity', 'type', 'payment_type'],
        'inventory' => ['location', 'item_count'],
    ];

    /** Reports::get_payment_type(): the Specific customer report's payment filter, with their language keys */
    public const PAYMENT_TYPES = ['all' => 'common_none_selected_text', 'cash' => 'sales_cash', 'due' => 'sales_due', 'check' => 'sales_check',
        'credit' => 'sales_credit', 'debit' => 'sales_debit', 'invoices' => 'sales_invoice'];

    /** Inventory_summary::getItemCountDropdownArray() */
    public const ITEM_COUNTS = ['all' => 'reports_all', 'zero_and_less' => 'reports_zero_and_less', 'more_than_zero' => 'reports_more_than_zero'];

    /** @return list<string> */
    public static function layout(string $kind): array
    {
        return self::LAYOUTS[$kind] ?? [];
    }

    /** @return list<string> */
    public static function visible(string $kind): array
    {
        return self::VISIBLE[$kind] ?? [];
    }

    /**
     * Reports::get_sale_type_options(): completed sales and returns, completed sales, quotes and work orders when
     * invoices (and work orders) are on, canceled, returns; the receivings report's own list
     * @param callable(string): string $line
     * @return array<string, string>
     */
    public static function type_options(string $kind, bool $invoice_enable, bool $work_order_enable, callable $line): array
    {
        if ($kind === 'receivings') {
            return ['all' => $line('reports_all'), 'receiving' => $line('reports_receivings'), 'returns' => $line('reports_returns'), 'requisitions' => $line('reports_requisitions')];
        }
        if (!in_array($kind, ['sales', 'discounts', 'specific', 'specific_discount', 'customer'], true)) {
            return [];
        }
        $options = ['complete' => $line('reports_complete'), 'sales' => $line('reports_completed_sales')];
        if ($invoice_enable) {
            $options['quotes'] = $line('reports_quotes');
            if ($work_order_enable) {
                $options['work_orders'] = $line('reports_work_orders');
            }
        }
        $options['canceled'] = $line('reports_canceled');
        $options['returns'] = $line('reports_returns');

        return $options;
    }

    /**
     * The location list (report_filter_options): "All" first, then the person's own locations in reverse order, as
     * array_reverse($locations + ['all' => ...], true) gives it
     * @param array<int, string> $allowed id => name
     * @return array<string, string>
     */
    public static function location_options(array $allowed, string $all): array
    {
        $locations = [];
        foreach ($allowed as $id => $name) {
            $locations[(string) $id] = $name;
        }
        $locations['all'] = $all;

        return array_reverse($locations, true);
    }

    /** The module whose location grants a report's location list follows (sales, receivings, or items for inventory) */
    public static function location_module(string $kind): ?string
    {
        return match ($kind) {
            'sales', 'discounts' => 'sales',
            'receivings' => 'receivings',
            'inventory' => 'items',
            default => null,
        };
    }

    /**
     * report_filter_today(): today as a date, or the whole day when the shop reports by date and time
     * @return array{0: string, 1: string}
     */
    public static function today(DateTimeImmutable $now, bool $date_and_time): array
    {
        $day = $now->format('Y-m-d');

        return $date_and_time ? [$day . ' 00:00:00', $day . ' 23:59:59'] : [$day, $day];
    }

    /**
     * report_filter_defaults(): today and the first choice of every list
     * @param array<string, array<string, string>> $options
     * @return array<string, string>
     */
    public static function defaults(string $kind, array $options, array $today, int $default_discount_type): array
    {
        $first = static fn (string $key, string $fallback): string => empty($options[$key]) ? $fallback : (string) array_key_first($options[$key]);

        return [
            'start' => $today[0],
            'end' => $today[1],
            'type' => $kind === 'date_only' ? '0' : ($kind === 'receivings' ? 'all' : 'complete'),
            'location' => 'all',
            'discount_type' => $kind === 'discounts' ? (string) $default_discount_type : '0',
            'entity' => $first('entity', '0'),
            'payment_type' => 'all',
            'item_count' => 'all',
        ];
    }

    /**
     * report_filter_url(): the report's path with these values, each segment URL-encoded; with "Include expenses" on
     * (#211, values['expenses'] '1') one more segment after the layout's, EXPENSES_SEGMENT (a report without it on keeps
     * the address it always had)
     */
    public static function path(string $report, string $kind, array $values): string
    {
        $segments = [];
        foreach (self::layout($kind) as $name) {
            $segments[] = rawurlencode((string) ($values[$name] ?? ''));
        }
        if (($values['expenses'] ?? '') === '1' && $segments !== []) {
            $segments[] = self::EXPENSES_SEGMENT;
        }

        return 'reports/' . $report . ($segments === [] ? '' : '/' . implode('/', $segments));
    }

    /** #211: the URL segment after a report's inputs that turns "Include expenses" on (reports/summary_sales/…/0/expenses) */
    public const EXPENSES_SEGMENT = 'expenses';

    /**
     * Whether a request's segments turn "Include expenses" on (#211): the segment right after the layout's is
     * EXPENSES_SEGMENT
     * @param list<string> $segments
     */
    public static function expenses_on(string $kind, array $segments): bool
    {
        $layout = self::layout($kind);

        return $layout !== [] && ($segments[count($layout)] ?? '') === self::EXPENSES_SEGMENT;
    }

    /**
     * The values of a request: the URL's segments over the defaults (a missing one keeps its default, as
     * views/reports/filters.php reads them), each checked. Returns the values, or the language key of what is
     * wrong: a date that is not a date (rpos_reports_bad_date), a stock location the person does not hold
     * (rpos_reports_location_refused). Other values go to the engine as sent (an unknown sale
     * type means every sale there); ids and numbers must be whole numbers, the lists' own choices only.
     * @param list<string> $segments the URL segments after the report name (raw, still URL-encoded)
     * @param array<string, string> $defaults
     * @param array<string, array<string, string>> $options
     * @return array{values: array<string, string>, error: ?string}
     */
    public static function values(string $kind, array $segments, array $defaults, array $options, bool $date_and_time): array
    {
        $values = $defaults;
        foreach (self::layout($kind) as $i => $name) {
            $segment = $segments[$i] ?? null;
            if ($segment !== null && $segment !== '') {
                $values[$name] = rawurldecode($segment);
            }
        }
        if (in_array('start', self::layout($kind), true)) {
            foreach (['start', 'end'] as $name) {
                $values[$name] = self::date_value($values[$name], $date_and_time, $name === 'end');
                if ($values[$name] === null) {
                    return ['values' => $defaults, 'error' => 'rpos_reports_bad_date'];
                }
            }
        }
        if (in_array('location', self::layout($kind), true) && $values['location'] !== 'all' && !isset($options['location'][$values['location']])) {
            return ['values' => $defaults, 'error' => 'rpos_reports_location_refused'];
        }
        if (!preg_match('/^[a-z_0-9]{1,32}$/', $values['type'])) {
            $values['type'] = $defaults['type'];
        }
        $values['discount_type'] = $values['discount_type'] === '1' ? '1' : '0';
        if (!ctype_digit($values['entity']) || strlen($values['entity']) > 10) {
            return ['values' => $defaults, 'error' => 'rpos_reports_bad_input'];
        }
        if (!isset(self::PAYMENT_TYPES[$values['payment_type']])) {
            $values['payment_type'] = 'all';
        }
        if (!isset(self::ITEM_COUNTS[$values['item_count']])) {
            $values['item_count'] = 'all';
        }

        return ['values' => $values, 'error' => null];
    }

    /**
     * A date segment: YYYY-MM-DD, or with the shop reporting by date and time also YYYY-MM-DD HH:MM:SS (a bare date
     * is the start or the end of that day there)
     */
    public static function date_value(string $text, bool $date_and_time, bool $end): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $date_and_time ? $text . ($end ? ' 23:59:59' : ' 00:00:00') : $text;
        }
        if ($date_and_time && preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/', $text, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) ($m[6] ?? 0) < 60) {
            return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?? '00');
        }

        return null;
    }

    /**
     * The engine's params for a report (reports/README.md), as each Reports controller method built its model's
     * $inputs: Summary payments always every location and completed sales; My Dashboard the dates only; Item ratings
     * "now" for its 7- and 30-day windows
     * @param array<string, string> $values
     * @return array<string, mixed>
     */
    public static function engine_params(string $report, string $kind, array $values, string $now): array
    {
        $dates = ['start_date' => $values['start'], 'end_date' => $values['end']];

        return match (true) {
            $report === 'summary_payments' => $dates + ['sale_type' => 'complete', 'location_id' => 'all'],
            $report === 'summary_dashboards' => $dates,
            $report === 'summary_expenses_categories', $report === 'graphical_summary_expenses_categories' => $dates + ['sale_type' => $values['type']],
            $report === 'graphical_summary_payments' => $dates + ['sale_type' => $values['type'], 'location_id' => $values['location']],
            $kind === 'discounts' => $dates + ['sale_type' => $values['type'], 'location_id' => $values['location'], 'discount_type' => (int) $values['discount_type']],
            $kind === 'sales', $kind === 'date_only' => $dates + ['sale_type' => $values['type'], 'location_id' => $values['location']],
            $kind === 'receivings' => $dates + ['receiving_type' => $values['type'], 'location_id' => $values['location']],
            $report === 'specific_customer' => $dates + ['customer_id' => (int) $values['entity'], 'sale_type' => $values['type'], 'payment_type' => $values['payment_type']],
            $report === 'specific_employee' => $dates + ['employee_id' => (int) $values['entity'], 'sale_type' => $values['type']],
            $report === 'specific_supplier' => $dates + ['supplier_id' => (int) $values['entity'], 'sale_type' => $values['type']],
            $report === 'specific_discount' => $dates + ['discount' => (int) $values['entity'], 'sale_type' => $values['type'], 'discount_type' => (int) $values['discount_type']],
            $report === 'inventory_rating' => ['location_id' => $values['location'], 'item_count' => $values['item_count'], 'now' => $now],
            $kind === 'inventory' => ['location_id' => $values['location'], 'item_count' => $values['item_count']],
            default => [],
        };
    }
}
