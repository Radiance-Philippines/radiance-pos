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

/**
 * The module's icon (#115): its squircle tile with the Lucide icon, drawn inline (core/ModuleIcons). $label names
 * the picture when nothing else in its link does; $class adds the place's own classes.
 */
function rpos_module_icon(string $module_id, string $label = '', string $class = ''): string
{
    return \Radiance\ModuleIcons::tile($module_id, $label, $class);
}

/**
 * A button's leading icon (#179: every button carries one): a glyphicon (radiance-base.css, public/css/rpos-icons.css),
 * hidden from screen readers, as the words beside it say what the button does. rpos_icon('play') . rpos_t('...')
 */
function rpos_icon(string $name): string
{
    return '<span class="glyphicon glyphicon-' . rpos_e((string) preg_replace('/[^a-z0-9-]/', '', $name)) . ' rpos-icon" aria-hidden="true"></span>';
}

/**
 * The product's name on pages, reports and the licence (#184; owner, 2026-10-31: "its a totally different product"):
 * the shop's app_config application_name, but never OSPOS's own ("Open Source Point of Sale", "OSPOS"), which old shop
 * files may still hold (their data is left as it is): then, and when empty, "Radiance POS"
 */
function rpos_product(): string
{
    $name = trim(\Radiance\AppConfig::get('application_name'));
    if ($name === '' || preg_match('/\bR?A?D?OSPOS\b|open\s*source\s*point\s*of\s*sale|opensourcepos/i', $name) === 1) {
        return 'Radiance POS';
    }

    return $name;
}
