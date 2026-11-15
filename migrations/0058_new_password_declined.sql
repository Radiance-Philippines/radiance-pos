-- radiance-pos migration 0058: "Don't ask me again" on the new password's modal (#358; owner, 2026-11-16: "bakit nirerequire
-- si joenathan mag change pass??? diba dapat sa modal may dont ask me again option. or change next time?", his choice
-- "Idagdag Don't ask me again"; core/NewPassword::decline). Additive: one column, empty for everyone.
--   rpos_person_auth.new_password_declined  since when the person chose never to be asked again (UTC), NULL: they haven't.
--                           Declining also empties new_password_due. An admin asking again (NewPassword::set) or any password
--                           set (Passkeys::password_changed) empties it. Radiance ID shows the person as "declined".
ALTER TABLE "rpos_person_auth" ADD COLUMN "new_password_declined" TEXT;
