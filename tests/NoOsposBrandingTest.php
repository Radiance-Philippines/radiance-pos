<?php
use PHPUnit\Framework\TestCase;

/*
 * Radiance POS V3 is its own product (#184; owner, 2026-10-31: "yes patanggal lahat ng ospos branding", "its a totally
 * different product"): no line a person can see says OSPOS, RadOSPOS, Open Source Point of Sale or opensourcepos, in
 * any language (the screens' words), in the views and templates (what they print, comments and code names apart), in
 * the scripts' strings or in public/license; English and Taglish keep the same keys in the same order with the same
 * placeholders. Code names stay (the database's ospos_ tables, the #ospos page hook, --ospos-* tokens),
 * and so do the parity notes in comments and the repo's own docs.
 */
final class NoOsposBrandingTest extends TestCase
{
    private const BRAND = '/\bR?A?D?OSPOS\b|open\s*source\s*point\s*of\s*sale|opensourcepos/i';
    /** code names, never shown: the page hook, its stylesheet, its tokens, getElementById('ospos') */
    private const CODE_NAMES = '/id="ospos"|#ospos\b|ospos\.css|--ospos-[a-z0-9-]+|\'ospos\'/i';

    /** @return array<string, string> key => line of one language file */
    private static function lines(string $file): array
    {
        $lang = [];
        include $file;

        return $lang;
    }

    public function test_no_language_line_names_ospos(): void
    {
        $files = glob(dirname(__DIR__) . '/language/*/*_lang.php') ?: [];
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            foreach (self::lines($file) as $key => $line) {
                $this->assertDoesNotMatchRegularExpression(self::BRAND, (string) $line, basename(dirname($file)) . '/' . basename($file) . ' ' . $key);
            }
        }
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

    public function test_no_view_or_template_prints_ospos(): void
    {
        $root = dirname(__DIR__);
        $files = array_merge(
            glob($root . '/modules/*/views/*.php') ?: [],
            glob($root . '/modules/*/views/*/*.php') ?: [],
            glob($root . '/public/*.php') ?: [],
        );
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $shown = '';
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue; // the parity notes
                }
                $shown .= is_array($token) ? $token[1] : $token;
            }
            $this->assertDoesNotMatchRegularExpression(self::BRAND, (string) preg_replace(self::CODE_NAMES, '', $shown), substr($file, strlen($root) + 1));
        }
    }

    public function test_no_script_string_licence_or_fallback_news_names_ospos(): void
    {
        $root = dirname(__DIR__);
        foreach (glob($root . '/public/js/*.js') ?: [] as $file) {
            $code = (string) file_get_contents($file);
            $code = (string) preg_replace('#/\*.*?\*/#s', '', $code);
            $code = (string) preg_replace('#(^|\s)//[^\n]*#', '$1', $code);
            $this->assertDoesNotMatchRegularExpression(self::BRAND, (string) preg_replace(self::CODE_NAMES, '', $code), 'public/js/' . basename($file));
        }
        foreach (glob($root . '/public/license/*') ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression(self::BRAND, (string) file_get_contents($file), 'public/license/' . basename($file));
        }
        // the news shown when no feed answers, and a feed's post about the old OSPOS: never on Radiance POS V3
        $dir = sys_get_temp_dir() . '/rpos-news-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $none = \Radiance\News::posts($dir, 3, static fn (): ?array => null);
            $this->assertNotEmpty($none);
            foreach ($none as $post) {
                $this->assertDoesNotMatchRegularExpression(self::BRAND, $post['title'] . ' ' . $post['summary'] . ' ' . $post['url']);
            }
            $feed = json_encode(['posts' => [
                ['title' => 'Our hosted OSPOS retires after December 31, 2026', 'summary' => 'The Open Source Point of Sale we host…', 'date' => '2026-10-20', 'url' => 'https://radianceph.com/news/ospos-retires-december-2026/'],
                ['title' => 'Radiance POS V3 phones', 'summary' => 'Scan for the PC.', 'date' => '2026-10-31', 'url' => 'https://radianceph.com/news/pos-phones/'],
            ]]);
            @unlink($dir . '/radiance-news.json');
            $posts = \Radiance\News::posts($dir, 3, static fn (): array => ['body' => (string) $feed, 'modified' => time()]);
            $this->assertSame(['Radiance POS V3 phones'], array_column($posts, 'title'));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function test_the_product_is_radiance_pos_even_where_an_old_shop_file_says_ospos(): void
    {
        $values = new ReflectionProperty(\Radiance\AppConfig::class, 'values');
        $before = $values->getValue();
        try {
            foreach (['Open Source Point of Sale' => 'Radiance POS', 'OSPOS' => 'Radiance POS', '' => 'Radiance POS', 'Radiance POS' => 'Radiance POS'] as $stored => $shown) {
                \Radiance\AppConfig::set_all(['application_name' => $stored]);
                $this->assertSame($shown, rpos_product(), $stored);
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

    public function test_the_old_pos_stylesheet_is_not_shipped_and_the_brand_says_radiance_pos(): void
    {
        // #184: OSPOS's own ospos.css replaced by our rpos-layout.css; the brand beside the logo in both languages
        $root = dirname(__DIR__);
        $this->assertFileDoesNotExist($root . '/public/css/ospos.css');
        $this->assertStringContainsString("css/rpos-layout.css", (string) file_get_contents($root . '/modules/templates/views/radiance.php'));
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include $root . '/language/' . $code . '/radiance_lang.php';
            $this->assertSame('Radiance POS', $lang['radiance_point_of_sales'], $code);
        }
    }
}
