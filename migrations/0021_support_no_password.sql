-- radiance-pos migration 0021: Radiance support ("super") has no password in any shop (#124; owner, 2026-10-26:
-- "switch to sso. i don't know how but allow me only me as the system user / super seperate account from their db").
-- Radiance support signs in only with a pass from admin.radianceph.com (core/SupportPass, modules/sso); the sign-in page
-- refuses "super" whatever is typed (core/Auth). Here the password hash it kept in the shop's file is replaced by
-- core/Support::NO_PASSWORD, which is not a hash: no password matches it, in radiance-pos or in OSPOS after a copy back
-- (tools/export-mysql.php). Only that one row's password changes; its person, grants, sales and activity stay.
-- The old hash is not kept anywhere: going back to an older release leaves "super" without a password sign-in.
UPDATE "employees" SET "password" = '!sso-only', "hash_version" = 2 WHERE "username" = 'super';
