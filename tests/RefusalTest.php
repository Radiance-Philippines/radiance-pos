<?php
use PHPUnit\Framework\TestCase;

/*
 * A refusal says who to ask (#157, core/Refusal; the read-only sweep #151 found every "you may not" stopping at OSPOS's
 * "You do not have permission to access the module named Items"): then the owner gives it (Office > Employees > your
 * name > Permissions), or someone who may open Employees gives it to themselves. Both languages, same keys, Taglish in
 * the shop's own words.
 */
require_once __DIR__ . '/PeopleShopTest.php';

final class RefusalTest extends TestCase
{
    private const BANNED = ['/\binventor(y|ies)\b/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bkaha\b/iu', '/\brows?\b/iu'];

    protected function tearDown(): void
    {
        Radiance\Lang::use('en-US');
    }

    public function testItSaysWhoToAskOrThatTheyMayGiveItThemselves(): void
    {
        [$db, $file] = rpos_people_test_shop('refusal');
        try {
            Radiance\Lang::use('en-US');
            // johanna (4): no Employees, so the owner gives it
            $this->assertSame('You do not have permission to access the module named Items. Ask the owner to give it to you: Office > Employees > your name > Permissions.',
                Radiance\Refusal::no_permission('Items', $db, 4));
            // the admin (2) may open Employees: they give it to themselves
            $this->assertStringEndsWith('You can give it to yourself: Office > Employees > your name > Permissions.', Radiance\Refusal::no_permission('Items', $db, 2));
            // no one to look up (a page's line): the owner
            $this->assertStringEndsWith('Ask the owner to give it to you: Office > Employees > your name > Permissions.', Radiance\Refusal::no_permission('Office'));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function testBothLanguagesHaveTheSameLinesInTheShopsWords(): void
    {
        $read = static function (string $code): array {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_refusal_lang.php';

            return $lang;
        };
        $en = $read('en-US');
        $tl = $read('tl-PH');
        $this->assertSame(array_keys($en), array_keys($tl));
        foreach ($tl as $key => $value) {
            $this->assertNotSame($en[$key], $value, $key . ' is still English');
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $value, $key);
            }
            $this->assertStringContainsString('Opisina > Mga tauhan', $value, 'the menu\'s own Taglish names');
        }
    }
}
