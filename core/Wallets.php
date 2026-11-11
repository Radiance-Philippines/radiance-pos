<?php
namespace Radiance;

/**
 * GCash and the other e-wallets under Cash count (#212; owner, 2026-11-02: "nauso na sa pilipinas ang cash in and cash
 * out service tapos chachargean nalang"; his dialog: "Optional", "owners may not track the gcash transactions within
 * the system"). The shop's switch: app_config SWITCH, '1' on, anything else off, no value off (so after the release
 * every shop is exactly as before until its owner or an admin turns it on in Settings > E-wallets). Off: no wallet, no
 * Cash-in / Cash-out, no wallet line on any screen, GCash just a payment type; whatever was recorded while it was on is
 * kept (a closed count's figures never move) and shows again when it is turned back on. The demo starts on.
 * The wallets, their entries and counts: modules/cashups/lib/Wallet_store.php.
 */
final class Wallets
{
    public const SWITCH = 'rpos_ewallets';
    /** "Cash-in and cash-out" (Employees > Permissions > Selling, migrations/0039): who records them */
    public const PERMISSION = 'cashups_ewallet';

    /**
     * Whether the shop uses e-wallets: the feature in the shop (core/Features, #326: the admin's switch wins) and the
     * shop's switch on
     */
    public static function on(object $db): bool
    {
        return Features::on('ewallets') && self::switched_on($db);
    }

    /**
     * The shop's own switch (Settings > E-wallets), whatever the admin says; read once a request (#330: \Db::memo(),
     * until anything is written, so turn() is seen)
     */
    public static function switched_on(object $db): bool
    {
        return \Db::kept($db, 'app_config:' . self::SWITCH, static function (object $db): bool {
            try {
                return (string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => self::SWITCH]) ?? '') === '1';
            } catch (\PDOException $e) {
                return false;
            }
        });
    }

    /**
     * The shop's e-wallets turned on or off (Settings > E-wallets, by the owner or an admin; the demo's seed): the switch
     * and its line in the activity log (wallet.turned_on / wallet.turned_off, the value before and after), in one
     * transaction; nothing else is touched. false when it already was so (nothing written).
     */
    public static function turn(object $db, bool $on, ?int $by = null): bool
    {
        return (bool) $db->transaction(static function (object $db) use ($on, $by): bool {
            $was = $db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => self::SWITCH]);
            if (((string) ($was ?? '') === '1') === $on) {
                return false;
            }
            $value = $on ? '1' : '0';
            if ($was === null) {
                $db->insert('app_config', ['key' => self::SWITCH, 'value' => $value]);
            } else {
                $db->update('app_config', ['value' => $value], '`key` = :k', ['k' => self::SWITCH]);
            }
            Activity::log($db, $on ? 'wallet.turned_on' : 'wallet.turned_off', 'app_config', self::SWITCH, ($on ? 'off' : 'on') . ' → ' . ($on ? 'on' : 'off'),
                [self::SWITCH => $was], [self::SWITCH => $value], $by);

            return true;
        });
    }
}
