<?php

declare(strict_types=1);

namespace Codepunker\Cli;

use Codepunker\Vault\VaultManager;

/**
 * Opens decrypted content in plain vim with zero-persistence flags
 * (no swapfile, backup, undofile, viminfo, or user vimrc/plugins)
 * inside a private temporary directory, detects modifications,
 * and recursively wipes/deletes the temporary directory on close or shutdown.
 */
class Editor
{
    /** @var list<string>|null */
    private ?array $editorCommand;

    /** @var array<string, string> Map of tempDir => tempFile */
    private static array $activeTempDirs = [];

    private static bool $shutdownRegistered = false;

    /**
     * @param list<string>|null $editorCommand Optional argv override (primarily for tests)
     */
    public function __construct(?array $editorCommand = null)
    {
        if ($editorCommand !== null && $editorCommand === []) {
            throw new \InvalidArgumentException('Editor command cannot be empty.');
        }
        $this->editorCommand = $editorCommand;
    }

    public static function resolveVimBinary(): string
    {
        $fromPath = trim((string) shell_exec('command -v vim 2>/dev/null'));
        if ($fromPath !== '' && is_executable($fromPath)) {
            return $fromPath;
        }

        $fallback = '/usr/bin/vim';
        if (is_executable($fallback)) {
            return $fallback;
        }

        throw new \RuntimeException('vim binary not found in PATH or /usr/bin/vim.');
    }

    /**
     * Edit content in a private temp file and return whether it changed.
     *
     * @return array{changed: bool, content: string}
     */
    public function editContent(
        string $relativePath,
        #[\SensitiveParameter] string $plaintext
    ): array {
        if (!self::$shutdownRegistered) {
            register_shutdown_function([self::class, 'cleanupAll']);
            self::$shutdownRegistered = true;
        }

        $command = $this->editorCommand !== null
            ? $this->editorCommand
            : [
                self::resolveVimBinary(),
                '-N',
                '-u', 'NONE',
                '-n',
                '-i', 'NONE',
                '-c', 'syntax on',
                '-c', 'set nobackup nowritebackup noundofile noswapfile',
                '-c', 'set number incsearch hlsearch ignorecase smartcase mouse=a',
            ];

        $oldUmask = umask(0077);
        $tempDir = rtrim(sys_get_temp_dir(), '/') . '/mea_' . bin2hex(random_bytes(12));
        $fileName = basename($relativePath);
        if ($fileName === '' || $fileName === '.' || $fileName === '..') {
            $fileName = 'vault_file.txt';
        }
        $tempFile = $tempDir . '/' . $fileName;

        try {
            if (!mkdir($tempDir, 0700, true)) {
                throw new \RuntimeException("Failed to create private temp directory: {$tempDir}");
            }
            chmod($tempDir, 0700);

            self::$activeTempDirs[$tempDir] = $tempFile;

            $written = file_put_contents($tempFile, $plaintext, LOCK_EX);
            if ($written === false) {
                throw new \RuntimeException('Failed to write temporary decrypted file.');
            }
            chmod($tempFile, 0600);
        } catch (\Throwable $e) {
            self::cleanupDir($tempDir, $tempFile);
            throw $e;
        } finally {
            umask($oldUmask);
        }

        try {
            $beforeHash = hash('sha256', $plaintext);
            $command[] = $tempFile;

            $descriptors = [
                0 => STDIN,
                1 => STDOUT,
                2 => STDERR,
            ];

            $hasPcntl = extension_loaded('pcntl') && function_exists('pcntl_signal');
            $prevSigInt = null;
            if ($hasPcntl) {
                $prevSigInt = function_exists('pcntl_signal_get_handler')
                    ? pcntl_signal_get_handler(SIGINT)
                    : SIG_DFL;
                // Use a PHP no-op handler (not SIG_IGN, which execve() inherits into vim)
                // so Ctrl+C inside vim does not wipe saved edits when vim exits.
                pcntl_signal(SIGINT, static function (): void {}, false);
            }

            try {
                $process = proc_open($command, $descriptors, $pipes);
                if (!is_resource($process)) {
                    throw new \RuntimeException('Failed to launch editor process.');
                }

                $exitCode = proc_close($process);
            } finally {
                if ($hasPcntl) {
                    if (function_exists('pcntl_signal_dispatch')) {
                        pcntl_signal_dispatch();
                    }
                    pcntl_signal(SIGINT, $prevSigInt ?? SIG_DFL, false);
                }
            }

            if ($exitCode !== 0) {
                throw new \RuntimeException("Editor exited with code {$exitCode}.");
            }

            if (!is_file($tempFile) || is_link($tempFile)) {
                throw new \RuntimeException('Temporary file was removed or replaced while editing.');
            }

            $afterContent = file_get_contents($tempFile);
            if ($afterContent === false) {
                throw new \RuntimeException('Failed to read updated temporary file.');
            }

            $afterHash = hash('sha256', $afterContent);

            return [
                'changed' => !hash_equals($beforeHash, $afterHash),
                'content' => $afterContent,
            ];
        } finally {
            self::cleanupDir($tempDir, $tempFile);
        }
    }

    public static function cleanupAll(): void
    {
        foreach (self::$activeTempDirs as $dir => $file) {
            self::cleanupDir($dir, $file);
        }
    }

    private static function cleanupDir(string $tempDir, string $tempFile): void
    {
        unset(self::$activeTempDirs[$tempDir]);

        if (is_file($tempFile) || is_link($tempFile)) {
            if (is_link($tempFile)) {
                @unlink($tempFile);
            } else {
                VaultManager::overwriteAndUnlink($tempFile);
            }
        }

        if (is_dir($tempDir) && !is_link($tempDir)) {
            self::wipeDirectoryRecursive($tempDir);
        }
    }

    private static function wipeDirectoryRecursive(string $dir): void
    {
        $entries = @scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                if (is_link($path)) {
                    @unlink($path);
                } elseif (is_dir($path)) {
                    self::wipeDirectoryRecursive($path);
                } elseif (is_file($path)) {
                    VaultManager::overwriteAndUnlink($path);
                } else {
                    @unlink($path);
                }
            }
        }

        @rmdir($dir);
    }
}
