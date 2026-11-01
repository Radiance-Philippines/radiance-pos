<?php
use PHPUnit\Framework\TestCase;

/*
 * Why stock was cut or added by hand (#199, modules/items/Stock_reasons.php): the codes a person picks and the ones the
 * screens give (the phone count, the CSV import, a new item), the stock move's comment "<label>: <remarks>", what each
 * refuses (no reason, Other without what happened, a cut reason on an add, Over on a cut, remarks too long), the labels
 * the Investigation keeps reading as hand changes with a reason, both languages' wording, and that nothing in the code
 * writes the old default "Manual Edit of Quantity" any more.
 */
require_once __DIR__ . '/../modules/items/Stock_reasons.php';

final class StockReasonsTest extends TestCase
{
    public function test_the_codes_their_labels_and_the_comment(): void
    {
        $this->assertSame(['lacking', 'over', 'expired', 'transfer', 'wrong_entry', 'switch', 'staff', 'supplier', 'other'], array_keys(Stock_reasons::CODES));
        $this->assertSame(['Lacking', 'Over', 'Expired / damaged', 'Transfer / pull-out', 'Wrong entry', 'Switch', 'Charged to staff', 'Returned to supplier', 'Other'], array_column(Stock_reasons::CODES, 0));
        $this->assertSame(['out' => ['lacking', 'expired', 'staff', 'supplier'], 'in' => ['over'], '' => ['transfer', 'wrong_entry', 'switch', 'other']], Stock_reasons::groups());
        $this->assertSame('Lacking: shelf B short by 2', Stock_reasons::comment('lacking', "  shelf B\n short   by 2 "));
        $this->assertSame('Over', Stock_reasons::comment('over'));
        $this->assertSame('Count: Counted on the phone (Pixel 9)', Stock_reasons::comment(Stock_reasons::COUNT, 'Counted on the phone (Pixel 9)'));
        $this->assertSame('Import: Quantity Imported from CSV', Stock_reasons::comment(Stock_reasons::IMPORT, 'Quantity Imported from CSV'));
        $this->assertSame('New item', Stock_reasons::comment(Stock_reasons::NEW_ITEM));
        $this->assertNull(Stock_reasons::label('manual'));
        $this->expectException(InvalidArgumentException::class);
        Stock_reasons::comment('manual');
    }

    public function test_what_each_reason_refuses(): void
    {
        $this->assertSame('rpos_items_reason_required', Stock_reasons::problem('', '', -1000));
        $this->assertSame('rpos_items_reason_required', Stock_reasons::problem('Manual Edit of Quantity', '', -1000));
        $this->assertSame('rpos_items_reason_required', Stock_reasons::problem('count', '', -1000), 'a person never picks the screens\' own');
        $this->assertNull(Stock_reasons::problem('count', '', -1000, true));
        $this->assertSame('rpos_items_reason_note_required', Stock_reasons::problem('other', '  ', -1000));
        $this->assertNull(Stock_reasons::problem('other', 'eaten by rats', -1000));
        $this->assertNull(Stock_reasons::problem('other', 'found a box', 1000), 'Other goes either way');
        foreach (['lacking', 'expired', 'staff', 'supplier'] as $cut) {
            $this->assertNull(Stock_reasons::problem($cut, '', -1000), $cut);
            $this->assertSame('rpos_items_reason_cut_only', Stock_reasons::problem($cut, '', 1000), $cut);
        }
        $this->assertNull(Stock_reasons::problem('over', '', 1000));
        $this->assertSame('rpos_items_reason_add_only', Stock_reasons::problem('over', '', -1000));
        foreach (['transfer', 'wrong_entry', 'switch'] as $either) {
            $this->assertNull(Stock_reasons::problem($either, '', -1000), $either);
            $this->assertNull(Stock_reasons::problem($either, '', 1000), $either);
        }
        $this->assertNull(Stock_reasons::problem('lacking', str_repeat('é', Stock_reasons::NOTE_MAX), -1000), 'characters, not bytes');
        $this->assertSame('rpos_items_reason_note_too_long', Stock_reasons::problem('lacking', str_repeat('a', Stock_reasons::NOTE_MAX + 1), -1000));
    }

    public function test_the_investigation_reads_every_one_as_a_hand_change_with_a_reason(): void
    {
        // its stock checks (Investigation_checks::MANUAL_STOCK, no_reason): not a sale's, a receiving's or a deleted
        // receiving's move, and never an empty comment; SQLite's LIKE, as the check runs it
        $db = new PDO('sqlite::memory:');
        $q = $db->prepare("SELECT :a NOT LIKE 'POS %' AND :b NOT LIKE 'RECV %' AND :c NOT LIKE 'Deleting receiving %' AND TRIM(:d) <> ''");
        foreach (array_merge(array_keys(Stock_reasons::CODES), array_keys(Stock_reasons::GIVEN)) as $code) {
            foreach ([Stock_reasons::comment($code), Stock_reasons::comment($code, 'POS 12 was short')] as $comment) {
                $q->execute(['a' => $comment, 'b' => $comment, 'c' => $comment, 'd' => $comment]);
                $this->assertSame(1, (int) $q->fetchColumn(), $comment);
            }
        }
    }

    public function test_every_reason_is_worded_in_both_languages(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include dirname(__DIR__) . '/language/' . $code . '/rpos_items_lang.php';
            foreach (array_merge(array_keys(Stock_reasons::CODES), ['out', 'in', 'either', 'pick', 'help', 'required', 'note_required', 'note_too_long', 'cut_only', 'add_only']) as $key) {
                $this->assertNotSame('', trim((string) ($lang['rpos_items_reason_' . $key] ?? '')), $code . ' rpos_items_reason_' . $key);
            }
        }
    }

    public function test_nothing_writes_the_old_default_any_more(): void
    {
        // #199: "Manual Edit of Quantity" stays a word of the language files (old stock moves keep it), never written
        $root = dirname(__DIR__);
        $found = [];
        foreach (['modules', 'core', 'tools', 'public', 'engine', 'config'] as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!str_ends_with($file->getFilename(), '.php') && !str_ends_with($file->getFilename(), '.js')) {
                    continue;
                }
                $text = (string) file_get_contents($file->getPathname());
                if (preg_match('/(items|giftcards)_manually_editing_of_quantity|[\'"]Manual Edit of Quantity[\'"]/', $text) === 1) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        $this->assertSame([], $found);
    }
}
