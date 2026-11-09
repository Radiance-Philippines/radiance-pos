<?php
namespace Radiance;

/**
 * The CBOR (RFC 8949) WebAuthn needs (core/Passkey): an attestation object and a COSE key. Unsigned and negative
 * integers, byte and text strings, arrays, maps, false / true / null; definite lengths only (what authenticators send;
 * anything else is refused). Byte strings stay PHP strings; map keys stay ints or strings.
 */
final class Cbor
{
    private const MAX_DEPTH = 16;

    /**
     * @param bool $first only the first item ($bytes may go on: a COSE key followed by extensions)
     * @throws \UnexpectedValueException on anything malformed or unsupported
     */
    public static function decode(string $bytes, bool $first = false): mixed
    {
        $at = 0;
        $value = self::item($bytes, $at, 0);
        if (!$first && $at !== strlen($bytes)) {
            throw new \UnexpectedValueException('cbor: trailing bytes');
        }

        return $value;
    }

    private static function item(string $b, int &$at, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \UnexpectedValueException('cbor: too deep');
        }
        $head = self::byte($b, $at);
        $major = $head >> 5;
        $info = $head & 0x1f;
        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22 => null,
                default => throw new \UnexpectedValueException('cbor: unsupported simple value'),
            };
        }
        $n = self::length($b, $at, $info);
        switch ($major) {
            case 0:
                return $n;
            case 1:
                return -1 - $n;
            case 2:
            case 3:
                if ($n > strlen($b) - $at) {
                    throw new \UnexpectedValueException('cbor: short string');
                }
                $s = substr($b, $at, $n);
                $at += $n;

                return $s;
            case 4:
                $list = [];
                for ($i = 0; $i < $n; $i++) {
                    $list[] = self::item($b, $at, $depth + 1);
                }

                return $list;
            case 5:
                $map = [];
                for ($i = 0; $i < $n; $i++) {
                    $key = self::item($b, $at, $depth + 1);
                    if (!is_int($key) && !is_string($key)) {
                        throw new \UnexpectedValueException('cbor: map key');
                    }
                    $map[$key] = self::item($b, $at, $depth + 1);
                }

                return $map;
            default:
                throw new \UnexpectedValueException('cbor: unsupported type');
        }
    }

    private static function length(string $b, int &$at, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $size = match ($info) {
            24 => 1,
            25 => 2,
            26 => 4,
            27 => 8,
            default => throw new \UnexpectedValueException('cbor: indefinite or reserved length'),
        };
        if ($size > strlen($b) - $at) {
            throw new \UnexpectedValueException('cbor: short length');
        }
        $n = 0;
        for ($i = 0; $i < $size; $i++) {
            $n = ($n << 8) | ord($b[$at + $i]);
        }
        $at += $size;
        if ($n < 0) {
            throw new \UnexpectedValueException('cbor: length too large');
        }

        return $n;
    }

    private static function byte(string $b, int &$at): int
    {
        if ($at >= strlen($b)) {
            throw new \UnexpectedValueException('cbor: short');
        }

        return ord($b[$at++]);
    }
}
