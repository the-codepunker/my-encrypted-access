<?php

declare(strict_types=1);

use Codepunker\Cli\CliHacker;
use Codepunker\Cli\Editor;
use Codepunker\Cli\Runner;
use Codepunker\GoogleDrive\GoogleDriveAuthenticator;
use Codepunker\GoogleDrive\GoogleDriveInteractor;
use Codepunker\Vault\VaultManager;
use Google\Service\Drive;
use PhpSchool\CliMenu\Builder\CliMenuBuilder;
use PhpSchool\CliMenu\CliMenu;
use PhpSchool\CliMenu\MenuItem\AsciiArtItem;

(php_sapi_name() === 'cli' && stripos(PHP_OS, 'winnt') === false) or die("cli on *nix only\n");

require_once __DIR__ . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Codepunker\\')) {
        return;
    }
    $parts = explode('\\', $class);
    $file = __DIR__ . '/' . array_pop($parts) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

define('__DEFAULT_FILE__', 'my_encrypted_access.txt');
define('__VAULT_DIR__', __DIR__ . '/vault');
define('__DESCRIPTION__', 'Created With My Encrypted Access');

// Number of lines to show above and below each matching line (0 to disable)
define('__LINES_BUFFER__', 2);

function exceptions_error_handler(int $severity, string $message, string $filename, int $lineno): bool
{
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if ($severity & (E_DEPRECATED | E_USER_DEPRECATED)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $filename, $lineno);
}

set_error_handler('exceptions_error_handler');

$initialStty = null;
$savedStty = shell_exec('stty -g < /dev/tty 2>/dev/null');
if (is_string($savedStty) && trim($savedStty) !== '') {
    $initialStty = trim($savedStty);
}

$googleDriveAuth = new GoogleDriveAuthenticator();
$client = $googleDriveAuth->getClient();
$driveService = new Drive($client);
$driveInteractor = new GoogleDriveInteractor($driveService);
$vaultManager = new VaultManager(__VAULT_DIR__);
$editor = new Editor();
$runner = new Runner($driveInteractor, $vaultManager, $editor);

$cleanup = static function () use ($initialStty, $runner): void {
    $runner->clearPassword();
    Editor::cleanupAll();
    if ($initialStty !== null) {
        shell_exec('stty ' . escapeshellarg($initialStty) . ' < /dev/tty 2>/dev/null');
    }
    echo "\033[?25h";
};

register_shutdown_function($cleanup);

if (extension_loaded('pcntl') && function_exists('pcntl_signal')) {
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
    }
    $signalHandler = static function (int $signo) use ($cleanup): void {
        $cleanup();
        echo PHP_EOL;
        exit(128 + $signo);
    };
    pcntl_signal(SIGINT, $signalHandler, false);
    pcntl_signal(SIGTERM, $signalHandler, false);
}

try {
    $runner->refreshRemoteFiles();
} catch (Throwable $e) {
    $runner->initLocalFallback();
    fwrite(
        STDERR,
        CliHacker::style('Warning: Unable to list Google Drive files: ' . $e->getMessage(), 'yellow+bold') . PHP_EOL
        . CliHacker::style('Running in offline mode. Pushing files now could create duplicates on Drive.', 'yellow') . PHP_EOL
    );
    CliHacker::pause('Press Enter to continue in offline mode...');
}

$termWidth = static function (): int {
    $cols = (int) trim((string) shell_exec('tput cols 2>/dev/null'));
    return $cols > 20 ? $cols : 100;
};

$runAction = static function (CliMenu $menu, callable $action, bool $rebuild): void {
    CliHacker::withCookedTerminal(static function () use ($action): void {
        try {
            $action();
        } catch (Throwable $e) {
            echo PHP_EOL . CliHacker::style('Error: ' . $e->getMessage(), 'red+bold') . PHP_EOL;
        }
        CliHacker::pause();
    });

    if ($rebuild) {
        $menu->close();
    } else {
        $menu->redraw(true);
    }
};

$screen = 'main';

while ($screen !== null) {
    $builder = (new CliMenuBuilder(CliHacker::terminal()))
        ->setWidth($termWidth())
        ->setBackgroundColour('default')
        ->setForegroundColour('default')
        ->setPadding(1)
        ->setMargin(5)
        ->setTitleSeparator('- ')
        ->disableDefaultItems()
        ->addAsciiArt(file_get_contents(__DIR__ . '/asciilogo.txt') ?: '', AsciiArtItem::POSITION_CENTER)
        ->addLineBreak('-');

    if ($screen === 'main') {
        $builder
            ->addStaticItem($runner->getSummaryLine())
            ->addLineBreak('-')
            ->addItem('Select Active File...', static function (CliMenu $menu) use (&$screen): void {
                $screen = 'select_file';
                $menu->close();
            })
            ->addItem('Decrypt & Search Active File', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->decryptAndSearch(), false);
            })
            ->addItem('Open & Edit Active File in Vim', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->openInEditor(), true);
            })
            ->addItem('Decrypt & Download Active File to vault/', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->decryptAndDownload(), true);
            })
            ->addItem('Append Entry to Active File', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->appendToActiveFile(), false);
            })
            ->addLineBreak('-')
            ->addItem('Encrypt & Push Active File to Drive', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->encryptAndPush(), true);
            })
            ->addItem('Encrypt & Push ALL Local vault/ Files to Drive', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->encryptAndPushAll(), true);
            })
            ->addItem('Decrypt & Download ALL Drive Files to vault/', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->decryptAndDownloadAll(), true);
            })
            ->addLineBreak('-')
            ->addItem('TOTP Authenticator', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->totp(), false);
            })
            ->addItem('Refresh Drive File List', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static function () use ($runner): void {
                    $runner->refreshRemoteFiles();
                    echo CliHacker::style('Drive file list refreshed.', 'green+bold') . PHP_EOL;
                }, true);
            })
            ->addLineBreak('-')
            ->addItem('Exit', static function (CliMenu $menu) use (&$screen): void {
                $screen = null;
                $menu->close();
            });
    } elseif ($screen === 'select_file') {
        $allFiles = $runner->getAllFiles();
        $activeFile = $runner->getActiveFile();

        $builder
            ->addStaticItem('Select Active Vault File')
            ->addLineBreak('-');

        if (empty($allFiles)) {
            $builder->addStaticItem('(No files found locally in vault/ or on Google Drive)');
        } else {
            foreach ($allFiles as $path => $status) {
                $prefix = ($path === $activeFile) ? '* ' : '  ';
                $label = "{$prefix}{$path}  [{$status}]";
                $builder->addItem($label, static function (CliMenu $menu) use ($runner, $path, &$screen): void {
                    $runner->setActiveFile($path);
                    $screen = 'main';
                    $menu->close();
                });
            }
        }

        $builder
            ->addLineBreak('-')
            ->addItem('Back to Main Menu', static function (CliMenu $menu) use (&$screen): void {
                $screen = 'main';
                $menu->close();
            });
    } else {
        $screen = null;
        continue;
    }

    $menu = $builder->build();
    try {
        $menu->open();
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'Terminal input closed (EOF).') {
            break;
        }
        throw $e;
    }
}
