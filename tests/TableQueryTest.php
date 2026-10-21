<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * modules/table/Table_query.php: whitelisted sort, search escaping, paging. The SQL is also run on SQLite, so the
 * LIKE escaping is checked by what it finds, not only by the text it writes.
 */
require_once __DIR__ . '/../modules/table/Table_query.php';

final class TableQueryTest extends TestCase
{
    private function query(array $extra = []): Table_query
    {
        return new Table_query($extra + [
            'select' => 'p.id, p.name, p.price',
            'from' => '{products} p',
            'where' => ['p.deleted = :deleted'],
            'params' => ['deleted' => 0],
            'sortable' => ['id' => 'p.id', 'name' => 'p.name', 'price' => 'p.price', 'margin' => '(p.price - p.cost)'],
            'search' => ['p.name', 'p.code'],
            'default_sort' => ['id', 'asc'],
            'tiebreak' => 'p.id',
        ]);
    }

    public function test_a_whitelisted_sort_is_used_with_its_sql(): void
    {
        $q = $this->query();
        $state = $q->state(['sort' => 'margin', 'order' => 'DESC'], 25);
        $this->assertSame('margin', $state['sort']);
        $this->assertSame('desc', $state['order']);
        $this->assertTrue($state['sorted']);
        [$sql] = $q->rows_sql($state);
        $this->assertStringContainsString('ORDER BY (p.price - p.cost) DESC, p.id ASC', $sql);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badSorts(): array
    {
        return [
            'unknown column' => [['sort' => 'cost', 'order' => 'desc']],
            'sql in the column' => [['sort' => 'p.name; DROP TABLE x', 'order' => 'desc']],
            'the expression itself' => [['sort' => 'p.price', 'order' => 'asc']],
            'an array' => [['sort' => ['name'], 'order' => 'asc']],
            'nothing' => [[]],
        ];
    }

    #[DataProvider('badSorts')]
    public function test_anything_else_falls_back_to_the_default_sort(array $get): void
    {
        $q = $this->query();
        $state = $q->state($get, 25);
        $this->assertSame('id', $state['sort']);
        $this->assertSame('asc', $state['order']);
        $this->assertFalse($state['sorted']);
        [$sql] = $q->rows_sql($state);
        $this->assertStringEndsWith('ORDER BY p.id ASC LIMIT 25 OFFSET 0', $sql);
        $this->assertStringNotContainsString('DROP', $sql);
    }

    public function test_the_order_is_only_asc_or_desc(): void
    {
        $q = $this->query();
        [$sql] = $q->rows_sql($q->state(['sort' => 'name', 'order' => 'desc; DELETE FROM x'], 25));
        $this->assertStringContainsString('ORDER BY p.name ASC', $sql);
    }

    public function test_the_default_sort_must_be_sortable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->query(['default_sort' => ['cost', 'asc']]);
    }

    /** @return array<string, array{string, string}> */
    public static function likes(): array
    {
        return [
            'plain' => ['biogesic', '%biogesic%'],
            'percent is literal' => ['100%', '%100!%%'],
            'underscore is literal' => ['mg_5', '%mg!_5%'],
            'the escape character itself' => ['a!b', '%a!!b%'],
            'quotes stay as they are (bound)' => ["o'neil", "%o'neil%"],
        ];
    }

    #[DataProvider('likes')]
    public function test_search_text_is_escaped_for_like(string $text, string $pattern): void
    {
        $this->assertSame($pattern, Table_query::like($text));
    }

    public function test_search_is_bound_on_every_column_or_ed(): void
    {
        $q = $this->query();
        [$sql, $params] = $q->rows_sql($q->state(['search' => '50%'], 25));
        $this->assertStringContainsString("WHERE p.deleted = :deleted AND (p.name LIKE :rpos_search_0 ESCAPE '!' OR p.code LIKE :rpos_search_1 ESCAPE '!')", $sql);
        $this->assertSame(['deleted' => 0, 'rpos_search_0' => '%50!%%', 'rpos_search_1' => '%50!%%'], $params);
        [$count_sql, $count_params] = $q->count_sql($q->state(['search' => '50%'], 25));
        $this->assertSame("SELECT COUNT(*) FROM {products} p WHERE p.deleted = :deleted AND (p.name LIKE :rpos_search_0 ESCAPE '!' OR p.code LIKE :rpos_search_1 ESCAPE '!')", $count_sql);
        $this->assertSame($params, $count_params);
    }

    public function test_no_search_no_like(): void
    {
        $q = $this->query();
        [$sql, $params] = $q->rows_sql($q->state(['search' => ''], 25));
        $this->assertStringNotContainsString('LIKE', $sql);
        $this->assertSame(['deleted' => 0], $params);
    }

    public function test_a_long_search_is_cut_to_255_characters(): void
    {
        $state = $this->query()->state(['search' => str_repeat('ñ', 300)], 25);
        $this->assertSame(255, mb_strlen($state['search']));
    }

    /** @return array<string, array{mixed, int, int}> */
    public static function limits(): array
    {
        return [
            '10' => ['10', 25, 10],
            '25' => ['25', 10, 25],
            '50' => ['50', 10, 50],
            '100' => ['100', 10, 100],
            'not in the list' => ['7', 10, 10],
            'the shop setting itself' => ['30', 30, 30],
            'huge' => ['100000', 10, 10],
            'negative' => ['-5', 25, 25],
            'text' => ['all', 25, 25],
            'nothing' => [null, 10, 10],
            'a silly shop setting' => [null, 0, 25],
        ];
    }

    #[DataProvider('limits')]
    public function test_page_sizes(mixed $requested, int $shop, int $expected): void
    {
        $this->assertSame($expected, Table_query::limit($requested, $shop));
    }

    public function test_paging_puts_the_offset_on_a_page_and_inside_the_result(): void
    {
        $q = $this->query();
        $state = Table_query::clamp($q->state(['limit' => '25', 'offset' => '30'], 25), 1444);
        $this->assertSame(['offset' => 25, 'page' => 2], ['offset' => $state['offset'], 'page' => $state['page']]);
        // past the end (a filter shrank the list): the last page
        $state = Table_query::clamp($q->state(['limit' => '25', 'offset' => '5000'], 25), 1444);
        $this->assertSame(['offset' => 1425, 'page' => 58], ['offset' => $state['offset'], 'page' => $state['page']]);
        // nothing found: page 1
        $state = Table_query::clamp($q->state(['limit' => '10', 'offset' => '40'], 25), 0);
        $this->assertSame(['offset' => 0, 'page' => 1], ['offset' => $state['offset'], 'page' => $state['page']]);
        $state = Table_query::clamp($q->state(['offset' => '-20'], 10), 100);
        $this->assertSame(0, $state['offset']);
        [$sql] = $q->rows_sql(Table_query::clamp($q->state(['limit' => '50', 'offset' => '100'], 25), 1444));
        $this->assertStringEndsWith('LIMIT 50 OFFSET 100', $sql);
    }

    public function test_the_export_has_no_limit(): void
    {
        $q = $this->query();
        [$sql] = $q->rows_sql($q->state([], 25), true);
        $this->assertStringNotContainsString('LIMIT', $sql);
    }

    public function test_a_grouped_list_counts_its_groups(): void
    {
        $q = $this->query(['group_by' => 'p.id']);
        [$sql] = $q->count_sql($q->state([], 25));
        $this->assertSame('SELECT COUNT(*) FROM (SELECT 1 FROM {products} p WHERE p.deleted = :deleted GROUP BY p.id) rpos_count', $sql);
    }

    public function test_on_sqlite_like_finds_percent_and_underscore_literally(): void
    {
        $file = sys_get_temp_dir() . '/rpos-tablequery-' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $db = Db::connect('tablequery', ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
            $db->pdo()->exec('CREATE TABLE ospos_products (id INTEGER PRIMARY KEY, name TEXT NOT NULL, code TEXT, price INTEGER NOT NULL, cost INTEGER NOT NULL, deleted INTEGER NOT NULL DEFAULT 0)');
            foreach ([['ALCOHOL 70%', 'A70', 6000, 4000], ['ALCOHOL 700ML', 'A700', 9000, 7000], ['MG_TAB 5', 'M5', 500, 300], ['MGXTAB 5', 'MX5', 500, 250], ['VITAMIN C', null, 300, 100]] as [$name, $code, $price, $cost]) {
                $db->insert('products', ['name' => $name, 'code' => $code, 'price' => $price, 'cost' => $cost]);
            }
            $q = $this->query();
            $find = function (string $text) use ($db, $q): array {
                $state = Table_query::clamp($q->state(['search' => $text], 25), 99);
                [$sql, $params] = $q->rows_sql($state);

                return array_column($db->select($sql, $params), 'name');
            };
            $this->assertSame(['ALCOHOL 70%'], $find('70%'));
            $this->assertSame(['MG_TAB 5'], $find('g_t'));
            $this->assertSame(['ALCOHOL 70%', 'ALCOHOL 700ML'], $find('alcohol'), 'case-insensitive, as MySQL');
            $this->assertSame(['ALCOHOL 700ML'], $find('a700'), 'the second search column');
            $this->assertSame([], $find("'; DROP TABLE ospos_products; --"));
            $state = Table_query::clamp($q->state(['sort' => 'margin', 'order' => 'desc'], 25), 5);
            [$sql, $params] = $q->rows_sql($state);
            $this->assertSame(['ALCOHOL 70%', 'ALCOHOL 700ML', 'MGXTAB 5', 'MG_TAB 5', 'VITAMIN C'], array_column($db->select($sql, $params), 'name'), 'integer money sorts as numbers; equal margins by id');
            [$count_sql, $count_params] = $q->count_sql($q->state(['search' => 'tab'], 25));
            $this->assertSame(2, (int) $db->value($count_sql, $count_params));
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }
}
