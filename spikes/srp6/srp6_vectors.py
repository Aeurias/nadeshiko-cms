#!/usr/bin/env python3
"""
Copyright (c) 2026 Nadeshiko
Licensed under the EUPL.
SPDX-License-Identifier: EUPL-1.2

SRP6 spike: prove the AzerothCore WotLK registration verifier
math offline, before any live account is touched.

Recipe (AzerothCore, see README citations):
    h1 = SHA1(UPPER(username) + ":" + UPPER(password))     raw digest bytes
    h2 = SHA1(salt_bytes || h1_bytes)                       raw digest bytes
    v  = g ** h2 mod N,  h2 read as a little-endian integer
    salt = 32 random raw bytes; verifier stored as 32 little-endian bytes

UPPER here means AzerothCore's Utf8ToUpperOnlyLatin: ASCII a-z only.
Python's str.upper() must NOT be used; it also uppercases non-ASCII
letters (for example é -> É), which AzerothCore does not do on this path.
"""

from __future__ import annotations

import hashlib
import hmac

# g and N: AzerothCore src/common/Cryptography/Authentication/SRP6.cpp:26-27
# (master 557c5d4ca201e6191f44e5a35b21fd9a4c05c232, fetched 2026-12-15).
# N's hex string is the integer written most-significant byte first.
G = 7
N_HEX = "894B645E89E1535BBDAD5B8B290650530801B18EBFBF5E8FAB3C82872A3E9BB7"
N = int(N_HEX, 16)

SALT_LENGTH = 32
VERIFIER_LENGTH = 32


def upper_only_latin(value: str) -> str:
    """Mirror Utf8ToUpperOnlyLatin: only ASCII a-z are uppercased.

    Evidence: Util.h:95-106 gates on isBasicLatinCharacter (A-Z / a-z
    only), Util.h:306-309 applies wcharToUpper only inside that gate,
    Util.cpp:532-543 is the Utf8ToUpperOnlyLatin entry point.
    """
    return "".join(chr(ord(char) - 32) if "a" <= char <= "z" else char for char in value)


def calculate_h1(username: str, password: str) -> bytes:
    """h1 = SHA1(UPPER(username) + ":" + UPPER(password)), raw bytes."""
    material = f"{upper_only_latin(username)}:{upper_only_latin(password)}".encode("utf-8")
    return hashlib.sha1(material, usedforsecurity=False).digest()


def calculate_h2(salt: bytes, h1: bytes) -> bytes:
    """h2 = SHA1(salt_bytes || h1_bytes), raw input bytes, raw digest out."""
    if len(salt) != SALT_LENGTH:
        raise ValueError(f"salt must be {SALT_LENGTH} bytes, got {len(salt)}")
    return hashlib.sha1(salt + h1, usedforsecurity=False).digest()


def calculate_verifier(username: str, password: str, salt: bytes) -> bytes:
    """v = g^h2 mod N as 32 little-endian bytes, zero-padded on the right.

    h2 is read little-endian: int.from_bytes(..., "little").
    The verifier integer is written little-endian and padded to 32
    bytes; in little-endian layout the padding zeros sit at the
    right-hand (most-significant) end.
    """
    h2_int = int.from_bytes(calculate_h2(salt, calculate_h1(username, password)), "little")
    verifier_int = pow(G, h2_int, N)
    return verifier_int.to_bytes(VERIFIER_LENGTH, "little")


def verify(username: str, candidate_password: str, salt: bytes, verifier: bytes) -> bool:
    """Recompute the verifier for a candidate password and compare.

    The username is a required argument even though callers often only
    think about the password: h1 binds UPPER(username), so a verifier
    cannot be recomputed from password, salt, and verifier alone.
    """
    if len(salt) != SALT_LENGTH or len(verifier) != VERIFIER_LENGTH:
        return False
    recomputed = calculate_verifier(username, candidate_password, salt)
    return hmac.compare_digest(recomputed, verifier)


# Fixed test vectors. Username/password stay inside the AzerothCore
# AccountMgr limits (MAX_ACCOUNT_STR 17, MAX_PASS_STR 16; see README).
VECTORS: list[dict[str, object]] = [
    {
        "label": "vector 1: mixed-case inputs, sequential salt",
        "username": "TestUser",
        "password": "Pass1234",
        "salt_hex": "000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f",
    },
    {
        "label": "vector 2: lowercase inputs prove uppercasing, 0xff salt",
        "username": "player_one",
        "password": "hunter2",
        "salt_hex": "ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff",
    },
    {
        "label": "vector 3: symbol in password, alternating salt",
        "username": "admin",
        "password": "S3cret!Pass",
        "salt_hex": "a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5",
    },
]


def main() -> int:
    print(f"g = {G}")
    print(f"N (integer, hex) = {N_HEX}")
    print(f"N byte length = {(N.bit_length() + 7) // 8} bytes; "
          f"salt/verifier length = {SALT_LENGTH}/{VERIFIER_LENGTH} bytes")
    failures = 0
    for vector in VECTORS:
        username = str(vector["username"])
        password = str(vector["password"])
        salt = bytes.fromhex(str(vector["salt_hex"]))
        h1 = calculate_h1(username, password)
        h2 = calculate_h2(salt, h1)
        verifier = calculate_verifier(username, password, salt)
        verifier_int = int.from_bytes(verifier, "little")

        print()
        print(str(vector["label"]))
        print(f"  username (as supplied)  = {username!r}")
        print(f"  upper_only_latin(user)  = {upper_only_latin(username)!r}")
        print(f"  password (as supplied)  = {password!r}")
        print(f"  upper_only_latin(pass)  = {upper_only_latin(password)!r}")
        print(f"  salt hex (raw bytes)    = {salt.hex()}")
        print(f"  h1 = SHA1(USER:PASS)    = {h1.hex()}")
        print(f"  h2 = SHA1(salt || h1)   = {h2.hex()}")
        print(f"  h2 as little-endian int = {int.from_bytes(h2, 'little'):064x}")
        print(f"  verifier LE bytes hex   = {verifier.hex()}  (store this)")
        print(f"  verifier BE integer hex = {verifier_int:064x}  (same integer, reversed)")
        print(f"  verifier LE byte layout = {' '.join(f'{b:02x}' for b in verifier)}")

        checks = {
            "verify(correct password)": verify(username, password, salt, verifier),
            "verify(lowercase user+pass)": verify(username.lower(), password.lower(), salt, verifier),
            "verify(wrong password) is False": not verify(username, password + "X", salt, verifier),
            "verify(wrong username) is False": not verify("WrongUser", password, salt, verifier),
            "verify(wrong salt) is False": not verify(
                username, password, bytes([salt[0] ^ 0x01]) + salt[1:], verifier
            ),
        }
        for name, ok in checks.items():
            print(f"  [{'PASS' if ok else 'FAIL'}] {name}")
            failures += 0 if ok else 1

    print()
    print("RESULT:", "ALL PASS" if failures == 0 else f"{failures} FAILURE(S)")
    return 0 if failures == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
