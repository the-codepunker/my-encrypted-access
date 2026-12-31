<?php

declare(strict_types=1);

use Codepunker\Cli\CliHacker;
use Codepunker\Cli\Editor;
use Codepunker\Cli\Runner;
use Codepunker\Cli\ThinFrameMenu;
use Codepunker\GoogleDrive\GoogleDriveAuthenticator;
use Codepunker\GoogleDrive\GoogleDriveInteractor;
use Codepunker\Vault\VaultManager;
use Google\Service\Drive;
use PhpSchool\CliMenu\Builder\CliMenuBuilder;
use PhpSchool\CliMenu\CliMenu;
use PhpSchool\CliMenu\Util\StringUtil;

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

$runAction = static function (CliMenu $menu, callable $action, bool $rebuild) use ($runner): void {
    $wasUnlocked = $runner->isUnlocked();

    CliHacker::withCookedTerminal(static function () use ($action): void {
        try {
            $action();
        } catch (Throwable $e) {
            echo PHP_EOL . CliHacker::style('Error: ' . $e->getMessage(), 'red+bold') . PHP_EOL;
        }
        CliHacker::pause();
    });

    if ($rebuild || $wasUnlocked !== $runner->isUnlocked()) {
        $menu->close();
    } else {
        $menu->redraw(true);
    }
};

$bannerLines = [
    "\033[1;36m>\033[5m_\033[25m\033[0m  \033[1mCODEPUNKER\033[0m",
    "\033[2mMy Encrypted Access\033[0m",
];

$formatFileLabel = static function (string $path, bool $isActive, string $status, ?string $modified, int $nameWidth): string {
    $marker = $isActive ? '* ' : '  ';
    $displayPath = $path;
    if (mb_strwidth($displayPath) > $nameWidth) {
        $displayPath = mb_strimwidth($displayPath, 0, $nameWidth - 3) . '...';
    }
    $paddedPath = $displayPath . str_repeat(' ', max(0, $nameWidth - mb_strwidth($displayPath)));
    $badge = Runner::statusBadge($status, true);
    $badgeWidth = mb_strwidth(StringUtil::stripAnsiEscapeSequence($badge));
    $paddedBadge = $badge . str_repeat(' ', max(0, 12 - $badgeWidth));
    $date = $modified ?? '—';

    return "{$marker}{$paddedPath}  {$paddedBadge}  {$date}";
};

$screen = 'main';

while ($screen !== null) {
    $menuWidth = min(max($termWidth() - 6, 48), 148);

    $builder = (new CliMenuBuilder(CliHacker::terminal()))
        ->setMarginAuto()
        ->setWidth($menuWidth)
        ->setPadding(1, 3)
        ->setBorder(0)
        ->setBackgroundColour('default')
        ->setForegroundColour('default')
        ->setTitleSeparator('─')
        ->disableDefaultItems()
        ->addMenuItem(ThinFrameMenu::centeredBannerItem($bannerLines))
        ->addLineBreak('─');

    if ($screen === 'main') {
        $builder->enableAutoShortcuts();

        foreach ($runner->getSummaryLines() as $summaryLine) {
            $builder->addMenuItem(ThinFrameMenu::styledStaticItem($summaryLine));
        }

        $builder
            ->addLineBreak('─')
            ->addItem('[F] Select Active File...', static function (CliMenu $menu) use (&$screen): void {
                $screen = 'select_file';
                $menu->close();
            })
            ->addItem('[S] Decrypt & Search Active File', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->decryptAndSearch(), false);
            })
            ->addItem('[V] Open & Edit Active File in Vim', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->openInEditor(), true);
            })
            ->addItem('[T] TOTP Authenticator', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->totp(), false);
            });

        if ($runner->isUnlocked()) {
            $builder->addItem('[X] Lock Vault (Clear Password)', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->lockVault(), true);
            });
        }

        $builder
            ->addLineBreak('─')
            ->addItem('Sync & Backup...', static function (CliMenu $menu) use (&$screen): void {
                $screen = 'sync';
                $menu->close();
            })
            ->addLineBreak('─')
            ->addItem('[Q] Exit', static function (CliMenu $menu) use (&$screen): void {
                $screen = null;
                $menu->close();
            });
    } elseif ($screen === 'sync') {
        $builder->addStaticItem('Sync & Backup');

        foreach ($runner->getSummaryLines() as $summaryLine) {
            $builder->addMenuItem(ThinFrameMenu::styledStaticItem($summaryLine));
        }

        $builder
            ->addLineBreak('─')
            ->addItem('Encrypt & Push Active File to Drive', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->encryptAndPush(), true);
            })
            ->addItem('Decrypt & Download Active File to vault/', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->decryptAndDownload(), true);
            })
            ->addItem('Append Entry to Active File', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->appendToActiveFile(), true);
            })
            ->addLineBreak('─')
            ->addItem('Encrypt & Push ALL Local vault/ Files to Drive', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->encryptAndPushAll(), true);
            })
            ->addItem('Decrypt & Download ALL Drive Files to vault/', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static fn () => $runner->decryptAndDownloadAll(), true);
            })
            ->addItem('Refresh Drive File List', static function (CliMenu $menu) use ($runAction, $runner): void {
                $runAction($menu, static function () use ($runner): void {
                    $runner->refreshRemoteFiles();
                    echo CliHacker::style('Drive file list refreshed.', 'green+bold') . PHP_EOL;
                }, true);
            })
            ->addLineBreak('─')
            ->addItem('Back to Main Menu', static function (CliMenu $menu) use (&$screen): void {
                $screen = 'main';
                $menu->close();
            });
    } elseif ($screen === 'select_file') {
        $details = $runner->getAllFileDetails();
        $activeFile = $runner->getActiveFile();

        $builder
            ->addStaticItem('Select Active Vault File')
            ->addLineBreak('─');

        if (empty($details)) {
            $builder->addStaticItem('(No files found locally in vault/ or on Google Drive)');
        } else {
            $maxNameLen = 12;
            foreach (array_keys($details) as $path) {
                $maxNameLen = max($maxNameLen, mb_strwidth($path));
            }
            $maxNameCap = max(24, min(96, $menuWidth - 46));
            $nameWidth = min($maxNameLen, $maxNameCap);

            foreach ($details as $path => $info) {
                $label = $formatFileLabel($path, $path === $activeFile, $info['status'], $info['modified'], $nameWidth);
                $builder->addItem($label, static function (CliMenu $menu) use ($runner, $path, &$screen): void {
                    $runner->setActiveFile($path);
                    $screen = 'main';
                    $menu->close();
                });
            }
        }

        $builder
            ->addLineBreak('─')
            ->addItem('Back to Main Menu', static function (CliMenu $menu) use (&$screen): void {
                $screen = 'main';
                $menu->close();
            });
    } else {
        $screen = null;
        continue;
    }

    $menu = ThinFrameMenu::fromMenu($builder->build(), "\033[36m");
    try {
        $menu->open();
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'Terminal input closed (EOF).') {
            break;
        }
        throw $e;
    }
}
