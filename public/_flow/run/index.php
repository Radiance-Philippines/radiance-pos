<?php
/*
 * POST /_flow/run: Radiance Flow's signed call (core/Flow/Run, radiance-flow docs/PROTOCOL.md §2). No session, no sign-in,
 * no shop: the account's own file (run/flow.json) holds the secret and the store-vps addresses, and every check is in
 * Radiance\Flow\Run. Flow off (no run/flow.json) answers 404, like any address that is not there.
 *
 * Where it runs from: a release's public/ (php -S -t public in the tests), or a copy installed in the site's folder
 * (public_html/_flow/run/index.php, as deploy/site.sh installs oauth/google): then RPOS_HOME or ~/radiance-pos names the
 * account home and core/current its code.
 */
(static function (): void {
    $release = dirname(__DIR__, 3);
    $fromRelease = is_file($release . '/core/autoload.php');
    $home = getenv('RPOS_HOME') ?: ($fromRelease && basename(dirname($release)) === 'releases' ? dirname($release, 3) : (getenv('HOME') ?: '') . '/radiance-pos');
    $root = $fromRelease ? $release : $home . '/core/current';
    if (!is_file($root . '/core/autoload.php')) {
        http_response_code(404);

        return;
    }
    require_once $root . '/core/autoload.php';
    $config = Radiance\Flow\Config::load($home);
    if ($config === null) {
        http_response_code(404);

        return;
    }
    (new Radiance\Flow\Run($config, $home))->serve();
})();
