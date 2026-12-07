# Free sign up (posv3.radianceph.com/signup/)

Owner, 2026-12-07: "payagan ang free tier na limited lang ang free"; "Email verify, tapos auto". See DECISIONS.md.

**Flow.** Form (`deploy/site/signup/index.php`, copied to `public_html/signup/` by `deploy/site.sh`) -> pending file + e-mailed link ->
the link's page shows a button -> POST writes `run/provision/requests/<slug>.json` with `"plan": "free"` -> the cron
(`php tools/new-shop.php --queue`, every minute) makes the shop, `run/plans/<slug>.json` (`{"v":1,"plan":"free","at":<unix>}`, 0644;
no file = paid plan, read by `core/Plan.php`) and sends a welcome e-mail -> the status page (polls `?status=<slug>&t=<token>`) offers "Open your shop".

**Rules** live in `core/Signup.php` (the page is thin) and `core/NewShopCheck.php` (the shop address, e-mail and sign-in name rules,
shared with `tools/new-shop.php`). Password at least 10 characters, kept only as bcrypt `$2y$` cost 12; the admin chose it, so no new password is asked.

**Files** under `<home>/run/signup/` (0600/0700): `pending/<sha256 token>.json` (24 h), `confirmed/<sha256 token>.json` (lets the status page answer for
that token's shop only), `limits/<Manila date>-<hashed IP>.count` and `-all.count` (3 per IP, 30 in all per day), `salt`.

**Closed until the limits exist.** Without `<home>/core/current/core/Plan.php` the page shows "Free sign up opens soon": nothing is stored, mailed or queued, and a pending link waits.

**Mail** goes through `Sales_mail` with the account Radiance Flow deploys (`run/config/posv3.json`, `smtp_*`); without it PHP `mail()` from hello@radianceph.com.

**Stop it:** remove `public_html/signup/`, or `core/current/core/Plan.php` is the switch for the closed state. Test: `tests/SignupTest.php`.

**Abuse notes.** The e-mails hold only fixed text, the shop address and the link (no name or shop name). Limits are checked and counted under one lock (reserve first, refund if the mail fails). An unconfirmed sign up never holds an address: a conflict is settled when the link is pressed (the request file is created only if absent; otherwise "that address was just taken", start again).
