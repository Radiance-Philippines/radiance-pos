# Radiance ID, phase 1 (Shadow): POS v3's side

Radiance ID replaces the shops' local accounts quietly: the same username, the same password, the same screens, and
nobody is asked or told anything (the owner, 2026-11-10: "yung radiance id na nga yung papalit sa local account nila
eh", "same username and pass pa rin sila"). In **Shadow**, Radiance ID keeps a copy of each shop's people and **the shop
still decides every sign-in**. The plan and the contract are radianceph `docs/IAM.md` (§4.5, §4.6 and §API, branch
`iam-p1`); the issue is #321. Nothing here runs on a live shop until the owner's dialogs below.

## The pieces

| Piece | What it does |
| --- | --- |
| `core/RadianceId.php` | The client. It signs every request with POS v3's host key (`rid-request-v1`: the key id, the time, a new nonce, the SHA-256 of the body) and trusts an answer only when Radiance ID's answer key signed it over our own nonce (`rid-answer-v1`). It seals hashes and passwords to Radiance ID's intake key (`sodium_crypto_box_seal`, standard base64). It POSTs JSON with timeouts (compare 3 s, import and changes 30 s) and maps every §7 error to what the caller does: `done`, `later`, `gap`, `not_imported`, `export_again`, `fix`. It works with or without PHP's sodium extension (core/lib's sodium_compat), and is held to the doc's test vector byte for byte (tests/RadianceIdTest.php). |
| `tools/iam-keys.php` | Makes POS v3's host key once: `~/radiance-pos/run/keys/iam-host` (Ed25519 secret half, base64, 0600, in a 0700 folder; never over a file that is there). It prints only the public half and its key id, for radianceph `admin/config/iam.php` `pos_keys`. The client reads the file only when it is closed to everyone but its owner. |
| `tools/iam-export.php <slug>` | The first copy (or a re-copy) of one shop, read-only: the shop file is opened as a `file:` URI with `mode=ro` and nothing is written. It carries every person but Radiance support, an access key's person and anyone without a password of their own (deleted people too, closed there), each hash sealed as it is read, counts that match the list, a batch id of its own, `outbox_seq` (the outbox's last number ever given) and the shop file's `epoch`. A file without an epoch, or one that looks restored to this host, is refused before anyone is read, naming `tools/iam-epoch.php`. The JSON goes only into a pipe (`\| php artisan iam:import`); standard error says counts only (and the epoch's first 8 characters). Never the demo shop. |
| `migrations/0056_iam_epoch.sql`, `core/RadianceIdEpoch.php` | The shop file's **epoch** (#354): its own random id (`bin2hex(random_bytes(16))`), made once by the migration for every shop file (at the release's migrate, or a new shop's build) and kept in `rpos_iam_epoch` (one row; never synced to devices, emptied in a device's copy). It goes with every copy and every batch of changes; Radiance ID refuses both without it (`422 invalid`, field `epoch`). **A restored file makes a new one**: the host remembers in `run/iam/<slug>.json` (0600) the epoch and the outbox's highest number it saw, and whether Radiance ID has taken that epoch; a file whose outbox numbers went back, or with another epoch, is a restored file. Radiance ID acknowledging numbers the file never gave says the same (a whole-host restore). Each new epoch is in the shop's activity log (`iam.epoch`). |
| `tools/iam-epoch.php <slug> [--new]` | Shows the shop file's epoch (first 8 characters), makes it when the row is missing, a new one when the file looks restored; `--new` right after a person puts a backup in place as the shop file. |
| `migrations/0050_iam_outbox.sql` | `rpos_iam_outbox`: seq (never given twice), at, type (`made`, `renamed`, `password_set`, `updated`, `deleted`), person_id and the change's JSON (a hash only sealed). Never synced to devices and emptied in a device's copy (`core/Sync/Tables` SKIP and COPY_EMPTY). |
| `core/RadianceIdOutbox.php` | Writes the outbox inside each account change's own transaction: a snapshot of the person before, the change, then `changed()` writes what differs. Its callers are listed below. |
| `migrations/0057_iam_compare.sql`, `core/RadianceIdCompare.php` | **The compare after sign-in** (step 6). After the shop decides a password sign-in (`core/Auth::attempt`: the sign-in page, `sync/signin`, `sync/new_password`) it queues one row in `rpos_iam_compare` (never synced to devices, emptied in a device's copy): `{username as typed, result ok or denied, hash_version before any md5 upgrade (null for an unknown name), password sealed to the intake key, address, at}`. The password is plain only in memory and is sealed at once; an unknown name is compared too (Radiance ID records `no_account`). Nothing for the demo, a shop not in Shadow, Radiance support, an access key's name, reCAPTCHA, unpaid or stopped answers, a passkey, Google, a one-time pass or an access key. **A sign-in never waits for it**: the row is a small local write; the request then closes the connection (`litespeed_finish_request`, else `fastcgi_finish_request`), releases the session, and only then asks Radiance ID (3 s at most), and only when the account-change outbox is empty. A host with neither function sends nothing from the request, and `tools/iam-send.php` sends the queue on its next run, after the shop's changes. Every error is caught and logged by class name only. The queue holds at most 500 rows (the oldest dropped), none older than an hour, each tried at most 3 times; acknowledged rows are deleted. |
| `tools/iam-send.php` | The sender, for a cron. For each shop with the switch on, it checks the file's epoch (a new one for a restored file), sends the outbox oldest first with that epoch, at most 500 changes a call, and deletes everything up to `acked_through`. On `409 gap` it sends again from `expected`; when the outbox no longer has that number, the shop needs a re-copy. On `409 epoch_changed` (a restored file) it sends a full re-copy with the new epoch (the read-only export, to `iam/shadow/import`; only a shop Radiance ID copied before gets that answer, so never a first copy), then the changes. Until Radiance ID has taken the file's epoch it is asked even with nothing waiting, so the re-copy comes at once. `not_imported`, `not_set_up`, an untrusted answer and the rest stop that shop until the next run. It is safe to run twice (Radiance ID applies a number once; a second run at the same time leaves). It prints counts only. |

`updated` carries `new_password` with the fixed values `"due"` (asked), `"declined"` (chose "Don't ask me again"; migration 0058 `rpos_person_auth.new_password_declined`) or `"none"` (nothing asked); a new password set arrives as `password_set` (state `none`). Only shops in Shadow write it, never the demo.

Where the outbox is written (each inside the change's own transaction):

| Change | Where | Type |
| --- | --- | --- |
| Employees: a new person, a username, a password, the name or the email | `Employee_store::save` (web Employees and the apps' Office > Employees) | `made`, `renamed`, `password_set`, `updated` |
| Employees: Delete (archive) | `Employee_store::delete` | `deleted` |
| Someone brought back, or given a password of their own | any caller, by the same diff | `made` |
| Profile's own password | `Home::save_password` | `password_set` |
| The new password step (web and the apps) | `NewPassword::save` | `password_set` (`new_password_due` false) |
| A new password asked | `NewPassword::set` | `updated` (`new_password_due` true, `new_password` "due") |
| "Don't ask me again" on the new password's modal (web `login/new_password_decline`, the apps' `sync/new_password {action: "decline"}`; #358) | `NewPassword::decline` | `updated` (`new_password_due` false, `new_password` "declined") |
| Google's reset | `GoogleLinks::reset_password` | `password_set` |
| The md5 or md5-wrapped upgrade at sign-in | `Auth::attempt` | `password_set` |

## The switch

A shop's `.env` line `RADIANCE_ID=shadow` turns its outbox and its sender on. It is a host setting, made after the
owner's dialog for that shop: `/test` first, then the canary shops, then the paying shops one by one. It is never on
for the demo shop. Even with the switch on, nothing is written or sent until Radiance ID's public keys (the intake key
and the answer key) are in `core/RadianceId.php` (`INTAKE_KEY`, `ANSWER_KEYS`), so a hash is never written unsealed.
To turn a shop off, remove the line: the outbox stops filling, and what it holds waits.

Order for a shop: the keys in the code, then the switch, then the first copy (`tools/iam-export.php <slug> | php artisan
iam:import`), then the sender. Changes made between the switch and the copy are in both, and Radiance ID counts the ones
up to the copy's `outbox_seq` as done. The shop file has its epoch from the release's migrate (0056) before any of it.

**Restoring a shop file** from a backup: put the backup in place, run the release's `tools/migrate.php` on it, then
`php tools/iam-epoch.php <slug> --new`. The sender's next run gets `epoch_changed` and sends the re-copy itself. (The
sender also notices a restore on its own, from the outbox's numbers going back; the `--new` covers a restore of the
whole host, where its memory of the file went back too.)

## What waits for the owner

1. `php artisan iam:keys` on the admin's host, then Radiance ID's two public halves committed to `core/RadianceId.php`.
2. `tools/iam-keys.php` on the POS v3 host, and its public half in radianceph `admin/config/iam.php` `pos_keys`.
3. The `id.radianceph.com` alias (a host setting he clicks).
4. Each shop's `RADIANCE_ID=shadow`.
5. The first copy of each shop's hashes (`/test` first).
6. The cron for `tools/iam-send.php`.
7. The cron for `tools/iam-send.php` also delivers the compares the sign-in's own request could not (see above); it should run every minute: `* * * * * php ~/radiance-pos/tools/iam-send.php`. Step 6, the compare after each sign-in, is built (migration 0057) and waits for the shop's switch.
