<?php

declare(strict_types=1);

namespace Codepunker\GoogleDrive;

use Google\Http\MediaFileUpload;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Psr\Http\Message\RequestInterface;

/**
 * Interacts with Google Drive to list, create, update, and download
 * encrypted vault files (including subdirectories mirrored as Drive folders).
 */
class GoogleDriveInteractor
{
    private const FILE_FIELDS = 'id, name, mimeType, modifiedTime, size, parents, appProperties';
    private const FOLDER_MIME = 'application/vnd.google-apps.folder';
    private const GOOGLE_APPS_PREFIX = 'application/vnd.google-apps.';
    private const APP_PROP_KEY = 'vaultPath';
    private const APP_PROP_MAX_BYTES = 124; // Google Drive limit: strlen(key) + strlen(value) <= 124 UTF-8 bytes
    private const RESUMABLE_THRESHOLD = 2097152; // 2 MiB (safely below Drive's 5 MB multipart cap after base64)
    private const RESUMABLE_CHUNK_SIZE = 1048576; // 1 MiB (multiple of 256 KiB)

    private Drive $service;
    private string $description;

    /** @var array<string, string> Map of normalized folder path => Drive folder ID */
    private array $folderCache = [];

    public function __construct(Drive $service, ?string $description = null)
    {
        $this->service = $service;
        $this->description = $description ?? (defined('__DESCRIPTION__') ? (string) __DESCRIPTION__ : 'Created With My Encrypted Access');
    }

    public function clearFolderCache(): void
    {
        $this->folderCache = [];
    }

    /**
     * Lists all downloadable, non-trashed files visible to this app (drive.file scope).
     * Reconstructs nested paths from Drive folders when appProperties.vaultPath is absent.
     *
     * @return array<string, DriveFile> Map of vault-relative path => DriveFile
     */
    public function listManagedFiles(): array
    {
        /** @var array<string, array{name: string, parent: ?string}> $foldersById */
        $foldersById = [];
        /** @var list<DriveFile> $files */
        $files = [];
        $pageToken = null;

        do {
            $params = [
                'q' => 'trashed = false',
                'spaces' => 'drive',
                'orderBy' => 'modifiedTime desc',
                'pageSize' => 1000,
                'fields' => 'nextPageToken, files(' . self::FILE_FIELDS . ')',
            ];

            if ($pageToken !== null) {
                $params['pageToken'] = $pageToken;
            }

            $response = $this->service->files->listFiles($params);
            foreach ($response->getFiles() as $item) {
                $mimeType = (string) $item->getMimeType();
                if ($mimeType === self::FOLDER_MIME) {
                    $parents = $item->getParents();
                    $foldersById[(string) $item->getId()] = [
                        'name' => (string) $item->getName(),
                        'parent' => (is_array($parents) && isset($parents[0])) ? (string) $parents[0] : null,
                    ];
                    continue;
                }

                // Skip Google Workspace native docs/shortcuts that cannot be fetched via alt=media.
                if (str_starts_with($mimeType, self::GOOGLE_APPS_PREFIX)) {
                    continue;
                }

                $files[] = $item;
            }

            $pageToken = $response->getNextPageToken();
        } while ($pageToken !== null && $pageToken !== '');

        $map = [];
        foreach ($files as $file) {
            $relativePath = $this->resolveRelativePath($file, $foldersById);

            // Keep the first match (most recently modified due to orderBy).
            if (!isset($map[$relativePath])) {
                $map[$relativePath] = $file;
            }
        }

        ksort($map, SORT_STRING);

        return $map;
    }

    /**
     * Ensures a nested folder path exists on Google Drive and returns the leaf folder ID.
     */
    public function ensureFolderPath(string $folderPath): ?string
    {
        $normalized = trim(str_replace('\\', '/', $folderPath), '/');
        if ($normalized === '' || $normalized === '.') {
            return null;
        }

        if (isset($this->folderCache[$normalized])) {
            return $this->folderCache[$normalized];
        }

        $segments = array_values(array_filter(explode('/', $normalized), static fn (string $s): bool => $s !== '' && $s !== '.'));
        if ($segments === []) {
            return null;
        }

        $parentId = 'root';
        $builtPath = '';

        foreach ($segments as $segment) {
            $builtPath = $builtPath === '' ? $segment : $builtPath . '/' . $segment;
            if (isset($this->folderCache[$builtPath])) {
                $parentId = $this->folderCache[$builtPath];
                continue;
            }

            $escaped = $this->escapeQueryValue($segment);
            $query = "mimeType = '" . self::FOLDER_MIME . "' and name = '{$escaped}' and '{$parentId}' in parents and trashed = false";
            $result = $this->service->files->listFiles([
                'q' => $query,
                'spaces' => 'drive',
                'orderBy' => 'createdTime asc',
                'pageSize' => 10,
                'fields' => 'files(id, name)',
            ]);

            $existing = $result->getFiles();
            if (count($existing) > 0) {
                $folderId = (string) $existing[0]->getId();
            } else {
                $folder = new DriveFile();
                $folder->setName($segment);
                $folder->setMimeType(self::FOLDER_MIME);
                $folder->setDescription($this->description);
                if ($parentId !== 'root') {
                    $folder->setParents([$parentId]);
                }

                $created = $this->service->files->create($folder, ['fields' => 'id']);
                $folderId = (string) $created->getId();
            }

            $this->folderCache[$builtPath] = $folderId;
            $parentId = $folderId;
        }

        return $parentId === 'root' ? null : $parentId;
    }

    /**
     * Uploads a new file to Google Drive, mirroring any parent folders.
     */
    public function uploadNewFile(string $relativePath, string $data): DriveFile
    {
        $normalized = str_replace('\\', '/', $relativePath);
        $dir = dirname($normalized);
        $base = basename($normalized);

        $newFile = new DriveFile();
        $newFile->setName($base);
        $newFile->setDescription($this->description);
        $newFile->setMimeType('text/plain');
        $this->maybeSetVaultPathProperty($newFile, $normalized);

        if ($dir !== '.' && $dir !== '') {
            $parentId = $this->ensureFolderPath($dir);
            if ($parentId !== null) {
                $newFile->setParents([$parentId]);
            }
        }

        return $this->uploadWithStrategy(false, $newFile, $data);
    }

    /**
     * Updates an existing file's content and metadata on Google Drive.
     * Never calls setParents() on update (Drive API v3 rejects it).
     */
    public function updateFile(DriveFile $driveFile, string $data, ?string $relativePath = null): DriveFile
    {
        $meta = new DriveFile();
        $meta->setDescription($this->description);
        if ($relativePath !== null) {
            $this->maybeSetVaultPathProperty($meta, str_replace('\\', '/', $relativePath));
        }

        return $this->uploadWithStrategy(true, $meta, $data, (string) $driveFile->getId());
    }

    /**
     * Updates an existing Drive file or uploads a new one.
     */
    public function upsertFile(string $relativePath, string $data, ?DriveFile $existing = null): DriveFile
    {
        if ($existing !== null) {
            return $this->updateFile($existing, $data, $relativePath);
        }

        return $this->uploadNewFile($relativePath, $data);
    }

    /**
     * Downloads the raw contents of a file from Google Drive.
     */
    public function downloadFile(string $fileId): string
    {
        $response = $this->service->files->get($fileId, ['alt' => 'media']);
        return $response->getBody()->getContents();
    }

    /**
     * @param array<string, array{name: string, parent: ?string}> $foldersById
     */
    private function resolveRelativePath(DriveFile $file, array $foldersById): string
    {
        $appProps = $file->getAppProperties();
        if (is_array($appProps) && isset($appProps[self::APP_PROP_KEY]) && $appProps[self::APP_PROP_KEY] !== '') {
            return (string) $appProps[self::APP_PROP_KEY];
        }

        $name = (string) $file->getName();
        $parents = $file->getParents();
        if (!is_array($parents) || !isset($parents[0])) {
            return $name;
        }

        $segments = [];
        $visited = [];
        $cursor = (string) $parents[0];

        while ($cursor !== '' && isset($foldersById[$cursor]) && !isset($visited[$cursor])) {
            $visited[$cursor] = true;
            $segments[] = $foldersById[$cursor]['name'];
            $cursor = (string) ($foldersById[$cursor]['parent'] ?? '');
        }

        if ($segments === []) {
            return $name;
        }

        return implode('/', array_reverse($segments)) . '/' . $name;
    }

    private function maybeSetVaultPathProperty(DriveFile $driveFile, string $normalizedPath): void
    {
        if (strlen(self::APP_PROP_KEY) + strlen($normalizedPath) <= self::APP_PROP_MAX_BYTES) {
            $driveFile->setAppProperties([self::APP_PROP_KEY => $normalizedPath]);
        }
    }

    private function uploadWithStrategy(bool $isUpdate, DriveFile $meta, string $data, ?string $fileId = null): DriveFile
    {
        $totalSize = strlen($data);
        if ($totalSize <= self::RESUMABLE_THRESHOLD) {
            $params = [
                'data' => $data,
                'mimeType' => 'text/plain',
                'uploadType' => 'multipart',
                'fields' => self::FILE_FIELDS,
            ];

            return $isUpdate
                ? $this->service->files->update((string) $fileId, $meta, $params)
                : $this->service->files->create($meta, $params);
        }

        $client = $this->service->getClient();
        $client->setDefer(true);

        try {
            $params = ['fields' => self::FILE_FIELDS];
            /** @var RequestInterface $request */
            $request = $isUpdate
                ? $this->service->files->update((string) $fileId, $meta, $params)
                : $this->service->files->create($meta, $params);

            $media = new MediaFileUpload(
                $client,
                $request,
                'text/plain',
                $data,
                true,
                self::RESUMABLE_CHUNK_SIZE
            );
            $media->setFileSize($totalSize);

            $status = false;
            while ($status === false) {
                $prevProgress = $media->getProgress();
                $status = $media->nextChunk();
                if ($status === false && $media->getProgress() <= $prevProgress) {
                    throw new \RuntimeException('Resumable upload stalled without advancing.');
                }
            }

            if (!$status instanceof DriveFile) {
                throw new \RuntimeException('Resumable upload did not return a DriveFile response.');
            }

            return $status;
        } finally {
            $client->setDefer(false);
        }
    }

    private function escapeQueryValue(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }
}
