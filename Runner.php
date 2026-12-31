<?php

declare(strict_types=1);

namespace Codepunker\Cli;

use Codepunker\Cipher\Crypto;
use Codepunker\GoogleDrive\GoogleDriveInteractor;
use Codepunker\Vault\VaultManager;
use Google\Service\Drive\DriveFile;
use OTPHP\InternalClock;
use OTPHP\TOTP;

/**
 * Executes vault actions for the CLI menu using a single session master password.
 */
class Runner
{
    private const OTP_FILE = 'otp_secrets.json';

    private GoogleDriveInteractor $drive;
    private VaultManager $vault;
    private Editor $editor;

    private ?string $masterPassword = null;

    private bool $remoteSynced = false;

    /** @var array<string, DriveFile> Map of vault-relative path => DriveFile */
    private array $remoteFiles = [];

    /** @var array<string, string> Map of "{fileId}:{modifiedTime}" => raw ciphertext */
    private array $remoteContentCache = [];

    private ?string $activeFile = null;

    public function __construct(
        GoogleDriveInteractor $drive,
        VaultManager $vault,
        Editor $editor
    ) {
        $this->drive = $drive;
        $this->vault = $vault;
        $this->editor = $editor;
    }

    public function __destruct()
    {
        $this->clearPassword();
    }

    public function isRemoteSynced(): bool
    {
        return $this->remoteSynced;
    }

    public function isUnlocked(): bool
    {
        return $this->masterPassword !== null;
    }

    public function lockVault(): void
    {
        $this->clearPassword();
        echo CliHacker::style('Vault locked. Master password cleared from memory.', 'green+bold') . PHP_EOL;
    }

    public function requirePassword(bool $confirmIfNew = false): string
    {
        if ($this->masterPassword !== null) {
            return $this->masterPassword;
        }

        $password = CliHacker::pass(false, 'Master password: ');
        if ($password === '') {
            throw new \RuntimeException('Password cannot be empty.');
        }

        if ($confirmIfNew) {
            $confirm = CliHacker::pass(true, 'Confirm master password: ');
            if (!hash_equals($password, $confirm)) {
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($password);
                    if ($confirm !== '') {
                        sodium_memzero($confirm);
                    }
                }
                throw new \RuntimeException('Passwords do not match.');
            }
            if ($confirm !== '' && function_exists('sodium_memzero')) {
                sodium_memzero($confirm);
            }
        }

        $this->masterPassword = $password;
        return $this->masterPassword;
    }

    public function clearPassword(): void
    {
        if (is_string($this->masterPassword)) {
            if ($this->masterPassword !== '' && function_exists('sodium_memzero')) {
                sodium_memzero($this->masterPassword);
            }
            $this->masterPassword = null;
        }
    }

    public function refreshRemoteFiles(): void
    {
        $this->remoteContentCache = [];
        $this->drive->clearFolderCache();

        $this->remoteFiles = $this->drive->listManagedFiles();
        $this->remoteSynced = true;

        $this->ensureValidActiveFile();
    }

    public function initLocalFallback(): void
    {
        $this->remoteSynced = false;
        $this->ensureValidActiveFile();
    }

    /**
     * @return array<string, string> Map of vault-relative path => 'synced' | 'local only' | 'drive only'
     */
    public function getAllFiles(): array
    {
        $map = [];
        $localFiles = $this->vault->listFiles();
        $localSet = array_fill_keys($localFiles, true);

        foreach (array_keys($this->remoteFiles) as $remotePath) {
            $map[$remotePath] = isset($localSet[$remotePath]) ? 'synced' : 'drive only';
        }

        foreach ($localFiles as $localPath) {
            if (!isset($map[$localPath])) {
                $map[$localPath] = 'local only';
            }
        }

        ksort($map, SORT_STRING);

        return $map;
    }

    public function getActiveFile(): ?string
    {
        return $this->activeFile;
    }

    public function setActiveFile(string $relativePath): void
    {
        $this->activeFile = $relativePath;
    }

    /**
     * @return array<string, array{status: string, modified: ?string}>
     */
    public function getAllFileDetails(): array
    {
        $all = $this->getAllFiles();
        $details = [];

        foreach ($all as $path => $status) {
            $modified = null;
            if (isset($this->remoteFiles[$path])) {
                $rawTime = $this->remoteFiles[$path]->getModifiedTime();
                if (is_string($rawTime) && strlen($rawTime) >= 10) {
                    $modified = substr($rawTime, 0, 10);
                }
            }
            $details[$path] = [
                'status' => $status,
                'modified' => $modified,
            ];
        }

        return $details;
    }

    /**
     * @return list<string>
     */
    public function getSummaryLines(): array
    {
        $all = $this->getAllFiles();
        $localCount = count($this->vault->listFiles());
        $remoteCount = count($this->remoteFiles);

        if ($this->activeFile === null) {
            $line1 = "\033[2mActive:\033[0m (none)";
        } else {
            $status = $all[$this->activeFile] ?? 'missing';
            $badge = self::statusBadge($status, true);
            $line1 = "\033[2mActive:\033[0m \033[1m{$this->activeFile}\033[0m  {$badge}";
        }

        $localPart = $localCount === 0
            ? "\033[32m◇\033[0m 0 local"
            : "\033[33m◆\033[0m {$localCount} local";
        $remotePart = "\033[36m◈\033[0m {$remoteCount} remote";
        $lockPart = $this->isUnlocked()
            ? "\033[32m✓ UNLOCKED\033[0m"
            : "\033[31m■ LOCKED\033[0m";
        $offlinePart = $this->remoteSynced
            ? ''
            : "  \033[2m│\033[0m  \033[1;31m▲ DRIVE OFFLINE\033[0m";

        $line2 = "\033[2mVault:\033[0m  {$localPart}  \033[2m·\033[0m  {$remotePart}  \033[2m│\033[0m  {$lockPart}{$offlinePart}";

        return [$line1, $line2];
    }

    public function getSummaryLine(): string
    {
        $plain = implode(' | ', $this->getSummaryLines());
        return (string) preg_replace('/\x1b[^m]*m/', '', $plain);
    }

    /**
     * Uses foreground-only reset (\033[39m) when colored so CliMenu's
     * inverted selection highlight (\033[7m) stays intact across the full row.
     */
    public static function statusBadge(string $status, bool $colored = true): string
    {
        if (!$colored) {
            return match ($status) {
                'synced'     => '● synced',
                'local only' => '▲ local only',
                'drive only' => '○ drive only',
                default      => $status,
            };
        }

        return match ($status) {
            'synced'     => "\033[32m●\033[39m synced",
            'local only' => "\033[33m▲\033[39m local only",
            'drive only' => "\033[36m○\033[39m drive only",
            default      => $status,
        };
    }

    public function decryptAndSearch(): void
    {
        $target = $this->activeFile;
        if ($target === null) {
            echo CliHacker::style('No active file selected.', 'red') . PHP_EOL;
            return;
        }

        if (!isset($this->remoteFiles[$target])) {
            echo CliHacker::style("'{$target}' is not on Google Drive yet. Encrypt & push it first.", 'yellow') . PHP_EOL;
            return;
        }

        $plaintext = $this->decryptRemoteFile($target);
        $query = CliHacker::prompt('Search text or /regex/flags');
        if ($query === '') {
            echo CliHacker::style('Empty search query.', 'yellow') . PHP_EOL;
            return;
        }

        $isRegex = preg_match('/^\/.+\/[imsxuADSUXJu]*$/', $query) === 1;
        $pattern = $isRegex ? $query : '/' . preg_quote($query, '/') . '/i';

        $lines = preg_split("/\r\n|\n|\r/", $plaintext) ?: [];
        $lineCount = count($lines);
        $buffer = __LINES_BUFFER__;
        $matches = 0;

        echo PHP_EOL;
        foreach ($lines as $i => $line) {
            try {
                $outcome = preg_match($pattern, $line);
            } catch (\Throwable $e) {
                echo CliHacker::style('Invalid regular expression: ' . $e->getMessage(), 'red') . PHP_EOL;
                return;
            }

            if ($outcome === false) {
                echo CliHacker::style('Regular expression error: ' . preg_last_error_msg(), 'red') . PHP_EOL;
                return;
            }

            if ($outcome !== 1) {
                continue;
            }

            $matches++;
            echo CliHacker::style("--- Match #{$matches} (line " . ($i + 1) . ') ---', 'yellow+bold') . PHP_EOL;

            $start = max(0, $i - $buffer);
            $end = min($lineCount - 1, $i + $buffer);

            for ($j = $start; $j < $i; $j++) {
                if (trim($lines[$j]) !== '') {
                    echo CliHacker::style(($j + 1) . ': ', 'dim') . $lines[$j] . PHP_EOL;
                }
            }

            $highlighted = preg_replace_callback(
                $pattern,
                static fn (array $m): string => CliHacker::style($m[0], 'black+bg_yellow+bold'),
                $line
            );

            echo CliHacker::style(($i + 1) . ': ', 'dim')
                . (is_string($highlighted) ? $highlighted : CliHacker::style($line, 'green+bold'))
                . PHP_EOL;

            for ($j = $i + 1; $j <= $end; $j++) {
                if (trim($lines[$j]) !== '') {
                    echo CliHacker::style(($j + 1) . ': ', 'dim') . $lines[$j] . PHP_EOL;
                }
            }

            echo PHP_EOL;
        }

        if ($matches === 0) {
            echo CliHacker::style("No matches found for {$query}.", 'yellow') . PHP_EOL;
        } else {
            echo CliHacker::style("Search finished: {$matches} matching line(s).", 'cyan+bold') . PHP_EOL;
        }
    }

    public function openInEditor(): void
    {
        $target = $this->activeFile;
        if ($target === null) {
            echo CliHacker::style('No active file selected.', 'red') . PHP_EOL;
            return;
        }

        if (!isset($this->remoteFiles[$target])) {
            echo CliHacker::style("'{$target}' is local only (not yet on Google Drive).", 'yellow') . PHP_EOL;
            if ($this->safeLocalExists($target) && CliHacker::confirm('Encrypt and push it to Google Drive first?', true)) {
                $this->encryptAndPush($target, false);
                if (!isset($this->remoteFiles[$target])) {
                    return;
                }
            } else {
                return;
            }
        }

        $plaintext = $this->decryptRemoteFile($target);
        echo CliHacker::style("Opening {$target} in vim (zero-persistence mode)...", 'cyan+bold') . PHP_EOL;

        $result = $this->editor->editContent($target, $plaintext);

        if (!$result['changed']) {
            echo CliHacker::style('No changes detected. Temporary file securely deleted.', 'green') . PHP_EOL;
            return;
        }

        echo CliHacker::style("Changes detected in {$target}.", 'yellow+bold') . PHP_EOL;
        if (!CliHacker::confirm("Re-encrypt and push updated {$target} to Google Drive?", true)) {
            echo CliHacker::style('Changes discarded. Temporary file securely deleted.', 'yellow') . PHP_EOL;
            return;
        }

        $this->requirePassword(false);
        $encrypted = Crypto::encrypt($result['content'], (string) $this->masterPassword);
        $this->storeRemoteFile($target, $encrypted);

        echo CliHacker::style("Updated {$target} encrypted and pushed to Google Drive.", 'green+bold') . PHP_EOL;

        $this->syncLocalCopyAfterRemoteEdit($target, $result['content']);
    }

    public function decryptAndDownload(?string $relativePath = null): void
    {
        $target = $relativePath ?? $this->activeFile;
        if ($target === null) {
            echo CliHacker::style('No active file selected.', 'red') . PHP_EOL;
            return;
        }

        if (!isset($this->remoteFiles[$target])) {
            echo CliHacker::style("'{$target}' does not exist on Google Drive.", 'red') . PHP_EOL;
            return;
        }

        if (!$this->validateDownloadTarget($target)) {
            return;
        }

        if ($this->vault->exists($target) && !CliHacker::confirm("Overwrite local vault/{$target}?", false)) {
            echo CliHacker::style('Download cancelled.', 'yellow') . PHP_EOL;
            return;
        }

        $plaintext = $this->decryptRemoteFile($target);
        $this->vault->writeFile($target, $plaintext, 0600);
        echo CliHacker::style("Decrypted and saved to vault/{$target} (0600).", 'green+bold') . PHP_EOL;
    }

    public function decryptAndDownloadAll(): void
    {
        if (empty($this->remoteFiles)) {
            echo CliHacker::style('No files found on Google Drive.', 'yellow') . PHP_EOL;
            return;
        }

        echo 'Files on Google Drive:' . PHP_EOL;
        foreach (array_keys($this->remoteFiles) as $path) {
            $tag = '';
            try {
                $this->vault->resolvePath($path);
                if ($this->vault->findCaseConflict($path) !== null) {
                    $tag = ' (case conflict - will skip)';
                } elseif ($this->vault->exists($path)) {
                    $tag = ' (will overwrite)';
                }
            } catch (\InvalidArgumentException) {
                $tag = ' (invalid local name - will skip)';
            }
            echo "  - {$path}{$tag}" . PHP_EOL;
        }

        if (!CliHacker::confirm('Decrypt and download ALL valid files into vault/?', false)) {
            echo CliHacker::style('Cancelled.', 'yellow') . PHP_EOL;
            return;
        }

        $this->requirePassword(false);

        $count = 0;
        $skipped = 0;
        foreach (array_keys($this->remoteFiles) as $path) {
            if (!$this->validateDownloadTarget($path, true)) {
                $skipped++;
                continue;
            }

            try {
                $plaintext = $this->decryptRemoteFile($path);
                $this->vault->writeFile($path, $plaintext, 0600);
                echo CliHacker::style("  [OK] {$path}", 'green') . PHP_EOL;
                $count++;
            } catch (\Throwable $e) {
                echo CliHacker::style("  [ERR] {$path}: " . $e->getMessage(), 'red') . PHP_EOL;
                $skipped++;
                if ($e->getCode() === Crypto::ERR_AUTH_FAILED) {
                    echo CliHacker::style('Aborting remaining downloads due to authentication failure.', 'red+bold') . PHP_EOL;
                    break;
                }
            }
        }

        echo CliHacker::style("Downloaded {$count} file(s) to vault/ (0600), skipped/failed {$skipped}.", 'green+bold') . PHP_EOL;
    }

    public function appendToActiveFile(): void
    {
        $target = $this->activeFile;
        if ($target === null) {
            echo CliHacker::style('No active file selected.', 'red') . PHP_EOL;
            return;
        }

        if (!isset($this->remoteFiles[$target])) {
            echo CliHacker::style("'{$target}' is not on Google Drive yet. Encrypt & push it first.", 'yellow') . PHP_EOL;
            return;
        }

        $plaintext = $this->decryptRemoteFile($target);
        $toAdd = CliHacker::prompt("Text to append to {$target}");
        if ($toAdd === '') {
            echo CliHacker::style('Nothing to append. Cancelled.', 'yellow') . PHP_EOL;
            return;
        }

        $updatedPlain = rtrim($plaintext, "\r\n") . "\n\n================\n\n{$toAdd}\n";
        $this->requirePassword(false);
        $encrypted = Crypto::encrypt($updatedPlain, (string) $this->masterPassword);
        $this->storeRemoteFile($target, $encrypted);

        echo CliHacker::style("Done! {$target} updated on Google Drive.", 'green+bold') . PHP_EOL;

        $this->syncLocalCopyAfterRemoteEdit($target, $updatedPlain);
    }

    public function encryptAndPush(?string $relativePath = null, bool $promptDelete = true): void
    {
        $target = $relativePath ?? $this->activeFile;
        if ($target === null) {
            echo CliHacker::style('No active file selected.', 'red') . PHP_EOL;
            return;
        }

        if (!$this->confirmOfflinePushIfNeeded()) {
            return;
        }

        if (!$this->safeLocalExists($target)) {
            $conflict = null;
            try {
                $conflict = $this->vault->findCaseConflict($target);
            } catch (\InvalidArgumentException) {
            }
            if ($conflict !== null) {
                echo CliHacker::style(
                    "Local file vault/{$target} does not exist (found differently-cased vault/{$conflict}).",
                    'yellow'
                ) . PHP_EOL;
            } else {
                echo CliHacker::style("Local file vault/{$target} does not exist.", 'red') . PHP_EOL;
            }
            return;
        }

        $plaintext = $this->vault->readFile($target);
        if (Crypto::isEncrypted($plaintext)) {
            echo CliHacker::style("Warning: vault/{$target} already starts with an MEA2 header.", 'yellow+bold') . PHP_EOL;
            if (!CliHacker::confirm('Encrypt it again anyway?', false)) {
                echo CliHacker::style('Skipped.', 'yellow') . PHP_EOL;
                return;
            }
        }

        $this->requirePassword(true);
        echo CliHacker::style("Encrypting and uploading {$target}...", 'cyan') . PHP_EOL;
        $encrypted = Crypto::encrypt($plaintext, (string) $this->masterPassword);
        $this->storeRemoteFile($target, $encrypted);

        echo CliHacker::style("Encrypted and pushed {$target} to Google Drive.", 'green+bold') . PHP_EOL;

        if ($promptDelete && CliHacker::confirm("Securely delete local plaintext vault/{$target}?", false)) {
            $this->vault->secureDelete($target);
            echo CliHacker::style("Securely deleted vault/{$target}.", 'green') . PHP_EOL;
        }
    }

    public function encryptAndPushAll(): void
    {
        if (!$this->confirmOfflinePushIfNeeded()) {
            return;
        }

        $localFiles = $this->vault->listFiles();
        if (empty($localFiles)) {
            echo CliHacker::style('No local files found in vault/.', 'yellow') . PHP_EOL;
            return;
        }

        echo 'Local files in vault/:' . PHP_EOL;
        foreach ($localFiles as $path) {
            $tag = isset($this->remoteFiles[$path]) ? 'update' : 'new';
            echo "  - {$path} ({$tag})" . PHP_EOL;
        }

        if (!CliHacker::confirm('Encrypt and push ALL listed files to Google Drive?', false)) {
            echo CliHacker::style('Cancelled.', 'yellow') . PHP_EOL;
            return;
        }

        $this->requirePassword(true);
        $pushed = [];

        foreach ($localFiles as $path) {
            $plaintext = $this->vault->readFile($path);
            if (Crypto::isEncrypted($plaintext)) {
                echo CliHacker::style("  [WARN] {$path} already looks MEA2-encrypted.", 'yellow') . PHP_EOL;
                if (!CliHacker::confirm("  Encrypt {$path} again anyway?", false)) {
                    echo CliHacker::style("  [SKIP] {$path}", 'dim') . PHP_EOL;
                    continue;
                }
            }

            $encrypted = Crypto::encrypt($plaintext, (string) $this->masterPassword);
            $this->storeRemoteFile($path, $encrypted);
            $pushed[] = $path;
            echo CliHacker::style("  [OK] {$path}", 'green') . PHP_EOL;
        }

        echo CliHacker::style('Pushed ' . count($pushed) . ' file(s) to Google Drive.', 'green+bold') . PHP_EOL;

        if (!empty($pushed) && CliHacker::confirm('Securely delete all pushed local plaintext files from vault/?', false)) {
            foreach ($pushed as $path) {
                $this->vault->secureDelete($path);
            }
            echo CliHacker::style('Securely deleted ' . count($pushed) . ' local plaintext file(s).', 'green') . PHP_EOL;
        }
    }

    public function totp(): void
    {
        if (isset($this->remoteFiles[self::OTP_FILE])) {
            $raw = $this->decryptRemoteFile(self::OTP_FILE);
            echo CliHacker::style('Loaded encrypted ' . self::OTP_FILE . ' from Google Drive (in memory).', 'dim') . PHP_EOL . PHP_EOL;
        } elseif ($this->vault->exists(self::OTP_FILE)) {
            echo CliHacker::style('Note: ' . self::OTP_FILE . ' is not encrypted on Drive yet; reading local vault/' . self::OTP_FILE . '.', 'yellow') . PHP_EOL . PHP_EOL;
            $raw = $this->vault->readFile(self::OTP_FILE);
        } else {
            echo CliHacker::style('Missing ' . self::OTP_FILE . ' (not found on Drive or in vault/).', 'red') . PHP_EOL;
            return;
        }

        $secrets = json_decode($raw, true);
        if (!is_array($secrets)) {
            echo CliHacker::style('Invalid JSON in ' . self::OTP_FILE . ': ' . json_last_error_msg(), 'red') . PHP_EOL;
            return;
        }

        if ($secrets === []) {
            echo CliHacker::style('No TOTP entries found in ' . self::OTP_FILE . '.', 'yellow') . PHP_EOL;
            return;
        }

        $clock = new InternalClock();
        $now = time();
        $maxLabelLen = 0;
        foreach (array_keys($secrets) as $provider) {
            $maxLabelLen = max($maxLabelLen, mb_strwidth((string) $provider));
        }
        $labelWidth = min(max($maxLabelLen, 8), 28);

        echo CliHacker::style(
            str_pad('PROVIDER', $labelWidth) . '  CODE    EXPIRES        NEXT',
            'bold+dim'
        ) . PHP_EOL;
        echo CliHacker::style(str_repeat('─', $labelWidth + 32), 'dim') . PHP_EOL;

        foreach ($secrets as $provider => $secret) {
            $providerLabel = str_pad((string) $provider, $labelWidth);
            if (!is_string($secret) || trim($secret) === '') {
                echo CliHacker::style($providerLabel, 'green+bold')
                    . '  '
                    . CliHacker::style('[ERR] empty or non-string secret', 'red')
                    . PHP_EOL;
                continue;
            }

            try {
                $cleanSecret = preg_replace('/\s+/', '', $secret) ?? $secret;
                $otp = TOTP::createFromSecret($cleanSecret, $clock);
                $period = $otp->getPeriod();
                $timecode = (int) floor($now / $period);
                $nextOtpAt = ($timecode + 1) * $period;
                $remainingTime = max(0, $nextOtpAt - $now);
                $currentOtp = $otp->at($now);
                $nextOtp = $otp->at($nextOtpAt);

                $filled = (int) round(($remainingTime / $period) * 10);
                $filled = max(0, min(10, $filled));
                $bar = str_repeat('█', $filled) . str_repeat('░', 10 - $filled);
                $barStyle = $remainingTime > 10 ? 'green' : ($remainingTime >= 6 ? 'yellow' : 'red');

                echo CliHacker::style($providerLabel, 'green+bold')
                    . '  '
                    . CliHacker::style($currentOtp, 'cyan+bold')
                    . '  '
                    . CliHacker::style($bar, $barStyle)
                    . ' '
                    . CliHacker::style(str_pad("{$remainingTime}s", 3, ' ', STR_PAD_LEFT), $barStyle)
                    . '  '
                    . CliHacker::style($nextOtp, 'dim')
                    . PHP_EOL;
            } catch (\Throwable $e) {
                echo CliHacker::style($providerLabel, 'green+bold')
                    . '  '
                    . CliHacker::style('[ERR] ' . $e->getMessage(), 'red')
                    . PHP_EOL;
            }
        }
    }

    private function ensureValidActiveFile(): void
    {
        $all = $this->getAllFiles();
        if ($this->activeFile !== null && isset($all[$this->activeFile])) {
            return;
        }

        if (isset($all[__DEFAULT_FILE__])) {
            $this->activeFile = __DEFAULT_FILE__;
        } else {
            $keys = array_keys($all);
            $this->activeFile = $keys[0] ?? null;
        }
    }

    private function confirmOfflinePushIfNeeded(): bool
    {
        if ($this->remoteSynced) {
            return true;
        }

        echo CliHacker::style(
            'Warning: Google Drive was not synced cleanly. Pushing now could create duplicate files on Drive.',
            'yellow+bold'
        ) . PHP_EOL;

        return CliHacker::confirm('Continue pushing while Drive sync is offline?', false);
    }

    private function safeLocalExists(string $relativePath): bool
    {
        try {
            return $this->vault->exists($relativePath);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private function validateDownloadTarget(string $relativePath, bool $compact = false): bool
    {
        try {
            $this->vault->resolvePath($relativePath);
        } catch (\InvalidArgumentException $e) {
            $prefix = $compact ? '  [SKIP] ' : '';
            echo CliHacker::style("{$prefix}{$relativePath}: invalid local vault path ({$e->getMessage()})", 'yellow') . PHP_EOL;
            return false;
        }

        $conflict = $this->vault->findCaseConflict($relativePath);
        if ($conflict !== null) {
            $prefix = $compact ? '  [SKIP] ' : '';
            echo CliHacker::style(
                "{$prefix}{$relativePath}: case conflict with existing local file vault/{$conflict} (APFS is case-insensitive).",
                'yellow'
            ) . PHP_EOL;
            return false;
        }

        return true;
    }

    private function syncLocalCopyAfterRemoteEdit(string $target, #[\SensitiveParameter] string $content): void
    {
        try {
            $this->vault->resolvePath($target);
        } catch (\InvalidArgumentException) {
            return;
        }

        $conflict = $this->vault->findCaseConflict($target);
        if ($conflict !== null) {
            echo CliHacker::style(
                "Note: Local file vault/{$conflict} differs only by case from {$target}; leaving local copy untouched.",
                'yellow'
            ) . PHP_EOL;
            return;
        }

        if (!$this->vault->exists($target)) {
            return;
        }

        while (true) {
            $choice = strtolower(CliHacker::prompt(
                "Local vault/{$target} exists: (u) update, (d) securely delete, (k) keep untouched",
                'u'
            ));

            if ($choice === '' || $choice === 'k' || $choice === 'keep') {
                echo CliHacker::style("Local vault/{$target} left untouched.", 'dim') . PHP_EOL;
                return;
            }
            if ($choice === 'u' || $choice === 'update') {
                $this->vault->writeFile($target, $content, 0600);
                echo CliHacker::style("Local vault/{$target} updated.", 'green') . PHP_EOL;
                return;
            }
            if ($choice === 'd' || $choice === 'delete') {
                $this->vault->secureDelete($target);
                echo CliHacker::style("Local vault/{$target} securely deleted.", 'green') . PHP_EOL;
                return;
            }

            echo CliHacker::style('Please enter u, d, or k.', 'red') . PHP_EOL;
        }
    }

    private function cacheKey(DriveFile $file): string
    {
        return (string) $file->getId() . ':' . (string) $file->getModifiedTime();
    }

    private function decryptRemoteFile(string $relativePath): string
    {
        $file = $this->remoteFiles[$relativePath];
        $key = $this->cacheKey($file);

        if (!isset($this->remoteContentCache[$key])) {
            echo CliHacker::style("Downloading {$relativePath} from Google Drive...", 'dim') . PHP_EOL;
            $this->remoteContentCache[$key] = $this->drive->downloadFile((string) $file->getId());
        }

        $ciphertext = $this->remoteContentCache[$key];
        $this->requirePassword(false);

        try {
            // Pass $this->masterPassword directly (avoid extra local refcount before clearPassword).
            return Crypto::decrypt($ciphertext, (string) $this->masterPassword);
        } catch (\Throwable $e) {
            if ($e->getCode() === Crypto::ERR_AUTH_FAILED) {
                $this->clearPassword();
            }
            throw $e;
        }
    }

    private function storeRemoteFile(string $relativePath, string $encrypted): DriveFile
    {
        $existing = $this->remoteFiles[$relativePath] ?? null;
        $oldKey = $existing !== null ? $this->cacheKey($existing) : null;

        $saved = $this->drive->upsertFile($relativePath, $encrypted, $existing);
        $newKey = $this->cacheKey($saved);

        if ($oldKey !== null && $oldKey !== $newKey) {
            unset($this->remoteContentCache[$oldKey]);
        }

        $this->remoteFiles[$relativePath] = $saved;
        $this->remoteContentCache[$newKey] = $encrypted;
        ksort($this->remoteFiles, SORT_STRING);

        return $saved;
    }
}
