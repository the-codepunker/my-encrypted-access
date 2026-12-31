#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/Crypto.php';

use Codepunker\Cipher\Crypto;

function mea_usage(): void
{
    $usage = <<<'TEXT'
Usage:
  php decrypt.php <file>                 Decrypt <file> and write plaintext to STDOUT
  php decrypt.php <file> -o <output>     Decrypt <file> and write plaintext to <output> (0600)
  php decrypt.php -                      Read ciphertext from STDIN and write plaintext to STDOUT
  php decrypt.php -e <file> [-o <out>]   Encrypt <file> and write MEA2 ciphertext to STDOUT or <out>
  php decrypt.php -- <file>              End option parsing (allows filenames starting with '-')
  php decrypt.php -h | --help            Show this help message

Options:
  -e, --encrypt      Encrypt instead of decrypt
  -o, --out <path>   Write output to <path> instead of STDOUT (atomic, 0600)
  -h, --help         Display this help message

TEXT;
    fwrite(STDOUT, $usage);
}

function mea_read_password(string $prompt, bool $requireTty): string
{
    $tty = @fopen('/dev/tty', 'r');
    $usingTty = is_resource($tty);

    if ($requireTty && !$usingTty) {
        throw new RuntimeException('Cannot read password when input is STDIN without an attached /dev/tty.');
    }

    $stream = $usingTty ? $tty : STDIN;
    $isInteractive = $usingTty || (function_exists('stream_isatty') && @stream_isatty($stream));
    $oldState = null;
    $prevSigInt = null;
    $prevSigTerm = null;
    $hasPcntl = extension_loaded('pcntl') && function_exists('pcntl_signal');

    if ($isInteractive) {
        $ttyDev = $usingTty ? ' < /dev/tty' : '';
        $saved = shell_exec('stty -g' . $ttyDev . ' 2>/dev/null');
        if (!is_string($saved) || trim($saved) === '') {
            if ($usingTty && is_resource($tty)) {
                fclose($tty);
            }
            throw new RuntimeException('Refusing to read password with terminal echo enabled.');
        }

        $oldState = trim($saved);
        $exitCode = 0;
        $out = [];
        exec('stty icanon -echo' . $ttyDev . ' 2>/dev/null', $out, $exitCode);
        if ($exitCode !== 0) {
            shell_exec('stty ' . escapeshellarg($oldState) . $ttyDev . ' 2>/dev/null');
            if ($usingTty && is_resource($tty)) {
                fclose($tty);
            }
            throw new RuntimeException('Refusing to read password with terminal echo enabled.');
        }

        if ($hasPcntl) {
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
            }
            $prevSigInt = function_exists('pcntl_signal_get_handler') ? pcntl_signal_get_handler(SIGINT) : SIG_DFL;
            $prevSigTerm = function_exists('pcntl_signal_get_handler') ? pcntl_signal_get_handler(SIGTERM) : SIG_DFL;
            $restoreHandler = static function (int $signo) use ($oldState, $ttyDev): void {
                shell_exec('stty ' . escapeshellarg($oldState) . $ttyDev . ' 2>/dev/null');
                fwrite(STDERR, PHP_EOL);
                exit(128 + $signo);
            };
            pcntl_signal(SIGINT, $restoreHandler, false);
            pcntl_signal(SIGTERM, $restoreHandler, false);
        }
    }

    try {
        fwrite(STDERR, $prompt);
        if (!mea_wait_for_readable($stream)) {
            fwrite(STDERR, PHP_EOL);
            throw new RuntimeException('Failed to read password from input.');
        }
        $line = fgets($stream);
        fwrite(STDERR, PHP_EOL);
        if ($line === false) {
            throw new RuntimeException('Failed to read password from input.');
        }
        return rtrim($line, "\r\n");
    } finally {
        if ($oldState !== null) {
            $ttyDev = $usingTty ? ' < /dev/tty' : '';
            shell_exec('stty ' . escapeshellarg($oldState) . $ttyDev . ' 2>/dev/null');
        }
        if ($hasPcntl && $isInteractive) {
            pcntl_signal(SIGINT, $prevSigInt ?? SIG_DFL, false);
            pcntl_signal(SIGTERM, $prevSigTerm ?? SIG_DFL, false);
        }
        if ($usingTty && is_resource($tty)) {
            fclose($tty);
        }
    }
}

function mea_wait_for_readable($stream): bool
{
    while (true) {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
        if (!is_resource($stream) || feof($stream)) {
            return false;
        }
        $read = [$stream];
        $write = null;
        $except = null;
        $selected = @stream_select($read, $write, $except, 1, 0);
        if ($selected === false) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            if (!is_resource($stream) || feof($stream)) {
                return false;
            }
            continue;
        }
        if ($selected > 0) {
            return true;
        }
    }
}

function mea_write_all($stream, string $data): void
{
    $total = strlen($data);
    $offset = 0;

    while ($offset < $total) {
        $chunk = $offset === 0 ? $data : substr($data, $offset);
        $written = @fwrite($stream, $chunk);
        if ($written === false || $written === 0) {
            throw new RuntimeException('Failed to write complete output.');
        }
        $offset += $written;
    }
}

function mea_write_file_atomic(string $outputPath, string $data, int $mode = 0600): void
{
    if (is_link($outputPath)) {
        throw new RuntimeException("Refusing to overwrite symlink: {$outputPath}");
    }

    $dir = dirname($outputPath);
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException("Output directory does not exist or is not writable: {$dir}");
    }

    $tmpPath = $dir . '/.mea_tmp_' . bin2hex(random_bytes(8));
    $oldUmask = umask(0077);
    $handle = null;

    try {
        $handle = @fopen($tmpPath, 'xb');
        if (!is_resource($handle)) {
            throw new RuntimeException("Failed to create temporary output file in: {$dir}");
        }

        mea_write_all($handle, $data);
        fflush($handle);
        if (function_exists('fsync')) {
            @fsync($handle);
        }
        fclose($handle);
        $handle = null;

        if (!chmod($tmpPath, $mode)) {
            throw new RuntimeException("Failed to set permissions on output file: {$outputPath}");
        }

        if (!rename($tmpPath, $outputPath)) {
            throw new RuntimeException("Failed to move output file into place: {$outputPath}");
        }
    } catch (Throwable $e) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        if (is_file($tmpPath) && !is_link($tmpPath)) {
            @unlink($tmpPath);
        }
        throw $e;
    } finally {
        umask($oldUmask);
    }
}

$args = array_slice($argv, 1);
$encryptMode = false;
$outputPath = null;
$inputPath = null;
$endOfOptions = false;

for ($i = 0; $i < count($args); $i++) {
    $arg = $args[$i];

    if (!$endOfOptions && $arg === '--') {
        $endOfOptions = true;
        continue;
    }

    if (!$endOfOptions && $arg !== '-' && str_starts_with($arg, '-')) {
        if ($arg === '-h' || $arg === '--help') {
            mea_usage();
            exit(0);
        } elseif ($arg === '-e' || $arg === '--encrypt') {
            $encryptMode = true;
        } elseif ($arg === '-o' || $arg === '--out') {
            if (!isset($args[$i + 1]) || $args[$i + 1] === '') {
                fwrite(STDERR, "Error: Missing output path for {$arg}\n");
                exit(1);
            }
            $outputPath = $args[++$i];
        } elseif (str_starts_with($arg, '--out=')) {
            $outputPath = substr($arg, 6);
            if ($outputPath === '') {
                fwrite(STDERR, "Error: Empty output path for --out=\n");
                exit(1);
            }
        } else {
            fwrite(STDERR, "Error: Unknown option: {$arg}\n");
            exit(1);
        }
        continue;
    }

    if ($inputPath === null) {
        $inputPath = $arg;
    } else {
        fwrite(STDERR, "Error: Unexpected argument: {$arg}\n");
        exit(1);
    }
}

if ($inputPath === null) {
    fwrite(STDERR, "Error: Missing input file. Use -h for usage.\n");
    exit(1);
}

$password = null;
$passwordConfirm = null;
$exitCode = 1;

try {
    if ($inputPath === '-') {
        $inputData = @stream_get_contents(STDIN);
        if ($inputData === false) {
            throw new RuntimeException('Failed to read from STDIN.');
        }
        $requireTty = true;
    } else {
        if (!is_file($inputPath) || !is_readable($inputPath)) {
            throw new RuntimeException("Input file not found or not readable: {$inputPath}");
        }
        $inputData = @file_get_contents($inputPath);
        if ($inputData === false) {
            throw new RuntimeException("Failed to read file: {$inputPath}");
        }
        $requireTty = false;
    }

    if ($encryptMode) {
        $password = mea_read_password('Password: ', $requireTty);
        if ($password === '') {
            throw new RuntimeException('Password cannot be empty.');
        }
        $passwordConfirm = mea_read_password('Confirm password: ', $requireTty);
        if (!hash_equals($password, $passwordConfirm)) {
            throw new RuntimeException('Passwords do not match.');
        }
        $outputData = Crypto::encrypt($inputData, $password);
    } else {
        $password = mea_read_password('Password: ', $requireTty);
        if ($password === '') {
            throw new RuntimeException('Password cannot be empty.');
        }
        $outputData = Crypto::decrypt($inputData, $password);
    }

    if ($outputPath !== null) {
        mea_write_file_atomic($outputPath, $outputData, 0600);
        $action = $encryptMode ? 'Encrypted' : 'Decrypted';
        fwrite(STDERR, "{$action} output written to {$outputPath} (0600)\n");
    } else {
        mea_write_all(STDOUT, $outputData);
    }

    $exitCode = 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    if (is_string($password) && $password !== '' && function_exists('sodium_memzero')) {
        sodium_memzero($password);
    }
    if (is_string($passwordConfirm) && $passwordConfirm !== '' && function_exists('sodium_memzero')) {
        sodium_memzero($passwordConfirm);
    }
}

exit($exitCode);
