<?php
/*
 * View helpers (global, rpos_ so they never meet Trongate's own helpers).
 */

/** Escape for HTML text and attributes */
function rpos_e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** A language line (language/<code>/*_lang.php), escaped */
function rpos_t(string $key, string ...$args): string
{
    return rpos_e(\Radiance\Lang::line($key, ...$args));
}

/** An address inside this shop: rpos_url('sales/manage') */
function rpos_url(string $path = ''): string
{
    return BASE_URL . ltrim($path, '/');
}

/**
 * A file in public/, with its version so a new release is never served from an old cache (#330): the hash of its
 * content from public/asset-hashes.php (tools/asset-hashes.php writes it at release), so the address changes only when
 * the file does and a browser keeps it for a year (deploy/assets.htaccess); a file it doesn't list (a checkout) has its
 * change time, as before
 */
function rpos_asset(string $path): string
{
    static $hashes = null;
    $hashes ??= is_file(APPPATH . 'public/asset-hashes.php') ? (array) (include APPPATH . 'public/asset-hashes.php') : [];

    return rpos_asset_url($path, $hashes, APPPATH . 'public/', BASE_URL);
}

/** rpos_asset() with what it reads given: $hashes (path => hash), else the file's change time in $public, else none */
function rpos_asset_url(string $path, array $hashes, string $public, string $base): string
{
    $path = ltrim($path, '/');
    if (isset($hashes[$path])) {
        return $base . $path . '?v=' . $hashes[$path];
    }
    $file = $public . $path;

    return $base . $path . (is_file($file) ? '?v=' . filemtime($file) : '');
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
 * the shop's app_config application_name when it is a Radiance name; any other (a shop file's data is left as it is)
 * or none: "Radiance POS"
 */
function rpos_product(): string
{
    $name = trim(\Radiance\AppConfig::get('application_name'));

    return stripos($name, 'Radiance') === 0 ? $name : 'Radiance POS';
}

/**
 * Whether a text names another product (#184): its names are written as character codes, so our code never spells
 * them. A news post that does is not shown (core/News)
 */
function rpos_names_other_product(string $text): bool
{
    return preg_match('/\bR?A?D?\x4f\x53\x50\x4f\x53\b|\x6f\x70\x65\x6e\s*\x73\x6f\x75\x72\x63\x65\s*\x70\x6f\x69\x6e\x74\s*\x6f\x66\s*\x73\x61\x6c\x65|\x6f\x70\x65\x6e\x73\x6f\x75\x72\x63\x65\x70\x6f\x73/i', $text) === 1;
}
