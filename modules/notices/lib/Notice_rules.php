<?php
require_once __DIR__ . '/Notice_store.php';

/**
 * The notice form's rules (RadOSPOS views/notices/form.php's jQuery validate rules and Notices::save), checked on the
 * server, as plain PHP so they are unit-tested (tests/NoticesRulesTest.php):
 * - title, category and message are required; the category is one of EMPLOYEE, MEMO, SYSTEM, UPDATE, WARNING;
 * - EMPLOYEE is no longer offered (#107: a notice to picked people is a chat message now): refused for a new notice and
 *   for one saved in another category, kept for a notice already sent as EMPLOYEE (Notice_store::offered);
 * - EMPLOYEE: at least one employee (stock_location -2, "Target Employees"); SYSTEM: everyone (stock_location -1,
 *   the form shows "All" and does not let it change); MEMO, UPDATE, WARNING: a location is required, "All" (-1) or
 *   one of the person's own locations (the form's list).
 * Fixed on purpose: RadOSPOS checked all of it in the browser only, so a crafted post could save an unknown category
 * (MySQL then failed or stored ''), notify a person who is not an employee, or a location the author does not hold;
 * a title over 255 characters or a message over 65,535 bytes (the MySQL columns) is refused, never cut.
 */
final class Notice_rules
{
    public const TITLE_MAX = 255;
    public const MESSAGE_MAX_BYTES = 65535;

    /**
     * @param array<string, mixed> $post $_POST
     * @param array<int, string> $locations the author's locations (Notice_store::allowed_locations)
     * @param array<int, string> $employees the employees one may pick (Notice_store::employees)
     * @param ?string $stored the saved notice's category (null: a new notice)
     * @return array{notice: array{category: string, title: string, message: string, stock_location: int}, picked: list<int>,
     *   errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse(array $post, array $locations, array $employees, ?string $stored = null): array
    {
        $errors = [];
        $title = self::text($post, 'title');
        $message = self::text($post, 'message');
        $category = strtoupper(self::text($post, 'category'));

        if (trim($title) === '') {
            $errors['title'] = ['notices_title_required', []];
        } elseif (mb_strlen($title) > self::TITLE_MAX) {
            $errors['title'] = ['rpos_home_too_long', ['notices_title', (string) self::TITLE_MAX]];
        }
        if (!in_array($category, Notice_store::CATEGORIES, true)) {
            $errors['category'] = ['notices_category_required', []];
        } elseif (!in_array($category, Notice_store::offered($stored), true)) {
            $errors['category'] = ['rpos_home_notice_use_chat', []];
        }

        $picked = [];
        $stock_location = Notice_store::ALL;
        if ($category === 'EMPLOYEE' && !isset($errors['category'])) {
            $stock_location = Notice_store::TARGET_EMPLOYEES;
            $posted = $post['employee'] ?? [];
            foreach (is_array($posted) ? $posted : [] as $id) {
                if (is_string($id) && ctype_digit($id) && isset($employees[(int) $id])) {
                    $picked[] = (int) $id;
                } elseif (is_string($id) && $id !== '') {
                    $errors['employee'] = ['rpos_home_notice_not_employee', []];
                }
            }
            $picked = array_values(array_unique($picked));
            if ($picked === [] && !isset($errors['employee'])) {
                $errors['employee'] = ['notices_employee_required', []];
            }
        } elseif ($category === 'SYSTEM') {
            $stock_location = Notice_store::ALL;
        } elseif ($category !== '' && !isset($errors['category'])) {
            $location = self::text($post, 'stock_location');
            if ($location === '') {
                $errors['stock_location'] = ['notices_stock_location_required', []];
            } elseif ($location === (string) Notice_store::ALL) {
                $stock_location = Notice_store::ALL;
            } elseif (ctype_digit($location) && isset($locations[(int) $location])) {
                $stock_location = (int) $location;
            } else {
                $errors['stock_location'] = ['rpos_home_notice_not_your_location', []];
            }
        }

        if (trim($message) === '') {
            $errors['message'] = ['notices_message_required', []];
        } elseif (strlen($message) > self::MESSAGE_MAX_BYTES) {
            $errors['message'] = ['rpos_home_text_too_long', ['notices_message']];
        }

        return [
            'notice' => ['category' => $category, 'title' => $title, 'message' => $message, 'stock_location' => $stock_location],
            'picked' => $picked,
            'errors' => $errors,
        ];
    }

    /** A posted text field as typed (OSPOS keeps a notice as it was written); an array or a missing field is '' */
    private static function text(array $post, string $field): string
    {
        return is_string($post[$field] ?? null) ? $post[$field] : '';
    }
}
