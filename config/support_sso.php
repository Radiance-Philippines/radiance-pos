<?php
/*
 * Radiance support's sign-in (#124, core/SupportPass): the PUBLIC half of the Ed25519 key admin.radianceph.com signs
 * its passes with, base64 of 32 bytes, as the admin's `php artisan pos:support-keys` prints it. Empty: every pass is
 * refused, so Radiance support cannot sign in to any shop.
 * Only the public half is ever here. The private half lives only in the admin's shared/.env (POS_SUPPORT_SSO_KEY);
 * neither is ever in a shop's database or .env. A new key pair: set both, this one by a release.
 */
return 'gnBrmRpkPuOlWd7LflYNppFTfvN0hJAwMURemrdDaNo=';
