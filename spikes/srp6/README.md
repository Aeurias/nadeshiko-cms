# SRP6 verifier reference

This folder records the AzerothCore WotLK SRP6 registration verifier maths. The Python reference and PHP mirror use the same vectors.

## How it works

- `g = 7` and `N` are defined in AzerothCore `src/common/Cryptography/Authentication/SRP6.cpp`.
- `h1 = SHA1(ASCII-upper(username) + ':' + ASCII-upper(password))`.
- `h2 = SHA1(salt || h1)`.
- `h2` is read as a little-endian integer.
- `verifier = 7^h2 mod N`, stored as 32 little-endian bytes.
- Salt and verifier are 32 bytes each in `acore_auth.account`.

> [!CAUTION]
> Uppercasing is ASCII-only, matching AzerothCore `Utf8ToUpperOnlyLatin`. Do not use Python `str.upper()` or PHP `mb_strtoupper()` for this step.

## Limits

AzerothCore allows usernames up to 17 code points and passwords up to 16 code points, and the CMS uses the same limits[^limits].

## Files

- `srp6_vectors.py`: Python reference with fixed vectors and `verify()`.
- `Srp6Verifier.php`: PHP mirror used by the application.

Run the Python self-test with `python srp6_vectors.py`. The PHP mirror is covered by PHPUnit.

This reference covers the registration verifier only, not the full game login exchange.

[^limits]: For new web passwords, the CMS adds a 12-code-point minimum.
