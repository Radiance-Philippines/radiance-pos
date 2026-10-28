<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use RposConfig\Crypt;
use RposConfig\Logo;
use RposConfig\NumberLocale;
use RposConfig\Options;
use RposConfig\Rules;

/*
 * Settings (modules/config): what each tab writes for what was posted, no database. The RadOSPOS bugs that must not come
 * back: an unticked box saved as NULL (C-056), anyone but person 1 switching the shop off (C-052), the Taglish shop's
 * language list showing English (C-057), the logo cleared by a save without a new one (C-058), values altered on the way.
 */
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Crypt.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';
require_once __DIR__ . '/../modules/config/lib/Logo.php';
require_once __DIR__ . '/../modules/config/lib/Form.php';
require_once __DIR__ . '/../modules/config/lib/Mailchimp.php';

final class ConfigRulesTest extends TestCase
{
    /** CodeIgniter 3's Encryption (RadOSPOS vendor copy) encrypted "smtp-pässword" with this key */
    private const CI3_KEY = 'rpos-test-key-0123456789abcdef0123456789abcdef0123456789abcdef';
    private const CI3_SECRET = '3f01576a9a703bfa47b9df766fa1b30791288a0bfb43418b7b5ea7da9e30c4ad41c2fdb5fe00a93b570b94b12de170c6d889f75ffc3ed7e4bad87d923736f5f2mkJPMeU8cR4xyIbNwXQWLimkdGH8/rI2SV2BSCRb6ng=';

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'config', 'rpos_config', 'items', 'sales', 'suppliers', 'enum'] as $file) {
            Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    // ------------------------------------------------------------ checkboxes (C-056)

    public function test_an_unticked_box_saves_its_off_value_never_null(): void
    {
        // the hidden '' twin alone = unticked; OSPOS saved post() != null as a boolean: '0'
        $tax = Rules::tax(['tax_included' => '', 'sc_pwd_vat_exempt' => '', 'use_destination_based_tax' => 'use_destination_based_tax'], [], [], []);
        $this->assertSame('0', $tax['values']['tax_included']);
        $this->assertSame('0', $tax['values']['sc_pwd_vat_exempt']);
        $this->assertSame('1', $tax['values']['use_destination_based_tax']);

        // Locale's "Date or time filter" was saved as the raw post: '' unticked (RadOSPOS saved NULL and the tab failed)
        $locale = Rules::locale(['date_or_time_format' => '']);
        $this->assertSame('', $locale['values']['date_or_time_format']);
        $this->assertSame('date_or_time_format', Rules::locale(['date_or_time_format' => 'date_or_time_format'])['values']['date_or_time_format']);

        foreach (array_merge($tax['values'], $locale['values']) as $key => $value) {
            $this->assertIsString($value, $key . ' is text, never NULL');
        }
    }

    public function test_a_disabled_field_is_not_posted_and_keeps_its_value(): void
    {
        // destination-based tax disables the default rates and "tax included": they are not posted, so not written
        $tax = Rules::tax(['use_destination_based_tax' => 'use_destination_based_tax', 'default_tax_code' => '1', 'tax_id' => 'X'], ['' => '', '1' => 'default'], [], []);
        $this->assertSame([], $tax['errors']);
        $this->assertArrayNotHasKey('tax_included', $tax['values']);
        $this->assertArrayNotHasKey('default_tax_1_rate', $tax['values']);
        $this->assertSame('1', $tax['values']['default_tax_code']);

        // the receipt's jsPrintSetup margins and boxes, disabled without the add-on
        $receipt = Rules::receipt(['receipt_font_size' => '16', 'print_delay_autoreturn' => '0', 'receipt_show_taxes' => '']);
        $this->assertArrayNotHasKey('print_top_margin', $receipt['values']);
        $this->assertArrayNotHasKey('print_silently', $receipt['values']);
        $this->assertSame('0', $receipt['values']['receipt_show_taxes']);
    }

    // ------------------------------------------------------------ C-052

    public function test_only_person_1_writes_application_status_and_notice(): void
    {
        $post = ['application_status' => '', 'application_notice' => 'Pay <b>now</b>', 'lines_per_page' => '25'];
        $admin = Rules::general($post, false);
        $this->assertArrayNotHasKey('application_status', $admin['values'], 'person 2 saving General must not switch the shop off');
        $this->assertArrayNotHasKey('application_notice', $admin['values']);
        $this->assertSame('25', $admin['values']['lines_per_page']);

        // even a forged post with status 0 from someone else is ignored
        $forged = Rules::general(['application_status' => '', 'application_notice' => 'x'], false);
        $this->assertSame([], array_intersect_key($forged['values'], ['application_status' => 1, 'application_notice' => 1]));

        $super = Rules::general($post, true);
        $this->assertSame('0', $super['values']['application_status']);
        $this->assertSame('Pay &lt;b&gt;now&lt;/b&gt;', $super['values']['application_notice'], 'stored as OSPOS does (htmlspecialchars), shown decoded');
        $this->assertSame('1', Rules::general(['application_status' => 'application_status'], true)['values']['application_status']);
    }

    /** item attributes (#155): hidden unless Radiance support turns them on; nobody else's post moves the switch */
    public function test_only_radiance_support_shows_the_item_attributes(): void
    {
        $this->assertArrayNotHasKey('rpos_attributes_shown', Rules::general(['rpos_attributes_shown' => 'rpos_attributes_shown', 'lines_per_page' => '25'], false)['values']);
        $this->assertSame('1', Rules::general(['rpos_attributes_shown' => 'rpos_attributes_shown', 'lines_per_page' => '25'], true)['values']['rpos_attributes_shown']);
        // the unticked checkbox posts its empty value
        $this->assertSame('0', Rules::general(['rpos_attributes_shown' => '', 'lines_per_page' => '25'], true)['values']['rpos_attributes_shown']);
    }

    public function test_general_tab_values(): void
    {
        $r = Rules::general([
            'login_form' => 'floating_labels', 'default_sales_discount' => '5', 'default_sales_discount_type' => '',
            'default_receivings_discount' => '0', 'default_receivings_discount_type' => '1', 'image_allowed_types_shown' => '1',
            'image_allowed_types' => ['png', 'jpg', 'exe'], 'image_max_width' => '640', 'image_max_height' => '480', 'image_max_size' => '128',
            'gcaptcha_enable' => '', 'gcaptcha_site_key' => '', 'show_office_group' => 'show_office_group', 'category_dropdown' => '',
            'suggestions_second_column' => '', 'giftcard_number' => 'random',
        ], true);
        $this->assertSame([], $r['errors']);
        $this->assertSame('jpg|png', $r['values']['image_allowed_types'], 'in the offered order, only offered types');
        $this->assertSame('0', $r['values']['default_sales_discount_type']);
        $this->assertSame('1', $r['values']['default_receivings_discount_type']);
        $this->assertSame('', $r['values']['suggestions_second_column']);
        $this->assertTrue($r['office_group']);
        $this->assertFalse($r['category_dropdown']);
        $this->assertNull(Rules::general([], true)['office_group'], 'not posted: the office icon is left alone');

        // reCAPTCHA on needs both keys
        $captcha = Rules::general(['gcaptcha_enable' => 'gcaptcha_enable', 'gcaptcha_site_key' => '', 'gcaptcha_secret_key' => 's'], true);
        $this->assertArrayHasKey('gcaptcha_site_key', $captcha['errors']);
        $this->assertSame([], $captcha['values'], 'nothing is saved while a field is wrong');
    }

    public function test_the_order_lead_time_and_cover_are_whole_days(): void
    {
        // Start from Low stock's two settings (modules/orders, #78), written only when posted
        $r = Rules::general(['rpos_order_lead_days' => '10', 'rpos_order_cover_days' => '0'], false);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['10', '0'], [$r['values']['rpos_order_lead_days'], $r['values']['rpos_order_cover_days']]);
        $this->assertArrayNotHasKey('rpos_order_lead_days', Rules::general([], false)['values']);
        foreach (['7.5', '366', '-1', 'abc', ''] as $bad) {
            $this->assertArrayHasKey('rpos_order_lead_days', Rules::general(['rpos_order_lead_days' => $bad], false)['errors'], $bad);
        }
    }

    public function test_update_notices_are_kept_for_whole_months_1_to_24(): void
    {
        // Settings > General (#107): written only when posted, 6 shown when not set, with its plain-words line
        $r = Rules::general(['rpos_notice_update_months' => '12'], false);
        $this->assertSame([], $r['errors']);
        $this->assertSame('12', $r['values']['rpos_notice_update_months']);
        $this->assertArrayNotHasKey('rpos_notice_update_months', Rules::general([], false)['values']);
        foreach (['0', '25', '1.5', '-1', 'abc', ''] as $bad) {
            $this->assertArrayHasKey('rpos_notice_update_months', Rules::general(['rpos_notice_update_months' => $bad], false)['errors'], $bad);
        }
        $this->assertSame(Lang::line('rpos_config_number_range', Lang::line('rpos_config_notice_update_months'), '1', '24'), Rules::general(['rpos_notice_update_months' => '1.5'], false)['errors']['rpos_notice_update_months']);

        \Radiance\AppConfig::set_all(['currency_symbol' => '₱']);
        $html = $this->render('general', ['c' => ['image_allowed_types' => 'png'], 'office_group' => false]);
        $this->assertSame(1, preg_match('#<input[^>]* name="rpos_notice_update_months"[^>]*>#', $html, $m));
        foreach (['type="number"', 'min="1"', 'max="24"', 'step="1"', 'aria-describedby="rpos_notice_update_months_help"', 'value="6"'] as $attribute) {
            $this->assertStringContainsString(' ' . $attribute, $m[0]);
        }
        $this->assertStringContainsString('<p class="rpos-help" id="rpos_notice_update_months_help">' . rpos_e(Lang::line('rpos_config_notice_update_months_help')) . '</p>', $html);
        $this->assertStringContainsString('value="3">', $this->render('general', ['c' => ['image_allowed_types' => 'png', 'rpos_notice_update_months' => '3'], 'office_group' => false]));
        // both languages say it
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_config_lang.php';
            $this->assertGreaterThan(40, mb_strlen($lang['rpos_config_notice_update_months_help'] ?? ''), $code);
            $this->assertNotSame('', $lang['rpos_config_notice_update_months'] ?? '', $code);
        }
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function bad_numbers(): array
    {
        return [
            'lines per page below 10' => [['lines_per_page' => '5'], 'lines_per_page'],
            'lines per page not a number' => [['lines_per_page' => 'abc'], 'lines_per_page'],
            'lines per page empty' => [['lines_per_page' => ''], 'lines_per_page'],
            'discount above 100' => [['default_sales_discount' => '150'], 'default_sales_discount'],
            'image width above 3840' => [['image_max_width' => '5000'], 'image_max_width'],
            'image size below 128' => [['image_max_size' => '10'], 'image_max_size'],
        ];
    }

    #[DataProvider('bad_numbers')]
    public function test_numbers_are_checked_as_on_ospos(array $post, string $field): void
    {
        $r = Rules::general($post, false);
        $this->assertArrayHasKey($field, $r['errors']);
        $this->assertSame([], $r['values']);
    }

    public function test_a_choice_must_be_offered(): void
    {
        $this->assertArrayHasKey('login_form', Rules::general(['login_form' => 'evil'], true)['errors']);
        $this->assertArrayHasKey('barcode_type', Rules::barcode(['barcode_type' => 'QR'], ['0' => 'none'])['errors']);
        $this->assertArrayHasKey('protocol', Rules::email(['protocol' => 'ftp'], '')['errors']);
        $this->assertSame('h:i:s A', Rules::locale(['timeformat' => 'H:i:s'])['values']['timeformat'], 'OSPOS: no 24-hour time (C-054)');
        $this->assertSame('Asia/Manila', Rules::locale(['timezone' => 'Asia/Manila'])['values']['timezone']);
        $this->assertArrayHasKey('timezone', Rules::locale(['timezone' => 'Mars/Olympus'])['errors']);
    }

    // ------------------------------------------------------------ C-057

    public function test_the_language_list_preselects_the_stored_language(): void
    {
        $this->assertSame('tl-PH:talong', Options::language_choice('tl-PH', 'talong'));
        // what RadOSPOS saved after f303b0c: the code is Taglish, the name CodeIgniter's English fallback
        $this->assertSame('tl-PH:talong', Options::language_choice('tl-PH', 'english'));
        $this->assertSame('en-US:english', Options::language_choice('en-US', 'english'));
        $this->assertSame('en-US:english', Options::language_choice('', ''));

        $saved = Rules::locale(['language' => 'tl-PH:talong'])['values'];
        $this->assertSame(['language_code' => 'tl-PH', 'language' => 'talong'], array_intersect_key($saved, ['language_code' => 1, 'language' => 1]));
        $this->assertArrayHasKey('language', Rules::locale(['language' => '../../etc:passwd'])['errors']);
    }

    public function test_the_locale_tab_shows_tagalog_selected_for_a_taglish_shop(): void
    {
        $html = $this->render('locale', ['c' => ['language_code' => 'tl-PH', 'language' => 'english', 'timezone' => 'Asia/Manila', 'number_locale' => 'en_PH'], 'example' => '₱1,234,567,890.12']);
        $this->assertMatchesRegularExpression('#<option value="tl-PH:talong" selected>#', $html);
        $this->assertDoesNotMatchRegularExpression('#<option value="en-US:english" selected>#', $html);
        $this->assertMatchesRegularExpression('#<option value="Asia/Manila" selected>#', $html);
    }

    public function test_the_file_types_picker_is_one_column_of_ticks_that_counts_its_choice(): void
    {
        $html = $this->render('general', ['c' => ['image_allowed_types' => 'jpg|gif|png', 'currency_symbol' => '₱'], 'office_group' => false]);
        // RadOSPOS's selectpicker, data-selected-text-format "count > 1": closed, it counts the three types
        $this->assertStringContainsString('data-id="image_allowed_types" title="3 items selected"><div class="filter-option"><div class="filter-option-inner"><div class="filter-option-inner-inner">3 items selected</div>', $html);
        $this->assertStringContainsString('<li class="selected"><label class="rpos-option"><input type="checkbox" name="image_allowed_types[]" value="gif" checked><span class="glyphicon glyphicon-ok check-mark" aria-hidden="true"></span><span class="text">gif</span></label></li>', $html);
        $this->assertStringContainsString('<li class=""><label class="rpos-option"><input type="checkbox" name="image_allowed_types[]" value="webp"><span class="glyphicon glyphicon-ok check-mark" aria-hidden="true"></span><span class="text">webp</span></label></li>', $html);
        $this->assertStringNotContainsString('rpos-multi-menu', $html);
        // one type: its name; none: the picker's "nothing selected"
        $this->assertStringContainsString('<div class="filter-option-inner-inner">png</div>', $this->render('general', ['c' => ['image_allowed_types' => 'png'], 'office_group' => false]));
        $this->assertStringContainsString('<div class="filter-option-inner-inner">' . Lang::line('common_none_selected_text') . '</div>', $this->render('general', ['c' => ['image_allowed_types' => ''], 'office_group' => false]));
    }

    public function test_an_info_tip_follows_its_box_after_a_space_as_on_ospos(): void
    {
        $html = \RposConfig\Form::checkbox_row('config_enforce_privacy', 'enforce_privacy', false, 'config_enforce_privacy_tooltip');
        $this->assertMatchesRegularExpression('#id="enforce_privacy" value="enforce_privacy">\n&nbsp;\n<label class="tw-form-label rpos-tip"><span class="glyphicon glyphicon-info-sign"#', $html);
    }

    // ------------------------------------------------------------ C-058 and the logo

    public function test_saving_information_without_a_new_logo_does_not_touch_the_logo(): void
    {
        $r = Rules::info(['company' => 'PGT', 'address' => 'Bago City', 'phone' => '0966 763 8737', 'email' => '', 'return_policy' => 'No returns', 'website' => '', 'fax' => '']);
        $this->assertSame([], $r['errors']);
        $this->assertArrayNotHasKey('company_logo', $r['values']);
        $this->assertSame([null, null], Logo::store(['name' => '', 'error' => UPLOAD_ERR_NO_FILE], sys_get_temp_dir()), 'no file chosen: nothing to store, no error');
    }

    public function test_information_requires_its_fields(): void
    {
        $r = Rules::info(['company' => ' ', 'address' => '', 'phone' => '1', 'return_policy' => 'x', 'email' => 'not-an-email']);
        $this->assertSame(['company', 'address', 'phone', 'email'], array_keys($r['errors']));
        $this->assertSame(Lang::line('common_email_invalid_format'), $r['errors']['email']);
    }

    public function test_information_is_strict_but_the_contact_number_is_not_required(): void
    {
        // owner, 2026-10-25: "make the contact number not required.", "inputs are not strict???" (the setup took "ewrwerew")
        $r = Rules::info(['company' => 'Botika', 'address' => '123 Rizal St., Antipolo City', 'phone' => '', 'return_policy' => 'x', 'email' => '']);
        $this->assertSame([], $r['errors'], 'no contact number is fine');
        $r = Rules::info(['company' => 'Botika', 'address' => 'erwrewr', 'phone' => 'ewrwerew', 'return_policy' => 'x', 'email' => '']);
        $this->assertSame(['address', 'phone'], array_keys($r['errors']));
        $this->assertSame(Lang::line('rpos_config_address_invalid'), $r['errors']['address']);
        $this->assertSame(Lang::line('rpos_config_phone_invalid'), $r['errors']['phone']);
        $this->assertSame(['company'], array_keys(Rules::info(['company' => '12', 'address' => 'Bago City', 'phone' => '', 'return_policy' => 'x', 'email' => ''])['errors']));
    }

    public function test_a_logo_is_a_small_gif_jpeg_or_png_and_never_overwrites(): void
    {
        $dir = sys_get_temp_dir() . '/rpos-logo-' . bin2hex(random_bytes(4));
        $png = $this->image(120, 60);
        try {
            [$name, $error] = Logo::store(['name' => 'logo.png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK], $dir, false);
            $this->assertNull($error);
            $this->assertSame('company_logo.png', $name);
            [$second] = Logo::store(['name' => 'logo.png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK], $dir, false);
            $this->assertSame('company_logo1.png', $second, 'CodeIgniter upload never overwrites: the next name is used');
            $this->assertSame($dir . '/company_logo.png', Logo::path('company_logo.png', $dir));
            $this->assertNull(Logo::path('../company_logo.png', $dir));

            $big = $this->image(900, 100);
            [$none, $too_large] = Logo::store(['name' => 'big.png', 'tmp_name' => $big, 'error' => UPLOAD_ERR_OK], $dir, false);
            $this->assertNull($none);
            $this->assertSame(Lang::line('rpos_config_upload_too_large', '800', '680'), $too_large);

            $text = tempnam(sys_get_temp_dir(), 'rpos');
            file_put_contents($text, '<?php echo "not an image";');
            [, $bad] = Logo::store(['name' => 'shell.php.png', 'tmp_name' => $text, 'error' => UPLOAD_ERR_OK], $dir, false);
            $this->assertSame(Lang::line('rpos_config_upload_bad_type'), $bad);
            @unlink($text);
            @unlink($big);
        } finally {
            @unlink($png);
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($dir);
        }
    }

    // ------------------------------------------------------------ values kept as typed

    public function test_text_keeps_its_full_value(): void
    {
        $start = "\nTHIS RECEIPT SERVES AS A SALES INVOICE.\r\n\"Salamat\" & <b>balik</b> po! ₱ ñ 😀 ";
        $policy = $start . str_repeat('x', 500 - mb_strlen($start));
        $r = Rules::info(['company' => "O'Brien & \"Sons\"", 'address' => 'Bago City', 'phone' => '', 'return_policy' => $policy]);
        $this->assertSame($policy, $r['values']['return_policy'], 'stored exactly as typed: no trimming, all 500 characters');

        // one character more than OSPOS's varchar(500) holds is refused, never cut
        $long = Rules::info(['company' => 'Co', 'address' => 'Bago City', 'phone' => '', 'return_policy' => $policy . 'x']);
        $this->assertSame([], $long['values']);
        $this->assertArrayHasKey('return_policy', $long['errors']);
        $this->assertSame("O'Brien & \"Sons\"", $r['values']['company']);

        // and shown so the browser posts it back unchanged (the leading newline survives the <textarea>)
        $html = \RposConfig\Form::textarea('return_policy', $policy);
        $this->assertSame($policy, html_entity_decode(preg_replace('#^<textarea[^>]*>\n(.*)</textarea>$#s', '$1', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $input = \RposConfig\Form::input('company', "O'Brien & \"Sons\"");
        $this->assertStringContainsString('value="O&#039;Brien &amp; &quot;Sons&quot;"', $input);
    }

    public function test_tax_rates_are_read_in_the_shops_number_format(): void
    {
        $this->assertSame('12.5', NumberLocale::parse('12.50', 'en_PH', true));
        $this->assertSame('1234.5', NumberLocale::parse('1,234.50', 'en_PH', true));
        $this->assertSame('12', NumberLocale::parse('12.00', 'en_PH', true));
        $this->assertNull(NumberLocale::parse('12%', 'en_PH', true));
        if (class_exists(\NumberFormatter::class)) {
            $this->assertSame('12.5', NumberLocale::parse('12,50', 'de_DE', true));
        }
        $r = Rules::tax(['default_tax_1_rate' => '12.00', 'default_tax_2_rate' => '', 'default_tax_1_name' => 'VAT'], [], [], []);
        $this->assertSame('12', $r['values']['default_tax_1_rate']);
        $this->assertSame('', $r['values']['default_tax_2_rate']);
        $this->assertArrayHasKey('default_tax_1_rate', Rules::tax(['default_tax_1_rate' => 'twelve'], [], [], [])['errors']);
    }

    public function test_barcode_formats_are_json_as_ospos_writes_them(): void
    {
        $fonts = ['0' => 'none', 'Arial.ttf' => 'Arial.ttf'];
        $this->assertSame('null', Rules::barcode(['barcode_formats_shown' => '1'], $fonts)['values']['barcode_formats']);
        $this->assertSame('["02(\\\\d{5})","x\\/y"]', Rules::barcode(['barcode_formats_shown' => '1', 'barcode_formats' => ['02(\d{5})', 'x/y', '02(\d{5})', ' ']], $fonts)['values']['barcode_formats']);
        $this->assertArrayNotHasKey('barcode_formats', Rules::barcode([], $fonts)['values']);
        $this->assertSame('Arial.ttf', Rules::barcode(['barcode_font' => 'Arial.ttf'], $fonts)['values']['barcode_font']);
    }

    // ------------------------------------------------------------ secrets

    public function test_secrets_are_stored_the_way_codeigniter_3_encrypts_them(): void
    {
        $this->assertSame('smtp-pässword', Crypt::decrypt(self::CI3_SECRET, self::CI3_KEY), 'a value OSPOS stored reads');
        $this->assertNull(Crypt::decrypt(self::CI3_SECRET, self::CI3_KEY . 'x'), 'another key: refused by the HMAC');
        $this->assertNull(Crypt::decrypt(substr(self::CI3_SECRET, 0, -4) . 'AAA=', self::CI3_KEY), 'tampered: refused');
        $this->assertSame('', Crypt::decrypt(Crypt::encrypt('', self::CI3_KEY), self::CI3_KEY));
    }

    public function test_a_blank_password_keeps_the_saved_one(): void
    {
        $blank = Rules::email(['protocol' => 'smtp', 'smtp_pass' => ''], self::CI3_KEY);
        $this->assertArrayNotHasKey('smtp_pass', $blank['values']);

        $typed = Rules::email(['protocol' => 'smtp', 'smtp_pass' => 's3cret'], self::CI3_KEY);
        $this->assertSame('s3cret', Crypt::decrypt($typed['values']['smtp_pass'], self::CI3_KEY));

        $no_key = Rules::email(['smtp_pass' => 's3cret'], '');
        $this->assertArrayNotHasKey('smtp_pass', $no_key['values'], 'without the shop key the password is not stored (OSPOS stored it empty)');
        $this->assertSame([Lang::line('rpos_config_no_encryption_key')], $no_key['warnings']);

    }

    public function test_mailchimp_values_are_encrypted_even_when_empty(): void
    {
        $r = Rules::mailchimp(['mailchimp_api_key' => '', 'mailchimp_list_id' => 'abc'], self::CI3_KEY);
        $this->assertSame('', Crypt::decrypt($r['values']['mailchimp_api_key'], self::CI3_KEY));
        $this->assertSame('abc', Crypt::decrypt($r['values']['mailchimp_list_id'], self::CI3_KEY));
    }

    public function test_a_mailchimp_key_only_reaches_mailchimp(): void
    {
        $asked = [];
        $get = function (string $url) use (&$asked): string {
            $asked[] = $url;

            return '{"lists":[{"id":"a1","name":"Suki","stats":{"member_count":12}}]}';
        };
        $this->assertSame(['a1' => 'Suki [12]'], \RposConfig\Mailchimp::lists('0123abcd-us21', $get));
        $this->assertStringStartsWith('https://us21.api.mailchimp.com/3.0/lists?', $asked[0]);
        $this->assertSame([], \RposConfig\Mailchimp::lists('x-evil.example/', $get), 'not a data centre: nothing is asked');
        $this->assertCount(1, $asked);
    }

    // ------------------------------------------------------------ repeating rows

    public function test_location_names_are_required_unique_and_without_underscore(): void
    {
        $existing = [1 => 'stock', 2 => 'Annex'];
        $ok = Rules::locations(['stock_location' => [1 => 'stock', 2 => 'Bodega'], 'stock_location_new' => ['Main Branch', '']], $existing);
        $this->assertSame([], $ok['errors']);
        $this->assertSame([[1, 'stock'], [2, 'Bodega'], [null, 'Main Branch']], array_map(fn ($r) => [$r['id'], $r['name']], $ok['rows']), 'a blank added row is dropped');

        $bad = Rules::locations(['stock_location' => [1 => 'Stock', 2 => ''], 'stock_location_new' => ['stock', 'main_branch']], $existing);
        $this->assertSame(['stock_location_2', 'stock_location_new_0', 'stock_location_new_1'], array_keys($bad['errors']));
        $this->assertSame(Lang::line('config_stock_location_duplicate'), $bad['errors']['stock_location_new_0'], 'case aside, as the database compares');
        $this->assertSame(Lang::line('config_stock_location_invalid_chars'), $bad['errors']['stock_location_new_1']);

        // an id that is not a saved location (a deleted one, or made up) is a new row, never a revived one
        $this->assertNull(Rules::locations(['stock_location' => [7 => 'Ghost']], $existing)['rows'][0]['id']);
    }

    public function test_rewards_need_a_name_and_a_points_percent(): void
    {
        $r = Rules::rewards(['customer_reward' => [1 => 'Default', 2 => 'Gold'], 'reward_points' => [1 => '0', 2 => '30.5'], 'customer_reward_new' => ['Platinum'], 'reward_points_new' => ['50']], [1 => [], 2 => []]);
        $this->assertSame([], $r['errors']);
        $this->assertSame([0.0, 30.5, 50.0], array_column($r['rows'], 'points'));
        $bad = Rules::rewards(['customer_reward' => [1 => 'Default'], 'reward_points' => [1 => 'ten']], [1 => []]);
        $this->assertArrayHasKey('customer_reward_1_points', $bad['errors']);
        $this->assertArrayHasKey('dinner_table_new_0', Rules::tables(['dinner_table_new' => [str_repeat('T', 31)]], [])['errors'], 'OSPOS keeps 30 characters');
    }

    private function render(string $view, array $data): string
    {
        $data += ['c' => [], 'tab' => $view, 'person_id' => 1];
        $c = $data['c'];
        $v = static fn (string $key, string $default = ''): string => array_key_exists($key, $c) ? (string) $c[$key] : $default;
        extract($data, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/../modules/config/views/' . $view . '.php';

        return (string) ob_get_clean();
    }

    private function image(int $width, int $height): string
    {
        $file = tempnam(sys_get_temp_dir(), 'rpos') . '.png';
        if (function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor($width, $height);
            imagepng($img, $file);
            imagedestroy($img);

            return $file;
        }
        // a valid PNG header with the size, enough for getimagesize()
        file_put_contents($file, "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $width, $height) . "\x08\x02\x00\x00\x00" . pack('N', 0));

        return $file;
    }
}
