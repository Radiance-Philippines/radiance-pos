<?php
namespace Radiance\Pos;

/**
 * One cart line (OSPOS keeps it in the session as an array): the item, how many, at what price and discount, and
 * the totals OSPOS keeps on the line (total = quantity x price, discounted_total = after the line discount; both at
 * the working scale). Amounts are Num; a line typed with more decimals than the currency keeps them (behaviour 11).
 */
final class Line
{
    public const PERCENT = 0;
    public const FIXED = 1;

    public const PRINT_YES = 0;
    public const PRINT_NO = 1;

    public int $line;
    public int $item_id;
    public int $item_location = 1;
    public string $name = '';
    public ?string $item_number = null;
    public string $description = '';
    public string $serialnumber = '';
    public int $allow_alt_description = 0;
    public int $is_serialized = 0;
    public Num $quantity;
    public Num $discount;
    public int $discount_type = self::PERCENT;
    public Num $in_stock;
    public Num $price;
    public Num $cost_price;
    public Num $total;
    public Num $discounted_total;
    public int $print_option = self::PRINT_YES;
    public int $stock_type = 0;
    public int $item_type = 0;
    public ?int $tax_category_id = null;
    /** SC/PWD VAT exemption: the price before the VAT inside it was taken off */
    public ?Num $price_with_vat = null;
    /** SC/PWD VAT exemption: a line of a saved exempt sale, already without VAT */
    public bool $vat_loaded = false;
    /**
     * #99: whether the sale's special discount covered this line when it was saved (a line of a saved special sale
     * brought back: a return by receipt, a resumed sale, a reprint); null: the item's mark decides (Coverage)
     */
    public ?bool $special_covered = null;

    public function __construct()
    {
        $this->quantity = Num::zero();
        $this->discount = Num::zero();
        $this->in_stock = Num::zero();
        $this->price = Num::zero();
        $this->cost_price = Num::zero();
        $this->total = Num::zero();
        $this->discounted_total = Num::zero();
    }

    /** The SC/PWD exemption marks a line (OSPOS: the price_with_vat key) */
    public function vat_marked(): bool
    {
        return $this->price_with_vat !== null || $this->vat_loaded;
    }
}
