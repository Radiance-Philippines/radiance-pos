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

A shop's `.env` line `RADIANCE_ID=shadow` (or `decide`, P2 below, which does everything shadow does) turns its outbox and its sender on. It is a host setting, made after the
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

# P2: Radiance ID decides the password (#360)

The owner, 2026-11-16: **"Radiance ID na ang magdedesisyon"**: no button, the same login screen, a local fallback so nobody
is ever stuck; `/test` first, then JVM right after it passes (its own go-live dialog); **"Local pa rin ang demo"**. The
design is radianceph `docs/IAM.md` §4.17, §4.19 and §API (P2). Built in `core/RadianceIdDecide.php`, `core/Auth::attempt`
(the web's `login/submit` and the apps' `sync/signin`, with the device's platform), `core/RadianceIdOutbox` (the switch, the
re-send, the send right after a change), `tools/iam-send.php` (the heartbeat and the counts) and migration 0060.

## The switch

`RADIANCE_ID` in the shop's `.env`: `off` (or no line), `shadow` (P1) or `decide`. `decide` does everything `shadow` does (the
outbox, the first copy, the sender, the epoch). The demo is `off` in code whatever its `.env` says. The effective step is the
**lower** of this and the owner's step in IAM > Shops, which every signed answer carries (`step`, kept in `rpos_iam_decide`):
either side stepping back takes effect at the next sign-in. A `shadow` heard from Radiance ID is believed for 5 minutes, then
the next sign-in asks again (so a step forward is heard). An unsigned answer never changes anything.

## The table at a sign-in (the shop's own check always runs too)

| Radiance ID | The shop's record | Result | Activity log words |
| --- | --- | --- | --- |
| `yes`, current | yes | in | `Radiance ID` |
| `yes`, current | **no** | **refused** (the owner's "2 with throttling": the shop's no decides): counted as a wrong try, `local_no` counted, throttled, logged (`iam.mismatch`), the shop marked out of step, that person's current hash queued again | `refused (shop says no)` |
| `no`, current | yes | in on the shop's record: `disagree` counted, hash queued again, out of step | `local fallback (disagree)` |
| `no`, current | no | refused, as today | none |
| `yes` / `no`, behind | decides | as the shop says; `behind` counted (expected after a change not yet sent) | `local fallback (behind)` |
| `paused` | - | refused, the same words as a wrong password | `paused in Radiance ID` |
| `limited` | decides | as the shop says; `limited` counted | `local fallback (limited)` |
| no answer in 3 s, any error, unsigned or badly signed | decides | as the shop says; `unreachable` counted; 3 in a row: Radiance ID skipped for 60 s (the run of failures goes on until one good answer) | `local fallback (unreachable)` |

- **Throttle**: 5 mismatches for one username in 15 minutes and Radiance ID is not asked about that name for 15 minutes (the
  shop alone decides, so it is never a lockout; `local fallback (throttled)`).
- **Never slower than today**: a check waits 3 s at most (a hard cap); 3 failures skip it for 60 s. Never a lockout: the
  shop's record lets in everyone it lets in today, except a `paused` person (the owner's own action) and the mismatch rule.
- **Not asked at all**: the demo, Radiance support's name, an access key's name, passkeys, Google, passes (the shop's alone),
  reCAPTCHA/unpaid/stopped (checked first, as today), a password too long to seal, a shop file without an epoch.
- **The compare is kept at Decides** (the PM's contract, 2026-11-16, where it differs from the doc): every password sign-in
  still queues the P1 compare (`iam/shadow/compare`) with the shop's own answer, so a mismatch goes as `denied` and Radiance
  ID counts the wrong try on the account too; `local_no` goes in the heartbeat's `fallbacks`.
- **The owner's step**, in every signed answer, is `local`, `shadow` or `decide`; the order is off/local < shadow < decide and
  POS uses the lower with its own switch. At `local` and `shadow` the shop decides and Radiance ID is not asked again for 5
  minutes (the next sign-in asks again, so a step forward is heard).
- Old usernames are unchanged: the name is sent as typed (trimmed), the shop is known.
- The `activity` lines hold a name and words only. No password, hash or sealed value is in a log, a count or a file; the
  password is sealed to Radiance ID's intake key at once.

## What goes to Radiance ID

- `POST iam/check` (`core/RadianceId::post('check')`, `/iam/check`, 3 s, never retried): the signed request of §API (P2) 1.
  The one place to adjust if the admin's contract differs: `RadianceIdDecide::ask()` builds the body and reads the answer;
  `RadianceId::PATHS` and `TIMEOUTS` name the endpoint.
- Every `changes` batch (and the **heartbeat**, an empty batch every 5 minutes when nothing else went, for Shadow shops too)
  carries `outbox_seq` (the AUTOINCREMENT counter) and `fallbacks` `{unreachable, behind, disagree, limited, local_no}`:
  counts only, taken off when the batch is acknowledged. A shop file without migration 0060 sends the batch of P1.
- The outbox is sent **right after each account change**, after the answer (a host that can close the connection:
  `core/RadianceIdOutbox::send_soon`, the same sender and lock as the cron), besides `tools/iam-send.php` every minute.
- The shop is marked **out of step** (`rpos_iam_decide.out_of_step_at`) at a mismatch and is in step again when its changes all
  went. IAM sees it as the `local_no` and `disagree` counts on the next batch.

## Turning a shop to `decide` (a host setting, after the owner's dialog for that shop)

1. The release with migration 0060 is on the host (`tools/migrate.php` on the shop's file), and P1 is working for the shop:
   its first copy is in, `tools/iam-send.php` runs every minute, the heartbeat shows in IAM > Shops.
2. In IAM > Shops the owner sets the shop to `decide` (fresh passkey).
3. On the POS host, in the shop's `.env` (`~/radiance-pos/tenants/<slug>/.env`): `RADIANCE_ID=shadow` becomes
   `RADIANCE_ID=decide`. The next sign-in uses it. Back: `RADIANCE_ID=shadow` (instant).
4. Watch the activity log (`iam.mismatch`, the `local fallback (...)` words) and IAM > Shops' fallbacks.
`/test` first; JVM right after `/test` passes, with its own dialog. Never the demo.

# P3a: Retired, the encrypted cache and Radiance ID writes first (#366)

The owner, 2026-11-16 (radianceph#137): **"dapat ba iswitch na totally ang POSV3 sa IAM. Radiance IAM na ang master naka cache sa
posv3 side?"**, then **"1 then now"**. Radiance ID is the master; each retired shop keeps an **encrypted, read-only cache** of its own
accounts, used **only** when Radiance ID can't be reached; nobody is ever locked out; same username, same password, same screens. The
contract is radianceph `docs/IAM.md` § API (P3) (PR #138); the admin side is radianceph PR #139. Built here: `core/RadianceIdCache.php`
(the cache, its box and key), `core/RadianceIdPull.php` (`iam/cache/pull`), `core/RadianceIdRetired.php` (signing in, the password asked
again), `core/RadianceIdAccount.php` (Radiance ID writes first), `core/Auth::attempt`, `tools/iam-retire.php`, `tools/iam-keys.php --seal`,
the pull and the step back in `tools/iam-send.php`, `migrations/0070_iam_cache.sql`.

## The step per shop

`RADIANCE_ID` in the shop's `.env` gains `retired` (`off` < `shadow` < `decide` < `retired`). The shop FILE's own state
(`rpos_iam_cache_state.retired_at`, set by the retirement tool in the same transaction as the markers) decides the rest:

| `.env` and Radiance ID's signed step | The shop file | What POS v3 does |
| --- | --- | --- |
| either below `retired` | not retired | P2 as built: the lower of the two |
| both `retired` | not retired | Decides, as built: nothing changes until `tools/iam-retire.php` has run |
| both `retired` | **retired** | **Retired**: Radiance ID decides alone, its cache when it can't; account changes go to Radiance ID first |
| either below `retired` | retired | still Retired until the step back has run: the cron runs it within a minute |

At Retired the shop sends no outbox, no changes batch, no heartbeat and no compare: its pull carries its report.

## Signing in at Retired

| Radiance ID's signed answer | Result | Activity words |
| --- | --- | --- |
| `yes` | in, as the answer's `person`, under the shop's own rules (row there, not deleted, not support, not an access key's) | `maria · password · Radiance ID` |
| `no` | refused, as today. **Never the cache on a no** | (as today) |
| `paused` | refused, a wrong password's words | `… · paused in Radiance ID` |
| `limited` | "Too many tries. Try again in {n} minutes." (at most 15) | `… · limited in Radiance ID` |
| no answer in 3 s, refused, any HTTP error, a signed `ok:false`, unsigned, badly signed | **the cache answers** | `… · cache` (`cache (not checked 7 days)` when the last passed check is over 7 days old) |

3 failures in a row skip Radiance ID for 60 seconds (the P2 counter, shared with the changes call). The cache (§7): key file there with the
state's key id, rows; the live rows of that username (none: refused; two or more: cache missing); the box must open (else cache missing);
paused: refused (`paused (cache)`); the password checked by kind (bcrypt, md5_wrapped = bcrypt of the md5, argon2id). **Cache missing**
(Radiance ID down AND the cache unusable) says "Signing in isn't possible right now. Try again in a few minutes." (the apps: 409
`signin_later`) and counts `cache_missing`; nobody is told their password is wrong. The password asked again (Profile, the new-password
step, adding a passkey, linking Google, the Google reset) goes through the same check with `purpose` `confirm`; its `yes` counts only for the
session's own person. Passkey and Google sign-ins stay the shop's own in P3a, with one addition: a paused or deleted cache row refuses them.

## Radiance ID writes first

Every change to what Radiance ID keeps goes to `POST iam/accounts/change` (5 s, never retried while the person waits) **before** the shop
writes, with no shop transaction open while it waits. A signed `ok`: one local transaction makes the change with the marker `!radiance-id`
and `hash_version` 0 for a password (never a hash), and puts the answer's entry in the cache. Refused, unreachable, unsigned or skipped:
nothing is written (a reserved `people` row is deleted again), `change_wait` is counted, and the form says "The account change can't be
saved right now. Nothing was changed. Try again in a minute." A username another person has: `username_taken`, the form's own words. What
Radiance ID doesn't keep (jobs, grants, language, phone) saves as today. A list of deletions goes one person at a time and stops at the first
that can't be sent. Places: `Employee_store::save`/`delete` (the web's Employees, the apps' Office > Employees), `NewPassword::save`/
`decline`/`set`, `GoogleLinks::reset_password`, Profile's password (`Home::save_password`).

## The cache and its keys

`migrations/0070_iam_cache.sql`: `rpos_iam_cache` (a row per person; the hash and authenticator secret only inside `box`) and
`rpos_iam_cache_state`; never synced to devices, emptied in a device's copy. The box is XChaCha20-Poly1305 under the shop's cache key with
every plain column in the associated data: a copied file shows no hash, an edited row (a pause taken off) no longer opens and is repaired
by the nightly check. Keys, all in `~/radiance-pos/run/keys/` (0700), files 0600, never in a shop folder, a backup or a release:
`iam-host` (Ed25519, P1), `iam-seal` (X25519, `php tools/iam-keys.php --seal`, once per POS host), `iam-cache/<slug>.key` (32 random bytes
per retired shop, made by the retirement tool). A lost cache key loses nothing: the Flow job with `mode: new-key` (by hand: `php tools/iam-retire.php <slug> --new-key`) makes a new one
(the old file kept as `<slug>.key.old-<time>`) and pulls everything again; the yearly rotation is the same command.

The pull (`tools/iam-send.php`, every minute, for each shop whose file is retired; after any answer showing the shop behind): the entries
since the cursor, the fallback counts (`cache`, `cache_stale`, `cache_missing`, `change_wait`), and once a day (first run after 02:00
Asia/Manila, or over 24 hours since the last) the check list `[person, seq, fp]`; Radiance ID answers `full` when it didn't pass, so the same
pull repairs it. The shop follows Radiance ID for what both keep: the username, a deletion, the new-password state, and a newer
`password_at` (which ends the person's device tokens; an Argon2id upgrade keeps `password_at`, so it ends nothing). 409 `cache_ahead`
(Radiance ID went back to an older copy): every row numbered above its `cache_seq` is sent back as a `made` (via `restore`), then a pull from 0.

## Go-live run book (after the owner's dialog for that shop; /test first, JVM after its 30 quiet days at Decides; never the demo)

1. The release with migration 0070 is on the host and the shop file is migrated (`tools/migrate.php`).
2. Once per POS host: `php tools/iam-keys.php --seal`; its public half goes into radianceph `admin/config/iam.php` `pos_seal_keys` (a commit)
   and the admin is deployed. Until then Radiance ID refuses the retirement.
3. In IAM > Shops the owner sets the shop to `retired` (a fresh passkey). The row reads "Retiring: waiting for the shop".
> **Use the Flow job; the CLI stays for emergencies** (owner, 2026-11-23: "ilipat ang iam retire sa flow"). Steps 4, 5 and the step back of 8 are
> one Radiance Flow job, `posv3.iam.retire`, started from the Flow web app by the pipeline `posv3-iam-retire` (`.flow/iam-retire.yml`, manual,
> **waits for the owner's approval** for paying shops, tied to its parameters). Parameters: `shop` (the slug; never the demo, must exist),
> `mode` (`retire` | `back` | `new-key`) and `confirm` (the slug typed again). One run per shop at a time (the shop's lock, and the pipeline's
> `unique: iam-retire:<shop>`). In order, each step safe to run again: it refuses the demo, an unknown shop and a wrong `confirm` before touching
> anything; makes an integrity-checked backup `run/pre-retire/<slug>-<ts>.sqlite` (`VACUUM INTO`, `integrity_check` = ok, else removed and refused)
> and, when it will change, a copy of the `.env` beside it (both 0600 in a 0700 folder: they hold the OLD hashes, so they are the owner's to keep
> or retire, and the job never deletes them); sets the `.env` `RADIANCE_ID=` line to `retired` (retire) or `decide` (back; new-key leaves it and
> needs it at `retired`); then calls the very functions of `tools/iam-retire.php` (`core/Flow/IamRetire`), their count-only lines streamed as the
> job's log. Outputs: `result` (JSON: people, hashes, cache key id, retired, in effect), `backup`, `env_changed`: never a hash, key, row or
> password (and the log blanks anything shaped like one). A failure leaves the shop as the tool's own rules say and returns the tool's words;
> run it again. The CLI below is what the job runs; use it by hand only when Flow cannot reach the host.

4. The shop's `.env`: `RADIANCE_ID=retired` (the Flow job sets it). Nothing changes yet (Decides, as built).
5. The Flow job `posv3.iam.retire` with `mode: retire` (by hand: `php tools/iam-retire.php <slug>`): drains the outbox, re-copies for retirement, makes the cache key, pulls everything, checks every
   entry against the shop's own hash, puts the markers in one transaction, tells Radiance ID. Counts only; exit 0 once retired. Run it again:
   it only checks and pulls. A hash that differs stops it before any marker, naming the person ids; "a change came in; run again" means
   someone saved an account between its steps.
6. The cron `* * * * * php ~/radiance-pos/tools/iam-send.php` keeps running (it pulls for a retired shop). Check IAM > Shops: the last pull,
   the cursor against `cache_seq`, the last passed nightly check, and any `cache_missing` (To fix).
7. Drill on the host: sign in on the web and in an app; make Radiance ID unreachable (the cache answers, `cache` counted); a change waits
   ("try again in a minute"); a pause in IAM refuses within a minute; a damaged cache row gives its words; step back; retire again.
8. **The step back**: the Flow job with `mode: back` (it sets the `.env` to `decide` and runs it). Otherwise set the `.env` back (or the owner's step in IAM), and the cron runs `tools/iam-retire.php <slug> --back` within a minute,
   or run it by hand: the hashes come back from the cache (version 2 for bcrypt and argon2id, 3 for md5_wrapped), the cache is emptied (the
   key stays), and the shop decides at Decides again on a record that is current. If Radiance ID can't be reached AND a cache row is damaged
   it stops and the shop stays Retired. The `.env` set back is the way out whatever Radiance ID is doing.
9. **A shop file restored from a backup at a retired shop**: the backup in place, `tools/migrate.php`, `php tools/iam-epoch.php <slug> --new`,
   then `php tools/iam-retire.php <slug>` **before the shop reopens**. Radiance ID is the master: the tool pulls everything into the restored
   file and puts the markers back; nothing of the restored file's accounts is sent (an import is refused `retired`). People added after the
   backup are in Radiance ID but not in the file; the tool names them.

Older backups of a shop still hold the hashes they held then (the retirement zeroes the old bytes in the live file, `secure_delete`, and
checkpoints the journal); they are the owner's to keep or retire.

## P3a amendments after the security review

- **A signed 429 `rate_limited` is a decision**: refused like `limited` (the "Too many tries" words, `retry_after` from the body or Retry-After, at most 15 minutes), never the cache, never counted toward the skip.
- **Only "no answer" counts toward the 3-in-a-row 60-second skip**: a timeout, a refused connection, a 5xx, an unsigned or badly signed answer. A signed 4xx other than `rate_limited` (`expired` from clock skew, say) lets the cache answer that one try and does not count.
- **A shop-side limiter whenever the cache answers**: per username 10 wrong tries and per address 30 in 15 minutes (`rpos_iam_cache_tries`), then the `limited` words (`… · limited (cache)`); the web and the apps both pass `core/Auth`.
- **A password too long to seal** is refused with a wrong password's words and time, never sent to the cache.
- **Decide first, then the bookkeeping**: only the network call and the check of its answer decide; the step heard, the failure counts and the pull-when-behind run apart, and a local error there can never turn a signed no, paused or limited into a cache answer.
- **`--new-key` rotates locally**: every row opened with the old key and sealed again with the new one in one transaction (key_id switched with it), then the key file replaced, the old one kept as `<slug>.key.old-<time>`. It works with Radiance ID down.
- **The step back** reads and writes its plan in one `BEGIN IMMEDIATE` transaction and, by hand, takes the sender's lock (`run/iam-send.lock`; it leaves when another run holds it). A person whose cache row says `paused` gets **no hash back** (they keep `!radiance-id`); the tool prints their count and person ids and the `iam.unretired` line counts them. After the owner lifts the pause, the shop admin sets them a new password.
- The nightly check's `check_sent_at` is set only after a signed answer, so a failed 02:00 check is tried again; a failed `.env` read (missing, a directory, empty) never triggers the cron's step back.
- **A `made` whose answer is lost** (amendment H): the shop reserves person N and calls `iam/accounts/change`; if there is NO answer (timeout, refused, 5xx, unsigned, badly signed) Radiance ID may have committed. The reserved row is released as before ("try again in a minute") **and** an undo (`deleted` for N, `via: undo`) is queued in `rpos_iam_cache_undo` (migration 0070, never synced). The minute cron sends it until acknowledged (200, or 409 `unknown_person`). While an undo for a username waits, a 409 `username_taken` for it shows the "try again in a minute" words, not the taken words. A `deleted` for an already-closed person is 200.
- **A lost answer for the other types converges and never wedges**: `password_set`, `renamed`, `updated` (the new-password state) and `deleted` are state-setting and idempotent; Radiance ID has the change, the shop doesn't, the person is told to try again, a retry sets the same state (a rename to its own new name is not `username_taken`), and the next pull's entry makes the shop follow (the username, the deletion, the new-password state, a newer `password_at`).
- **Second review**: the length check (720 bytes, what the seal takes) runs before every early return, so a skipped Radiance ID, a missing epoch or missing keys never let an over-long password reach the cache; the nightly check's `check_sent_at` is set only on an ok reply; `--new-key` takes the sender's lock and keeps the old key file in place until the new one has been moved over it inside the rows' transaction (a failure rolls everything back and says "nothing changed"); the limiter and undo methods do nothing on a file without their tables, so no catch is left half done.

## The Ban (radiance-pos #368; `migrations/0071_iam_banned.sql`; radianceph docs/IAM.md §API (Ban), PR #150)

The owner (2026-11-16: "Bagong Ban, permanente", "Isang account lang", "Ipakita sa Employees") bans one Radiance ID account in IAM. POS v3's side:

- **`knows: ["banned"]`** on every request body (`RadianceId::KNOWS`): a Radiance ID that sees it answers a banned person `banned` (with `person`) after the right password, and cache entries carry `banned`.
- **The shop's list**, `rpos_iam_banned` (person ids only, never synced; `core/RadianceIdBans`): the changes answer's `banned` list (every accepted batch, the heartbeat too: present replaces, absent or malformed leaves it), a signed `banned` answer (adds, and a batch is asked for at once), a signed `yes` (removes), an applied cache entry (the cache's `banned`). Read only while the shop's `RADIANCE_ID` is shadow, decide or retired (or its file is retired), never the demo. A person added has their device tokens ended and the activity line `iam.banned`; removed, `iam.unbanned`. The employee is never deleted.
- **Signing in** (web `login/submit`, the apps' `sync/signin` and `sync/new_password`): Shadow refuses a listed person (the plain refusal when the shop's own check says the password is right, else a wrong password's words, no compare); Decides refuses a `banned` answer whatever `step`, `current` and the shop's own check say, and a listed person when Radiance ID is down or skipped; Retired takes `banned` as a decision (never the cache), and the cache's row (`banned` 1) or the list refuses when Radiance ID gives no decision. A signed `yes` takes the person off first. The apps get **409 `banned`** (the shop's words in `message`); a wrong password stays 401 `login`.
- **Passkeys, Google, web passes**: refused after their own check (`Passkeys::sign_in` after the assertion, `login/google_return`, `login/pass`); a username alone tells nothing.
- **Open sessions** end at the next request (`modules/guard`, `RadianceIdBans::end_session`): the sign-in page shows the plain refusal once. **Devices**: `sync/pull` carries `banned` (the list while it counts, `[]` otherwise).
- **Cache box version 2** (`c2.`, `rpos-iam-cache-v2`, `banned` the thirteenth line); a `c1.` row opens only while its `banned` is 0. `--back` gives a banned row no hash; a restore sends `banned`.
- **Office > Employees** shows a read-only "Banned by Radiance" / "Na-ban ng Radiance" chip (the Ban icon first) in the list (inside the last name's cell, after the name) and on the person's page. Never the reason.
