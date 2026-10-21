<?php
/*
 * View helpers (global, rpos_ so they never meet Trongate's own helpers).
 */

/** Escape for HTML text and attributes */
function rpos_e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** OSPOS's wording (language/<code>/*_lang.php), escaped */
function rpos_t(string $key, string ...$args): string
{
    return rpos_e(\Radiance\Lang::line($key, ...$args));
}

/** An address inside this shop: rpos_url('sales/manage') */
function rpos_url(string $path = ''): string
{
    return BASE_URL . ltrim($path, '/');
}

/** A file in public/, with its change time so a new release is never served from an old cache */
function rpos_asset(string $path): string
{
    $file = APPPATH . 'public/' . ltrim($path, '/');

    return BASE_URL . ltrim($path, '/') . (is_file($file) ? '?v=' . filemtime($file) : '');
}

function rpos_csrf_token(): string
{
    return (string) ($_SESSION['rpos_csrf'] ?? '');
}

/** The hidden field every form posts (modules/guard checks it) */
function rpos_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . rpos_e(rpos_csrf_token()) . '">';
}

/** The module's icon: the traced SVG when there is one */
function rpos_module_icon(string $module_id): string
{
    $id = preg_replace('/[^a-z0-9_]/', '', strtolower($module_id));

    return rpos_asset('images/menubar/svg/' . $id . '.svg');
}
