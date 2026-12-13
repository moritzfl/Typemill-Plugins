<?php

namespace Plugins\versions\Models;

use Typemill\Models\StorageWrapper;

class VersionRecordRepository
{
    private string $pluginName;
    private StorageWrapper $storage;

    public function __construct(StorageWrapper $storage, string $pluginName = 'versions')
    {
        $this->storage = $storage;
        $this->pluginName = $pluginName;

        $this->storage->createFolder('dataFolder', $this->pluginName . DIRECTORY_SEPARATOR . 'pages');
        $this->storage->createFolder('dataFolder', $this->pluginName . DIRECTORY_SEPARATOR . 'assets');
    }

    public function loadAllRecords(): array
    {
        return array_merge($this->loadAllPageRecords(), $this->loadAllAssetRecords());
    }

    public function loadAllPageRecords(): array
    {
        return $this->loadRecordsFromFolder('pages', static function (string $id): array {
            return [
                'pageid' => $id,
                'page' => [],
                'versions' => [],
                'deleted' => null,
            ];
        });
    }

    public function loadAllAssetRecords(): array
    {
        return $this->loadRecordsFromFolder('assets', static function (string $id): array {
            return [
                'record_id' => $id,
                'asset' => [],
                'versions' => [],
                'deleted' => null,
            ];
        });
    }

    private function isValidRecordId(string $recordId): bool
    {
        // Real record IDs are hex: sha1() (40 chars) or bin2hex(random_bytes(8))
        // (16 chars). This guard keeps a user-supplied record_id from escaping
        // the storage folder via path traversal into recursiveDeleteDir/getFile.
        return $recordId !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $recordId) === 1;
    }

    public function loadPageRecord(string $pageId): array
    {
        return $this->loadRecord('pages', $pageId, static function (string $id): array {
            return [
                'pageid' => $id,
                'page' => [],
                'versions' => [],
                'deleted' => null,
            ];
        });
    }

    public function savePageRecord(string $pageId, array $record): bool
    {
        return $this->saveRecord('pages', $pageId, $record);
    }

    public function loadAssetRecord(string $recordId): array
    {
        return $this->loadRecord('assets', $recordId, static function (string $id): array {
            return [
                'record_id' => $id,
                'asset' => [],
                'versions' => [],
                'deleted' => null,
            ];
        });
    }

    public function saveAssetRecord(string $recordId, array $record): bool
    {
        return $this->saveRecord('assets', $recordId, $record);
    }

    public function deleteTrashEntry(string $recordId, string $recordType = 'page'): bool
    {
        if (!$this->isValidRecordId($recordId)) {
            return false;
        }

        $folder = $recordType === 'asset' ? 'assets' : 'pages';

        if (!$this->storage->deleteFile('dataFolder', $this->pluginName . DIRECTORY_SEPARATOR . $folder, $recordId . '.json')) {
            return false;
        }

        // The metadata must no longer reference these files before we remove them.
        $snapshotBase = rtrim($this->storage->getFolderPath('dataFolder'), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . $this->pluginName
            . DIRECTORY_SEPARATOR . 'snapshots'
            . DIRECTORY_SEPARATOR . $recordId;
        if (is_dir($snapshotBase)) {
            $this->recursiveDeleteDir($snapshotBase);
        }

        return true;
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

    private function loadRecordsFromFolder(string $folder, callable $defaultRecord): array
    {
        $path = $this->storage->getFolderPath('dataFolder', $this->pluginName . DIRECTORY_SEPARATOR . $folder);
        if (!$path || !is_dir($path)) {
            return [];
        }

        $records = [];
        foreach (array_diff(scandir($path), ['.', '..']) as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }

            $recordId = substr($file, 0, -5);
            $records[] = $this->loadRecord($folder, $recordId, $defaultRecord);
        }

        return $records;
    }

    private function loadRecord(string $folder, string $recordId, callable $defaultRecord): array
    {
        if (!$this->isValidRecordId($recordId)) {
            return $defaultRecord($recordId);
        }

        $raw = $this->storage->getFile('dataFolder', $this->pluginName . DIRECTORY_SEPARATOR . $folder, $recordId . '.json');
        if ($raw === false && !$this->storage->checkFile('dataFolder', $this->pluginName . DIRECTORY_SEPARATOR . $folder, $recordId . '.json')) {
            return $defaultRecord($recordId);
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded['versions'] ?? null)) {
            throw new \RuntimeException("Unreadable version history: $folder/$recordId.json");
        }

        // Old exports contain absolute paths on the source server. Reconstruct
        // their original (pre-location) layout under this installation instead.
        foreach ($decoded['versions'] as &$version) {
            if (empty($version['snapshot_files'])) {
                continue;
            }
            foreach ($version['snapshot_files'] as &$file) {
                if (isset($file['snapshot_path'])) {
                    $file['snapshot_key'] = $recordId . '/' . $version['id'] . '/' . str_replace('\\', '/', $file['path']);
                    unset($file['snapshot_path']);
                }
            }
            unset($file);
        }
        unset($version);

        $fallback = $defaultRecord($recordId);
        foreach ($fallback as $key => $value) {
            if (!array_key_exists($key, $decoded)) {
                $decoded[$key] = $value;
            }
        }

        return $decoded;
    }

    private function saveRecord(string $folder, string $recordId, array $record): bool
    {
        if (!$this->isValidRecordId($recordId)) {
            return false;
        }

        try {
            $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            error_log('[versions] Cannot encode ' . $recordId . ': ' . $error->getMessage());
            return false;
        }

        $dir = $this->storage->getFolderPath('dataFolder', $this->pluginName . DIRECTORY_SEPARATOR . $folder);
        if (!$dir || !is_dir($dir)) {
            return false;
        }
        $target = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $recordId . '.json';
        $tmp = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            return @file_put_contents($tmp, $json) === strlen($json) && @rename($tmp, $target);
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }
}
