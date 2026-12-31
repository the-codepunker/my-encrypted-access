<?php

declare(strict_types=1);

namespace Codepunker\GoogleDrive;

use Codepunker\Cli\CliHacker;
use Google\Client;

/**
 * Handles CLI OAuth authentication with Google Drive,
 * storing tokens safely with 0600 permissions and persisting refreshes.
 */
class GoogleDriveAuthenticator
{
    public const APPLICATION_NAME = 'My Access Management';
    public const CREDENTIALS_PATH = __DIR__ . '/credentials.json';
    public const CLIENT_SECRET_PATH = __DIR__ . '/secret.json';
    public const SCOPES = 'https://www.googleapis.com/auth/drive.file';

    private Client $gclient;

    public function __construct()
    {
        if (!is_file(self::CLIENT_SECRET_PATH) || !is_readable(self::CLIENT_SECRET_PATH)) {
            fwrite(
                STDERR,
                "It looks like the API access file is missing.\n"
                . "Create a project on Google Cloud (" . CliHacker::style('https://console.cloud.google.com/apis', 'red+bold') . ").\n"
                . "Enable the Google Drive API and create an OAuth 2.0 Client ID of type "
                . CliHacker::style('Desktop app', 'red+bold') . ".\n"
                . "Download the JSON file and save it as "
                . CliHacker::style('secret.json', 'yellow+bold') . " in the root folder of the repo.\n"
            );
            exit(1);
        }

        try {
            $this->gclient = new Client([
                'token_callback' => function ($cacheKey, $newAccessToken): void {
                    $existing = $this->gclient->getAccessToken();
                    $merged = is_array($existing) ? $existing : [];
                    $merged['access_token'] = $newAccessToken;
                    $merged['expires_in'] = 3600;
                    $merged['created'] = time();

                    $this->gclient->setAccessToken($merged);
                    $this->saveCredentials($merged);
                },
            ]);
            $this->gclient->setApplicationName(self::APPLICATION_NAME);
            $this->gclient->addScope(self::SCOPES);
            $this->gclient->setAuthConfig(self::CLIENT_SECRET_PATH);
            $this->gclient->setAccessType('offline');
            $this->gclient->setPrompt('consent');
            $this->setClient();
        } catch (\Throwable $e) {
            fwrite(STDERR, CliHacker::style('Google Drive authentication error: ' . $e->getMessage(), 'red+bold') . PHP_EOL);
            exit(1);
        }
    }

    private function setClient(): void
    {
        if (!is_file(self::CREDENTIALS_PATH)) {
            $this->authorizeInteractively();
            return;
        }

        if (is_link(self::CREDENTIALS_PATH)) {
            throw new \RuntimeException('Refusing to read credentials.json because it is a symlink.');
        }

        @chmod(self::CREDENTIALS_PATH, 0600);
        $raw = @file_get_contents(self::CREDENTIALS_PATH);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($decoded) || empty($decoded['access_token']) || !empty($decoded['error'])) {
            fwrite(STDERR, CliHacker::style('Stored credentials.json is invalid. Re-authorizing...', 'yellow') . PHP_EOL);
            @unlink(self::CREDENTIALS_PATH);
            $this->authorizeInteractively();
            return;
        }

        $this->gclient->setAccessToken($decoded);

        if ($this->gclient->isAccessTokenExpired()) {
            $refreshToken = $this->gclient->getRefreshToken();
            if (!is_string($refreshToken) || $refreshToken === '') {
                fwrite(STDERR, CliHacker::style('No refresh token available. Re-authorizing...', 'yellow') . PHP_EOL);
                @unlink(self::CREDENTIALS_PATH);
                $this->authorizeInteractively();
                return;
            }

            try {
                $outcome = $this->gclient->fetchAccessTokenWithRefreshToken($refreshToken);
            } catch (\Throwable $e) {
                fwrite(
                    STDERR,
                    CliHacker::style(
                        'Warning: Unable to refresh OAuth token right now (' . $e->getMessage() . '). Keeping credentials.json for offline mode.',
                        'yellow'
                    ) . PHP_EOL
                );
                return;
            }

            if (!empty($outcome['error'])) {
                $errorCode = (string) $outcome['error'];
                $detail = is_string($outcome['error_description'] ?? null)
                    ? $outcome['error_description']
                    : $errorCode;

                if ($errorCode === 'invalid_grant') {
                    @unlink(self::CREDENTIALS_PATH);
                    throw new \RuntimeException("Unable to refresh token ({$detail}). Re-run the app to re-authorize.");
                }

                fwrite(
                    STDERR,
                    CliHacker::style(
                        "Warning: Temporary token refresh error ({$detail}). Keeping credentials.json for offline mode.",
                        'yellow'
                    ) . PHP_EOL
                );
                return;
            }

            $updated = $this->gclient->getAccessToken();
            if (!is_array($updated)) {
                throw new \RuntimeException('Token refresh returned an invalid token payload.');
            }
            if (empty($updated['refresh_token'])) {
                $updated['refresh_token'] = $refreshToken;
                $this->gclient->setAccessToken($updated);
            }

            $this->saveCredentials($updated);
        }
    }

    private function authorizeInteractively(): void
    {
        $authUrl = $this->gclient->createAuthUrl();
        printf("Open the following link in your browser:\n%s\n", $authUrl);
        print 'Enter verification code: ';
        $line = fgets(STDIN);
        $authCode = $line === false ? '' : trim($line);

        if ($authCode === '') {
            throw new \RuntimeException('Verification code cannot be empty.');
        }

        $tkn = $this->gclient->fetchAccessTokenWithAuthCode($authCode);
        if (!is_array($tkn) || !empty($tkn['error']) || empty($tkn['access_token'])) {
            $detail = is_array($tkn) && isset($tkn['error_description'])
                ? (string) $tkn['error_description']
                : (is_array($tkn) && isset($tkn['error']) ? (string) $tkn['error'] : 'unknown error');
            throw new \RuntimeException("Authorization failed: {$detail}");
        }

        $this->saveCredentials($tkn);
        printf("Credentials saved to %s (0600)\n", self::CREDENTIALS_PATH);
    }

    /**
     * Atomically writes credentials.json with 0600 permissions.
     *
     * @param array<string, mixed> $token
     */
    private function saveCredentials(array $token): void
    {
        if (empty($token['access_token']) || !empty($token['error'])) {
            throw new \RuntimeException('Refusing to save invalid OAuth token.');
        }

        if (is_link(self::CREDENTIALS_PATH)) {
            throw new \RuntimeException('Refusing to overwrite symlink credentials.json.');
        }

        $json = json_encode($token);
        if ($json === false) {
            throw new \RuntimeException('Failed to encode OAuth credentials.');
        }

        $tmpPath = dirname(self::CREDENTIALS_PATH) . '/.credentials_tmp_' . bin2hex(random_bytes(8));
        $oldUmask = umask(0077);
        $handle = null;

        try {
            $handle = @fopen($tmpPath, 'xb');
            if (!is_resource($handle)) {
                throw new \RuntimeException('Failed to create temporary credentials file.');
            }

            $written = fwrite($handle, $json);
            if ($written === false || $written !== strlen($json)) {
                throw new \RuntimeException('Failed to write OAuth credentials.');
            }
            fflush($handle);
            if (function_exists('fsync')) {
                @fsync($handle);
            }
            fclose($handle);
            $handle = null;

            chmod($tmpPath, 0600);
            if (!rename($tmpPath, self::CREDENTIALS_PATH)) {
                throw new \RuntimeException('Failed to save credentials.json.');
            }
        } catch (\Throwable $e) {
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

    public function getClient(): Client
    {
        return $this->gclient;
    }
}
