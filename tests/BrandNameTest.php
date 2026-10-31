<?php
use PHPUnit\Framework\TestCase;

/*
 * Radiance POS V3 is its own product (#184; owner, 2026-10-31: "its a totally different product"; 2026-11-01): no file
 * of the repo names another product or points at one with other words, in any language, in code, comments, docs,
 * tests or file names. The names and words are written here as character codes, so this file does not spell them
 * either. English and Taglish keep the same keys in the same order with the same placeholders.
 */
final class BrandNameTest extends TestCase
{
    /** another product's names, and the English and Taglish words that point at it (character codes: see the header) */
    private const NAMES = '/\x6f\x73\x70\x6f\x73|\x6f\x70\x65\x6e\s*\x73\x6f\x75\x72\x63\x65\s*\x70\x6f\x69\x6e\x74|\x6f\x70\x65\x6e\x73\x6f\x75\x72\x63\x65\x70\x6f\x73|\b\x6f\x6c\x64\s+\x50\x4f\x53\b|\b(\x6c\x75\x6d\x61\x6e\x67|\x64\x61\x74\x69\x6e\x67)\s+\x50\x4f\x53\b/i';
    /** what is never read: the shops' own files, built and binary things */
    private const SKIP_DIRS = ['.git', '.claude', 'node_modules', 'target', 'tenants', 'run', 'vendor-src', '.phpunit.cache'];
    private const SKIP_TYPES = '/\.(png|jpe?g|gif|webp|ico|svgz|webm|mp4|m4a|mp3|ogg|opus|wav|woff2?|ttf|eot|otf|pdf|zip|gz|tgz|br|sqlite|db|phar|wasm|onnx|bin)$/i';

    public function test_no_file_names_another_product(): void
    {
        $root = dirname(__DIR__);
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $f): bool => !($f->isDir() && in_array($f->getFilename(), self::SKIP_DIRS, true)),
        ));
        $read = 0;
        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (preg_match(self::NAMES, $path) === 1) {
                $found[] = $path . ' (its name)';
            }
            if (!$file->isFile() || preg_match(self::SKIP_TYPES, $path) === 1 || $file->getSize() > 20_000_000 || str_starts_with($path, 'bin/') || $path === '.phpunit.result.cache') {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            if (str_contains(substr($text, 0, 8000), "\0")) {
                continue; // binary
            }
            $read++;
            if (preg_match_all(self::NAMES, $text, $m, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m[0] as [, $at]) {
                    $found[] = $path . ':' . (substr_count(substr($text, 0, $at), "\n") + 1);
                }
            }
        }
        $this->assertGreaterThan(1000, $read, 'the whole repo was read');
        $this->assertSame([], $found, 'names another product');
    }

    /** @return array<string, string> key => line of one language file */
    private static function lines(string $file): array
    {
        $lang = [];
        include $file;

        return $lang;
    }

    public function test_english_and_taglish_keep_the_same_keys_order_and_placeholders(): void
    {
        $root = dirname(__DIR__) . '/language';
        $names = static fn (string $code): array => array_map('basename', glob($root . '/' . $code . '/*_lang.php') ?: []);
        $this->assertSame($names('en-US'), $names('tl-PH'), 'the same files');
        $tokens = static function (string $line): array {
            preg_match_all('/%\d+\$[sd]|%\d+|%[sd]|<[^>]+>|\{\d+\}/', $line, $m);
            $set = array_values(array_unique($m[0]));
            sort($set);

            return $set;
        };
        foreach ($names('en-US') as $name) {
            $en = self::lines($root . '/en-US/' . $name);
            $tl = self::lines($root . '/tl-PH/' . $name);
            $this->assertSame(array_keys($en), array_keys($tl), $name . ': the same keys, in the same order');
            foreach ($en as $key => $line) {
                if ($line === '' || ($tl[$key] ?? '') === '') {
                    continue; // a line one language leaves to the other
                }
                $this->assertSame($tokens($line), $tokens($tl[$key]), $name . ' ' . $key . ': the same placeholders');
            }
        }
    }

    public function test_the_news_never_shows_a_post_about_another_product(): void
    {
        // the news shown when no feed answers, and a feed's post naming another product (written as character codes)
        $other = "\x4f\x53\x50\x4f\x53";
        $dir = sys_get_temp_dir() . '/rpos-news-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $none = \Radiance\News::posts($dir, 3, static fn (): ?array => null);
            $this->assertNotEmpty($none);
            foreach ($none as $post) {
                $this->assertDoesNotMatchRegularExpression(self::NAMES, $post['title'] . ' ' . $post['summary'] . ' ' . $post['url']);
            }
            $feed = json_encode(['posts' => [
                ['title' => 'Our hosted ' . $other . ' retires after December 31, 2026', 'summary' => 'What we host…', 'date' => '2026-10-20', 'url' => 'https://radianceph.com/news/' . strtolower($other) . '-retires-december-2026/'],
                ['title' => 'Radiance POS V3 phones', 'summary' => 'Scan for the PC.', 'date' => '2026-10-31', 'url' => 'https://radianceph.com/news/pos-phones/'],
            ]]);
            @unlink($dir . '/radiance-news.json');
            $posts = \Radiance\News::posts($dir, 3, static fn (): array => ['body' => (string) $feed, 'modified' => time()]);
            $this->assertSame(['Radiance POS V3 phones'], array_column($posts, 'title'));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function test_the_product_is_radiance_pos_whatever_a_shop_file_says(): void
    {
        $values = new ReflectionProperty(\Radiance\AppConfig::class, 'values');
        $before = $values->getValue();
        try {
            $stored = ["\x4f\x70\x65\x6e \x53\x6f\x75\x72\x63\x65 \x50\x6f\x69\x6e\x74 \x6f\x66 \x53\x61\x6c\x65" => 'Radiance POS', "\x4f\x53\x50\x4f\x53" => 'Radiance POS', 'Shop POS' => 'Radiance POS', '' => 'Radiance POS', 'Radiance POS' => 'Radiance POS', 'Radiance POS V3' => 'Radiance POS V3'];
            foreach ($stored as $name => $shown) {
                \Radiance\AppConfig::set_all(['application_name' => $name]);
                $this->assertSame($shown, rpos_product(), $name);
            }
        } finally {
            $values->setValue(null, $before);
        }
    }

    public function test_the_words_a_shop_file_keeps_stay_as_they_were(): void
    {
        // saved into the shop's data as they are (a payment's type, a stock change's comment, a pack's name) and
        // matched later (the cash count, the reports, the investigation), so #184's rewording left them alone
        $lines = [];
        foreach (['sales', 'expenses', 'items', 'giftcards'] as $file) {
            $lines += self::lines(dirname(__DIR__) . '/language/en-US/' . $file . '_lang.php');
        }
        $kept = [
            'sales_cash' => 'Cash', 'sales_check' => 'Check', 'sales_credit' => 'Credit Card', 'sales_debit' => 'Debit Card', 'sales_due' => 'Due',
            'sales_giftcard' => 'Gift Card', 'sales_rewards' => 'Reward Points', 'sales_gcash' => 'GCash', 'sales_withholding' => 'Withholding Tax',
            'sales_upi' => 'UPI', 'sales_cash_adjustment' => 'Cash Adjustment', 'sales_cash_deposit' => 'Cash Deposit', 'sales_credit_deposit' => 'Credit Deposit',
            'sales_cash_filter' => 'Cash', 'sales_check_filter' => 'Check', 'sales_credit_filter' => 'Credit Card', 'sales_due_filter' => 'Due',
            'expenses_cash' => 'Cash', 'expenses_check' => 'Check', 'expenses_credit' => 'Credit Card', 'expenses_debit' => 'Debit Card', 'expenses_due' => 'Due',
            'items_manually_editing_of_quantity' => 'Manual Edit of Quantity', 'items_inventory_CSV_import_quantity' => 'Quantity Imported from CSV',
            'items_default_pack_name' => 'Each', 'giftcards_manually_editing_of_quantity' => 'Manual Edit of Quantity',
        ];
        foreach ($kept as $key => $line) {
            $this->assertSame($line, $lines[$key] ?? null, $key);
        }
    }

    public function test_our_page_frame_and_the_brand_says_radiance_pos(): void
    {
        // #184: the page frame is our rpos-layout.css; the brand beside the logo in both languages
        $root = dirname(__DIR__);
        $this->assertStringContainsString("css/rpos-layout.css", (string) file_get_contents($root . '/modules/templates/views/radiance.php'));
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include $root . '/language/' . $code . '/radiance_lang.php';
            $this->assertSame('Radiance POS', $lang['radiance_point_of_sales'], $code);
        }
    }
}
