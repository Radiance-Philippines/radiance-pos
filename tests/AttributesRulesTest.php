<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/attributes Attribute_rules: the type changes the definition form allows, what it saves and refuses
 * (the category dropdown -1 included), dropdown values, the list's visibility column, and how values convert.
 */
require_once __DIR__ . '/../modules/attributes/Attribute_rules.php';

final class AttributesRulesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'attributes', 'rpos_catalogue'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    private static function stored(int $id, string $type, int $flags = 1, ?int $fk = null, string $name = 'Brand Name'): array
    {
        return ['definition_id' => $id, 'definition_name' => $name, 'definition_type' => $type, 'definition_flags' => $flags, 'definition_fk' => $fk, 'definition_unit' => null, 'deleted' => 0];
    }

    public function test_the_type_list_as_the_form_leaves_it(): void
    {
        $this->assertSame(Attribute_rules::TYPES, Attribute_rules::allowed_types(null));
        $this->assertSame(['DATE'], Attribute_rules::allowed_types('DATE'));
        $this->assertSame(['DECIMAL'], Attribute_rules::allowed_types('DECIMAL'));
        $this->assertSame(['GROUP'], Attribute_rules::allowed_types('GROUP'));
        $this->assertSame(['DROPDOWN', 'TEXT', 'CHECKBOX'], Attribute_rules::allowed_types('DROPDOWN'));
        $this->assertSame(['DROPDOWN', 'TEXT', 'CHECKBOX'], Attribute_rules::allowed_types('CHECKBOX'));
        $this->assertSame(['DROPDOWN', 'DECIMAL', 'TEXT', 'DATE', 'CHECKBOX'], Attribute_rules::allowed_types('TEXT'));
        $this->assertSame(['DROPDOWN'], Attribute_rules::allowed_types('DROPDOWN', true));
    }

    public function test_a_new_dropdown_with_its_values(): void
    {
        $result = Attribute_rules::definition([
            'definition_name' => 'Dosage Form', 'definition_type' => '1', 'definition_group' => '1', 'definition_flags' => ['1', '4', '8'],
            'definition_unit' => '', 'definition_values' => ['Tablet', 'Syrup', 'tablet ', ''],
        ], ['existing' => null, 'groups' => [1 => 'Order Attributes']]);
        $this->assertSame([], $result['errors']);
        $this->assertSame(['definition_name' => 'Dosage Form', 'definition_type' => 'DROPDOWN', 'definition_unit' => null, 'definition_flags' => 5, 'definition_fk' => 1], $result['definition']);
        // the same value once (the shop compares values without case, as MySQL did)
        $this->assertSame(['Tablet', 'Syrup'], $result['values']);
    }

    public function test_what_the_form_refuses(): void
    {
        $result = Attribute_rules::definition([
            'definition_name' => ' ', 'definition_type' => '9', 'definition_group' => '3', 'definition_unit' => str_repeat('u', 17),
        ], ['existing' => null, 'groups' => [1 => 'Order Attributes']]);
        $this->assertSame(['definition_name', 'definition_type', 'definition_group', 'definition_unit'], array_keys($result['errors']));
        $this->assertSame('Attribute name is a required field', Attribute_rules::message($result['errors']['definition_name']));
        // a one-word label inside a sentence starts small; a title-case one ("Choose the Tax Code.") stays
        $this->assertSame('Choose the group.', Attribute_rules::message($result['errors']['definition_group']));

        $values = Attribute_rules::definition(['definition_name' => 'X', 'definition_type' => '1', 'definition_values' => ['a_b']], ['existing' => null, 'groups' => []]);
        $this->assertSame("Attribute value cannot contain '_' or '|'", Attribute_rules::message($values['errors']['definition_value']));
    }

    public function test_a_type_changes_only_as_the_form_offers(): void
    {
        $groups = ['groups' => [1 => 'Order Attributes']];
        // TEXT -> DATE is offered; DROPDOWN -> DECIMAL is not; a disabled DATE list posts nothing and stays DATE
        $this->assertSame([], Attribute_rules::definition(['definition_name' => 'Expiry', 'definition_type' => '4'], ['existing' => self::stored(3, 'TEXT')] + $groups)['errors']);
        $refused = Attribute_rules::definition(['definition_name' => 'Type', 'definition_type' => '2'], ['existing' => self::stored(2, 'DROPDOWN')] + $groups);
        $this->assertSame('This attribute cannot be changed to DECIMAL.', Attribute_rules::message($refused['errors']['definition_type']));
        // DROPDOWN -> TEXT is offered, but RadOSPOS refuses it: refused before anything is written
        $text = Attribute_rules::definition(['definition_name' => 'Type', 'definition_type' => '3'], ['existing' => self::stored(2, 'DROPDOWN')] + $groups);
        $this->assertSame('This attribute cannot be changed to TEXT.', Attribute_rules::message($text['errors']['definition_type']));
        $this->assertSame([], Attribute_rules::definition(['definition_name' => 'Type', 'definition_type' => '5'], ['existing' => self::stored(2, 'DROPDOWN')] + $groups)['errors']);
        $date = Attribute_rules::definition(['definition_name' => 'Expiry'], ['existing' => self::stored(5, 'DATE')] + $groups);
        $this->assertSame([], $date['errors']);
        $this->assertSame('DATE', $date['definition']['definition_type']);
        // a group may not join itself; the groups offered exclude it
        $this->assertArrayHasKey('definition_group', Attribute_rules::definition(['definition_name' => 'G', 'definition_type' => '0', 'definition_group' => '1'], ['existing' => self::stored(1, 'GROUP'), 'groups' => []])['errors']);
    }

    public function test_the_category_dropdown_keeps_its_name_type_and_visibility(): void
    {
        $category = self::stored(-1, 'DROPDOWN', 0, null, 'ospos_category');
        $result = Attribute_rules::definition(['definition_name' => 'renamed', 'definition_type' => '3', 'definition_flags' => ['1'], 'definition_group' => '1'], ['existing' => $category, 'groups' => [1 => 'G']]);
        $this->assertSame([], $result['errors']);
        $this->assertSame(['definition_name' => 'ospos_category', 'definition_type' => 'DROPDOWN', 'definition_unit' => null, 'definition_flags' => 0, 'definition_fk' => null], $result['definition']);
    }

    public function test_the_list_shows_visibility_as_ospos(): void
    {
        $this->assertSame('Items', Attribute_rules::visibility('TEXT', 1));
        $this->assertSame('Items, Sales, Receivings', Attribute_rules::visibility('DROPDOWN', 7));
        $this->assertSame('-', Attribute_rules::visibility('GROUP', 7));
        $this->assertSame('[Select]', Attribute_rules::visibility('GROUP', 0));
        $this->assertSame('[Select]', Attribute_rules::visibility('TEXT', 0));
    }

    public function test_values_convert_as_valid_decimal_and_valid_date_read_them(): void
    {
        $this->assertSame(12500, Attribute_rules::decimal_value('12.5'));
        $this->assertSame(500, Attribute_rules::decimal_value('.5'));
        $this->assertSame(9999999, Attribute_rules::decimal_value('9999.999'));
        foreach (['-1', '1,5', '10000', '1.2345', 'abc', '', '12.'] as $text) {
            $this->assertNull(Attribute_rules::decimal_value($text), "'$text'");
        }
        $this->assertSame('2026-10-22', Attribute_rules::date_value('10/22/2026', 'm/d/Y'));
        $this->assertNull(Attribute_rules::date_value('2026-10-22', 'm/d/Y'));
        $this->assertSame('2026-10-22', Attribute_rules::date_value('22/10/2026', 'd/m/Y'));
    }
}
