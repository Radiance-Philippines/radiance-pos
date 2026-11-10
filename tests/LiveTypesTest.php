<?php
use PHPUnit\Framework\TestCase;

/*
 * The live events a page listens for are the ones the server sends (#291). An EventSource drops a named event nobody
 * listens to, and ts/rpos-live.ts once listened for "chat_read", which nothing sends, and not "badge", which a read on
 * another tab or device sends (Chat.php, Home.php): the badge counts stayed up there until some other event came.
 */
final class LiveTypesTest extends TestCase
{
    public function test_the_page_listens_for_every_type_the_server_sends_and_no_other(): void
    {
        $root = dirname(__DIR__);
        $sent = [];
        $calls = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/modules', FilesystemIterator::SKIP_DOTS));
        $files = iterator_to_array($it);
        $files[] = new SplFileInfo($root . '/core/Badges.php');
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $php = (string) file_get_contents($file->getPathname());
            $calls += preg_match_all('#Events::emit(?:_with_badges)?\(#', $php);
            // the third argument: the people may be a call with commas of its own (array_column($people, 'person_id'))
            preg_match_all("#Events::emit(?:_with_badges)?\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*?,\s*'([a-z_]+)',#", $php, $m);
            foreach ($m[1] as $type) {
                $sent[$type] = true;
            }
        }
        $sent = array_keys($sent);
        sort($sent);
        $this->assertGreaterThanOrEqual(10, $calls);
        $this->assertSame(['badge', 'chat', 'notice', 'scan'], $sent, 'every emit names its type as a literal');

        $live = (string) file_get_contents($root . '/ts/rpos-live.ts');
        $this->assertSame(1, preg_match("#var TYPES: RposLiveType\[\] = \[([^\]]*)\];#", $live, $types));
        preg_match_all("#'([a-z_]+)'#", $types[1], $listened);
        $heard = $listened[1];
        sort($heard);
        $this->assertSame($sent, $heard, 'ts/rpos-live.ts listens for exactly what is sent');
        $this->assertStringContainsString("type RposLiveType = 'notice' | 'chat' | 'badge' | 'scan';", (string) file_get_contents($root . '/ts/types/rpos-live.d.ts'));
        // who hears "badge": the counts in the top bar drop on the other tabs too
        $this->assertStringContainsString("document.addEventListener('rpos:live:badge'", (string) file_get_contents($root . '/ts/rpos-chat.ts'));
    }
}
