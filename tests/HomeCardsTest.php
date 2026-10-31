<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../modules/home/lib/Home_cards.php';

/*
 * The promos of Home's "For you" band a person may put away for a while (#179, modules/home/lib/Home_cards.php): 30
 * days from the day it is hidden, only the known cards, the others kept as they were, a stale or broken value ignored.
 */
final class HomeCardsTest extends TestCase
{
    public function test_a_card_is_hidden_for_thirty_days(): void
    {
        $value = Home_cards::hide('', 'refer', '2026-10-31');
        $this->assertSame('refer=2026-11-30', $value);
        $this->assertSame(['refer' => '2026-11-30'], Home_cards::hidden($value, '2026-10-31'));
        $this->assertSame(['refer' => '2026-11-30'], Home_cards::hidden($value, '2026-11-29'), 'still hidden the day before');
        $this->assertSame([], Home_cards::hidden($value, '2026-11-30'), 'back on the 30th day');
    }

    public function test_the_other_cards_keep_their_own_days(): void
    {
        $value = Home_cards::hide('refer=2026-11-05', 'training', '2026-10-31');
        $this->assertSame('refer=2026-11-05,training=2026-11-30', $value);
        // hiding again moves only that card's day; one that has come back is dropped
        $this->assertSame('training=2026-12-10', Home_cards::hide($value, 'training', '2026-11-10'));
    }

    public function test_only_the_known_cards_and_a_broken_value_is_ignored(): void
    {
        $this->assertNull(Home_cards::hide('', 'news', '2026-10-31'));
        $this->assertNull(Home_cards::hide('', '', '2026-10-31'));
        $this->assertSame(['training' => '2026-12-01'], Home_cards::hidden('junk,news=2099-01-01,refer=tomorrow,training=2026-12-01,=', '2026-10-31'));
        $this->assertSame('rpos_cards_hidden_7', Home_cards::key(7));
    }
}
