<?php
declare(strict_types=1);

/*
 * The rules a new shop's request is checked by (tools/new-shop.php, and the free sign up page, deploy/site/signup, through
 * core/Signup): they live once, here. Not CLI-only, unlike the tool.
 */

require_once __DIR__ . '/Support.php';

const RPOS_NEW_SHOP_RESERVED = ['css', 'js', 'images', 'fonts', 'uploads', 'admin', 'api', 'hub', 'live', 'www', 'jvm', 'default', 'index', 'cgi-bin', 'well-known', 'super', 'downloads', 'oauth', 'google-oauth', '_flow', 'signup'];

/**
 * The request, checked and cleaned: [spec, errors]. An error is a field => plain words for the admin.
 * @return array{0: array<string, string>, 1: array<string, string>}
 */
function rpos_new_shop_check(array $in, string $root, string $site): array
{
    $text = static fn (string $k): string => is_string($in[$k] ?? null) ? trim(preg_replace('/\s+/u', ' ', $in[$k]) ?? '') : '';
    $spec = [
        'slug' => strtolower($text('slug')),
        'company' => $text('company'),
        'address' => $text('address'),
        'phone' => $text('phone'),
        'email' => $text('email'),
        'location' => $text('location'),
        'admin_username' => $text('admin_username') ?: 'admin',
        'admin_password_hash' => is_string($in['admin_password_hash'] ?? null) ? $in['admin_password_hash'] : '',
        // "free": a shop opened from the posv3 sign up page (core/Signup); no plan means the paid one
        'plan' => ($in['plan'] ?? null) === 'free' ? 'free' : '',
    ];
    $errors = [];
    if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/', $spec['slug']) !== 1 || strlen($spec['slug']) < 2) {
        $errors['slug'] = 'The shop address is 2 to 40 small letters, numbers or dashes (not at either end).';
    } elseif (in_array($spec['slug'], RPOS_NEW_SHOP_RESERVED, true)) {
        $errors['slug'] = 'That address is kept for the site itself. Choose another.';
    } elseif (file_exists($root . '/tenants/' . $spec['slug']) || file_exists($site . '/' . $spec['slug'])) {
        $errors['slug'] = 'A shop with that address already exists.';
    }
    foreach (['company' => 100, 'address' => 255, 'phone' => 40, 'email' => 100, 'location' => 100] as $k => $max) {
        if (mb_strlen($spec[$k]) > $max) {
            $errors[$k] = "At most $max characters.";
        }
    }
    if ($spec['company'] === '') {
        $errors['company'] = 'The shop\'s name is needed.';
    }
    if ($spec['email'] !== '' && filter_var($spec['email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors['email'] = 'That is not an e-mail address.';
    }
    // as the employee form (Employee_rules): at least 5 characters; never super's
    if (preg_match('/^[A-Za-z0-9._@-]{5,32}$/', $spec['admin_username']) !== 1 || \Radiance\Support::is_name($spec['admin_username'])) {
        $errors['admin_username'] = 'The sign-in name is 5 to 32 letters, numbers or . _ @ -, and not "super".';
    }
    if (preg_match('#^\$2y\$(?:1[0-4])\$[./A-Za-z0-9]{53}$#', $spec['admin_password_hash']) !== 1) {
        $errors['admin_password'] = 'The password did not arrive as a bcrypt hash.';
    }

    return [$spec, $errors];
}
