<?php
require_once __DIR__ . '/Table_query.php';
require_once __DIR__ . '/Table_list.php';

/**
 * The shared list table (README.md here). A module uses it through Trongate:
 *   $list = $this->table->define([...]);   // a Table_list
 * and prints $this->table->assets() once on its page (the stylesheet and the scripts).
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

    /** The slide-over dialog and the toasts (views/dialog.php), once per page */
    public function dialog(): string
    {
        ob_start();
        require __DIR__ . '/views/dialog.php';

        return (string) ob_get_clean();
    }

    /**
     * The list's stylesheet (served from this module: modules/table/css) and the scripts (public/js), for a page
     * drawn inside the Radiance layout, which has no slot in <head>: a stylesheet link is allowed in <body>, and the
     * scripts are deferred so they run after htmx and rpos.js.
     */
    public function assets(): string
    {
        $css = __DIR__ . '/css/rpos-table.css';

        return '<link rel="stylesheet" href="' . rpos_e(BASE_URL . 'table_module/css/rpos-table.css') . '" data-v="' . (is_file($css) ? filemtime($css) : 0) . '">'
            . '<script src="' . rpos_e(rpos_asset('js/rpos-table.js')) . '" defer></script>'
            . '<script src="' . rpos_e(rpos_asset('js/rpos-dialog.js')) . '" defer></script>';
    }
}
