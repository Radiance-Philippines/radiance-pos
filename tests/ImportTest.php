<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The MySQL -> SQLite copy (tools/import-mysql.php, tools/schema-from-mysql.php): DECIMAL text <-> scaled INTEGER is
 * exact string arithmetic, the MySQL type map, and the table prefix read from the database. No database is opened.
 */
require_once __DIR__ . '/../tools/import-mysql.php';

final class ImportTest extends TestCase
{
    /** @return array<string, array{string, int, int}> MySQL text, scale, scaled integer */
    public static function decimals(): array
    {
        return [
            'money' => ['12.50', 2, 1250],
            'whole' => ['12', 2, 1200],
            'one decimal' => ['12.5', 2, 1250],
            'negative below one' => ['-0.50', 2, -50],
            'negative' => ['-1234.56', 2, -123456],
            'zero' => ['0.00', 2, 0],
            'negative zero' => ['-0.00', 2, 0],
            'one centavo' => ['0.01', 2, 1],
            'minus one centavo' => ['-0.01', 2, -1],
            'leading zeros' => ['007.10', 2, 710],
            'largest DECIMAL(15,2)' => ['9999999999999.99', 2, 999999999999999],
            'smallest DECIMAL(15,2)' => ['-9999999999999.99', 2, -999999999999999],
            'quantity' => ['1.000', 3, 1000],
            'thousandth' => ['0.001', 3, 1],
            'negative quantity' => ['-2.500', 3, -2500],
            'DECIMAL(7,3)' => ['9999.999', 3, 9999999],
            'tax percent' => ['12.0000', 4, 120000],
            'tax amount' => ['1.0715', 4, 10715],
            'negative tax' => ['-0.0001', 4, -1],
            'scale 0' => ['42', 0, 42],
            'not floats: 2.675' => ['2.675', 3, 2675],
            'not floats: 0.1 + 0.2' => ['0.30', 2, 30],
            'trailing zeros beyond the scale are exact' => ['12.500', 2, 1250],
            'just inside 64 bits' => ['92233720368547758.07', 2, PHP_INT_MAX],
        ];
    }

    #[DataProvider('decimals')]
    public function test_decimal_text_becomes_the_exact_scaled_integer(string $text, int $scale, int $scaled): void
    {
        $this->assertSame($scaled, rpos_decimal_to_scaled($text, $scale));
        $this->assertSame((string) $scaled, rpos_decimal_to_scaled_string($text, $scale));
    }

    /** @return array<string, array{int, int, string}> scaled integer, scale, MySQL's text */
    public static function scaledBack(): array
    {
        return [
            'money' => [1250, 2, '12.50'],
            'negative below one' => [-50, 2, '-0.50'],
            'one centavo' => [1, 2, '0.01'],
            'minus one centavo' => [-1, 2, '-0.01'],
            'zero, scale 2' => [0, 2, '0.00'],
            'zero, scale 3' => [0, 3, '0.000'],
            'quantity' => [2500, 3, '2.500'],
            'tax amount' => [10715, 4, '1.0715'],
            'ten-thousandth' => [5, 4, '0.0005'],
            'negative tax' => [-123456, 4, '-12.3456'],
            'scale 0' => [-42, 0, '-42'],
            'largest DECIMAL(15,2)' => [999999999999999, 2, '9999999999999.99'],
            'PHP_INT_MAX' => [PHP_INT_MAX, 2, '92233720368547758.07'],
            'PHP_INT_MIN' => [PHP_INT_MIN, 2, '-92233720368547758.08'],
        ];
    }

    #[DataProvider('scaledBack')]
    public function test_a_scaled_integer_reads_back_as_mysql_writes_it(int $scaled, int $scale, string $text): void
    {
        $this->assertSame($text, rpos_scaled_to_decimal($scaled, $scale));
        $this->assertSame($text, rpos_scaled_to_decimal((string) $scaled, $scale));
    }

    public function test_round_trip_is_exact_for_every_scale_and_sign(): void
    {
        mt_srand(20261021);
        foreach ([0, 2, 3, 4] as $scale) {
            for ($i = 0; $i < 2000; $i++) {
                $int = (string) mt_rand(0, 9999999999);
                $frac = '';
                for ($d = 0; $d < $scale; $d++) {
                    $frac .= (string) mt_rand(0, 9);
                }
                $text = (mt_rand(0, 1) === 1 ? '-' : '') . $int . ($scale > 0 ? '.' . $frac : '');
                if (trim($text, '-0.') === '') {
                    $text = ltrim($text, '-'); // MySQL never writes -0.00
                }
                $this->assertSame($text, rpos_scaled_to_decimal(rpos_decimal_to_scaled($text, $scale), $scale), $text);
            }
        }
    }

    public function test_digit_strings_go_beyond_64_bits_for_sums(): void
    {
        $this->assertSame('123456789012345678901234', rpos_decimal_to_scaled_string('1234567890123456789012.34', 2));
        $this->assertSame('-1234567890123456789012.34', rpos_scaled_to_decimal('-123456789012345678901234', 2));
    }

    /** @return array<string, array{string, int, ?int}> */
    public static function refused(): array
    {
        return [
            'a third decimal at scale 2' => ['12.345', 2, null],
            'a fifth decimal at scale 4' => ['0.00001', 4, null],
            'any decimal at scale 0' => ['1.5', 0, null],
            'a non-zero digit after zeros' => ['12.5001', 2, null],
            'more digits than DECIMAL(15,2)' => ['12345678901234.00', 2, 15],
            'more digits than DECIMAL(7,3)' => ['10000.000', 3, 7],
            'past 64 bits' => ['92233720368547758.08', 2, null],
            'far past 64 bits' => ['-100000000000000000000', 0, null],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_value_that_would_need_rounding_or_does_not_fit_is_refused(string $text, int $scale, ?int $precision): void
    {
        $this->expectException(RangeException::class);
        rpos_decimal_to_scaled($text, $scale, $precision);
    }

    /** @return array<string, array{string}> */
    public static function notDecimals(): array
    {
        return [
            'empty' => [''],
            'word' => ['abc'],
            'exponent' => ['1e5'],
            'leading space' => [' 12.50'],
            'trailing newline' => ["12.50\n"],
            'plus sign' => ['+12.50'],
            'bare point' => ['.5'],
            'trailing point' => ['12.'],
            'comma' => ['1,234.50'],
            'two points' => ['1.2.3'],
            'double minus' => ['--1'],
        ];
    }

    #[DataProvider('notDecimals')]
    public function test_anything_but_plain_decimal_text_is_refused(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        rpos_decimal_to_scaled($text, 2);
    }

    public function test_scaled_back_refuses_what_is_not_an_integer(): void
    {
        $this->expectException(InvalidArgumentException::class);
        rpos_scaled_to_decimal('12.5', 2);
    }

    public function test_mysql_integers_are_exact_and_never_wrap(): void
    {
        $this->assertSame(0, rpos_int_from_mysql('0'));
        $this->assertSame(42, rpos_int_from_mysql('00042')); // zerofill
        $this->assertSame(-1, rpos_int_from_mysql('-1'));
        $this->assertSame(4294967295, rpos_int_from_mysql('4294967295')); // int unsigned
        $this->assertSame(PHP_INT_MAX, rpos_int_from_mysql('9223372036854775807'));
        $this->assertSame(PHP_INT_MIN, rpos_int_from_mysql('-9223372036854775808'));
        $this->expectException(RangeException::class);
        rpos_int_from_mysql('18446744073709551615'); // bigint unsigned max
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function types(): array
    {
        return [
            'int' => ['int(11)', ['type' => 'int', 'sqlite' => 'INTEGER']],
            'int without width (MySQL 8)' => ['int', ['type' => 'int', 'sqlite' => 'INTEGER']],
            'tinyint(1)' => ['tinyint(1)', ['type' => 'int', 'sqlite' => 'INTEGER']],
            'smallint' => ['smallint(2)', ['type' => 'int', 'sqlite' => 'INTEGER']],
            'mediumint' => ['mediumint(8)', ['type' => 'int', 'sqlite' => 'INTEGER']],
            'bigint' => ['bigint(20)', ['type' => 'int', 'sqlite' => 'INTEGER']],
            'unsigned' => ['int(10) unsigned', ['type' => 'int', 'sqlite' => 'INTEGER', 'unsigned' => true]],
            'money' => ['decimal(15,2)', ['type' => 'decimal', 'sqlite' => 'INTEGER', 'scale' => 2, 'precision' => 15]],
            'quantity' => ['decimal(15,3)', ['type' => 'decimal', 'sqlite' => 'INTEGER', 'scale' => 3, 'precision' => 15]],
            'tax' => ['decimal(15,4)', ['type' => 'decimal', 'sqlite' => 'INTEGER', 'scale' => 4, 'precision' => 15]],
            'attribute' => ['decimal(7,3)', ['type' => 'decimal', 'sqlite' => 'INTEGER', 'scale' => 3, 'precision' => 7]],
            'decimal without scale' => ['decimal(10)', ['type' => 'decimal', 'sqlite' => 'INTEGER', 'scale' => 0, 'precision' => 10]],
            'upper case' => ['DECIMAL(15,2)', ['type' => 'decimal', 'sqlite' => 'INTEGER', 'scale' => 2, 'precision' => 15]],
            'float' => ['float', ['type' => 'real', 'sqlite' => 'REAL']],
            'double' => ['double', ['type' => 'real', 'sqlite' => 'REAL']],
            'float(M,D)' => ['float(10,2)', ['type' => 'real', 'sqlite' => 'REAL']],
            'varchar' => ['varchar(255)', ['type' => 'text', 'sqlite' => 'TEXT']],
            'char' => ['char(2)', ['type' => 'text', 'sqlite' => 'TEXT']],
            'text' => ['text', ['type' => 'text', 'sqlite' => 'TEXT']],
            'mediumtext' => ['mediumtext', ['type' => 'text', 'sqlite' => 'TEXT']],
            'longtext' => ['longtext', ['type' => 'text', 'sqlite' => 'TEXT']],
            'enum' => ["enum('EMPLOYEE','MEMO','SYSTEM')", ['type' => 'text', 'sqlite' => 'TEXT', 'enum' => ['EMPLOYEE', 'MEMO', 'SYSTEM']]],
            'enum with a quote' => ["enum('it''s','x')", ['type' => 'text', 'sqlite' => 'TEXT', 'enum' => ["it's", 'x']]],
            'set' => ["set('a','b')", ['type' => 'text', 'sqlite' => 'TEXT', 'set' => ['a', 'b']]],
            'date' => ['date', ['type' => 'date', 'sqlite' => 'TEXT']],
            'datetime' => ['datetime', ['type' => 'datetime', 'sqlite' => 'TEXT']],
            'timestamp' => ['timestamp', ['type' => 'datetime', 'sqlite' => 'TEXT']],
            'timestamp(6)' => ['timestamp(6)', ['type' => 'datetime', 'sqlite' => 'TEXT']],
            'time' => ['time', ['type' => 'time', 'sqlite' => 'TEXT']],
            'blob' => ['blob', ['type' => 'blob', 'sqlite' => 'BLOB']],
            'mediumblob' => ['mediumblob', ['type' => 'blob', 'sqlite' => 'BLOB']],
            'varbinary' => ['varbinary(16)', ['type' => 'blob', 'sqlite' => 'BLOB']],
        ];
    }

    #[DataProvider('types')]
    public function test_mysql_types_map_to_sqlite(string $mysql, array $expected): void
    {
        $this->assertSame($expected, rpos_map_mysql_type($mysql));
    }

    public function test_a_decimal_too_wide_for_64_bits_once_scaled_is_refused(): void
    {
        $this->expectException(RangeException::class);
        rpos_map_mysql_type('decimal(19,2)');
    }

    /** @return array<string, array{string}> */
    public static function unmapped(): array
    {
        return [['bit(1)'], ['geometry'], ['point'], ['year(2) zerofill garbage']];
    }

    #[DataProvider('unmapped')]
    public function test_an_unknown_type_is_refused_not_guessed(string $mysql): void
    {
        $this->expectException(UnexpectedValueException::class);
        rpos_map_mysql_type($mysql);
    }

    public function test_defaults_are_translated_and_decimal_defaults_scaled(): void
    {
        $money = rpos_map_mysql_type('decimal(15,2)');
        $qty = rpos_map_mysql_type('decimal(15,3)');
        $ts = rpos_map_mysql_type('timestamp');
        $text = rpos_map_mysql_type('varchar(8)');
        $int = rpos_map_mysql_type('int(11)');
        $enum = rpos_map_mysql_type("enum('NONE','RECEIVING')");
        // MariaDB: literals quoted, NULL for DEFAULT NULL, expressions bare
        $this->assertSame('0', rpos_default_sql('0.00', '', $money, true));
        $this->assertSame('1000', rpos_default_sql('1.000', '', $qty, true));
        $this->assertSame('-1', rpos_default_sql('-1', '', $int, true));
        $this->assertSame("'Each'", rpos_default_sql("'Each'", '', $text, true));
        $this->assertSame("''", rpos_default_sql("''", '', $text, true));
        $this->assertSame("'it''s'", rpos_default_sql("'it''s'", '', $text, true));
        $this->assertSame("'NONE'", rpos_default_sql("'NONE'", '', $enum, true));
        $this->assertSame('CURRENT_TIMESTAMP', rpos_default_sql('current_timestamp()', 'on update current_timestamp()', $ts, true));
        $this->assertNull(rpos_default_sql('NULL', '', $text, true));
        $this->assertNull(rpos_default_sql(null, '', $text, true));
        // MySQL 8: bare literals, expressions flagged in EXTRA
        $this->assertSame("'home'", rpos_default_sql('home', '', $text, false));
        $this->assertSame('0', rpos_default_sql('0.00', '', $money, false));
        $this->assertSame('CURRENT_TIMESTAMP', rpos_default_sql('CURRENT_TIMESTAMP', 'DEFAULT_GENERATED', $ts, false));
    }

    public function test_an_enum_default_outside_its_values_is_refused(): void
    {
        $this->expectException(UnexpectedValueException::class);
        rpos_default_sql("'OTHER'", '', rpos_map_mysql_type("enum('NONE','RECEIVING')"), true);
    }

    public function test_values_bind_for_sqlite_as_their_kind(): void
    {
        $money = ['type' => 'decimal', 'scale' => 2, 'precision' => 15];
        $this->assertSame([-50, PDO::PARAM_INT], rpos_sqlite_param($money, '-0.50'));
        $this->assertSame([null, PDO::PARAM_NULL], rpos_sqlite_param($money, null));
        $this->assertSame([7, PDO::PARAM_INT], rpos_sqlite_param(['type' => 'int'], '7'));
        $this->assertSame(['0.1', PDO::PARAM_STR], rpos_sqlite_param(['type' => 'real'], '0.1'));
        $this->assertSame(["\x00\xff", PDO::PARAM_LOB], rpos_sqlite_param(['type' => 'blob'], "\x00\xff"));
        $this->assertSame(['0000-00-00 00:00:00', PDO::PARAM_STR], rpos_sqlite_param(['type' => 'datetime'], '0000-00-00 00:00:00'));
        $this->assertSame(1250, rpos_expected_value($money, '12.50'));
        $this->assertSame(0.1, rpos_expected_value(['type' => 'real'], '0.1'));
    }

    public function test_a_centavo_column_refuses_a_float_in_sqlite(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE t ("amount" INTEGER NOT NULL) STRICT');
        [$value, $type] = rpos_sqlite_param(['type' => 'decimal', 'scale' => 2, 'precision' => 15], '12.50');
        $st = $db->prepare('INSERT INTO t VALUES (?)');
        $st->bindValue(1, $value, $type);
        $st->execute();
        $this->assertSame([1250], $db->query('SELECT amount FROM t')->fetchAll(PDO::FETCH_COLUMN));
        $this->expectException(PDOException::class);
        $db->exec('INSERT INTO t VALUES (12.5)');
    }

    public function test_names_lose_the_prefix(): void
    {
        $this->assertSame('sales_ibfk_1', rpos_strip_prefix('shop_sales_ibfk_1', 'shop_'));
        $this->assertSame('fk_attribute_definitions_ibfk_1', rpos_strip_prefix('fk_shop_attribute_definitions_ibfk_1', 'shop_'));
        $this->assertSame('fk_author_id', rpos_strip_prefix('fk_author_id', 'shop_'));
    }

    public function test_the_prefix_comes_from_the_settings_table(): void
    {
        $this->assertSame('shop_', rpos_prefix_from_tables('db', ['shop_items', 'shop_app_config', 'shop_sales']));
        $this->assertSame('', rpos_prefix_from_tables('db', ['items', 'app_config']));
        $this->assertSame('a_b_', rpos_prefix_from_tables('db', ['a_b_app_config']));
    }

    public function test_no_settings_table_or_two_is_refused(): void
    {
        foreach ([['items', 'sales'], ['x_app_config', 'y_app_config']] as $names) {
            try {
                rpos_prefix_from_tables('db', $names);
                $this->fail('accepted ' . implode(', ', $names));
            } catch (DomainException $e) {
                $this->assertStringContainsString('give --prefix', $e->getMessage());
            }
        }
    }

    public function test_tables_come_after_the_tables_they_point_to(): void
    {
        $t = static fn (array $fks): array => ['foreign' => array_map(static fn (string $to): array => ['name' => 'x', 'references' => $to], $fks)];
        $order = rpos_order_tables(['sales_items' => $t(['sales', 'items']), 'sales' => $t(['people']), 'items' => $t(['items']), 'people' => $t([])]);
        $this->assertSame(['items', 'people', 'sales', 'sales_items'], $order);
    }

    public function test_host_with_port_from_a_shop_env(): void
    {
        $this->assertSame(['127.0.0.1', '3307'], rpos_split_host('127.0.0.1:3307'));
        $this->assertSame(['localhost', null], rpos_split_host('localhost'));
        $this->assertSame(['db', '3310'], rpos_split_host('db:3307', '3310'));
    }
}
