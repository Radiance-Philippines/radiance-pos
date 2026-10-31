<?php
namespace Radiance;

/**
 * A small DER reader (ASN.1, X.690), enough to read a certificate's extensions and Android's key attestation in them
 * (core/KeyAttestation). Each element is [class, constructed, tag, content start, content end]; tags above 30 (the
 * attestation's [704], [709]) are read in their long form. Anything malformed throws \UnexpectedValueException; a
 * caller treats that as "not proven". Unit-tested: tests/KeyAttestationTest.php.
 */
final class Der
{
    public const UNIVERSAL = 0;
    public const CONTEXT = 2;
    public const BOOLEAN = 1;
    public const INTEGER = 2;
    public const OCTET_STRING = 4;
    public const OID = 6;
    public const ENUMERATED = 10;
    public const SEQUENCE = 16;
    public const SET = 17;

    /**
     * The element at $pos: [class, constructed, tag, start, end], where start..end is its content
     * @return array{0: int, 1: bool, 2: int, 3: int, 4: int}
     */
    public static function at(string $der, int $pos, ?int $limit = null): array
    {
        $limit ??= strlen($der);
        if ($pos >= $limit) {
            throw new \UnexpectedValueException('DER: past the end');
        }
        $first = ord($der[$pos++]);
        $class = $first >> 6;
        $constructed = ($first & 0x20) !== 0;
        $tag = $first & 0x1f;
        if ($tag === 0x1f) {
            $tag = 0;
            do {
                if ($pos >= $limit) {
                    throw new \UnexpectedValueException('DER: a tag cut short');
                }
                $b = ord($der[$pos++]);
                $tag = ($tag << 7) | ($b & 0x7f);
                if ($tag > 0xffffff) {
                    throw new \UnexpectedValueException('DER: a tag too long');
                }
            } while ($b & 0x80);
        }
        if ($pos >= $limit) {
            throw new \UnexpectedValueException('DER: no length');
        }
        $len = ord($der[$pos++]);
        if ($len === 0x80) {
            throw new \UnexpectedValueException('DER: an indefinite length');
        }
        if ($len > 0x80) {
            $n = $len & 0x7f;
            if ($n > 4 || $pos + $n > $limit) {
                throw new \UnexpectedValueException('DER: a length too long');
            }
            $len = 0;
            for ($i = 0; $i < $n; $i++) {
                $len = ($len << 8) | ord($der[$pos++]);
            }
        }
        if ($pos + $len > $limit) {
            throw new \UnexpectedValueException('DER: content past the end');
        }

        return [$class, $constructed, $tag, $pos, $pos + $len];
    }

    /** The root element of a whole DER value (nothing after it) */
    public static function root(string $der): array
    {
        $el = self::at($der, 0);
        if ($el[4] !== strlen($der)) {
            throw new \UnexpectedValueException('DER: bytes after the value');
        }

        return $el;
    }

    /**
     * The elements inside a constructed one
     * @param array{0: int, 1: bool, 2: int, 3: int, 4: int} $el
     * @return list<array{0: int, 1: bool, 2: int, 3: int, 4: int}>
     */
    public static function children(string $der, array $el): array
    {
        if (!$el[1]) {
            throw new \UnexpectedValueException('DER: not constructed');
        }
        $out = [];
        for ($pos = $el[3]; $pos < $el[4]; $pos = $child[4]) {
            $child = self::at($der, $pos, $el[4]);
            $out[] = $child;
        }

        return $out;
    }

    /** @param array{0: int, 1: bool, 2: int, 3: int, 4: int} $el */
    public static function bytes(string $der, array $el): string
    {
        return substr($der, $el[3], $el[4] - $el[3]);
    }

    /** @param array{0: int, 1: bool, 2: int, 3: int, 4: int} $el */
    public static function is(array $el, int $class, int $tag): bool
    {
        return $el[0] === $class && $el[2] === $tag;
    }

    /** A small non-negative INTEGER or ENUMERATED (up to 6 bytes) */
    public static function int(string $der, array $el): int
    {
        $bytes = self::bytes($der, $el);
        if ($bytes === '' || strlen($bytes) > 7 || (ord($bytes[0]) & 0x80)) {
            throw new \UnexpectedValueException('DER: not a small whole number');
        }
        $n = 0;
        foreach (str_split($bytes) as $b) {
            $n = ($n << 8) | ord($b);
        }

        return $n;
    }

    /** An OBJECT IDENTIFIER as dotted text */
    public static function oid(string $der, array $el): string
    {
        $bytes = self::bytes($der, $el);
        if ($bytes === '') {
            throw new \UnexpectedValueException('DER: an empty OID');
        }
        $first = ord($bytes[0]);
        $parts = [intdiv(min($first, 80), 40), $first - 40 * intdiv(min($first, 80), 40)];
        $n = 0;
        for ($i = 1, $l = strlen($bytes); $i < $l; $i++) {
            $b = ord($bytes[$i]);
            $n = ($n << 7) | ($b & 0x7f);
            if (!($b & 0x80)) {
                $parts[] = $n;
                $n = 0;
            }
        }

        return implode('.', $parts);
    }

    /**
     * A certificate's extensions: OID => the extension's value (the OCTET STRING's content), the first of each kept
     * @return array<string, string>
     */
    public static function extensions(string $cert): array
    {
        $tbs = self::children($cert, self::root($cert))[0] ?? null;
        if ($tbs === null) {
            throw new \UnexpectedValueException('DER: no TBSCertificate');
        }
        $out = [];
        foreach (self::children($cert, $tbs) as $field) {
            if (!self::is($field, self::CONTEXT, 3)) {
                continue;
            }
            $list = self::children($cert, $field)[0] ?? null;
            foreach ($list === null ? [] : self::children($cert, $list) as $ext) {
                $parts = self::children($cert, $ext);
                $oid = self::oid($cert, $parts[0]);
                $value = end($parts);
                if (!self::is($value, self::UNIVERSAL, self::OCTET_STRING)) {
                    throw new \UnexpectedValueException('DER: an extension without its value');
                }
                $out[$oid] ??= self::bytes($cert, $value);
            }
        }

        return $out;
    }
}
