<?php
// See tools/escpos-documents-check.mjs: two shops (English, Filipino) from the seeded dev/tenants/proof, for the document proofs
$root = $argv[1];
$port = (int) $argv[2];
foreach (['proof-en' => 'en-US', 'proof-fil' => 'tl-PH'] as $slug => $code) {
    $dir = $root . '/dev/tenants/' . $slug;
    @mkdir($dir, 0700, true);
    copy($root . '/dev/tenants/proof/pos.sqlite', $dir . '/pos.sqlite');
    file_put_contents($dir . '/.env', 'BASE_URL=http://127.0.0.1:' . $port . '/' . $slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
    $db = new PDO('sqlite:' . $dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("UPDATE app_config SET value = '$code' WHERE key = 'language_code'");
    $db->exec("UPDATE app_config SET value = '" . ($code === 'en-US' ? 'english' : 'talong') . "' WHERE key = 'language'");
    $db->prepare("UPDATE employees SET password = ?, hash_version = 2, language = '', language_code = '' WHERE username = 'admin'")->execute([password_hash('proof-password', PASSWORD_BCRYPT, ['cost' => 4])]);
    $ids = [
        'cashups' => $db->query('SELECT cashup_id FROM cash_up ORDER BY cashup_id DESC LIMIT 3')->fetchAll(PDO::FETCH_COLUMN),
        'sale' => $db->query('SELECT sale_id FROM sales ORDER BY sale_id DESC LIMIT 1')->fetchAll(PDO::FETCH_COLUMN),
        'void' => $db->query('SELECT sale_id FROM rpos_voids ORDER BY void_id DESC LIMIT 1')->fetchAll(PDO::FETCH_COLUMN),
        'recv' => $db->query('SELECT receiving_id FROM receivings ORDER BY receiving_id DESC LIMIT 1')->fetchAll(PDO::FETCH_COLUMN),
        'wallet' => $db->query("SELECT entry_id FROM rpos_wallet_entries WHERE kind IN ('cash_in','cash_out') AND voided_at IS NULL ORDER BY entry_id DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN),
    ];
    file_put_contents($dir . '/ids.json', json_encode($ids));
}
echo "ready\n";
