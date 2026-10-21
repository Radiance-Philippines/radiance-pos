# Vendored code

## Trongate v2 — engine/ and some modules/
- Source: https://github.com/trongate/trongate-framework, branch `master`, commit **fe9d653**
  ("Release 2.2026.1019"), MIT (`LICENSE-trongate.txt`).
- Taken as they are: `engine/` (all), `public/index.php`, and the modules `file`, `flashdata`, `form`, `image`,
  `language`, `pagination`, `string_service`, `trongate_email`, `url`, `utilities`, `validation`.
- **Left out on purpose**: `setup` (anyone could reach it and it resets the admin accounts), `trongate_control`
  (Flo, a code generator that writes into `modules/` and runs SQL), `welcome`, `login`,
  `trongate_administrators`, `trongate_tokens`, `trongate_security` (Trongate's own users; radiance-pos signs in
  with OSPOS's employees), `module_relations`, `image_uploader`.
- **Replaced**: `modules/db/Db.php` (transactions, the table prefix, checked column names, no SHOW TABLES per
  call) and `modules/templates` (the Radiance layout).
- **Engine patches: none.** `ENV` is never `dev` (config/config.php forces it), so the engine's dev-only paths
  (auto-login, the SQL import wizard that redirects to trongate_control) never run.
- Upgrading: diff the new release's `engine/` and the kept modules against these files, review, copy, run the
  tests. Never copy `setup` or `trongate_control` back.

## htmx — public/js/lib/htmx.min.js
- htmx.org **2.0.4** (https://unpkg.com/htmx.org@2.0.4/dist/htmx.min.js), BSD-0, sha256 `e209dda5c8235479…`.

## Radiance OSPOS (RadOSPOS) — public/css, public/images, language/
- From Radiance-Philippines/RadOSPOS `release` (d5ae905 and later): the built Radiance CSS (`radiance-base.css`,
  `tailwind.css`, `widgets.css`, `ospos.css`, `login.min.css`), the module icons (`images/menubar/svg`, traced from
  Elegant Themes' Beautiful Flat Icons, GPL-2.0), Sinag, and OSPOS's language files (`language/en-US`, `tl-PH`;
  Open Source Point of Sale, MIT). Same look and same wording as the shops know. Step 4 rebuilds the CSS with
  Tailwind 4 from radiance-pos's own views and checks it screenshot by screenshot.
