<?php
namespace Radiance\Pos;

/**
 * An exact decimal held as an integer and its scale (value = $units / 10^$scale): the money engine's working number.
 *
 * A cart is computed with bcmath's rules at the working scale bcscale(max(2, currency + tax decimals)), which truncate
 * every result (75 / 1.12 = 66.9642, not 66.9643), and with PHP 7.4 float rules in a few places. Num does both on
 * integers only:
 *   - bc_add / bc_sub / bc_mul / bc_div truncate toward zero at the scale given, as bcmath does;
 *   - round() is PHP's round() (half up / down / even / odd on the decimal value, as PHP 7.4 pre-rounds);
 *   - add / sub / mul / div are PHP float arithmetic on two decimals, kept exact, then cut to the 14 significant
 *     digits PHP 7.4 prints a float with (precision = 14), which is the form a float has when it next meets bcmath,
 *     the database or the page (9999999999999.99 as a float is "10000000000000").
 * Values stay normalised (no trailing zeros in $units), so the integers stay small; a product that would not fit in
 * 64 bits is computed on digit strings instead.
 */
final class Num
{
    /** PHP_ROUND_HALF_* */
    public const HALF_UP = 1;
    public const HALF_DOWN = 2;
    public const HALF_EVEN = 3;
    public const HALF_ODD = 4;

    private function __construct(public readonly int $units, public readonly int $scale)
    {
    }

    public static function zero(): self
    {
        return new self(0, 0);
    }

    public static function int(int $value): self
    {
        return new self($value, 0);
    }

    /** $units / 10^$scale, normalised */
    public static function scaled(int $units, int $scale): self
    {
        if ($units === 0) {
            return new self(0, 0);
        }
        while ($scale > 0 && $units % 10 === 0) {
            $units = intdiv($units, 10);
            $scale--;
        }
        while ($scale < 0) {
            $units = self::checked_mul($units, 10);
            $scale++;
        }

        return new self($units, $scale);
    }

    /**
     * A PHP value as the money arithmetic sees it: int, a float (through its 14-digit text), a numeric string
     * ("112.0000", "-0.45", "1.0E+13"), null / '' / false as 0, a non-numeric string by its leading number
     */
    public static function of(int|float|string|bool|self|null $value): self
    {
        if ($value instanceof self) {
            return $value;
        }
        if ($value === null || $value === false || $value === '') {
            return self::zero();
        }
        if ($value === true) {
            return self::int(1);
        }
        if (is_int($value)) {
            return self::int($value);
        }
        if (is_float($value)) {
            return self::parse_text(self::float_text($value)) ?? self::zero();
        }

        return self::parse_text(trim($value)) ?? self::leading($value);
    }

    /** A float written as PHP 7.4 writes it (precision 14: "0.030000000000001", "1.0E+13" from 1.0E+13 only) */
    public static function float_text(float $value): string
    {
        if ($value == 0.0) {
            return $value === -0.0 || (1 / $value) < 0 ? '-0' : '0';
        }
        $text = sprintf('%.13E', $value);
        [$mantissa, $exponent] = explode('E', $text);
        $exp = (int) $exponent;
        $negative = $mantissa[0] === '-';
        $digits = rtrim(str_replace(['-', '.'], '', $mantissa), '0');
        if ($digits === '') {
            $digits = '0';
        }
        if ($exp < -4 || $exp >= 14) {
            $out = $digits[0] . '.' . (strlen($digits) > 1 ? substr($digits, 1) : '0') . 'E' . ($exp < 0 ? '-' : '+') . abs($exp);
        } elseif ($exp >= 0) {
            $int = substr(str_pad($digits, $exp + 1, '0'), 0, $exp + 1);
            $frac = substr($digits, $exp + 1);
            $out = $int . ($frac !== '' ? '.' . $frac : '');
        } else {
            $out = '0.' . str_repeat('0', -$exp - 1) . $digits;
        }

        return ($negative ? '-' : '') . $out;
    }

    /** A strict decimal text ("-12.50", ".5", "1.0E-5"); null if it is not one */
    public static function parse_text(string $text): ?self
    {
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return null;
        }
        $int = ltrim($m[2], '0');
        $frac = rtrim($m[3] ?? '', '0');
        $exp = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0;
        $digits = $int . $frac;
        $scale = strlen($frac) - $exp;
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return self::zero();
        }
        $units = self::digits_to_int($digits);
        if ($units === null) {
            throw new \OverflowException('radiance-pos: amount too large: ' . $text);
        }

        return self::scaled($m[1] === '-' ? -$units : $units, $scale);
    }

    /** PHP 7.4 leading-number conversion of a non-numeric string ("12abc" -> 12, "abc" -> 0) */
    private static function leading(string $text): self
    {
        if (preg_match('/^\s*([+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?)/', $text, $m)) {
            return self::parse_text($m[1]) ?? self::zero();
        }

        return self::zero();
    }

    // ---- bcmath: the result truncated toward zero at $scale ----

    public static function bc_add(self|int|float|string|null $a, self|int|float|string|null $b, int $scale): self
    {
        $a = self::of($a);
        $b = self::of($b);
        $m = max($a->scale, $b->scale);

        return self::cut(self::add_units(self::up($a->units, $m - $a->scale), self::up($b->units, $m - $b->scale)), $m, $scale);
    }

    public static function bc_sub(self|int|float|string|null $a, self|int|float|string|null $b, int $scale): self
    {
        return self::bc_add($a, self::of($b)->neg(), $scale);
    }

    public static function bc_mul(self|int|float|string|null $a, self|int|float|string|null $b, int $scale): self
    {
        $a = self::of($a);
        $b = self::of($b);

        return self::cut(self::mul_units($a->units, $b->units), $a->scale + $b->scale, $scale);
    }

    public static function bc_div(self|int|float|string|null $a, self|int|float|string|null $b, int $scale): self
    {
        $a = self::of($a);
        $b = self::of($b);
        if ($b->units === 0) {
            throw new \DivisionByZeroError('radiance-pos: division by zero');
        }
        // a/b at $scale = trunc(a.units * 10^(scale + b.scale - a.scale) / b.units)
        $shift = $scale + $b->scale - $a->scale;
        if ($shift >= 0) {
            $q = self::div_units(self::mul_units($a->units, self::pow10($shift)), $b->units);
        } else {
            $q = self::div_units($a->units, self::mul_units($b->units, self::pow10(-$shift)));
        }

        return self::scaled($q, $scale);
    }

    /** bccomp($a, $b, $scale): both sides truncated to $scale first */
    public static function bc_comp(self|int|float|string|null $a, self|int|float|string|null $b, int $scale): int
    {
        return self::cut(self::of($a)->units, self::of($a)->scale, $scale)->cmp(self::cut(self::of($b)->units, self::of($b)->scale, $scale));
    }

    // ---- PHP float arithmetic (exact, then the 14 significant digits a PHP 7.4 float keeps in text) ----

    public function add(self|int|float|string|null $b): self
    {
        $b = self::of($b);
        $m = max($this->scale, $b->scale);

        return self::float_value(self::add_units(self::up($this->units, $m - $this->scale), self::up($b->units, $m - $b->scale)), $m);
    }

    public function sub(self|int|float|string|null $b): self
    {
        return $this->add(self::of($b)->neg());
    }

    public function mul(self|int|float|string|null $b): self
    {
        $b = self::of($b);

        return self::float_value(self::mul_units($this->units, $b->units), $this->scale + $b->scale);
    }

    /** An exact result (int or digit string units) as the 14 significant digits a PHP float keeps */
    private static function float_value(int|string $units, int $scale): self
    {
        if (is_int($units)) {
            return self::scaled($units, $scale)->float14();
        }
        $negative = str_starts_with($units, '-');
        $digits = ltrim($units, '-');
        $drop = strlen($digits) - 14;
        $int = (int) substr($digits, 0, 14);
        if ((int) $digits[14] >= 5) {
            $int++;
        }

        return self::scaled($negative ? -$int : $int, $scale - $drop);
    }

    public function div(self|int|float|string|null $b): self
    {
        $b = self::of($b);
        if ($b->units === 0) {
            throw new \DivisionByZeroError('radiance-pos: division by zero');
        }
        // 16 significant digits (truncated), then rounded to the 14 a printed float keeps
        $integer_digits = (strlen((string) abs($this->units)) - $this->scale) - (strlen((string) abs($b->units)) - $b->scale);

        return self::bc_div($this, $b, max(0, 16 - $integer_digits))->float14();
    }

    /** The value as a PHP 7.4 float prints: rounded to 14 significant digits */
    public function float14(): self
    {
        $digits = strlen((string) abs($this->units));
        if ($digits <= 14) {
            return $this;
        }

        return self::scaled(self::round_units($this->units, $digits - 14, self::HALF_UP), $this->scale - ($digits - 14));
    }

    // ---- PHP round() ----

    /** round($value, $places, $mode) on the decimal value (PHP 7.4 pre-rounds, so 1.045 -> 1.05) */
    public function round(int $places, int $mode = self::HALF_UP): self
    {
        if ($this->scale <= $places) {
            return $this;
        }

        return self::scaled(self::round_units($this->units, $this->scale - $places, $mode), $places);
    }

    /** Truncated (bcmath style) to $scale */
    public function trunc(int $scale): self
    {
        return self::cut($this->units, $this->scale, $scale);
    }

    /** As an integer at $scale, half away from zero: how MySQL stores it in a DECIMAL(p, $scale) / INT column */
    public function to_scaled(int $scale): int
    {
        if ($scale >= $this->scale) {
            return self::checked_mul($this->units, self::pow10($scale - $this->scale));
        }

        return self::round_units($this->units, $this->scale - $scale, self::HALF_UP);
    }

    // ---- comparisons, sign, text ----

    public function cmp(self|int|float|string|null $b): int
    {
        $b = self::of($b);
        $m = max($this->scale, $b->scale);
        $x = self::up($this->units, $m - $this->scale);
        $y = self::up($b->units, $m - $b->scale);
        if (is_string($x) || is_string($y)) {
            return self::cmp_big((string) $x, (string) $y);
        }

        return $x <=> $y;
    }

    public function eq(self|int|float|string|null $b): bool
    {
        return $this->cmp($b) === 0;
    }

    public function lt(self|int|float|string|null $b): bool
    {
        return $this->cmp($b) < 0;
    }

    public function gt(self|int|float|string|null $b): bool
    {
        return $this->cmp($b) > 0;
    }

    public function is_zero(): bool
    {
        return $this->units === 0;
    }

    public function sign(): int
    {
        return $this->units <=> 0;
    }

    public function neg(): self
    {
        return new self(-$this->units, $this->scale);
    }

    public function abs(): self
    {
        return new self(abs($this->units), $this->scale);
    }

    public function to_float(): float
    {
        return (float) $this->text();
    }

    /** Plain decimal text with exactly $scale decimals (truncating, as bcmath prints), or as short as it is */
    public function text(?int $scale = null): string
    {
        $value = $scale === null ? $this : self::cut($this->units, $this->scale, $scale);
        $s = $scale ?? $value->scale;
        $digits = (string) abs($value->units) . str_repeat('0', max(0, $s - $value->scale));
        if ($value->scale < 0) {
            $digits .= str_repeat('0', -$value->scale);
        }
        if ($s === 0) {
            return ($value->units < 0 ? '-' : '') . $digits;
        }
        $abs = str_pad($digits, $s + 1, '0', STR_PAD_LEFT);

        return ($value->units < 0 ? '-' : '') . substr($abs, 0, -$s) . '.' . substr($abs, -$s);
    }

    public function __toString(): string
    {
        return $this->text();
    }

    // ---- integer plumbing ----

    /** truncate units at $from decimals to $to decimals (toward zero) */
    private static function cut(int|string $units, int $from, int $to): self
    {
        if (is_string($units)) {
            $negative = $units[0] === '-';
            $digits = ltrim($units, '-');
            $scale = $from;
            if ($from > $to) {
                $digits = strlen($digits) > $from - $to ? substr($digits, 0, strlen($digits) - ($from - $to)) : '0';
                $scale = $to;
            }
            $digits = ltrim($digits, '0') === '' ? '0' : ltrim($digits, '0');
            // trailing zeros carry no value: drop them before the digits must fit in 64 bits
            while ($scale > 0 && strlen($digits) > 1 && str_ends_with($digits, '0')) {
                $digits = substr($digits, 0, -1);
                $scale--;
            }
            $int = self::digits_to_int($digits);
            if ($int === null) {
                throw new \OverflowException('radiance-pos: amount too large');
            }

            return self::scaled($negative ? -$int : $int, $scale);
        }
        if ($from > $to) {
            $p = self::pow10($from - $to);

            return self::scaled(is_int($p) ? intdiv($units, $p) : 0, $to);
        }

        // nothing to cut: the value is exact as it is (padding it to $to decimals could only overflow)
        return self::scaled($units, $from);
    }

    /** round $units by dropping $drop digits, the PHP way for $mode */
    private static function round_units(int $units, int $drop, int $mode): int
    {
        if ($drop <= 0) {
            return $units;
        }
        if ($drop > 18) {
            return 0;
        }
        $p = 10 ** $drop;
        $q = intdiv($units, $p);
        $r = abs($units % $p) * 2;
        $away = match ($mode) {
            self::HALF_DOWN => $r > $p,
            self::HALF_EVEN => $r > $p || ($r === $p && abs($q) % 2 === 1),
            self::HALF_ODD => $r > $p || ($r === $p && abs($q) % 2 === 0),
            default => $r >= $p,
        };
        if ($away) {
            $q += $units < 0 ? -1 : 1;
        }

        return $q;
    }

    private static function pow10(int $n): int|string
    {
        return $n <= 18 ? 10 ** $n : '1' . str_repeat('0', $n);
    }

    private static function checked_mul(int $a, int|string $b): int
    {
        $r = self::mul_units($a, $b);
        if (is_string($r)) {
            throw new \OverflowException('radiance-pos: amount too large');
        }

        return $r;
    }

    /** $units x 10^$n, as int or (too large) digit string */
    private static function up(int $units, int $n): int|string
    {
        return $n === 0 ? $units : self::mul_units($units, self::pow10($n));
    }

    /** a + b as int, or as a signed digit string when it does not fit */
    private static function add_units(int|string $a, int|string $b): int|string
    {
        if (is_int($a) && is_int($b)) {
            $s = $a + $b;
            if (is_int($s)) {
                return $s;
            }
        }
        $na = str_starts_with((string) $a, '-');
        $nb = str_starts_with((string) $b, '-');
        $x = ltrim((string) $a, '-');
        $y = ltrim((string) $b, '-');
        if ($na === $nb) {
            $digits = self::add_digits($x, $y);
            $negative = $na;
        } elseif (self::cmp_big($x, $y) >= 0) {
            $digits = self::sub_digits($x, $y);
            $negative = $na;
        } else {
            $digits = self::sub_digits($y, $x);
            $negative = $nb;
        }
        $int = self::digits_to_int($digits);
        if ($int !== null) {
            return $negative ? -$int : $int;
        }

        return ($negative ? '-' : '') . $digits;
    }

    private static function add_digits(string $a, string $b): string
    {
        $a = strrev($a);
        $b = strrev($b);
        $out = '';
        $carry = 0;
        for ($i = 0, $n = max(strlen($a), strlen($b)); $i < $n; $i++) {
            $t = (int) ($a[$i] ?? 0) + (int) ($b[$i] ?? 0) + $carry;
            $out .= $t % 10;
            $carry = intdiv($t, 10);
        }
        if ($carry) {
            $out .= $carry;
        }

        return ltrim(strrev($out), '0') ?: '0';
    }

    /** a - b for digit strings with a >= b */
    private static function sub_digits(string $a, string $b): string
    {
        $a = strrev($a);
        $b = strrev($b);
        $out = '';
        $borrow = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $t = (int) $a[$i] - (int) ($b[$i] ?? 0) - $borrow;
            $borrow = $t < 0 ? 1 : 0;
            $out .= $t + 10 * $borrow;
        }

        return ltrim(strrev($out), '0') ?: '0';
    }

    /** a x b as int, or as a digit string when it does not fit */
    private static function mul_units(int|string $a, int|string $b): int|string
    {
        if (is_int($a) && is_int($b)) {
            $p = $a * $b;
            if (is_int($p)) {
                return $p;
            }
        }
        $negative = (str_starts_with((string) $a, '-')) !== (str_starts_with((string) $b, '-'));
        $product = self::mul_digits(ltrim((string) $a, '-'), ltrim((string) $b, '-'));
        $int = self::digits_to_int($product);
        if ($int !== null) {
            return $negative ? -$int : $int;
        }

        return ($negative ? '-' : '') . $product;
    }

    /** trunc(a / b) for an int or digit-string numerator and int divisor */
    private static function div_units(int|string $a, int|string $b): int
    {
        if (is_int($a) && is_int($b)) {
            return intdiv($a, $b);
        }
        if (is_string($b)) {
            // a divisor beyond 64 bits only arises with a tiny numerator
            if (is_int($a) || strlen(ltrim($a, '-')) < strlen(ltrim($b, '-'))) {
                return 0;
            }
            throw new \OverflowException('radiance-pos: amount too large');
        }
        $negative = (str_starts_with($a, '-')) !== ($b < 0);
        $divisor = abs($b);
        $q = '';
        $rem = 0;
        foreach (str_split(ltrim($a, '-')) as $digit) {
            $rem = $rem * 10 + (int) $digit;
            $q .= intdiv($rem, $divisor);
            $rem %= $divisor;
        }
        $int = self::digits_to_int(ltrim($q, '0') === '' ? '0' : ltrim($q, '0'));
        if ($int === null) {
            throw new \OverflowException('radiance-pos: amount too large');
        }

        return $negative ? -$int : $int;
    }

    private static function mul_digits(string $a, string $b): string
    {
        $x = array_reverse(str_split($a));
        $y = array_reverse(str_split($b));
        $out = array_fill(0, count($x) + count($y), 0);
        foreach ($x as $i => $dx) {
            $carry = 0;
            foreach ($y as $j => $dy) {
                $t = $out[$i + $j] + (int) $dx * (int) $dy + $carry;
                $out[$i + $j] = $t % 10;
                $carry = intdiv($t, 10);
            }
            $k = $i + count($y);
            while ($carry > 0) {
                $t = $out[$k] + $carry;
                $out[$k] = $t % 10;
                $carry = intdiv($t, 10);
                $k++;
            }
        }
        $s = ltrim(implode('', array_reverse($out)), '0');

        return $s === '' ? '0' : $s;
    }

    private static function digits_to_int(string $digits): ?int
    {
        if (strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, '9223372036854775807') <= 0)) {
            return (int) $digits;
        }

        return null;
    }

    private static function cmp_big(string $x, string $y): int
    {
        $nx = str_starts_with($x, '-');
        $ny = str_starts_with($y, '-');
        if ($nx !== $ny) {
            return $nx ? -1 : 1;
        }
        $ax = ltrim($x, '-');
        $ay = ltrim($y, '-');
        $c = strlen($ax) <=> strlen($ay) ?: strcmp($ax, $ay) <=> 0;

        return $nx ? -$c : $c;
    }
}
