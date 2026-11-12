<?php
namespace Radiance;

/**
 * Refer & earn (#171; owner, 2026-10-31: "add a referer badge. and a refer to earn 500 each referal."). Anyone in a shop
 * has a link of their own (radianceph.com/refer/?c=<code>); a shop that comes through it and pays its first month
 * earns them ₱500, which Radiance sends by GCash (the owner's choices: anyone in the shop; counted on the first paid
 * month; paid by GCash). The Referrer badge has levels by the referrals counted: Bronze at 1, Silver at 3, Gold at 5.
 *
 * The files, in the radiance-pos home on this host, as Training's are (core/Training); each side writes only its own:
 *   run/referrals/people/<slug>/<person_id>.json  the person's, the POS's: {code, person_id, name, company,
 *                                                 gcash_name, gcash_number, created_at, updated_at}
 *   run/referrals/status/<slug>.json              Radiance's answer, the admin's (admin.radianceph.com > POS v3 >
 *                                                 Referrals): {"at", "people": {"<person_id>": [{id, business, city,
 *                                                 status, at, counted_at, paid_at, reference, amount}]}}
 * A code is 7 letters and digits with none that look alike (no 0/O, 1/I/L), random, and unique across every shop's
 * people files. Unit-tested: tests/ReferralsTest.php.
 */
final class Referrals
{
    /** what a counted referral earns, in pesos */
    public const AMOUNT = 500;
    /** the Referrer badge: level => the referrals counted it takes, lowest first */
    public const LEVELS = ['bronze' => 1, 'silver' => 3, 'gold' => 5];
    /** where Radiance stands on a referral (the admin's): waiting, the shop is opened, its first month paid, the ₱500 sent */
    public const STATUSES = ['new', 'signed_up', 'counted', 'paid', 'not_counted'];
    /** the ones that earned the ₱500 */
    public const COUNTED = ['counted', 'paid'];
    public const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    public const CODE = '/^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{7}$/D';
    public const LINK = 'https://radianceph.com/refer/?c=';
    /** the demo's sample code (modules/refer): never given to anyone */
    public const DEMO_CODE = 'DEM2SHP';
    public const SLUG = '/^[a-z0-9_-]+$/D';
    /** the GCash name as typed: letters, spaces, dots, dashes, apostrophes */
    private const NAME = '/^[\p{L}][\p{L}\p{M} .\'\-]{1,79}$/uD';

    /** The person's file, or null for an address that is not a shop's or a person that is not one */
    public static function file(string $home, string $slug, int $person_id): ?string
    {
        return preg_match(self::SLUG, $slug) === 1 && $person_id > 0 ? rtrim($home, '/') . '/run/referrals/people/' . $slug . '/' . $person_id . '.json' : null;
    }

    /** @return array<string, mixed>|null the person's link and GCash, or null before they have one */
    public static function person(string $home, string $slug, int $person_id): ?array
    {
        $file = self::file($home, $slug, $person_id);
        $data = $file === null ? null : self::read($file);

        return $data !== null && is_string($data['code'] ?? null) && preg_match(self::CODE, $data['code']) === 1 ? $data : null;
    }

    /**
     * The person's link: theirs if they have one (their name and the shop's kept up to date), else a new code. Null when
     * it could not be kept.
     * @param (callable(): string)|null $code a new code (tests)
     * @return array<string, mixed>|null
     */
    public static function ensure(string $home, string $slug, int $person_id, string $name, string $company, \DateTimeImmutable $now, ?callable $code = null): ?array
    {
        $file = self::file($home, $slug, $person_id);
        if ($file === null) {
            return null;
        }
        $at = $now->format('Y-m-d H:i:s');
        $data = self::person($home, $slug, $person_id);
        if ($data !== null) {
            if (($data['name'] ?? '') === $name && ($data['company'] ?? '') === $company) {
                return $data;
            }
            $data = ['name' => $name, 'company' => $company, 'updated_at' => $at] + $data;

            return self::write($file, $data) ? $data : null;
        }
        $taken = self::codes($home) + [self::DEMO_CODE => 'demo'];
        $code ??= static fn (): string => self::new_code();
        for ($try = 0; $try < 20; $try++) {
            $new = $code();
            if (preg_match(self::CODE, $new) === 1 && !isset($taken[$new])) {
                break;
            }
            $new = null;
        }
        if ($new === null) {
            return null;
        }
        $data = ['code' => $new, 'person_id' => $person_id, 'name' => $name, 'company' => $company, 'gcash_name' => '', 'gcash_number' => '', 'created_at' => $at, 'updated_at' => $at];
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }

        return self::write($file, $data) ? $data : null;
    }

    /** A random code from the alphabet */
    public static function new_code(): string
    {
        $code = '';
        for ($i = 0; $i < 7; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    /**
     * Every code given out, in every shop: code => "<slug>/<person_id>"
     * @return array<string, string>
     */
    public static function codes(string $home): array
    {
        $codes = [];
        foreach (glob(rtrim($home, '/') . '/run/referrals/people/*/*.json') ?: [] as $file) {
            $data = self::read($file);
            if ($data !== null && is_string($data['code'] ?? null)) {
                $codes[$data['code']] = basename(dirname($file)) . '/' . basename($file, '.json');
            }
        }

        return $codes;
    }

    /**
     * The GCash form: the name on the account and its mobile number (09XX XXX XXXX), both needed; the number kept as
     * 11 digits. [fields, errors]: fields null when there is something to fix, errors field => language key.
     * @return array{0: ?array{gcash_name: string, gcash_number: string}, 1: array<string, string>}
     */
    public static function check_gcash(array $post): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($post['gcash_name'] ?? '')));
        $number = self::mobile((string) ($post['gcash_number'] ?? ''));
        $errors = [];
        if ($name === '') {
            $errors['gcash_name'] = 'rpos_refer_gcash_name_required';
        } elseif (preg_match(self::NAME, $name) !== 1) {
            $errors['gcash_name'] = 'rpos_refer_gcash_name_invalid';
        }
        if (trim((string) ($post['gcash_number'] ?? '')) === '') {
            $errors['gcash_number'] = 'rpos_refer_gcash_number_required';
        } elseif ($number === null) {
            $errors['gcash_number'] = 'rpos_refer_gcash_number_invalid';
        }

        return $errors === [] ? [['gcash_name' => $name, 'gcash_number' => $number], []] : [null, $errors];
    }

    /** A Philippine mobile number as 11 digits (09XXXXXXXXX), from "0917 123 4567", "+63 917-123-4567", "639171234567" */
    public static function mobile(string $text): ?string
    {
        $text = trim($text);
        if ($text === '' || preg_match('/^[\d\s\-\.\(\)\+]+$/D', $text) !== 1) {
            return null;
        }
        $digits = (string) preg_replace('/\D/', '', $text);
        if (str_starts_with($digits, '63') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 2);
        } elseif (str_starts_with($digits, '9') && strlen($digits) === 10) {
            $digits = '0' . $digits;
        }

        return preg_match('/^09\d{9}$/D', $digits) === 1 ? $digits : null;
    }

    /** 09171234567 as 0917 123 4567 */
    public static function mobile_text(string $digits): string
    {
        return preg_match('/^09\d{9}$/D', $digits) === 1 ? substr($digits, 0, 4) . ' ' . substr($digits, 4, 3) . ' ' . substr($digits, 7) : $digits;
    }

    /** Keep the person's GCash name and number (their link already given) */
    public static function save_gcash(string $home, string $slug, int $person_id, array $gcash, \DateTimeImmutable $now): bool
    {
        $file = self::file($home, $slug, $person_id);
        $data = self::person($home, $slug, $person_id);
        if ($file === null || $data === null) {
            return false;
        }

        return self::write($file, ['gcash_name' => (string) $gcash['gcash_name'], 'gcash_number' => (string) $gcash['gcash_number'], 'updated_at' => $now->format('Y-m-d H:i:s')] + $data);
    }

    /**
     * Radiance's answer for the whole shop: person_id => their referrals, newest first
     * @return array<int, list<array<string, mixed>>>
     */
    public static function shop_status(string $home, string $slug): array
    {
        if (preg_match(self::SLUG, $slug) !== 1) {
            return [];
        }
        $data = self::read(rtrim($home, '/') . '/run/referrals/status/' . $slug . '.json', 1048576);
        $people = [];
        foreach ((array) ($data['people'] ?? []) as $person_id => $list) {
            if ((int) $person_id <= 0 || !is_array($list)) {
                continue;
            }
            $rows = [];
            foreach ($list as $row) {
                if (is_array($row) && in_array($row['status'] ?? null, self::STATUSES, true)) {
                    $rows[] = $row;
                }
            }
            usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
            $people[(int) $person_id] = $rows;
        }

        return $people;
    }

    /** @return list<array<string, mixed>> the person's referrals, newest first */
    public static function referrals(string $home, string $slug, int $person_id): array
    {
        return self::shop_status($home, $slug)[$person_id] ?? [];
    }

    /** How many of them earned the ₱500 */
    public static function counted(array $referrals): int
    {
        return count(array_filter($referrals, static fn (array $r): bool => in_array($r['status'] ?? null, self::COUNTED, true)));
    }

    /** The Referrer badge for that many counted: bronze, silver, gold, or null before the first */
    public static function level(int $counted): ?string
    {
        $level = null;
        foreach (self::LEVELS as $name => $need) {
            if ($counted >= $need) {
                $level = $name;
            }
        }

        return $level;
    }

    /**
     * The next level and the referrals still to go, null at the top
     * @return array{level: string, need: int, to_go: int}|null
     */
    public static function next_level(int $counted): ?array
    {
        foreach (self::LEVELS as $name => $need) {
            if ($counted < $need) {
                return ['level' => $name, 'need' => $need, 'to_go' => $need - $counted];
            }
        }

        return null;
    }

    /**
     * The person's pesos: earned (counted), sent (paid by GCash), waiting (counted, not sent yet)
     * @return array{earned: int, sent: int, waiting: int}
     */
    public static function totals(array $referrals): array
    {
        $earned = $sent = 0;
        foreach ($referrals as $r) {
            $amount = max(0, (int) ($r['amount'] ?? self::AMOUNT));
            if (in_array($r['status'] ?? null, self::COUNTED, true)) {
                $earned += $amount;
            }
            if (($r['status'] ?? null) === 'paid') {
                $sent += $amount;
            }
        }

        return ['earned' => $earned, 'sent' => $sent, 'waiting' => $earned - $sent];
    }

    /**
     * Every person's Referrer level in the shop, for the lists and cards: person_id => level (those with one)
     * @return array<int, string>
     */
    public static function levels(string $home, string $slug): array
    {
        $levels = [];
        foreach (self::shop_status($home, $slug) as $person_id => $referrals) {
            $level = self::level(self::counted($referrals));
            if ($level !== null) {
                $levels[$person_id] = $level;
            }
        }

        return $levels;
    }

    /** This shop's level for one person (RPOS_TENANT), null without a shop or a level */
    public static function level_of(int $person_id): ?string
    {
        // Refer & earn off for the shop from the admin (#326, core/Features): no badge shows (the referrals are kept)
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR') || !Features::on('refer')) {
            return null;
        }

        return self::levels(ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT)[$person_id] ?? null;
    }

    public static function link(string $code): string
    {
        return self::LINK . rawurlencode($code);
    }

    /** A JSON object from a file, or null (missing, too big, not one) */
    public static function read(string $file, int $max = 65536): ?array
    {
        if (!is_file($file) || filesize($file) > $max) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    private static function write(string $file, array $data): bool
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }
}
