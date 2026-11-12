# Radiance Kasama, the phone app (#172), its time clock (#173) and employee rewards (#174)

**Retired, 2026-11-12 (#344; owner: "decommission kasama app all in one na yung posv3 sa android", "Ngayon na").** The
Radiance POS app for Android takes its place. POS v3 answers every `api/v1` route 410 `kasama_retired` (`core/Phones::RETIRED`),
and phone clock-in pauses (`core/TimeClock::PHONES_PAUSED`) until the Radiance POS app has the time clock. Nothing kept is
deleted. What follows is the design as it was built.

Owner, 2026-11-04 (dialogs, #214): the phone app is named **Radiance Kasama** (repo Radiance-Philippines/radiance-kasama,
renamed from radiance-pos-android; app id com.radianceph.pos kept). It is the helper next to the shop's PC POS, not a POS.
Kasama is for staff. The real Radiance POS apps (owner, same day: "i dont want chromium based app", "a store manager
and owner doesnt need the companiopn app") are two native apps, Windows (C# + WinUI 3) first and then Android (Kotlin),
on one shared Rust core, in Radiance-Philippines/radiance-pos-apps (#183).

Owner, 2026-10-31: "android companion app." "barcode" "rewards, find a secure ttamper proof and hindi ako maduduya
ng mga empleyado time in time out mechanism."

The owner's choices (dialogs, 2026-10-31):

| Question | Answer |
| --- | --- |
| What the app does first | all of: phone = scanner for the PC; scan to count / price check; owner's Today + alerts; Refer & earn; rewards; the time clock |
| Rewards | customer reward points, employee rewards, referral earnings |
| Time clock checks | rotating QR on the shop PC; phone locked to one person; GPS at the shop (asked: "will it work in PH with NAT?": yes, GPS is the phone's own; IP location is never used). No selfie. |
| Alerts | instant push by Firebase (a free project in hello@radianceph.com's Google; the owner sets it up from the steps) |
| Install | a download page + the app updates itself (as Radiance Music for Android); no Play Store yet |

Hard rules that apply: build on ribs02 only; every release in a dialog; POS v3 releases demo first; nothing the app
does may stop a sale; stock changes only through receiving or Update stock (#57); BIR: the app never issues a receipt.

## 1. The pieces

```
Radiance Kasama (Kotlin, Compose)      POS v3 (this repo)                            admin.radianceph.com
  link once (QR from POS v3) ───────▶  modules/api: /api/v1/* (JSON, signed)
  scan ─────────────────────────────▶  api/scan ──▶ rpos_events "scan" ──▶ the person's register / receiving (SSE)
  price check, count ───────────────▶  api/item, api/count (Update stock's own rules)
  Today ────────────────────────────▶  api/today (Home's panels, the person's own grants)
  punch (QR on the PC + GPS) ───────▶  api/punch ──▶ rpos_punches (append-only, chained)
  Refer & earn ─────────────────────▶  api/refer (core/Referrals)                    Referrals (#171)
  push token ───────────────────────▶  api/push ──▶ run/push/out/<slug>/*.json ─────▶ push:send (the owner's
                                                                                      Firebase key, uploaded)
```

## 2. Linking a phone to a person (once, by the person; approved by an owner or admin)

- The person, signed in as themselves: Profile (their name at the top) > **My phone** > **Link my phone** (#194; owner,
  2026-11-01: "dapat sa sarili nilang account sila mag lilink phone"). Nobody links a phone for someone else.
  POS v3 shows a QR for 10 minutes: the shop's `.../api/v1/link?code=<one-time code>` (code 144 bits, stored hashed,
  one use).
- The phone then WAITS (`rpos_phones.waiting`, migration 0034) until an owner or admin (the Employees permission)
  approves it in Office > Phones ("tas yung owner / admin mag aapprove"); they get a notice and a phone alert
  (`phone_waiting`). A waiting phone is refused everything (403 `phone_waiting`); the person's approved phone keeps
  working meanwhile. An owner's or admin's own phone is approved by another one; when the shop has no one else who
  can, it is approved at once and noted in the activity log. Reject revokes the waiting phone; Unlink is the
  person's (Profile) or any owner's or admin's (Phones).
- The app scans it, makes a key pair in the phone's hardware (Android Keystore, EC P-256, not exportable, with
  key attestation: the attestation challenge is the one-time code), and sends `POST /api/v1/link`
  `{code, public_key, attestation_chain[], device: {model, android, app_version}}`.
- The server checks the chain up to Google's attestation roots (hardware-backed, the challenge is the code, the
  package name and signing certificate are ours, verified boot), keeps the public key in `rpos_devices`
  `(device_id, person_id, public_key, attested_level, model, linked_at, linked_by, revoked_at)`, and answers
  `{phone_id, person, shop, attested, waiting}`. One phone per person: approving a new one revokes the old one.
- Every later request is signed by that key: headers `X-Rpos-Device: <id>`, `X-Rpos-Time: <unix s>`,
  `X-Rpos-Sig: base64(ECDSA-SHA256(method \n path \n time \n sha256(body)))`; refused outside ±120 s or when the
  same signature was seen (a replay). No password is kept on the phone; signing out = the owner revokes the device.

## 3. Phone = scanner for the PC

- The register or receiving page open on the PC belongs to the person signed in there. The phone sends
  `POST /api/v1/scan {code, to: "register"|"receiving"}`; the server writes an `rpos_events` row of type `scan` for
  that person (core/Events, already per person, already reaching every open tab through SSE / the live hub).
- ts/rpos-scan.ts listens for it and puts the code in its queue, exactly as a USB scanner's Enter does
  (#47: nothing lost, in order). The page shows a small "from your phone" chip. No sale is ever made by the phone.

## 4. Price check and counting

- `GET /api/v1/item?code=` → name, price (the person's grants decide: price for Sales or Items), stock per branch
  they hold. A not-found code says so (and offers New item only with the Items grant, as the register does, #152).
- `POST /api/v1/count {location_id, lines: [{item_id, counted}], note}` → for each line the change is
  `counted - on hand now`, applied through the Items store's own `adjust` (the Items grant, the branch's grant,
  `Item_rules::adjust`), with the note "Counted on <phone> by <name>". The phone first shows before → after for
  each line and asks to confirm. This is Update stock (#57), not a new way to change stock.

## 5. The owner's Today and alerts

- `GET /api/v1/today` → Home_dashboard's panels for this person (their own grants; a cashier sees their own sales
  only, as on Home).
- Push (#175; owner's dialogs 2026-10-31): the app registers its FCM token (`POST /api/v1/push {"token": "…"}`, ""
  clears it), kept on its row of rpos_phones. POS v3 never holds the Firebase key: the owner uploads the service
  account's JSON himself on admin.radianceph.com > POS v3 > Push (kept encrypted; Radiance support never sees it), and
  the admin's `push:send` sends (radianceph#34).
- The alerts (owner: all four):
  - a sale voided, a cash count closed short or over: to the people with the Reports grant (not the one who did it);
  - the day closed (Z-Reading), the branch and the day's sales: the same people;
  - a chat message or @mention to them, a new notice for them (anyone with a linked phone), and Radiance's own
    notices (the admin's News editor, "Send to POS v3 phones");
  - a refused punch that looks like cheating (far, an old or forged QR, a fake location, a phone that can't prove its
    key): to the people with the Employees grant (the timesheet's), once per person per 10 minutes.
  - Chat shows the name and the first line ("Ana: Wala na tayong Biogesic sa Lacson…").
- Each alert is a row of rpos_push_queue written in the change's own transaction (so it exists exactly when the change
  does), with its title and body already in the recipient's language. After the request (and on the next one, if a
  process died) the queue is written out and emptied. The files, all under `~/radiance-pos/run/push/`, each written
  whole then renamed into place, 0600; each side writes only its own and the admin deletes only what it was given:

  | File | Written by | What |
  |---|---|---|
  | `out/<slug>/<YYYYmmddTHHMMSS>-<8 hex>.json` | POS v3 | `{"v":1,"shop":"<slug>","made":"<ISO 8601>","messages":[{"id":<push_id>,"token":"…","kind":"…","title":"…","body":"…","url":"https://…","tag":"…"}]}`; the admin sends each message, then deletes the file |
  | `dead/<slug>.json` | admin | `{"at":"<ISO 8601>","tokens":["…"]}` the tokens Firebase said are gone (UNREGISTERED, or not a token), the last 500; POS v3 clears them from rpos_phones |
  | `tokens/<slug>.json` | POS v3 | `{"v":1,"shop":"<slug>","at":"<ISO 8601>","phones":[{"token":"…","lang":"en-US"\|"tl-PH"}]}` every linked phone with a token, for Radiance's own notices |

  - kind: `sale_voided` `cash_short` `cash_over` `day_closed` `chat` `notice` `clock_cheat` `test`; title ≤ 100
    characters, body ≤ 240, url an https address of the shop (tapping the alert opens it in the browser), tag ≤ 64
    (a newer alert with the same tag replaces the older one on the phone).
  - The admin's FCM HTTP v1 message: `notification {title, body}`, `android {priority: HIGH, ttl: 86400s,
    notification {channel_id: "alerts", tag}}`, `data {kind, url}`. A 404 UNREGISTERED or a 400 about the token: the
    token goes to dead/. A 401/403: the file stays, the Push page says the key was refused. A 429 / 5xx / no answer:
    the file stays and is tried again; a file older than an hour is dropped (and counted as failed).
  - The admin checks what it reads: the slug is a shop's, the file name and sizes as above, the kind one of the list,
    the url on the shop's own address.

## 6. Time in / time out that can't be cheated (#173)

What makes a punch true:

1. **The QR on the shop PC.** Settings > Branches > a branch > **Time clock on this PC** (owner/admin): that PC shows
   a full-screen page with a QR that changes every 30 s:
   `rposclock:1:<location_id>:<window>:<mac>` where `window = floor(server time / 30)` and
   `mac = HMAC-SHA256(key, slug|location_id|window)` cut to 16 bytes, the key derived (HKDF, its own label) from the
   shop's ENCRYPTION_KEY as Bir_device does. The page asks the server for each new window (it never makes one), so
   the PC's own clock doesn't matter. A photo of it is good for at most 60 s (this window and the one before).
2. **The phone locked to the person** (section 2): the punch is signed by the hardware key of the phone linked to
   that person. A friend's phone, a second phone or a copied app has no key.
3. **GPS at the shop.** Settings > Branches: the branch's spot (picked on a map or "use this phone's location" once)
   and a radius (default 100 m; GPS can't tell floors). The punch carries `lat, lng, accuracy, mock`; refused when
   outside the radius plus the accuracy, when the fix is older than 60 s, or when Android says it is a mock location
   (`Location.isMock()`); the app also refuses on a rooted phone or an emulator (key attestation says so too).
4. **The server's clock.** The punch's time is the server's when it arrives, never the phone's.

The record: `rpos_punches (punch_id, person_id, location_id, kind in|out, at, device_id, lat, lng, accuracy,
window, prev_hash, hash)`, `hash = sha256(prev_hash | every field)`. Triggers refuse UPDATE and DELETE (as
rpos_activity, migration 0014). A wrong or missing punch is fixed by a new row in `rpos_punch_fixes` (the punch, or
a missing one with its time, the reason, who), never by changing the punch. A check of the chain runs nightly and on
the timesheet page: a broken link is shown in red with where.

The timesheet: per person per day: in, out, hours, the fixes and who made them; by branch; export CSV/PDF. A punch
refused is logged too (who, why: "QR expired", "outside the shop by 340 m", "fake location") so the owner sees
attempts.

## 7. Rewards

- **Customer points** (POS v3's rewards, as they are): `GET /api/v1/customer?code=` (their card's barcode or QR) →
  name, points, the shop's rule; only with the Customers or Sales grant. Spending points stays at the register.
- **Employee rewards** (#174): points given by the server only, from records nobody can change: on time (punches vs
  the person's schedule), no short count at closing (cash counts), certified (#162). The owner sets how many points
  each and the rewards (what, how many points), and approves each claim. To be decided with the owner before it's
  built.
- **Referral earnings**: core/Referrals (#171) as on the Refer & earn page.

## 8. The app

- Kotlin + Jetpack Compose, minSdk 29, built on ribs02 (`/srv/build/android`, as Radiance Music), its own release key
  (made on ribs02, kept there and backed up to the owner's laptop, never committed).
- Camera: CameraX + ML Kit barcode scanning, the bundled model (works offline, no Google Play download).
- Location: the platform LocationManager (GPS + network), no Google Play services needed.
- Push: Firebase Cloud Messaging (google-services.json from the owner's Firebase project).
- Updates: as Radiance Music (newest release → same package, newer version, same signer → PackageInstaller).
- Screens: Link · Scan (to the PC / price check / count) · Today · Clock in/out · Refer & earn · Rewards · Settings.
- Taglish and English, as the shop's language; Sinag; nothing sharp; every button with an icon.

## 9. Order of work

1. POS v3: `modules/api` with linking and signed requests; Profile > My phone (the person's own) and Office > Phones (approve, reject, unlink).
2. Scanner to the PC (api/scan + rpos-scan.js); price check; count.
3. The time clock: migration, the PC's QR page, Settings > Branches spot and radius, api/punch, the timesheet.
4. The app: link, scan, price check, count, clock, Today, Refer & earn.
5. Push (#175, radianceph#34), customer points, employee rewards (after the owner's rules).
6. The download page and self-update; demo first, then the shops, each in a dialog.
