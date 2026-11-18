<?php
namespace Radiance\Pos;

/**
 * What the money engine reads and writes, nothing more: the catalogue, customers, gift cards, tax tables and the
 * saved sales and receivings. Rows are shaped like the shop's tables (core/schema_map.php): DECIMAL columns are
 * scaled integers (Schema::num() turns them into Num). MemoryStore holds them in arrays (tests, the golden replay);
 * the shop's SQLite file implements the same calls.
 *
 * Every lookup returns what the shops' figures were built on, including its quirks (named on each method).
 */
interface Store
{
    /** {app_config} as key => value text */
    public function config(): array;

    /** An item by item_number, or by item_id when the text is digits not starting with 0 */
    public function find_item(string $id_or_number, bool $include_deleted): ?array;

    /** The item row (deleted ones too) */
    public function item(int $item_id): ?array;

    /** The item id for an id or an item number (receivings) */
    public function receivable_item_id(string $id_or_number, bool $include_deleted): ?int;

    /** An item's taxes: [['name' => .., 'percent' => Num]], in the table's key order (name, percent) */
    public function item_taxes(int $item_id): array;

    /** The stock at a location (0 when there is no row) */
    public function stock(int $item_id, int $location_id): Num;

    /** A kit by item_kit_id or item_kit_number, with the kit item's id as kit_item_id */
    public function kit(string $id_or_number): ?array;

    /** Whether a kit id exists */
    public function kit_exists(string $kit_id): bool;

    /** Whether a kit number exists */
    public function kit_number_exists(string $number): bool;

    /** The kit's items in kit_sequence order (item_id, quantity Num, stock_type...) */
    public function kit_items(string $id_or_number): array;

    /** A customer's person and customer fields, or null for a walk-in / unknown id */
    public function customer(int|string|null $person_id): ?array;

    /** A supplier's person and supplier fields */
    public function supplier(int|string|null $person_id): ?array;

    /** The gift card with this number, if not deleted */
    public function giftcard(string $number): ?array;

    /** customers_packages row */
    public function package(int|string|null $package_id): ?array;

    /** The rates of a tax code and category with their jurisdiction, in the order the shops' taxes were built on */
    public function tax_rates(int|string $tax_code_id, int|string $tax_category_id): array;

    /** A sales tax code by city and state, then state alone, else null (the default code) */
    public function tax_code_for(string $city, string $state): ?int;

    /** Saved rows of a table matching every column => value of $where, in key order */
    public function rows(string $table, array $where = []): array;

    /**
     * How many saved sales a numbering token counts ({CO} {SCO} {YCO} {QCO}): 'invoices', 'suspended_invoices',
     * 'invoices_in_year', 'quotes_in_year'; $year for the *_in_year ones. A count, so a big shop never reads every sale.
     */
    public function count_sales(string $what, string $year = ''): int;

    /**
     * What a customer paid (each payment less its cash refund) over their completed sales
     * that have item lines; null when there is no such payment. One sum, so a customer with thousands of sales never
     * costs the register two queries per sale (the register shows it on every change while the customer is on).
     */
    public function customer_paid(int $customer_id): ?Num;

    /** Insert a row (PHP values; decimals as Num); returns the new auto-increment id (0 if the table has none) */
    public function insert(string $table, array $row): int;

    /** Update the rows matching $where */
    public function update(string $table, array $where, array $set): void;

    /** Delete the rows matching $where */
    public function delete(string $table, array $where): void;

    /** Run $work as one transaction: everything it wrote is undone if it throws; returns what it returns */
    public function transaction(callable $work): mixed;

    // ---- radiance-pos's own: the special-discount buyers (migrations/0009, DiscountBuyer) ----

    /**
     * Who a sale's special discount was given to (rpos_discount_buyers): code, id_number, name, tin, child_name,
     * child_birth_date, recorded_at, corrected_at, corrected_by; null when the sale has no such record
     */
    public function discount_buyer(int $sale_id): ?array;

    /** The customer's last ID number ['code' => 'SC', 'id_number' => ...] (rpos_discount_buyer_ids), or null */
    public function remembered_buyer_id(int $person_id): ?array;

    /**
     * Keeps a completed sale's buyer ($buyer: code, id_number, name, tin, child_name, child_birth_date) and remembers
     * the ID on the customer, inside the sale's own transaction; a value the file refuses throws StoreError
     */
    public function save_discount_buyer(int $sale_id, int $customer_id, array $buyer, string $now): void;

    // ---- radiance-pos's own: which goods the special discounts cover (migrations/0015, Coverage) ----

    /**
     * Whether $code's discount covers the item: its own mark (rpos_item_coverage), else its category's
     * (rpos_category_coverage), else covered (the default: no mark). ['covered' => bool, 'source' => Coverage::FROM_*,
     * 'category' => the item's category]
     */
    public function discount_coverage(int $item_id, string $code): array;

    /**
     * How a saved sale's items were rung (rpos_sale_coverage): item_id => ['code' => ..., 'covered' => bool,
     * 'vat_exempt' => bool]; [] when the sale keeps none (every line was covered)
     */
    public function sale_coverage(int $sale_id): array;

    /** Keeps a sale's $rows (sale_coverage()'s shape) in its own transaction, in place of what it kept before ([] none) */
    public function save_sale_coverage(int $sale_id, array $rows): void;

    // ---- radiance-pos's own: a table's order (migrations/0075, docs/KITCHEN.md M2, #392) ----

    /** The order a held sale is (rpos_table_orders: order_id, sale_id, dinner_table_id, bill_no, opened_by, opened_at, channel, reference, state), in any state; null: not a table's */
    public function table_order(int $sale_id): ?array;

    /** The table's ACTIVE order (state open or bill_asked) of that bill number, or null: the table is free */
    public function active_table_order(int $table_id, int $bill_no = 1): ?array;

    /** Every active order, oldest first (the floor) */
    public function active_table_orders(): array;

    /**
     * Makes the held sale $sale_id the order of $table_id (bill 1) opened by $by, or leaves it as it is when it already
     * is one (saving a sale twice keeps one order). Throws StoreError when the table has another sale's active order.
     */
    public function save_table_order(int $sale_id, int $table_id, int $by, string $now): void;

    /** Ends a sale's order: $state closed (the sale was completed) or canceled; nothing when the sale is not an order */
    public function end_table_order(int $sale_id, string $state): void;
}
