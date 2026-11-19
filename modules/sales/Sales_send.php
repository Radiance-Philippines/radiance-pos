<?php
require_once __DIR__ . '/Sales_mail.php';
require_once __DIR__ . '/Sales_receipt.php';

use Radiance\Grants;
use Radiance\Pos\SaveRows;

/**
 * Who may open a sale by its number, and a sale's printout sent to its customer's email, apart from the request
 * (apps#54): the Sales page's Send by email (Sales::send_receipt, send_pdf) and a paired device's
 * sync/office/sales/<id>/email (modules/sync/lib/Sync_office) both decide and send here, so the two cannot differ.
 */
final class Sales_send
{
    /** The kinds of printout that go by email */
    public const TYPES = ['receipt', 'invoice', 'quote', 'work_order'];

    /** A held quote or work order is the whole shop's to resume; a plain hold, its cashier's (#218) */
    public const SHARED_HOLDS = [SaveRows::SALE_TYPE_WORK_ORDER, SaveRows::SALE_TYPE_QUOTE];

    /**
     * The person whose sales alone Daily Sales shows (#96; owner, 2026-10-25: "they should only be able to see their own
     * sales at all times"): the person, unless they may see the whole shop's sales (core/Grants::shop_sales)
     */
    public static function own_sales_only(object $db, int $person_id): ?int
    {
        return Grants::shop_sales($db, $person_id) ? null : $person_id;
    }

    /** A sale this person may open: any, or with own_sales_only() one they rang up */
    public static function may_open_sale(object $db, int $person_id, int $sale_id): bool
    {
        $own = self::own_sales_only($db, $person_id);

        return $own === null || (int) ($db->value('SELECT employee_id FROM {sales} WHERE sale_id = :id', ['id' => $sale_id]) ?? 0) === $own;
    }

    /** The person whose plain held sales alone the On hold list shows and Resume takes (#218): the person, unless they hold Employees */
    public static function own_holds_only(object $db, int $person_id): ?int
    {
        return Grants::has_module($db, $person_id, 'employees') ? null : $person_id;
    }

    /** Whether this person may resume a suspended sale (its sales row): a quote or work order anyone, a plain hold own_holds_only() */
    public static function may_resume(object $db, int $person_id, array $sale): bool
    {
        $own = self::own_holds_only($db, $person_id);

        return $own === null || in_array((int) $sale['sale_type'], self::SHARED_HOLDS, true) || (int) $sale['employee_id'] === $own;
    }

    /** Whether a sale (its sales row) is another cashier's held sale this person may not open by its number (#219) */
    public static function held_by_another(object $db, int $person_id, ?array $sale): bool
    {
        return $sale !== null && (int) $sale['sale_status'] === SaveRows::SUSPENDED && !self::may_resume($db, $person_id, $sale);
    }

    /** Whether a sale (its sales row) is voided (#97): never emailed from a device */
    public static function voided(?array $sale): bool
    {
        return $sale !== null && (int) $sale['sale_status'] === SaveRows::CANCELED;
    }

    /**
     * The sale's printout composed and sent to its customer: ['not_found'] when there is none, ['no_email', to] when the
     * customer has no address that works, ['not_set_up', to] when the shop has no email set up, else ['sent'|'unsent', to].
     * A sent one is logged ("sale.emailed", by $person_id: sale, kind, address).
     * @param array<string, mixed>|null $fresh the page of the sale just completed in this session (web only)
     * @return array{0: string, 1?: string}
     */
    public static function deliver(Sales_receipt $receipts, object $db, int $person_id, int $sale_id, string $type, ?array $fresh = null, ?Sales_mail $sender = null): array
    {
        $mail = $receipts->email($sale_id, $type, $fresh);
        if ($mail === null) {
            return ['not_found'];
        }
        [$to, $subject, $html] = $mail;
        $sender ??= Sales_mail::from_settings();
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['no_email', $to];
        }
        if (!$sender->configured()) {
            return ['not_set_up', $to];
        }
        $sent = $sender->send($to, $subject, $html);
        if ($sent) {
            \Radiance\Activity::log($db, 'sale.emailed', 'sales', $sale_id, 'POS ' . $sale_id . ' · ' . $type . ' · ' . $to, null, null, $person_id);
        }

        return [$sent ? 'sent' : 'unsent', $to];
    }
}
