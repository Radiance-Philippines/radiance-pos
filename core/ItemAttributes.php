<?php
namespace Radiance;

/**
 * Item attributes (#155; owner, 2026-10-28: "does attribute really helps??? am thinking if we should remove it",
 * then, from a read-only count of the 22 shops, "Hide, keep data"): hidden in every shop unless Radiance support
 * turns them on for it (Settings > General, support only). Hidden: the menu and the Attributes screen, the item
 * form's attribute fields (an item saved then keeps the values it has), the items list's attribute columns and its
 * "Search attributes", the import template's and an import's attribute columns, the employees' permission for it.
 * Nothing is deleted: the values stay on their items, and old sales, receipts and reports show them as before.
 */
final class ItemAttributes
{
    public const KEY = 'rpos_attributes_shown';

    public static function shown(): bool
    {
        return AppConfig::enabled(self::KEY);
    }
}
