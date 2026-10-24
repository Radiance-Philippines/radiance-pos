<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * Share in chat (#62): the picker shows the record's card as the conversation will, the person's branches, their direct
 * conversations, then everyone else (each person once), and posts to chat/share_send. Who may share what is
 * Chat_mentions::resolve's (ChatMentionsTest); the conversation is the chat's own (made the first time).
 */
require_once __DIR__ . '/../modules/chat/lib/Chat_store.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_mentions.php';

final class ChatShareTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'rpos_chat'] as $file) {
            Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    private function render(array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/../modules/chat/views/share.php';

        return (string) ob_get_clean();
    }

    public function testThePickerShowsTheCardAndWhereItCanGo(): void
    {
        $html = $this->render([
            'ref' => 'item:12',
            'card' => ['kind' => 'item', 'ref_id' => 12, 'label' => 'Biogesic <500mg>', 'sub' => '₱5.00 · stock 40'],
            'list' => [
                ['key' => 'b1', 'kind' => 'location', 'title' => 'Lipa', 'other_id' => 0],
                ['key' => 'd7', 'kind' => 'direct', 'title' => 'Johanna Cruz', 'other_id' => 7],
            ],
            'people' => [7 => 'Johanna Cruz', 9 => 'Mark Reyes'],
        ]);
        $this->assertStringContainsString('hx-post="' . BASE_URL . 'chat/share_send"', $html);
        $this->assertStringContainsString('data-rpos-dialog-form', $html, 'the dialog\'s Send posts it');
        $this->assertStringContainsString('<input type="hidden" name="ref" value="item:12">', $html);
        $this->assertStringContainsString('<strong>Biogesic &lt;500mg&gt;</strong>', $html);
        foreach (['b1', 'd7', 'd9'] as $key) {
            $this->assertSame(1, substr_count($html, 'value="' . $key . '"'), $key);
        }
        $this->assertSame(1, substr_count($html, '<strong>Johanna Cruz</strong>'), 'a person with a conversation is listed once, with it');
        $this->assertLessThan(strpos($html, Lang::line('rpos_chat_share_people')), strpos($html, 'value="d7"'), 'the conversations before everyone else');
        $this->assertStringContainsString('data-rpos-share-name="mark reyes"', $html, 'the search reads lower case');
        $this->assertStringContainsString('maxlength="' . Chat_store::MAX_LENGTH . '"', $html);
    }

    public function testNothingToPickSaysSo(): void
    {
        $html = $this->render(['ref' => 'sale:5', 'card' => ['kind' => 'sale', 'ref_id' => 5, 'label' => 'POS 5', 'sub' => ''], 'list' => [], 'people' => []]);
        $this->assertStringContainsString('<span class="rpos-chat-ref-icon" aria-hidden="true">POS</span>', $html);
        $this->assertStringNotContainsString('type="radio"', $html);
        $this->assertStringContainsString('<p class="rpos-chat-none">' . Lang::line('rpos_chat_share_nobody') . '</p>', $html, 'no one at all, not "no results"');
    }
}
