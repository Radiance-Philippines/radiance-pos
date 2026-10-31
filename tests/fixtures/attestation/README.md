Real Android key attestation chains for tests/KeyAttestationTest.php, from Google's attestation verification library
(https://github.com/android/keyattestation, `testdata/`, Apache License 2.0), each with the values Google's library
reads from it (the .json):

- `caiman_sdk36_TEE_EC_RKP` and `caiman_sdk36_SB_EC_RKP`: a Pixel 9 Pro, Android 16, TEE and StrongBox keys, remotely
  provisioned ("Droid CA2/CA3", certificates that last weeks), made 2025-09-26
- `walleye_sdk27_TEE_EC_NONE`: a Pixel 2, Android 8.1, a factory chain (to the 2016 root)

Copied unchanged on 2026-10-31.
