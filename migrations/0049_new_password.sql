-- radiance-pos migration 0049: a shop's admin still on the password given when the shop was made sets a new one at their
-- next sign-in (owner, IAM dialog 2026-11-10, relayed by the PM: "yung default pass ng admin date sa bawat instance
-- bigyan sila ng force update password"; core/NewPassword). Additive: one column, empty for everyone but person 2.
--   rpos_person_auth.new_password_due  since when a new password is asked of the person (UTC), NULL: nothing asked. Any
--                           password set clears it (core/Passkeys::password_changed: the step, Profile, Employees,
--                           Google's reset)
-- Person 2 is the admin tools/new-shop.php makes, with the password typed in admin.radianceph.com (person 1 is Radiance
-- support, who has none). It is asked of them while they are an employee here and nothing shows a password set since:
-- no password_at (0046 keeps it on every change since) and no Employees save that changed it (an activity row
-- employee.saved for record 2 whose after-JSON says "password_changed": true). Never by reading the hash.
-- Safe on any shop file of the line: tools/migrate.php applies every migration once and in number order, so 0014
-- (rpos_activity) and 0046 (rpos_person_auth) are there; a file without person 2, or with them deleted, gets no row; and
-- a row is only added or filled where it is empty, so the statement run again changes nothing. The demo shop, Radiance
-- support and an access key's person are never asked, whatever the column says (core/NewPassword::due).
ALTER TABLE "rpos_person_auth" ADD COLUMN "new_password_due" TEXT;

INSERT INTO "rpos_person_auth" ("person_id", "new_password_due")
SELECT e."person_id", strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "employees" e
WHERE e."person_id" = 2 AND e."deleted" = 0
  AND NOT EXISTS (SELECT 1 FROM "rpos_person_auth" a WHERE a."person_id" = 2 AND a."password_at" IS NOT NULL)
  AND NOT EXISTS (SELECT 1 FROM "rpos_activity" l WHERE l."action" = 'employee.saved' AND l."what_table" = 'employees' AND l."what_id" = '2'
      AND CASE WHEN json_valid(l."after_json") THEN json_extract(l."after_json", '$.password_changed') END = 1)
ON CONFLICT ("person_id") DO UPDATE SET "new_password_due" = excluded."new_password_due" WHERE "new_password_due" IS NULL;
