<?php
/*
 * The cashier's wording with OSPOS's %1, %2 placeholders (Lang::line() formats %s only): rpos_sales_line() as
 * text, rpos_sales_t() escaped for the page.
 */
if (!function_exists('rpos_sales_line')) {
    function rpos_sales_line(string $key, string ...$args): string
    {
        $line = \Radiance\Lang::line($key);
        foreach ($args as $i => $arg) {
            $line = str_replace('%' . ($i + 1), $arg, $line);
        }

        return $line;
    }

    function rpos_sales_t(string $key, string ...$args): string
    {
        return rpos_e(rpos_sales_line($key, ...$args));
    }
}
