<?php

declare(strict_types=1);

namespace Codepunker\Vault;

/**
 * Manages local plaintext/working files inside the dedicated vault directory.
 */
class VaultManager
{
    private string $vaultDir;
    private string $vaultRealDir;

    public function __construct(string $vaultDir)
    {
        $normalized = rtrim($vaultDir, '/');
        if ($normalized === '') {
            throw new \InvalidArgumentException('Vault directory path cannot be empty.');
        }

        if (is_link($normalized)) {
            throw new \RuntimeException("Refusing to use symlink as vault directory: {$normalized}");
        }

        $oldUmask = umask(0077);
        try {
            if (!is_dir($normalized)) {
                if (!mkdir($normalized, 0700, true) && !is_dir($normalized)) {
                    throw new \RuntimeException("Failed to create vault directory: {$normalized}");
                }
            }
            @chmod($normalized, 0700);
        } finally {
            umask($oldUmask);
        }

        $real = realpath($normalized);
        if ($real === false) {
            throw new \RuntimeException("Failed to resolve vault directory path: {$normalized}");
        }

        $this->vaultDir = $normalized;
        $this->vaultRealDir = $real;
    }

    public function getVaultDir(): string
    {
        return $this->vaultDir;
    }

    /**
     * Validate and resolve a vault-relative path syntactically inside the vault root.
     */
    public function resolvePath(string $relativePath): string
    {
        $normalized = $this->normalizeRelativePath($relativePath);
        return $this->vaultDir . '/' . $normalized;
    }

    /**
     * Normalize and validate a relative path without touching the filesystem.
     */
    public function normalizeRelativePath(string $relativePath): string
    {
        if (str_contains($relativePath, "\0")) {
            throw new \InvalidArgumentException('Invalid path: contains null byte.');
        }

        $normalized = str_replace('\\', '/', $relativePath);
        if ($normalized === '' || str_starts_with($normalized, '/')) {
            throw new \InvalidArgumentException('Invalid vault path: must be a non-empty relative path.');
        }

        $normalized = preg_replace('#/+#', '/', $normalized) ?? $normalized;
        $segments = explode('/', $normalized);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
                throw new \InvalidArgumentException("Invalid vault path segment in '{$relativePath}'.");
            }
        }

        return implode('/', $segments);
    }

    /**
     * Recursively list all non-hidden, non-symlink files inside the vault.
     *
     * @return list<string>
     */
    public function listFiles(): array
    {
        if (!is_dir($this->vaultDir) || is_link($this->vaultDir)) {
            return [];
        }

        $files = [];
        $this->collectFiles($this->vaultDir, '', $files);
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Detect case-insensitive filename or directory-prefix collisions (important on macOS APFS).
     * Returns the existing vault-relative entry path prefix if one differs only by case.
     */
    public function findCaseConflict(string $relativePath): ?string
    {
        $normalized = $this->normalizeRelativePath($relativePath);
        $segments = explode('/', $normalized);
        $lastIndex = count($segments) - 1;
        $cursor = $this->vaultDir;
        $builtPrefix = '';

        foreach ($segments as $index => $segment) {
            $entries = @scandir($cursor);
            if ($entries === false) {
                return null;
            }

            if (in_array($segment, $entries, true)) {
                if ($index === $lastIndex) {
                    return null;
                }
                $cursor .= '/' . $segment;
                $builtPrefix = $builtPrefix === '' ? $segment : $builtPrefix . '/' . $segment;
                if (!is_dir($cursor) || is_link($cursor)) {
                    return null;
                }
                continue;
            }

            $segmentLower = self::toLower($segment);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (self::toLower($entry) === $segmentLower) {
                    return $builtPrefix === '' ? $entry : $builtPrefix . '/' . $entry;
                }
            }

            return null;
        }

        return null;
    }

    public function exists(string $relativePath): bool
    {
        try {
            $full = $this->assertSafePath($relativePath, true);
        } catch (\RuntimeException) {
            return false;
        }

        if (!$this->exactCaseExists($relativePath)) {
            return false;
        }

        return is_file($full) && !is_link($full);
    }

    public function readFile(string $relativePath): string
    {
        $full = $this->assertSafePath($relativePath, true);
        if (!$this->exactCaseExists($relativePath) || !is_file($full) || is_link($full) || !is_readable($full)) {
            throw new \RuntimeException("Vault file not found or not readable: {$relativePath}");
        }

        $data = file_get_contents($full);
        if ($data === false) {
            throw new \RuntimeException("Failed to read vault file: {$relativePath}");
        }

        return $data;
    }

    public function writeFile(string $relativePath, #[\SensitiveParameter] string $contents, int $mode = 0600): void
    {
        $full = $this->assertSafePath($relativePath, true);
        $conflict = $this->findCaseConflict($relativePath);
        if ($conflict !== null) {
            throw new \RuntimeException("Case conflict with existing vault entry: {$conflict}");
        }

        $parent = dirname($full);
        $tmpPath = null;
        $handle = null;

        $oldUmask = umask(0077);
        try {
            if (!is_dir($parent)) {
                if (!mkdir($parent, 0700, true) && !is_dir($parent)) {
                    throw new \RuntimeException("Failed to create directory: {$parent}");
                }
                @chmod($parent, 0700);
            }

            // Re-verify after directory creation.
            $parentReal = realpath($parent);
            if ($parentReal === false || ($parentReal !== $this->vaultRealDir && !str_starts_with($parentReal, $this->vaultRealDir . '/'))) {
                throw new \RuntimeException("Refusing to write outside vault directory: {$relativePath}");
            }

            if (is_link($full)) {
                throw new \RuntimeException("Refusing to overwrite symlink inside vault: {$relativePath}");
            }

            $tmpPath = $parent . '/.vault_tmp_' . bin2hex(random_bytes(8));
            $handle = @fopen($tmpPath, 'xb');
            if (!is_resource($handle)) {
                throw new \RuntimeException("Failed to create temporary vault file for: {$relativePath}");
            }

            $total = strlen($contents);
            $offset = 0;
            while ($offset < $total) {
                $chunk = $offset === 0 ? $contents : substr($contents, $offset);
                $written = @fwrite($handle, $chunk);
                if ($written === false || $written === 0) {
                    throw new \RuntimeException("Failed to write vault file: {$relativePath}");
                }
                $offset += $written;
            }

            @fflush($handle);
            if (function_exists('fsync')) {
                @fsync($handle);
            }
            @fclose($handle);
            $handle = null;

            if (!@chmod($tmpPath, $mode)) {
                throw new \RuntimeException("Failed to set permissions on vault file: {$relativePath}");
            }

            if (!@rename($tmpPath, $full)) {
                throw new \RuntimeException("Failed to move vault file into place: {$relativePath}");
            }
            $tmpPath = null;
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if (is_string($tmpPath) && is_file($tmpPath) && !is_link($tmpPath)) {
                @unlink($tmpPath);
            }
            umask($oldUmask);
        }
    }

    /**
     * Overwrite a vault file with random bytes and zeros, unlink it,
     * and prune now-empty subdirectories up to the vault root.
     */
    public function secureDelete(string $relativePath): void
    {
        $full = $this->assertSafePath($relativePath, true);
        if (!$this->exactCaseExists($relativePath) || !is_file($full) || is_link($full)) {
            return;
        }

        self::overwriteAndUnlink($full);

        $dir = dirname($full);
        while ($dir !== $this->vaultDir && str_starts_with($dir, $this->vaultDir . '/')) {
            if (is_link($dir)) {
                break;
            }
            $entries = @scandir($dir);
            if ($entries === false || count($entries) > 2) {
                break;
            }
            if (!@rmdir($dir)) {
                break;
            }
            $dir = dirname($dir);
        }
    }

    /**
     * Best-effort two-pass overwrite (random bytes + zeros) with fsync before unlinking.
     * Temporarily makes read-only files (e.g. 0400 SSH keys) writable so overwriting runs.
     * Always attempts unlink() even if overwriting fails (e.g. disk full under ErrorException handler).
     */
    public static function overwriteAndUnlink(string $filePath): void
    {
        if (!is_file($filePath) || is_link($filePath)) {
            return;
        }

        if (!is_writable($filePath)) {
            @chmod($filePath, 0600);
        }

        clearstatcache(true, $filePath);
        $size = @filesize($filePath);
        $handle = @fopen($filePath, 'r+b');
        if (is_resource($handle)) {
            try {
                if (is_int($size) && $size > 0) {
                    $chunkSize = 65536;
                    $hasFsync = function_exists('fsync');

                    // Pass 1: random bytes
                    @fseek($handle, 0);
                    $remaining = $size;
                    while ($remaining > 0) {
                        $len = min($chunkSize, $remaining);
                        $written = @fwrite($handle, random_bytes($len));
                        if ($written === false || $written === 0) {
                            break;
                        }
                        $remaining -= $written;
                    }
                    @fflush($handle);
                    if ($hasFsync) {
                        @fsync($handle);
                    }

                    // Pass 2: zeros
                    @fseek($handle, 0);
                    $remaining = $size;
                    $zeroChunk = str_repeat("\0", $chunkSize);
                    while ($remaining > 0) {
                        $len = min($chunkSize, $remaining);
                        $written = @fwrite($handle, $len === $chunkSize ? $zeroChunk : str_repeat("\0", $len));
                        if ($written === false || $written === 0) {
                            break;
                        }
                        $remaining -= $written;
                    }
                    @fflush($handle);
                    if ($hasFsync) {
                        @fsync($handle);
                    }
                }
            } finally {
                @fclose($handle);
            }
        }

        @unlink($filePath);
    }

    private function exactCaseExists(string $relativePath): bool
    {
        $normalized = $this->normalizeRelativePath($relativePath);
        $segments = explode('/', $normalized);
        $lastIndex = count($segments) - 1;
        $cursor = $this->vaultDir;

        foreach ($segments as $index => $segment) {
            $entries = @scandir($cursor);
            if ($entries === false || !in_array($segment, $entries, true)) {
                return false;
            }

            $cursor .= '/' . $segment;
            if (is_link($cursor)) {
                return false;
            }

            if ($index < $lastIndex && !is_dir($cursor)) {
                return false;
            }
        }

        return is_file($cursor) && !is_link($cursor);
    }

    private static function toLower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    /**
     * Validate every path prefix inside the vault against symlinks and realpath escape.
     */
    private function assertSafePath(string $relativePath, bool $mustNotBeSymlinkTarget): string
    {
        $normalized = $this->normalizeRelativePath($relativePath);
        $segments = explode('/', $normalized);
        $lastIndex = count($segments) - 1;
        $cursor = $this->vaultDir;

        foreach ($segments as $index => $segment) {
            $cursor .= '/' . $segment;
            $isLast = ($index === $lastIndex);

            if (is_link($cursor)) {
                if (!$isLast || $mustNotBeSymlinkTarget) {
                    throw new \RuntimeException("Refusing to follow symlink inside vault: {$relativePath}");
                }
                continue;
            }

            if (file_exists($cursor)) {
                $real = realpath($cursor);
                if ($real === false || ($real !== $this->vaultRealDir && !str_starts_with($real, $this->vaultRealDir . '/'))) {
                    throw new \RuntimeException("Path escapes vault directory: {$relativePath}");
                }
            }
        }

        return $cursor;
    }

    /**
     * @param list<string> $files
     */
    private function collectFiles(string $dir, string $prefix, array &$files): void
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $full = $dir . '/' . $entry;
            if (is_link($full)) {
                continue;
            }

            $rel = $prefix === '' ? $entry : $prefix . '/' . $entry;
            if (is_dir($full)) {
                $this->collectFiles($full, $rel, $files);
            } elseif (is_file($full)) {
                $files[] = $rel;
            }
        }
    }
}
