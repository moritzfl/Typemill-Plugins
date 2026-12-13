<?php

namespace Plugins\versions\Models;

use Typemill\Models\StorageWrapper;

class AssetVersionStore
{
    private const MAX_SNAPSHOT_FILES = 500;
    private const MAX_SNAPSHOT_BYTES = 50 * 1024 * 1024;

    private StorageWrapper $storage;
    private VersionRecordRepository $records;
    private LineDiff $diff;
    public function __construct(StorageWrapper $storage, VersionRecordRepository $records, LineDiff $diff)
    {
        $this->storage = $storage;
        $this->records = $records;
        $this->diff = $diff;
    }

    public function storeDeletion(
        string $assetType,
        string $name,
        string $username,
        int $maxVersions,
        string $userLabel,
        string $versionId
    ): array {
        $assetType = $this->sanitizeType($assetType);
        $name = basename(trim($name));

        if ($name === '') {
            return ['success' => false, 'message' => 'Asset name is missing.'];
        }

        return $this->capture($assetType, $name, $username, $maxVersions, $userLabel, $versionId);
    }

    public function storeMediaFilesDeletion(
        string $relativePath,
        string $username,
        int $maxVersions,
        string $userLabel,
        string $versionId
    ): array {
        $relativePath = $this->normalizeMediaFilesPath($relativePath);
        if ($relativePath === null || $relativePath === '') {
            return ['success' => false, 'message' => 'Invalid path.'];
        }

        return $this->capture('mediafiles', $relativePath, $username, $maxVersions, $userLabel, $versionId);
    }

    private function capture(string $assetType, string $relativePath, string $username, int $maxVersions, string $userLabel, string $versionId): array
    {
        $recordId = $this->resolveRecordId($assetType, $relativePath);
        $saved = false;
        try {
            $record = $this->records->loadAssetRecord($recordId);
            $snapshotFiles = $assetType === 'image'
                ? $this->snapshotImageFiles($relativePath, $recordId, $versionId)
                : $this->createMediaFilesSnapshots($relativePath, $recordId, $versionId);
            if (!$snapshotFiles) {
                return ['success' => false, 'message' => 'File or folder not found.', 'status' => 404];
            }
            $previousDeleted = $record['deleted'] ?? null;
            $record = $this->appendDeletion($record, $recordId, $versionId, $assetType, $relativePath, $username, $userLabel, $snapshotFiles);
            $saved = $this->records->saveAssetRecord($recordId, $record);
            if (!$saved) {
                throw new \RuntimeException('Cannot persist asset record.');
            }
            return [
                'success' => true,
                'record_id' => $recordId,
                'version_id' => $versionId,
                'previous_deleted' => $previousDeleted,
                'prune' => count($record['versions']) > $maxVersions ? $maxVersions : null,
            ];
        } catch (SnapshotTooLargeException $exception) {
            throw $exception;
        } catch (\RuntimeException $exception) {
            error_log('[versions] ' . $exception->getMessage());
            return ['success' => false, 'message' => 'Could not back up the complete asset.'];
        } finally {
            if (!$saved) {
                $this->cleanupVersionSnapshots($recordId, $versionId);
            }
        }
    }

    private function appendDeletion(array $record, string $recordId, string $versionId, string $assetType, string $relativePath, string $username, string $userLabel, array $snapshotFiles): array
    {
        $displayTitle = basename($relativePath) ?: $relativePath;

        $base = rtrim($this->storage->getFolderPath('fileFolder'), DIRECTORY_SEPARATOR);
        $absolute = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        $elementType = $assetType === 'mediafiles' && is_dir($absolute) ? 'folder' : 'file';
        $label = $this->resolveLabel($assetType);
        $isoNow = gmdate('c');

        $entry = [
            'id' => $versionId,
            'action' => 'delete',
            'created_at' => $isoNow,
            'updated_at' => $isoNow,
            'username' => $username,
            'user_label' => $userLabel,
            'status' => null,
            'item_type' => 'asset_' . $assetType,
            'asset_type' => $assetType,
            'title' => $displayTitle,
            'url' => $this->resolveUrl($assetType, $relativePath),
            'path' => $this->resolveUrl($assetType, $relativePath),
            'path_without_type' => '',
            'markdown' => '',
            'metadata' => [
                'asset_type' => $assetType,
                'name' => $relativePath,
                'label' => $label,
                'element_type' => $elementType,
            ],
            'snapshot_files' => $snapshotFiles,
            'restorable' => true,
            'deleted_snapshot' => true,
        ];
        $entry['previewable'] = $this->isVersionPreviewable($entry);

        $record['versions'][] = $entry;

        $record['asset'] = [
            'record_id' => $recordId,
            'asset_type' => $assetType,
            'name' => $relativePath,
            'title' => $displayTitle,
            'url' => $entry['url'],
            'path' => $entry['path'],
            'updated_at' => $isoNow,
        ];

        $record['deleted'] = [
            'record_type' => 'asset',
            'record_id' => $recordId,
            'version_id' => $entry['id'],
            'deleted_at' => $isoNow,
            'username' => $username,
            'user_label' => $entry['user_label'],
            'title' => $entry['title'],
            'url' => $entry['url'],
            'path' => $entry['path'],
            'item_type' => $entry['item_type'],
            'asset_type' => $assetType,
            'previewable' => $entry['previewable'],
        ];

        return $record;
    }

    // Called only after the actual delete succeeded. Keep the prior entry intact
    // until then, even when retention is one.
    public function prune(string $recordId, int $limit): void
    {
        $record = $this->records->loadAssetRecord($recordId);
        $dropped = array_splice($record['versions'], 0, max(0, count($record['versions']) - $limit));
        if ($dropped && $this->records->saveAssetRecord($recordId, $record)) {
            foreach ($dropped as $version) {
                $this->cleanupVersionSnapshots($recordId, $version['id']);
            }
        }
    }

    public function listDeletedEntries(): array
    {
        $entries = [];

        foreach ($this->records->loadAllAssetRecords() as $record) {
            if (empty($record['deleted'])) {
                continue;
            }

            $deletedVersion = $this->findVersion($record, (string) ($record['deleted']['version_id'] ?? ''));

            $entries[] = [
                'record_type' => 'asset',
                'record_id' => $record['deleted']['record_id'],
                'pageid' => $record['deleted']['record_id'],
                'version_id' => $record['deleted']['version_id'],
                'title' => $record['deleted']['title'],
                'url' => $record['deleted']['url'],
                'path' => $record['deleted']['path'],
                'item_type' => $record['deleted']['item_type'],
                'asset_type' => $record['deleted']['asset_type'] ?? null,
                'entry_kind' => TrashEntryKind::resolve($deletedVersion, 'asset'),
                'deleted_at' => $record['deleted']['deleted_at'],
                'username' => $record['deleted']['username'],
                'user_label' => $record['deleted']['user_label'],
                'previewable' => $deletedVersion
                    ? $this->isVersionPreviewable($deletedVersion)
                    : (bool) ($record['deleted']['previewable'] ?? false),
            ];
        }

        return $entries;
    }

    public function getVersionDetail(string $recordId, string $versionId): ?array
    {
        $record = $this->records->loadAssetRecord($recordId);
        $version = $this->findVersion($record, $versionId);
        if (!$version) {
            return null;
        }

        $preview = $this->resolvePreviewMeta($version);
        $markdown = $preview['text'] ?? (
            ($version['metadata']['label'] ?? ucfirst($version['asset_type'] ?? 'asset'))
            . ' snapshot stored for restore. Captured files: '
            . count($version['snapshot_files'] ?? [])
        );

        return [
            'version' => [
                'id' => $version['id'],
                'action' => $version['action'],
                'created_at' => $version['created_at'],
                'updated_at' => $version['updated_at'] ?? $version['created_at'],
                'username' => $version['username'],
                'user_label' => $version['user_label'] ?? $version['username'],
                'status' => null,
                'title' => $version['title'] ?? '',
                'url' => $version['url'] ?? '/',
                'markdown' => $markdown,
                'metadata' => $version['metadata'] ?? [],
                'restorable' => $version['restorable'] ?? true,
                'deleted_snapshot' => $version['deleted_snapshot'] ?? true,
                'previewable' => $preview['previewable'],
                'preview_kind' => $preview['kind'] ?? null,
                'preview_mime' => $preview['mime_type'] ?? null,
                'preview_filename' => $preview['filename'] ?? null,
                'preview_files' => $preview['files'] ?? null,
                'preview_file_count' => $preview['file_count'] ?? null,
            ],
            'compare_to' => [
                'label' => 'deleted asset',
                'created_at' => null,
                'user_label' => null,
                'version_id' => null,
            ],
            'diff' => $this->diff->compare('', ''),
        ];
    }

    public function selectPrimaryDownloadFile(array $downloadFiles, array $version): ?array
    {
        if (empty($downloadFiles)) {
            return null;
        }

        $assetType = $version['asset_type'] ?? $version['metadata']['asset_type'] ?? 'file';
        $assetName = basename((string) ($version['metadata']['name'] ?? $version['title'] ?? ''));

        if ($assetType !== 'image') {
            foreach ($downloadFiles as $file) {
                $filePath = str_replace('\\', '/', (string) ($file['path'] ?? ''));
                if ($filePath === $assetName || basename($filePath) === basename($assetName)) {
                    return $file;
                }
            }

            return $downloadFiles[0];
        }

        foreach (['liveFolder', 'fileFolder', 'originalFolder', 'thumbsFolder', 'customFolder'] as $location) {
            foreach ($downloadFiles as $file) {
                if (($file['location'] ?? null) === $location) {
                    return $file;
                }
            }
        }

        foreach ($downloadFiles as $file) {
            if (basename($file['path']) === $assetName) {
                return $file;
            }
        }

        return $downloadFiles[0];
    }

    public function collectSnapshotContents(array $version): array
    {
        $downloadFiles = [];
        $keys = [];
        foreach ($version['snapshot_files'] ?? [] as $file) {
            $path = ltrim(str_replace('\\', '/', (string) ($file['path'] ?? '')), '/');
            if ($path === '' || in_array('..', explode('/', $path), true)) {
                return [];
            }
            if (isset($file['snapshot_key'])) {
                if (!is_string($file['snapshot_key']) || isset($keys[$file['snapshot_key']])) {
                    return [];
                }
                $keys[$file['snapshot_key']] = true;
            }

            $content = $this->readSnapshotFileContent($file);
            if ($content === null) {
                return [];
            }

            $downloadFiles[] = [
                'path' => $path . (!empty($file['directory']) ? '/' : ''),
                'content' => $content,
                'location' => $file['location'] ?? null,
            ];
        }

        return $downloadFiles;
    }

    public function isVersionPreviewable(array $version): bool
    {
        return $this->resolvePreviewMeta($version)['previewable'];
    }

    public function getPreviewFile(array $version): ?array
    {
        $preview = $this->resolvePreviewMeta($version);
        if (!$preview['previewable'] || $preview['kind'] === 'text') {
            return null;
        }

        $file = $preview['file'] ?? null;
        if (!$file || !isset($file['content'])) {
            return null;
        }

        return [
            'filename' => $preview['filename'],
            'content' => $file['content'],
            'mime_type' => $preview['mime_type'],
        ];
    }

    private function resolvePreviewMeta(array $version): array
    {
        $support = $this->getPreviewSupport();
        if ($support === null) {
            return ['previewable' => false];
        }

        $trashPreview = $this->getTrashPreviewResolver();
        if ($trashPreview !== null && $trashPreview->isFolderDeletion($version)) {
            return $trashPreview->resolveFolder(
                $trashPreview->buildSnapshotDescriptors($version['snapshot_files'] ?? [])
            );
        }

        $downloadFiles = $this->collectSnapshotContents($version);
        if ($downloadFiles === []) {
            return ['previewable' => false];
        }

        $primary = $this->selectPrimaryDownloadFile($downloadFiles, $version);
        $candidates = $primary ? [$primary] : [];
        foreach ($downloadFiles as $file) {
            if ($primary && ($file['path'] ?? '') === ($primary['path'] ?? '')) {
                continue;
            }
            $candidates[] = $file;
        }

        foreach ($candidates as $file) {
            $path = (string) ($file['path'] ?? '');
            $kind = $support->getPreviewKind($path);
            if ($kind === null) {
                continue;
            }

            $content = $file['content'] ?? '';
            $size = strlen($content);
            if ($size === 0 || $size > $support->maxPreviewBytes($kind)) {
                continue;
            }

            if ($kind === 'text' && !$support->isLikelyTextContent($content)) {
                continue;
            }

            $meta = [
                'previewable' => true,
                'kind' => $kind,
                'filename' => basename($path),
                'mime_type' => $support->guessMimeType($path),
                'file' => $file,
            ];

            if ($kind === 'text') {
                $meta['text'] = $content;
            }

            return $meta;
        }

        return ['previewable' => false];
    }

    private function getPreviewSupport(): ?\Plugins\preview\Models\PreviewSupport
    {
        if (!class_exists(\Plugins\preview\PreviewIntegration::class)) {
            return null;
        }

        if (!\Plugins\preview\PreviewIntegration::isAvailable()) {
            return null;
        }

        return \Plugins\preview\PreviewIntegration::support();
    }

    private function getTrashPreviewResolver(): ?\Plugins\preview\Models\TrashPreviewResolver
    {
        if (!class_exists(\Plugins\preview\PreviewIntegration::class)) {
            return null;
        }

        return \Plugins\preview\PreviewIntegration::trashPreviewResolver();
    }

    public static function isValidSnapshotKey(mixed $key): bool
    {
        return is_string($key) && preg_match('~^[a-zA-Z0-9_-]+/[a-zA-Z0-9_-]+/.+$~D', $key)
            && !str_contains($key, '\\') && !str_contains($key, "\0")
            && !array_intersect(['', '.', '..'], explode('/', $key));
    }

    public function readSnapshotFileContent(array $file): ?string
    {
        if (!empty($file['directory'])) {
            return '';
        }
        if (isset($file['snapshot_key'])) {
            $key = $file['snapshot_key'];
            if (!self::isValidSnapshotKey($key)) {
                return null;
            }
            $path = $this->getSnapshotBasePath() . '/' . $key;
            $content = is_file($path) && !is_link($path) ? @file_get_contents($path) : false;
            if ($content === false || (isset($file['size']) && strlen($content) !== $file['size'])
                || (isset($file['sha256']) && hash('sha256', $content) !== $file['sha256'])) {
                return null;
            }
            return $content;
        }

        if (isset($file['content_base64'])) {
            $content = base64_decode((string) $file['content_base64'], true);

            return $content === false ? null : $content;
        }

        if (isset($file['content']) && is_string($file['content'])) {
            return $file['content'];
        }

        return null;
    }

    public function cleanupVersionSnapshots(string $recordId, string $versionId): void
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $versionId) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $recordId)) {
            return;
        }
        $dir = $this->getSnapshotBasePath() . DIRECTORY_SEPARATOR . $recordId . DIRECTORY_SEPARATOR . $versionId;
        if (is_dir($dir)) {
            $this->recursiveDeleteDir($dir);
            @rmdir(dirname($dir));
        }
    }

    private function createMediaFilesSnapshots(string $relativePath, string $recordId, string $versionId): array
    {
        $base = rtrim($this->storage->getFolderPath('fileFolder'), DIRECTORY_SEPARATOR);
        $absolute = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!file_exists($absolute)) {
            return [];
        }

        if (is_file($absolute)) {
            return [$this->copyToSnapshot($absolute, $recordId, $versionId, 'fileFolder', $relativePath)];
        }

        if (!is_dir($absolute)) {
            return [];
        }

        return $this->snapshotMediaFilesDirectory($absolute, $relativePath, $recordId, $versionId);
    }

    private function snapshotMediaFilesDirectory(string $absoluteDir, string $relativeDir, string $recordId, string $versionId): array
    {
        $snapshots = [];
        $fileCount = 0;
        $totalBytes = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absoluteDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $fileInfo) {
            $absolutePath = $fileInfo->getPathname();
            $subPath = ltrim(str_replace('\\', '/', substr($absolutePath, strlen($absoluteDir) + 1)), '/');
            $relativePath = $relativeDir === '' ? $subPath : $relativeDir . '/' . $subPath;
            if ($fileInfo->isLink() || $this->normalizeMediaFilesPath($relativePath) === null) {
                throw new \RuntimeException('Cannot snapshot this folder completely.');
            }
            if ($fileInfo->isDir()) {
                if (!(new \FilesystemIterator($absolutePath))->valid()) {
                    $snapshots[] = ['location' => 'fileFolder', 'path' => $relativePath, 'directory' => true];
                }
                continue;
            }

            $fileCount++;
            if ($fileCount > self::MAX_SNAPSHOT_FILES) {
                throw new SnapshotTooLargeException(
                    'This folder exceeds the ' . self::MAX_SNAPSHOT_FILES . '-file limit for the recycle bin.'
                );
            }

            $fileSize = $fileInfo->getSize();
            if ($fileSize === false || !$fileInfo->isFile()) {
                throw new \RuntimeException('Cannot determine snapshot file size.');
            }

            $totalBytes += $fileSize;
            if ($totalBytes > self::MAX_SNAPSHOT_BYTES) {
                throw new SnapshotTooLargeException(
                    'This folder exceeds the ' . (self::MAX_SNAPSHOT_BYTES / 1024 / 1024) . ' MB size limit for the recycle bin.'
                );
            }

            $snapshots[] = $this->copyToSnapshot($absolutePath, $recordId, $versionId, 'fileFolder', $relativePath);
        }

        return $snapshots ?: [['location' => 'fileFolder', 'path' => $relativeDir, 'directory' => true]];
    }

    private function normalizeMediaFilesPath(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '') {
            return '';
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
            if ($segment === '.tmp' || str_starts_with($segment, '.')) {
                return null;
            }
        }

        return $path;
    }

    private function snapshotImageFiles(string $name, string $recordId, string $versionId): array
    {
        $name = basename($name);
        $pathInfo = pathinfo($name);
        $baseName = $pathInfo['filename'] ?? '';
        $extension = $pathInfo['extension'] ?? '';

        if ($baseName === '') {
            return [];
        }

        // Strip glob meta-characters so user-supplied filenames cannot escape the pattern
        $baseName  = preg_replace('/[*?\[\]{}\\\\]/', '', $baseName) ?? '';
        $extension = preg_replace('/[*?\[\]{}\\\\]/', '', $extension) ?? '';

        if ($baseName === '') {
            return [];
        }

        $snapshots = [];
        $snapshots = array_merge($snapshots, $this->snapshotAssetLocationFiles('liveFolder', [$name], $recordId, $versionId));
        $snapshots = array_merge($snapshots, $this->snapshotAssetLocationFiles('thumbsFolder', [$name], $recordId, $versionId));
        $snapshots = array_merge($snapshots, $this->snapshotAssetLocationFiles('originalFolder', $this->globLocationFiles('originalFolder', $baseName . '.*'), $recordId, $versionId));

        if ($extension !== '') {
            $snapshots = array_merge(
                $snapshots,
                $this->snapshotAssetLocationFiles('customFolder', $this->globLocationFiles('customFolder', $baseName . '-*.' . $extension), $recordId, $versionId)
            );
        }

        return $snapshots;
    }

    private function snapshotAssetLocationFiles(string $location, array $filenames, string $recordId, string $versionId): array
    {
        $snapshots = [];
        foreach ($filenames as $filename) {
            $filename = basename($filename);
            if ($filename === '') {
                continue;
            }

            $srcPath = rtrim($this->storage->getFolderPath($location), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
            if (!file_exists($srcPath)) {
                continue;
            }

            $snapshots[] = $this->copyToSnapshot($srcPath, $recordId, $versionId, $location, $filename);
        }

        return $snapshots;
    }

    private function globLocationFiles(string $location, string $pattern): array
    {
        $folderPath = $this->storage->getFolderPath($location);
        if (!$folderPath) {
            return [];
        }

        $matches = glob($folderPath . $pattern);
        if (!$matches) {
            return [];
        }

        return array_map('basename', $matches);
    }

    private function getSnapshotBasePath(): string
    {
        $base = $this->storage->getFolderPath('dataFolder');
        return rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'versions' . DIRECTORY_SEPARATOR . 'snapshots';
    }

    private function copyToSnapshot(string $srcPath, string $recordId, string $versionId, string $location, string $relativePath): array
    {
        $relativePath = str_replace('\\', '/', $relativePath);
        $key = "$recordId/$versionId/$location/$relativePath";
        if (!self::isValidSnapshotKey($key) || is_link($srcPath)) {
            throw new \RuntimeException('Invalid snapshot source.');
        }

        $destPath = $this->getSnapshotBasePath() . '/' . $key;
        $destDir = dirname($destPath);
        if (!is_dir($destDir) && !@mkdir($destDir, 0775, true) && !is_dir($destDir)) {
            throw new \RuntimeException('Cannot create snapshot directory.');
        }

        $digest = @hash_file('sha256', $srcPath);
        if ($digest === false || !@copy($srcPath, $destPath) || @hash_file('sha256', $destPath) !== $digest) {
            throw new \RuntimeException('Cannot verify snapshot copy.');
        }

        return ['location' => $location, 'path' => $relativePath, 'snapshot_key' => $key,
            'size' => filesize($destPath), 'sha256' => $digest];
    }

    private function recursiveDeleteDir(string $dir): void
    {
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            is_dir($path) ? $this->recursiveDeleteDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function findVersion(array $record, string $versionId): ?array
    {
        foreach ($record['versions'] ?? [] as $version) {
            if (($version['id'] ?? null) === $versionId) {
                return $version;
            }
        }

        return null;
    }

    private function resolveRecordId(string $assetType, string $name): string
    {
        return sha1('asset|' . $assetType . '|' . $name);
    }

    private function resolveUrl(string $assetType, string $name): string
    {
        if ($assetType === 'image') {
            return 'media/live/' . $name;
        }

        return 'media/files/' . $name;
    }

    private function resolveLabel(string $assetType): string
    {
        return match ($assetType) {
            'image' => 'Image',
            'mediafiles' => 'File',
            default => 'File',
        };
    }

    private function sanitizeType(string $assetType): string
    {
        return match ($assetType) {
            'image' => 'image',
            'mediafiles' => 'mediafiles',
            default => 'file',
        };
    }
}
