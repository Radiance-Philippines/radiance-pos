<?php
namespace Radiance;

/**
 * A Philippine phone number as people type it (owner, 2026-10-25, on the setup's "Contact number ng negosyo" taking
 * "ewrwerew": "inputs are not strict???"): a mobile 09XX XXX XXXX / +63 9XX XXX XXXX, or a landline 0 + area + number
 * ((02) 8123 4567 in Metro Manila, (032) 234 5678 elsewhere: ten digits with the 0), spaces, dashes, dots and brackets
 * as they come; several numbers may be joined with "/", ",", ";" or "or", and a number may end with "loc. 12".
 */
final class PhPhone
{
    public static function valid(string $text): bool
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 120) {
            return false;
        }
        foreach (preg_split('#\s*(?:/|,|;|\bor\b)\s*#iu', $text) ?: [] as $part) {
            if ($part === '' || !self::one($part)) {
                return false;
            }
        }

        return true;
    }

    private static function one(string $part): bool
    {
        // an extension: "loc. 12", "local 123", "ext 4"
        $part = (string) preg_replace('/\s*(?:loc\.?|local|ext\.?)\s*\d{1,5}\s*$/iu', '', $part);
        if (preg_match('/^[\d\s\-\.\(\)\+]+$/D', $part) !== 1) {
            return false;
        }
        $digits = (string) preg_replace('/\D/', '', $part);
        if (str_starts_with(ltrim($part), '+')) {
            if (!str_starts_with($digits, '63')) {
                return false;
            }
            $digits = '0' . substr($digits, 2);
        } elseif (str_starts_with($digits, '63') && strlen($digits) >= 11) {
            $digits = '0' . substr($digits, 2);
        }

        // a mobile: 09 + 9 digits; a landline: 0 + area + number, ten digits (02 + 8 digits, 0XX + 7 digits)
        return preg_match('/^09\d{9}$/D', $digits) === 1 || preg_match('/^0[2-8]\d{8}$/D', $digits) === 1;
    }
}
