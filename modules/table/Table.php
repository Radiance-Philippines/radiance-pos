<?php
require_once __DIR__ . '/Table_query.php';
require_once __DIR__ . '/Table_list.php';

/**
 * The shared list table (README.md here). A module uses it through Trongate:
 *   $list = $this->table->define([...]);   // a Table_list
 * (the layout loads its stylesheet and scripts on every page).
 * Not reachable by URL (block_url), like templates.
 */
class Table extends Trongate
{
    public function __construct(?string $module_name = null)
    {
        parent::__construct($module_name);
        block_url('table');
    }

    /** @param array<string, mixed> $definition */
    public function define(array $definition): Table_list
    {
        return new Table_list($definition);
    }

    /** @param array<string, mixed> $spec Table_query's spec */
    public function query(array $spec): Table_query
    {
        return new Table_query($spec);
    }

    /** Whether this request has already been given the dialog (every Table instance shares it) */
    private static bool $dialog_printed = false;

    /**
     * The slide-over dialog and the toasts (views/dialog.php), once per request: the first call gets the markup, any
     * later one '' (the layout asks for it at the end of every page, so a page that printed it keeps its own)
     */
    public function dialog(): string
    {
        if (self::$dialog_printed) {
            return '';
        }
        self::$dialog_printed = true;
        ob_start();
        require __DIR__ . '/views/dialog.php';

        return (string) ob_get_clean();
    }

    /**
     * Nothing any more: the layout (modules/templates) loads public/css/rpos-table.css, public/js/rpos-table.js and
     * public/js/rpos-dialog.js on every page, cached by their change time. Kept so a page that prints it still works.
     */
    public function assets(): string
    {
        return '';
    }
}
