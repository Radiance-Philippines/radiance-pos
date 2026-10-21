<?php
use PHPUnit\Framework\TestCase;

final class DbSqlTest extends TestCase
{
    public function test_table_names_get_the_shop_prefix(): void
    {
        $this->assertSame('SELECT * FROM `ospos_sales` s JOIN `ospos_sales_items` i ON i.sale_id = s.sale_id', Db::sql('SELECT * FROM {sales} s JOIN {sales_items} i ON i.sale_id = s.sale_id'));
    }

    public function test_a_bad_table_name_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Db::table('sales; DROP TABLE x');
    }
}
