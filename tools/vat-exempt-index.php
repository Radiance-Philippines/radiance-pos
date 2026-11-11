#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/vat-exempt-index.php: the built-in VAT-exempt list made searchable once, at release (#330), so no request
 * makes it again (it cost 13 ms on every Items list, search and form):
 *
 *   php tools/vat-exempt-index.php [<file>]      (default: modules/items/data/vat_exempt_index.php, Vat_exempt::BUILT_INDEX)
 *
 * deploy.yml runs it in the release tree it builds. The file is PHP of var_export() only (Vat_exempt::export(): written
 * whole, never anything from the data as code), so OPcache serves it from memory. Vat_exempt reads it while the data file
 * and its own code are the ones it was made from; otherwise (or without it, in a checkout) it makes the index in the
 * request as before. Exit 0 written, 1 not.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/modules/items/Vat_exempt.php';

$file = $argv[1] ?? Vat_exempt::BUILT_INDEX;
$built = Vat_exempt::built();
if (!Vat_exempt::export($file, $built)) {
    fwrite(STDERR, "vat-exempt-index: $file not written\n");
    exit(1);
}
printf("vat-exempt-index: %s (%d keys, %d bytes, from %s)\n", $file, count($built['index']['keys']), (int) filesize($file), substr($built['data_sha256'], 0, 12));
exit(0);
