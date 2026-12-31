<?php

declare(strict_types=1);

namespace Codepunker\Cli;

/**
 * PHP CLI enhancements:
 * - ANSI styles
 * - Silent password prompting and cooked-mode prompts via /dev/tty
 * - Blocking Terminal wrapper for php-school/cli-menu
 */
class CliHacker
{
    /**
     * Receives a string and human-readable '+'-separated styles
     * and returns ANSI-styled text.
     */
    public static function style(string $str, string $style): string
    {
        $ansiCodes = [
            'off'       => 0,
            'bold'      => 1,
            'dim'       => 2,
            'black'     => 30,
            'red'       => 31,
            'green'     => 32,
            'yellow'    => 33,
            'cyan'      => 36,
            'bg_yellow' => 43,
        ];

        $ansiStr = '';
        foreach (explode('+', $style) as $attr) {
            if (isset($ansiCodes[$attr])) {
                $ansiStr .= "\033[" . $ansiCodes[$attr] . 'm';
            }
        }

        return $ansiStr . $str . "\033[0m";
    }

    /**
     * Reads a password silently from /dev/tty (or STDIN fallback).
     * Refuses to echo passwords on an interactive TTY if stty fails.
     */
    public static function pass(bool $again = false, ?string $prompt = null): string
    {
        $label = $prompt ?? ($again ? 'Confirm your password: ' : 'Type your password: ');
        $tty = @fopen('/dev/tty', 'r');
        $usingTty = is_resource($tty);
        $stream = $usingTty ? $tty : STDIN;
        $isInteractive = $usingTty || (function_exists('stream_isatty') && @stream_isatty($stream));
        $oldStyle = null;
        $ttyDev = $usingTty ? ' < /dev/tty' : '';

        if ($isInteractive) {
            $saved = shell_exec('stty -g' . $ttyDev . ' 2>/dev/null');
            if (!is_string($saved) || trim($saved) === '') {
                if ($usingTty && is_resource($tty)) {
                    fclose($tty);
                }
                throw new \RuntimeException('Refusing to read password with terminal echo enabled.');
            }

            $oldStyle = trim($saved);
            $exitCode = 0;
            $out = [];
            exec('stty icanon -echo' . $ttyDev . ' 2>/dev/null', $out, $exitCode);
            if ($exitCode !== 0) {
                shell_exec('stty ' . escapeshellarg($oldStyle) . $ttyDev . ' 2>/dev/null');
                if ($usingTty && is_resource($tty)) {
                    fclose($tty);
                }
                throw new \RuntimeException('Refusing to read password with terminal echo enabled.');
            }
        }

        try {
            echo $label;
            stream_set_blocking($stream, true);
            if (!self::waitForReadable($stream)) {
                echo PHP_EOL;
                return '';
            }
            $key = fgets($stream);
            echo PHP_EOL;

            return $key === false ? '' : rtrim($key, "\r\n");
        } finally {
            if ($oldStyle !== null) {
                shell_exec('stty ' . escapeshellarg($oldStyle) . $ttyDev . ' 2>/dev/null');
            }
            if ($usingTty && is_resource($tty)) {
                fclose($tty);
            }
        }
    }

    /**
     * Prompts for a single line of text via /dev/tty (or STDIN fallback).
     */
    public static function prompt(string $label, string $default = ''): string
    {
        $suffix = $default !== '' ? " [{$default}]: " : ': ';
        echo $label . $suffix;

        $line = self::readLine();
        if ($line === null) {
            echo PHP_EOL;
            return '';
        }

        $trimmed = trim($line);
        return $trimmed === '' ? $default : $trimmed;
    }

    /**
     * Prompts for a yes/no confirmation until a valid answer is provided.
     * Treats EOF (Ctrl+D) as false so [Y/n] prompts are never silently accepted.
     */
    public static function confirm(string $label, bool $defaultYes = false): bool
    {
        $hint = $defaultYes ? '[Y/n]' : '[y/N]';

        while (true) {
            echo "{$label} {$hint}: ";
            $line = self::readLine();
            if ($line === null) {
                echo PHP_EOL;
                return false;
            }

            $answer = strtolower(trim($line));
            if ($answer === '') {
                return $defaultYes;
            }
            if ($answer === 'y' || $answer === 'yes') {
                return true;
            }
            if ($answer === 'n' || $answer === 'no') {
                return false;
            }
            echo self::style('Please answer yes or no.', 'red') . PHP_EOL;
        }
    }

    /**
     * Waits for the user to press Enter before returning to the menu.
     */
    public static function pause(string $message = 'Press Enter to return to menu...'): void
    {
        echo PHP_EOL . self::style($message, 'dim');
        self::readLine();
    }

    /**
     * Temporarily switches the terminal to normal cooked mode (echo + cursor visible)
     * on a clean screen so interactive CLI actions run without clashing with CliMenu.
     */
    public static function withCookedTerminal(callable $fn): mixed
    {
        $oldStyle = null;
        $saved = shell_exec('stty -g < /dev/tty 2>/dev/null');
        if (is_string($saved) && trim($saved) !== '') {
            $oldStyle = trim($saved);
            shell_exec('stty icanon echo < /dev/tty 2>/dev/null');
        }

        echo "\033[?25h\033[2J\033[H";

        try {
            return $fn();
        } finally {
            if ($oldStyle !== null) {
                shell_exec('stty ' . escapeshellarg($oldStyle) . ' < /dev/tty 2>/dev/null');
            }
            echo "\033[?25l";
        }
    }

    /**
     * Creates a Terminal instance whose input stream stays in blocking mode.
     * php-school/terminal 0.3.0 sets STDIN to non-blocking after every read,
     * which also makes STDOUT non-blocking on shared TTY file descriptors and
     * causes partial writes / corrupted ANSI output when redrawing the menu.
     */
    public static function terminal(): \PhpSchool\Terminal\Terminal
    {
        $input = new class implements \PhpSchool\Terminal\IO\InputStream {
            public function read(int $numBytes, callable $callback): void
            {
                if ($numBytes < 1) {
                    throw new \InvalidArgumentException('Number of bytes to read must be greater than 0');
                }

                stream_set_blocking(\STDIN, true);
                if (feof(\STDIN) || !CliHacker::waitForReadable(\STDIN)) {
                    throw new \RuntimeException('Terminal input closed (EOF).');
                }

                $data = fread(\STDIN, $numBytes);
                if ($data === false || ($data === '' && feof(\STDIN))) {
                    throw new \RuntimeException('Terminal input closed (EOF).');
                }

                $callback($data);
            }

            public function isInteractive(): bool
            {
                return stream_isatty(\STDIN);
            }
        };

        return new \PhpSchool\Terminal\UnixTerminal(
            $input,
            new \PhpSchool\Terminal\IO\ResourceOutputStream()
        );
    }

    private static function readLine(): ?string
    {
        $tty = @fopen('/dev/tty', 'r');
        $usingTty = is_resource($tty);
        $stream = $usingTty ? $tty : STDIN;

        try {
            stream_set_blocking($stream, true);
            if (!self::waitForReadable($stream)) {
                return null;
            }
            $line = fgets($stream);
            return $line === false ? null : $line;
        } finally {
            if ($usingTty && is_resource($tty)) {
                fclose($tty);
            }
        }
    }

    /**
     * Waits until a stream is readable using stream_select() so EINTR lets
     * pending SIGINT/SIGTERM handlers fire immediately instead of hanging in fgets/fread.
     *
     * @param resource $stream
     */
    public static function waitForReadable($stream): bool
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
}
