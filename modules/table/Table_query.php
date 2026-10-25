<?php
/**
 * The SQL behind a list (RadOSPOS models' search() + get_found_rows(), as bootstrap-table called them with
 * search / sort / order / limit / offset). Plain PHP, no framework and no connection, so the rules are unit-tested:
 * - sorting only by the whitelisted columns (key => SQL expression); anything else falls back to the default sort
 *   (OSPOS passed the request's sort straight into ORDER BY);
 * - the search text is matched with LIKE '%text%' on each search column, OR-ed (CodeIgniter's like()/or_like()),
 *   with %, _ and the escape character itself escaped (ESCAPE '!', as CodeIgniter writes it), as bound parameters;
 * - paging: a page size from the allowed list (10/25/50/100, or the shop's lines_per_page), an offset that is a
 *   whole page and never past the last page.
 * Tables are written {items} and resolved by Db::sql() when the statement runs.
 */
final class Table_query
{
    /** bootstrap-table's page list, as RadOSPOS shows it */
    public const PAGE_SIZES = [10, 25, 50, 100];

    /** The longest search text taken (the widest searched column is varchar(255)) */
    public const SEARCH_MAX = 255;

    /** The name a paged list's FROM reads its page's keys from (spec 'paged') */
    public const PAGE = 'rpos_page';

    private string $select;
    private string $from;
    /** a lighter FROM for counting only (count_sql), or null: the list's own */
    private ?string $count_from;
    /** @var array{key: string, page_from: string, from: string, sortable: list<string>}|null */
    private ?array $paged;
    /** @var list<string> */
    private array $where;
    /** @var array<string, mixed> */
    private array $params;
    private ?string $group_by;
    /** @var array<string, string> */
    private array $sortable;
    /** @var list<string> */
    private array $search;
    /** @var array{0: string, 1: string} */
    private array $default_sort;
    private string $tiebreak;

    /**
     * @param array{
     *   select?: string, from: string, where?: list<string>, params?: array<string, mixed>, group_by?: string|null,
     *   sortable: array<string, string>, search?: list<string>, default_sort: array{0: string, 1: string},
     *   tiebreak?: string, count_from?: string|null,
     *   paged?: array{key: string, page_from: string, from: string, sortable: list<string>}|null
     * } $spec
     *   select: the SELECT list (default "*"); from: "FROM ..." without the word FROM, with {tables} and JOINs;
     *   where: conditions AND-ed (their :named values in params); sortable: request key => SQL expression;
     *   search: SQL expressions LIKE-searched; default_sort: [key of sortable, asc|desc]; tiebreak: a unique
     *   expression appended to every ORDER BY so pages never repeat or skip a row.
     *   count_from (optional): a FROM with the same rows as from (one per row of the list) that holds every column the
     *   where and search conditions name, without the figures only the page shows; count_sql reads it instead (Daily
     *   Sales: a year counted in 20 ms instead of adding up a year of lines, payments and taxes, 172 ms).
     *   paged (optional): one page in two steps, when the sort is one of its sortable keys: the page's keys (key, a
     *   column of both FROMs) from page_from (same rows as from, with every column the where, the search and those
     *   sorts name), with the list's WHERE, ORDER BY, LIMIT and OFFSET; then the page's rows from paged from, which
     *   reads the keys from Table_query::PAGE (a CTE) so it sums only those rows' figures. The same rows in the same
     *   order as one step (the keys are the ones that page shows; the order is the same ORDER BY on the same values).
     */
    public function __construct(array $spec)
    {
        if (empty($spec['from']) || empty($spec['sortable']) || empty($spec['default_sort'])) {
            throw new InvalidArgumentException('radiance-pos: a list needs from, sortable and default_sort');
        }
        $this->select = $spec['select'] ?? '*';
        $this->from = $spec['from'];
        $this->count_from = $spec['count_from'] ?? null;
        $this->paged = $spec['paged'] ?? null;
        $this->where = array_values($spec['where'] ?? []);
        $this->params = $spec['params'] ?? [];
        $this->group_by = $spec['group_by'] ?? null;
        $this->sortable = $spec['sortable'];
        $this->search = array_values($spec['search'] ?? []);
        [$key, $order] = $spec['default_sort'];
        if (!isset($this->sortable[$key])) {
            throw new InvalidArgumentException('radiance-pos: the default sort ' . $key . ' is not sortable');
        }
        $this->default_sort = [$key, self::order($order)];
        $this->tiebreak = $spec['tiebreak'] ?? '';
    }

    /**
     * The request as the list understands it: sort (a whitelisted key), order, search, limit, offset, page.
     * sorted: whether the person chose the sort (a header shows its arrow only then, as bootstrap-table)
     * @param array<string, mixed> $get the query string ($_GET)
     * @return array{sort: string, order: string, search: string, limit: int, offset: int, page: int, sorted: bool}
     */
    public function state(array $get, int $default_limit): array
    {
        $sort = is_string($get['sort'] ?? null) ? $get['sort'] : '';
        $sorted = isset($this->sortable[$sort]);
        if ($sorted) {
            $order = self::order(is_string($get['order'] ?? null) ? $get['order'] : 'asc');
        } else {
            [$sort, $order] = $this->default_sort;
        }
        $search = is_string($get['search'] ?? null) ? $get['search'] : '';
        if (mb_strlen($search) > self::SEARCH_MAX) {
            $search = mb_substr($search, 0, self::SEARCH_MAX);
        }

        return [
            'sort' => $sort,
            'order' => $order,
            'search' => $search,
            'limit' => self::limit($get['limit'] ?? null, $default_limit),
            'offset' => max(0, (int) (is_scalar($get['offset'] ?? null) ? $get['offset'] : 0)),
            'page' => 1,
            'sorted' => $sorted,
        ];
    }

    /**
     * The state with its offset put on a page boundary and inside the result (a filter that shrank the list
     * brings the person back to its last page, not to an empty one)
     * @param array{sort: string, order: string, search: string, limit: int, offset: int, page: int} $state
     * @return array{sort: string, order: string, search: string, limit: int, offset: int, page: int}
     */
    public static function clamp(array $state, int $total): array
    {
        $limit = max(1, $state['limit']);
        $last = max(1, (int) ceil($total / $limit));
        $page = min($last, intdiv(max(0, $state['offset']), $limit) + 1);
        $state['page'] = $page;
        $state['offset'] = ($page - 1) * $limit;

        return $state;
    }

    /** A page size from the list, else the shop's own (lines_per_page) when it is sensible, else 25 */
    public static function limit(mixed $requested, int $default_limit): int
    {
        $requested = is_scalar($requested) ? (int) $requested : 0;
        if (in_array($requested, self::PAGE_SIZES, true) || ($requested > 0 && $requested === $default_limit)) {
            return $requested;
        }

        return $default_limit > 0 && $default_limit <= 500 ? $default_limit : 25;
    }

    public static function order(string $order): string
    {
        return strtolower(trim($order)) === 'desc' ? 'desc' : 'asc';
    }

    /** '%text%' for LIKE ... ESCAPE '!', with %, _ and ! taken literally (CodeIgniter's escape_like_str) */
    public static function like(string $text): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
    }

    /**
     * WHERE for the state: the list's own conditions AND (search on any column)
     * @param array{search: string} $state
     * @return array{0: string, 1: array<string, mixed>} SQL ("" when none) and its parameters
     */
    public function where(array $state): array
    {
        $where = $this->where;
        $params = $this->params;
        if ($state['search'] !== '' && $this->search !== []) {
            $like = [];
            foreach ($this->search as $i => $expression) {
                $like[] = $expression . " LIKE :rpos_search_$i ESCAPE '!'";
                $params["rpos_search_$i"] = self::like($state['search']);
            }
            $where[] = '(' . implode(' OR ', $like) . ')';
        }

        return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $params];
    }

    /** @return array{0: string, 1: array<string, mixed>} the number of rows matching (Item::get_found_rows) */
    public function count_sql(array $state): array
    {
        [$where, $params] = $this->where($state);
        $from = $this->count_from ?? $this->from;
        if ($this->group_by !== null) {
            return ['SELECT COUNT(*) FROM (SELECT 1 FROM ' . $from . $where . ' GROUP BY ' . $this->group_by . ') rpos_count', $params];
        }

        return ['SELECT COUNT(*) FROM ' . $from . $where, $params];
    }

    /**
     * @param array{sort: string, order: string, search: string, limit: int, offset: int} $state
     * @param bool $all every matching row (the CSV export), not one page
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function rows_sql(array $state, bool $all = false): array
    {
        [$where, $params] = $this->where($state);
        $key = isset($this->sortable[$state['sort'] ?? '']) ? $state['sort'] : $this->default_sort[0];
        if (!$all && $this->paged !== null && $this->group_by === null && in_array($key, $this->paged['sortable'], true)) {
            $limit = ' LIMIT ' . max(1, (int) $state['limit']) . ' OFFSET ' . max(0, (int) $state['offset']);
            $page = 'SELECT ' . $this->paged['key'] . ' FROM ' . $this->paged['page_from'] . $where . ' ORDER BY ' . $this->order_by($state) . $limit;

            return ['WITH ' . self::PAGE . ' (' . $this->paged['key'] . ') AS MATERIALIZED (' . $page . ') SELECT ' . $this->select
                . ' FROM ' . $this->paged['from'] . $where . ' ORDER BY ' . $this->order_by($state), $params];
        }
        $sql = 'SELECT ' . $this->select . ' FROM ' . $this->from . $where;
        if ($this->group_by !== null) {
            $sql .= ' GROUP BY ' . $this->group_by;
        }
        $sql .= ' ORDER BY ' . $this->order_by($state);
        if (!$all) {
            // whole numbers checked above, written into the SQL (MySQL refuses quoted LIMIT values)
            $sql .= ' LIMIT ' . max(1, (int) $state['limit']) . ' OFFSET ' . max(0, (int) $state['offset']);
        }

        return [$sql, $params];
    }

    /** ORDER BY for the state: only a whitelisted expression, then the tiebreak */
    public function order_by(array $state): string
    {
        $key = isset($this->sortable[$state['sort'] ?? '']) ? $state['sort'] : $this->default_sort[0];
        $order = isset($this->sortable[$state['sort'] ?? '']) ? self::order((string) $state['order']) : $this->default_sort[1];
        $sql = $this->sortable[$key] . ' ' . strtoupper($order);
        if ($this->tiebreak !== '' && $this->tiebreak !== $this->sortable[$key]) {
            // equal values keep the order MySQL gave OSPOS's grouped rows: the key, ascending
            $sql .= ', ' . $this->tiebreak . ' ASC';
        }

        return $sql;
    }

    public function is_sortable(string $key): bool
    {
        return isset($this->sortable[$key]);
    }

    /** @return array{0: string, 1: string} */
    public function default_sort(): array
    {
        return $this->default_sort;
    }
}
