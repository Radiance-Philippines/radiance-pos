# Decisions

The owner's answers that shape radiance-pos. Any money or report rule that differs from OSPOS on purpose is
added here with the owner's answer before it ships.

| Date | Decision | Owner's words / source |
|---|---|---|
| 2026-10-21 | radiance-pos is OSPOS rewritten on **Trongate v2 + HTMX + Tailwind + MySQL**, new repo, same business logic, same look and feel. | "REWRITE EVERYTHING … NEW VERSION FOR TRONGATE V2", "NON NEGO NEW REPO", "SAME BUSINESS LOGIC", "SAME LOOK AND FEEL" |
| 2026-10-21 | It is the **"stay" option** (₱1,999/mo); every other shop still moves to Radiance Store in January 2027; the dates stay. | plan question |
| 2026-10-21 | It runs on **each shop's existing OSPOS database**, no data migration; only additive changes (indexes, new tables). Old data is never touched; fixes apply going forward. | plan question |
| 2026-10-21 | **Everything OSPOS does**, every module, report and Radiance customisation. | plan question |
| 2026-10-21 | Security and data-integrity bugs are fixed outright; every money or report difference goes to the owner first. | plan question |
| 2026-10-21 | **PHP 8.5** (Hostinger). | "pls do php 8.5" |
| 2026-10-21 | **No `ospos_` in the code**: tables are written `{sales}`; the prefix is a per-shop setting (`DB_PREFIX`, `ospos_` while old OSPOS still reads the database). A shop's tables are renamed only after it has left old OSPOS; data persists either way. | "pls remove ospos_ prefixes on table names", "i cannot decide as long as data persists. non nego." |
| 2026-10-21 | The **report engine is written in Rust**, called from PHP (exec / shell_exec; the owner enables them and symlink in hPanel). | "add to queue report engine will be written in rust i will enable symlink, shell_exec and exec on hpanel" |
| 2026-10-21 | Staging is **stay.radianceph.com** (its own Hostinger website, PHP 8.5). | plan question |
| 2026-10-21 | Interactivity with **HTMX** (not Trongate MX). | plan |

## Fixed on purpose (security / data integrity, going forward)
- reCAPTCHA is checked **before** the password (OSPOS signed the person in first; a failed reCAPTCHA still left a session).
- A new session id on signing in (`session_regenerate_id`); per-shop cookie name and path; HttpOnly, SameSite=Lax, Secure on https.
- CSRF on every write, checked before any handler runs (modules/guard).
- An unknown username takes as long as a wrong password (no way to probe which usernames exist).
