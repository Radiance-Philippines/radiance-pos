<?php
require_once dirname(__DIR__) . '/expenses/lib/Office_screen.php';
require_once __DIR__ . '/lib/Giftcard_rules.php';
require_once __DIR__ . '/lib/Giftcard_store.php';

/**
 * Gift Cards (RadOSPOS controllers/Giftcards.php, models/Giftcard.php, views/giftcards/*, tabular_helper
 * get_giftcards_manage_table_headers / get_giftcard_data_row). Everything needs the "giftcards" grant; every write is
 * a POST (CSRF checked by modules/guard) and one transaction.
 *
 *   GET  giftcards                       the list (modules/table): ID, Last Name, First Name, Gift Card Number, Value
 *   GET  giftcards/search, giftcards/export   its rows (HTMX), its CSV
 *   GET  giftcards/view/{id}             the gift card form (no id: a new card), into the slide-over dialog
 *   POST giftcards/save/{id}             save it
 *   POST giftcards/delete                delete the ticked cards (ids[])
 *   GET  giftcards/suggest_customer?term=   the Customer box's suggestions (Customers::suggest in RadOSPOS: with the
 *                                        customers grant too, as there)
 *
 * RadOSPOS shows no value history for a card (a sale paid by gift card lowers its value; the sales keep the
 * payments), so there is none here either.
 */
class Giftcards extends Office_screen
{
    protected function module_id(): string
    {
        return 'giftcards';
    }

    protected function language_files(): array
    {
        return ['customers', 'giftcards'];
    }

    /** giftcards/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        echo $this->form($id !== null ? $this->store()->card($id) : null, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $store = $this->store();
        $id = $this->segment_id();
        $existing = $id !== null ? $store->card($id) : null;
        if ($existing === null) {
            $id = null; // Giftcard::save: an id that is not a card is a new card
        }
        $parsed = Giftcard_rules::parse($_POST, [
            'existing' => $existing,
            'numbering' => $this->numbering(),
            'customer' => fn (int $person_id): ?array => $store->customer($person_id),
            'number_taken' => fn (string $number): bool => $store->number_taken($number, $id),
        ]);
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        $value_text = $this->amount_text($parsed['card']['value']);
        try {
            $saved = $store->save($id, $parsed['card'], date('Y-m-d H:i:s'), static fn (callable $taken): string => Giftcard_rules::random_number($value_text, $taken));
        } catch (Throwable $e) {
            error_log('radiance-pos giftcards/save: ' . $e->getMessage());
            $message = \Radiance\Lang::line('giftcards_error_adding_updating') . ' ' . ($parsed['card']['giftcard_number'] ?? '');
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            echo $this->form($existing, $_POST, ['_' => ['giftcards_error_adding_updating', []]]);

            return;
        }
        // the card's number (RadOSPOS printed the new card's row id here: Giftcard::save overwrote the number with it)
        $this->saved(\Radiance\Lang::line($id === null ? 'giftcards_successful_adding' : 'giftcards_successful_updating') . ' ' . $saved['giftcard_number'], $saved['giftcard_id']);
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('giftcards_none_selected'));

            return;
        }
        try {
            $this->store()->delete($ids);
            $this->deleted(true, \Radiance\Lang::line('giftcards_successful_deleted') . ' ' . count($ids) . ' ' . \Radiance\Lang::line('giftcards_one_or_multiple'));
        } catch (Throwable $e) {
            error_log('radiance-pos giftcards/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('giftcards_cannot_be_deleted'));
        }
    }

    /**
     * The Customer box's suggestions, as you type. Only for someone who may also open Customers: RadOSPOS asked
     * customers/suggest, which refused anyone without that grant, so the customers' names and phone numbers stay with
     * the people allowed to see them (the box then suggests nothing, as it did there)
     */
    public function suggest_customer(): void
    {
        $this->open();
        $term = is_string($_GET['term'] ?? null) ? mb_substr(trim($_GET['term']), 0, Table_query::SEARCH_MAX) : '';
        $allowed = \Radiance\Grants::has_module($this->db(), $this->person_id, 'customers');
        echo $this->render_office('suggestions', ['suggestions' => $term !== '' && $allowed ? $this->store()->customer_suggestions($term) : [], 'for' => 'person_name']);
    }

    // ------------------------------------------------------------------ the list

    protected function page(Table_list $list, array $result): array
    {
        return ['table_html' => $list->render($this->render('toolbar', []), $result)];
    }

    /** Giftcard::search + tabular_helper get_giftcard_data_row */
    protected function list(array $get): Table_list
    {
        $query = $this->table->query([
            'select' => 'giftcards.giftcard_id, giftcards.giftcard_number, giftcards.value, giftcards.person_id, person.first_name, person.last_name',
            'from' => '{giftcards} giftcards LEFT JOIN {people} person ON person.person_id = giftcards.person_id',
            'where' => ['giftcards.deleted = 0'],
            'sortable' => [
                'giftcard_id' => 'giftcards.giftcard_id',
                'last_name' => 'person.last_name',
                'first_name' => 'person.first_name',
                'giftcard_number' => 'giftcards.giftcard_number',
                'value' => 'giftcards.value',
            ],
            // Giftcard::search: the customer's names, "first last", the card number, the customer's id
            'search' => ['person.first_name', 'person.last_name', "person.first_name || ' ' || person.last_name", 'giftcards.giftcard_number', 'CAST(giftcards.person_id AS TEXT)'],
            // RadOSPOS sends no sort at first: the cards in id order
            'default_sort' => ['giftcard_id', 'asc'],
            'tiebreak' => 'giftcards.giftcard_id',
        ]);
        $L = static fn (string $key): string => \Radiance\Lang::line($key);

        return $this->table->define([
            'id' => 'giftcards',
            'url' => rpos_url('giftcards/search'),
            'export_name' => 'giftcards',
            'query' => $query,
            'key' => 'giftcard_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('giftcards_no_giftcards_to_display'),
            // none yet (#156): New gift card, the page's tutorial
            'next' => Table_list::next([[rpos_url('giftcards/view'), $L('giftcards_new'), $L('giftcards_new')]], $this->db(), $this->person_id, 'giftcards'),
            'columns' => [
                'giftcard_id' => ['title' => $L('common_id')],
                'last_name' => ['title' => $L('common_last_name')],
                'first_name' => ['title' => $L('common_first_name')],
                'giftcard_number' => ['title' => $L('giftcards_giftcard_number')],
                'value' => [
                    'title' => $L('giftcards_card_value'),
                    'value' => fn (array $r): string => rpos_e($this->currency((int) $r['value'])),
                ],
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('giftcards/view/' . (int) $r['giftcard_id']), $L('giftcards_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')]),
                ],
            ],
            // a phone shows each row as a card; as RadOSPOS's table_cards.js, the first "...name" column is its headline
            'card_line' => fn (array $r): string => implode(' · ', array_map('rpos_e', array_filter([$this->currency((int) $r['value']), trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')), '#' . (int) $r['giftcard_id']], static fn (string $s): bool => $s !== ''))),
        ]);
    }

    // ------------------------------------------------------------------ the form

    /**
     * Giftcards::view: the stored card, or a new one (series: the next number; random: blank); $posted what was sent
     * back when there is something to fix
     */
    private function form(?array $card, ?array $posted, array $errors): string
    {
        $series = $this->numbering() === Giftcard_rules::SERIES;
        $values = [
            'person_name' => $card !== null && $card['person_id'] !== null ? trim($card['first_name'] . ' ' . $card['last_name']) : '',
            'person_id' => $card !== null && $card['person_id'] !== null ? (string) (int) $card['person_id'] : '',
            'giftcard_number' => $card !== null ? (string) $card['giftcard_number'] : ($series ? $this->store()->next_number() : ''),
            'giftcard_amount' => $this->amount_text($card !== null ? (int) $card['value'] : 0),
        ];
        if ($posted !== null) {
            foreach (array_keys($values) as $field) {
                $values[$field] = Office_rules::text($posted, $field);
            }
        }

        return $this->render('form', [
            'giftcard_id' => $card !== null ? (int) $card['giftcard_id'] : null,
            'values' => $values,
            'errors' => $errors,
            'series' => $series,
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
        ]);
    }

    /** Settings > giftcard_number: series (the default) or random */
    private function numbering(): string
    {
        return \Radiance\AppConfig::get('giftcard_number') === Giftcard_rules::RANDOM ? Giftcard_rules::RANDOM : Giftcard_rules::SERIES;
    }

    private function store(): Giftcard_store
    {
        return new Giftcard_store($this->db());
    }
}
