<?php
/**
 * The promos in Home's "For you" band that a person may put away for a while (#179; owner, 2026-10-31: the promos
 * "compact, grouped, and some can be hidden"): the free training's offer (#104) and Refer & earn's card (#171). Hidden
 * for DAYS days for that person only, on every device they sign in on; the page itself stays where it was (the
 * training on the Office tiles, Refer & earn in the profile and Help). Sinag's setup list and the tutorials are not
 * here: the list goes away by itself once the shop is set up, the tutorials' own Hide is per page on the device.
 * Kept in the shop's app_config, one row per person (KEY . person id), "card=Y-m-d" pairs: the day it shows again.
 * Plain PHP, unit-tested (tests/HomeCardsTest.php).
 */
final class Home_cards
{
    public const CARDS = ['training', 'refer'];
    public const DAYS = 30;
    public const KEY = 'rpos_cards_hidden_';

    /** The app_config key of a person's hidden cards */
    public static function key(int $person_id): string
    {
        return self::KEY . $person_id;
    }

    /**
     * The cards still hidden on $today, from the stored value
     * @return array<string, string> card => the day it shows again (Y-m-d)
     */
    public static function hidden(string $stored, string $today): array
    {
        $hidden = [];
        foreach (explode(',', $stored) as $pair) {
            [$card, $until] = array_pad(explode('=', trim($pair), 2), 2, '');
            if (in_array($card, self::CARDS, true) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) === 1 && $until > $today) {
                $hidden[$card] = $until;
            }
        }

        return $hidden;
    }

    /** The value to store once $card is hidden on $today (the others kept while they are still hidden); null: no such card */
    public static function hide(string $stored, string $card, string $today): ?string
    {
        if (!in_array($card, self::CARDS, true)) {
            return null;
        }
        $hidden = self::hidden($stored, $today);
        $hidden[$card] = (new DateTimeImmutable($today))->modify('+' . self::DAYS . ' days')->format('Y-m-d');
        ksort($hidden);
        $pairs = [];
        foreach ($hidden as $name => $until) {
            $pairs[] = $name . '=' . $until;
        }

        return implode(',', $pairs);
    }
}
