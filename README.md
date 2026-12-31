# My Encrypted Access

A command-line vault written in PHP that encrypts files locally with libsodium, syncs them to Google Drive, lets you search or edit them in plain `vim` (with zero disk persistence), and includes TOTP support.

## Requirements

- macOS or Linux (`cli` on `*nix` only)
- 64-bit PHP 8.2+ with `ext-sodium` enabled (`ext-pcntl` recommended for responsive `Ctrl+C` cleanup)
- [Composer](https://getcomposer.org/)
- `vim` (for editing decrypted files in zero-persistence mode)

## Encryption

- **KDF:** Argon2id (`sodium_crypto_pwhash`, `ALG_ARGON2ID13`, moderate ops/memory limits, random 16-byte salt)
- **Cipher:** XChaCha20-Poly1305-IETF authenticated encryption (random 24-byte nonce, authenticated 58-byte header)
- **Envelope:** `MEA2:<base64(header || ciphertext+tag)>`
- **Password model:** One master password entered once per session and kept in memory only (zeroed via `sodium_memzero()` on **`[X] Lock Vault`**, authentication failure, `Ctrl+C`, or exit).

> **Breaking Change (v0.3.0):** Legacy `OpenSsl.php` (`AES-256-CBC` + `md5`) encryption has been removed with no fallback. If you have existing encrypted files on Google Drive created with `v0.2.5` or earlier, download/decrypt them using that version before upgrading, then re-encrypt and push them with `MEA2`.

## Vault Layout

All sensitive working files live inside the gitignored `vault/` folder (permissions `0700`, created automatically if missing):

- `vault/my_encrypted_access.txt` (default active file if present)
- `vault/notes.md`
- `vault/otp_secrets.json` (decrypted in memory by the TOTP menu once pushed to Drive)
- `vault/keys/` (subdirectories are mirrored as Google Drive folders)

Example `vault/otp_secrets.json` format:
```json
{
    "GitHub": "JBSWY3DPEHPK3PXP",
    "AWS": "BASE32SECRET"
}
```

> Note: Secure deletion performs a two-pass overwrite (random bytes + zeros with `fsync`) before unlinking. On copy-on-write filesystems (APFS/NVMe) or with Time Machine snapshots enabled, userland overwrites are best-effort.

## Installation and First-Run Setup

1. Clone the repository and install dependencies:
   ```bash
   git clone https://github.com/the-codepunker/my-encrypted-access.git
   cd my-encrypted-access
   composer install
   ```
2. Configure Google Drive API credentials in the [Google Cloud Console](https://console.cloud.google.com/apis):
   - Create or select a project and enable the **Google Drive API**.
   - Configure the **OAuth consent screen** (if left in *Testing* mode, add your Google account under *Test users*).
   - Create an **OAuth 2.0 Client ID** of type **Desktop app**.
   - Download the JSON file and save it as `secret.json` in the project root (gitignored).
   - The app requests only the `drive.file` scope, so it can only access files and folders it creates.
3. Place the files you want to encrypt inside `vault/`:
   ```bash
   mkdir -m 700 vault
   ```
   *(You can also skip creating it manually — `php access.php` creates `vault/` with `0700` permissions on launch.)*
4. Start the CLI and authorize Google Drive:
   ```bash
   php access.php
   ```
   - Open the printed authorization URL in your browser and grant access.
   - Your browser will redirect to a local address (e.g. `http://localhost/?code=...&scope=...`) that may fail to load — copy the value of the `code` query parameter and paste it at the `Enter verification code:` prompt.
   - Tokens are written atomically to `credentials.json` (`0600`, gitignored) and refreshed automatically.
5. Push your initial encrypted backup:
   - From the main menu, open **Sync & Backup... → Encrypt & Push ALL Local vault/ Files to Drive**.
   - Choose a strong master password — all vault files are encrypted locally before upload.
   - After pushing, you will be asked whether to securely delete the local plaintext copies from `vault/`.

## Usage and Shortcuts

### Main Menu

Single-key shortcuts are enabled only for safe everyday actions:

- **`[F]` Select Active File...** — pick any local or Drive file (aligned with sync badge and last modified date).
- **`[S]` Decrypt & Search Active File** — search in memory by plain text or `/regex/flags` with highlighted matches and surrounding context lines.
- **`[V]` Open & Edit Active File in Vim** — decrypts into a private temp directory (`0700`), opens plain `vim` (`-N -u NONE -n -i NONE`, no swap/backup/undo/viminfo), re-encrypts and pushes changes back on exit, and recursively wipes the temp directory.
- **`[T]` TOTP Authenticator** — decrypts `otp_secrets.json` in memory from Drive and renders current/next codes with a countdown bar.
- **`[X]` Lock Vault (Clear Password)** — shown once unlocked; clears the master password from memory without exiting.
- **`Sync & Backup...`** — opens the sync submenu (no shortcut by design).
- **`[Q]` Exit**

### Sync & Backup Submenu

Shortcuts are intentionally disabled on this screen to avoid accidental pushes, appends, or local plaintext downloads:

- **Encrypt & Push Active File to Drive**
- **Decrypt & Download Active File to vault/**
- **Append Entry to Active File**
- **Encrypt & Push ALL Local vault/ Files to Drive**
- **Decrypt & Download ALL Drive Files to vault/**
- **Refresh Drive File List**
- **Back to Main Menu**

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

# Use -- before filenames that start with '-'
php decrypt.php -- -weird.enc -o weird.txt
```

## Note

If you are not a developer or don't know what you are doing, do not use this!
