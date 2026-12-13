<?php

namespace Plugins\versions\Models;

use Typemill\Models\StorageWrapper;

class PageSnapshotService
{
    private const MAX_SNAPSHOT_FILES = 500;
    private const MAX_SNAPSHOT_BYTES = 50 * 1024 * 1024; // 50 MB

    public function __construct(private StorageWrapper $storage)
    {
    }

    public function createSnapshotFiles(object $item): array
    {
        if (($item->elementType ?? 'file') === 'folder') {
            return $this->doSnapshotFolderFiles($item->path ?? '');
        }

        return $this->doSnapshotPageFiles($item->pathWithoutType ?? '');
    }

    public function snapshotPageFiles(string $pathWithoutType): array
    {
        return $this->doSnapshotPageFiles($pathWithoutType);
    }

    public function snapshotFolderFiles(string $folderPath): array
    {
        return $this->doSnapshotFolderFiles($folderPath);
    }

    public function findSnapshotConflicts(array $snapshotFiles): array
    {
        $conflicts = [];
        foreach ($snapshotFiles as $file) {
            $location = $file['location'] ?? 'contentFolder';
            if ($this->storage->checkFile($location, '', $file['path'])) {
                $conflicts[] = $file['path'];
            }
        }

        return $conflicts;
    }

    private function doSnapshotPageFiles(string $pathWithoutType): array
    {
        $files = [];
        foreach (['md', 'txt', 'yaml'] as $extension) {
            $relativePath = $pathWithoutType . '.' . $extension;
            $content = $this->storage->getFile('contentFolder', '', $relativePath);
            if ($content !== false) {
                $files[] = $this->snapshot($relativePath, $content);
            } elseif ($this->storage->checkFile('contentFolder', '', $relativePath)) {
                throw new \RuntimeException('Could not read a page file.');
            }
        }

        return $files;
    }

    private function snapshot(string $path, string $content): array
    {
        $payload = preg_match('//u', $content) === 1
            ? ['content' => $content]
            : ['content_base64' => base64_encode($content)];
        return ['location' => 'contentFolder', 'path' => str_replace('\\', '/', $path)] + $payload;
    }

    private function doSnapshotFolderFiles(string $folderPath): array
    {
        $basePath = rtrim($this->storage->getFolderPath('contentFolder'), DIRECTORY_SEPARATOR);
        $fullPath = $basePath . DIRECTORY_SEPARATOR . trim($folderPath, DIRECTORY_SEPARATOR);

        if (!is_dir($fullPath)) {
            return [];
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($fullPath, \FilesystemIterator::SKIP_DOTS)
        );

        $files = [];
        $totalBytes = 0;
        foreach ($iterator as $file) {
            if ($file->isLink() || !$file->isFile()) {
                throw new \RuntimeException('Cannot snapshot this page folder completely.');
            }

            if (count($files) >= self::MAX_SNAPSHOT_FILES) {
                throw new SnapshotTooLargeException('This folder exceeds the ' . self::MAX_SNAPSHOT_FILES . '-file limit for the recycle bin.');
            }

            if ($totalBytes + $file->getSize() > self::MAX_SNAPSHOT_BYTES) {
                throw new SnapshotTooLargeException('This folder exceeds the ' . (self::MAX_SNAPSHOT_BYTES / 1024 / 1024) . ' MB size limit for the recycle bin.');
            }

            $content = file_get_contents($file->getPathname());
            if ($content === false || strlen($content) !== $file->getSize()) {
                throw new \RuntimeException('Could not read a file in the page folder.');
            }

            $totalBytes += strlen($content);
            $path = str_replace($basePath . DIRECTORY_SEPARATOR, '', $file->getPathname());
            $files[] = $this->snapshot($path, $content);
        }

        return $files;
    }
}
