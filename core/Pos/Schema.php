<?php
namespace Radiance\Pos;

/**
 * A shop's columns as stored (core/schema_map.php): DECIMAL(p,s) columns hold value x 10^s as an INTEGER. The money
 * engine computes on Num and stores through here, which also does what MySQL did on an INSERT in strict mode: a
 * value with more decimals than the column is rounded half away from zero (10.555 -> 10.56, an INT column 66.666 ->
 * 67), and a value beyond the column's precision is refused (the whole sale is then not saved).
 */
final class Schema
{
    /** @var array<string, array>|null */
    private static ?array $map = null;

    public static function table(string $table): array
    {
        self::$map ??= require dirname(__DIR__) . '/schema_map.php';
        if (!isset(self::$map[$table])) {
            throw new \InvalidArgumentException('radiance-pos: no table ' . $table);
        }

        return self::$map[$table];
    }

    public static function column(string $table, string $column): array
    {
        $def = self::table($table)['columns'][$column] ?? null;
        if ($def === null) {
            throw new \InvalidArgumentException("radiance-pos: no column $table.$column");
        }

        return $def;
    }

    /** A PHP value as the column stores it (decimal -> scaled int, int -> rounded int, real -> float) */
    public static function store(string $table, string $column, mixed $value): int|float|string|null
    {
        $def = self::column($table, $column);
        if ($value === null) {
            if (!$def['nullable']) {
                throw new StoreError("radiance-pos: $table.$column cannot be NULL");
            }

            return null;
        }
        switch ($def['type']) {
            case 'decimal':
                $units = ($value instanceof Num ? $value : Num::of($value))->to_scaled($def['scale']);
                if (abs($units) > 10 ** $def['precision'] - 1) {
                    throw new StoreError("radiance-pos: out of range value for column '$column'");
                }

                return $units;
            case 'int':
                if (is_bool($value)) {
                    return $value ? 1 : 0;
                }
                if (is_int($value)) {
                    return $value;
                }
                $int = ($value instanceof Num ? $value : Num::of($value))->to_scaled(0);
                if (abs($int) > 2147483647 && !str_contains($def['mysql'], 'bigint')) {
                    throw new StoreError("radiance-pos: out of range value for column '$column'");
                }

                return $int;
            case 'real':
                return ($value instanceof Num ? $value : Num::of($value))->to_float();
            default:
                return $value instanceof Num ? $value->text() : (string) $value;
        }
    }

    /** A stored decimal column back as a Num */
    public static function num(string $table, string $column, mixed $stored): Num
    {
        if ($stored === null) {
            return Num::zero();
        }
        $def = self::column($table, $column);
        if ($def['type'] === 'decimal') {
            return Num::scaled((int) $stored, $def['scale']);
        }

        return Num::of(is_float($stored) || is_int($stored) ? $stored : (string) $stored);
    }

    /** A stored value as MySQL would print it (DECIMAL with its scale, "12.00"; FLOAT with 6 significant digits) */
    public static function text(string $table, string $column, mixed $stored): ?string
    {
        if ($stored === null) {
            return null;
        }
        $def = self::column($table, $column);

        return match ($def['type']) {
            'decimal' => Num::scaled((int) $stored, $def['scale'])->text($def['scale']),
            'real' => Num::of((float) sprintf('%.6G', $stored))->text(),
            default => (string) $stored,
        };
    }
}
