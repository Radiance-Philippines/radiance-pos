<?php
use PHPUnit\Framework\TestCase;

/*
 * The stock card's timeline (#72): moves by day, newest first; OSPOS's own remarks for a sale (POS n) and a receiving
 * (RECV n) become links with a preview, only for who may open them; any other remark stays as it is.
 */
require_once __DIR__ . '/../modules/items/Item_timeline.php';

final class ItemTimelineTest extends TestCase
{
    private static function rows(): array
    {
        return [
            ['trans_date' => '2025-11-04 08:11:54', 'trans_inventory' => 1000, 'trans_comment' => 'RECV 117', 'trans_user' => 3, 'first_name' => 'Ospos', 'last_name' => 'Admin'],
            ['trans_date' => '2025-11-04 08:07:52', 'trans_inventory' => 5000, 'trans_comment' => '', 'trans_user' => 9, 'first_name' => 'Emmanuela', 'last_name' => 'Cristobal'],
            ['trans_date' => '2025-01-19 16:41:23', 'trans_inventory' => -2000, 'trans_comment' => 'POS 7473', 'trans_user' => 12, 'first_name' => 'Rowena', 'last_name' => 'Novio'],
            ['trans_date' => '2024-11-14 20:42:52', 'trans_inventory' => -1000, 'trans_comment' => 'Manual Edit of Quantity', 'trans_user' => 15, 'first_name' => null, 'last_name' => null],
        ];
    }

    public function testMovesByDayWithTheirReferences(): void
    {
        $days = Item_timeline::days(self::rows());
        $this->assertSame(['2025-11-04', '2025-01-19', '2024-11-14'], array_column($days, 'day'));
        $this->assertCount(2, $days[0]['moves']);
        $this->assertSame(['kind' => 'receiving', 'id' => 117], $days[0]['moves'][0]['ref']);
        $this->assertSame(['kind' => 'sale', 'id' => 7473], $days[1]['moves'][0]['ref']);
        $this->assertSame([-2000, 'Rowena Novio', 12], [$days[1]['moves'][0]['change'], $days[1]['moves'][0]['who'], $days[1]['moves'][0]['who_id']]);
        $this->assertNull($days[2]['moves'][0]['ref']);
        $this->assertSame('', $days[2]['moves'][0]['who'], 'a person gone from people: no name');
        $this->assertNull(Item_timeline::ref('POS sale 12'));
        $this->assertSame(['kind' => 'sale', 'id' => 5], Item_timeline::ref(' pos 5 '));
    }

    public function testPreviewsOnlyForWhatThePersonMayOpen(): void
    {
        $asked = [];
        $db = new class ($asked) {
            public function __construct(public array &$asked)
            {
            }

            public function select(string $sql, array $params): array
            {
                $this->asked[] = [str_contains($sql, '{sales}') ? 'sales' : 'receivings', array_values($params)];

                return str_contains($sql, '{sales}')
                    ? [['sale_id' => 7473, 'sale_time' => '2025-01-19 16:41:23', 'first_name' => 'Juan', 'last_name' => 'Cruz', 'paid' => 12900]]
                    : [['receiving_id' => 117, 'receiving_time' => '2025-11-04 08:11:54', 'company_name' => 'Zuellig']];
            }
        };
        $days = Item_timeline::days(self::rows());
        $both = Item_timeline::previews($db, $days, ['sale' => true, 'receiving' => true]);
        $this->assertSame(['at' => '2025-01-19 16:41:23', 'who' => 'Juan Cruz', 'total' => 12900], $both['sale'][7473]);
        $this->assertSame('Zuellig', $both['receiving'][117]['supplier']);
        $this->assertSame([['sales', [7473]], ['receivings', [117]]], $db->asked);
        $db->asked = [];
        $none = Item_timeline::previews($db, $days, ['sale' => false, 'receiving' => false]);
        $this->assertSame(['sale' => [], 'receiving' => []], $none);
        $this->assertSame([], $db->asked, 'nothing is read for what the person may not open');
    }
}
