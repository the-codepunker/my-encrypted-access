# My Encrypted Access

A command-line vault written in PHP that encrypts files locally with libsodium, syncs them to Google Drive, lets you search or edit them in plain `vim` (with zero disk persistence), and includes TOTP support.

## Encryption

- **KDF:** Argon2id (`sodium_crypto_pwhash`, `ALG_ARGON2ID13`, moderate ops/memory limits, random 16-byte salt)
- **Cipher:** XChaCha20-Poly1305-IETF authenticated encryption (random 24-byte nonce, authenticated 58-byte header)
- **Envelope:** `MEA2:<base64(header || ciphertext+tag)>`
- **Password model:** One master password entered once per session and kept in memory only (zeroed on authentication failure or exit).

Requires 64-bit PHP with `ext-sodium` enabled.

> **Breaking Change (v0.3.0):** Legacy `OpenSsl.php` (`AES-256-CBC` + `md5`) encryption has been removed with no fallback. If you have existing encrypted files on Google Drive created with `v0.2.5` or earlier, download/decrypt them using that version before upgrading, then re-encrypt and push them with `MEA2`.

## Vault Layout

All sensitive working files live inside the gitignored `vault/` folder (permissions `0700`):

- `vault/my_encrypted_access.txt`
- `vault/notes.md`
- `vault/otp_secrets.json` (decrypted in memory by the TOTP menu once pushed to Drive)
- `vault/keys/` (subdirectories are mirrored as Google Drive folders)

> Note: Secure deletion performs a two-pass overwrite (random bytes + zeros with `fsync`) before unlinking. On copy-on-write filesystems (APFS/NVMe) or with Time Machine snapshots enabled, userland overwrites are best-effort.

## Installation and Usage

1. Install dependencies:
   ```bash
   composer install
   ```
2. Create a Google Cloud project, enable the Google Drive API, generate an OAuth 2.0 Client ID (**Desktop app**), and save the downloaded file as `secret.json` in the project root.
3. Place the files you want to encrypt inside `vault/`.
4. Run the interactive CLI:
   ```bash
   php access.php
   ```
5. Use **Encrypt & Push ALL Local vault/ Files to Drive** on first run (or push individual files).
6. Use **Open & Edit Active File in Vim** to decrypt a Drive file into a private temporary directory (`0700`), open it in plain `vim` (`-u NONE -n -i NONE`, no swap/backup/undo/viminfo), re-encrypt and push changes back on exit, and recursively wipe the temporary directory.

## Standalone CLI Decryption

`decrypt.php` has zero Composer or Google Drive dependencies (only `Crypto.php` and `ext-sodium`):

```bash
# Decrypt a file to STDOUT
php decrypt.php notes.md

# Decrypt a file to disk (atomic write, 0600 permissions)
php decrypt.php notes.md -o notes.decrypted.md

# Read ciphertext from STDIN (requires an attached /dev/tty for the password prompt)
cat notes.md | php decrypt.php -

# Encrypt a file
php decrypt.php -e notes.md -o notes.md.enc
```

## Note

If you are not a developer or don't know what you are doing, do not use this!
