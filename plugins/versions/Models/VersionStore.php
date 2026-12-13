<?php

namespace Plugins\versions\Models;

use Typemill\Models\Content;
use Typemill\Models\StorageWrapper;
use Typemill\Models\User;

class VersionStore
{
    private StorageWrapper $storage;
    private LineDiff $diff;
    private VersionRecordRepository $records;
    private AssetVersionStore $assetVersions;
    private PageSnapshotService $snapshots;
    private TrashDownloadService $downloads;
    private VersionExportService $exports;

    public function __construct(?StorageWrapper $storage = null)
    {
        $this->storage = $storage ?? new StorageWrapper('\Typemill\Models\Storage');
        $this->diff = new LineDiff();
        $this->records = new VersionRecordRepository($this->storage, 'versions');
        $this->assetVersions = new AssetVersionStore($this->storage, $this->records, $this->diff);
        $this->snapshots = new PageSnapshotService($this->storage);
        $this->downloads = new TrashDownloadService($this->assetVersions);
        $this->exports = new VersionExportService();
    }

    public function exportPageHistory(object $item, array $metadata): ?array
    {
        $pageId = $this->resolvePageId($item, $metadata);
        $record = $this->records->loadPageRecord($pageId);
        $pageMeta = [
            'title' => $metadata['meta']['title'] ?? null,
            'url' => $item->urlRelWoF ?? $item->url ?? null,
            'path' => $item->path ?? null,
        ];

        return $this->exports->createPageExport($pageId, $record, $pageMeta);
    }

    public function exportAllHistory(ExportOptions $options): ?array
    {
        return $this->exports->createFullExport($this->records, $this->storage, $options);
    }

    public function getExportOptionsPayload(): array
    {
        $folders = $this->exports->listMediaSubfolders($this->storage);
        $defaults = ExportOptions::defaults($folders);

        return [
            'media_folders' => $folders,
            'media_folder_sizes' => $this->exports->getMediaSubfolderSizes($this->storage),
            'defaults' => [
                'media_folders' => $defaults->mediaFolders,
                'include_recycle_bin' => $defaults->includeRecycleBin,
            ],
        ];
    }

    public function getSettings(array $pluginSettings = []): array
    {
        return [
            'retention_days' => $this->sanitizeInteger($pluginSettings['retention_days'] ?? 30, 1, 3650, 30),
            'group_hours' => $this->sanitizeInteger($pluginSettings['group_hours'] ?? 24, 1, 120, 24),
            'max_versions' => $this->sanitizeInteger($pluginSettings['max_versions'] ?? 50, 1, 1000, 50),
        ];
    }

    public function storeVersion(
        object $item,
        array $metadata,
        string $markdown,
        string $username,
        array $pluginSettings = [],
        string $action = 'update',
        array $options = []
    ): array {
        $settings = $this->getSettings($pluginSettings);
        $pageId = $this->resolvePageId($item, $metadata);
        $record = $this->records->loadPageRecord($pageId);
        $timestamp = time();

        // When content is unchanged, store a lightweight event entry (no markdown copy)
        // so status changes like publish/unpublish still appear in the timeline.
        // Delete actions are always full entries regardless of content.
        // Compare against the last *non-event-only* version — event-only entries have
        // markdown: null and must not be used as the baseline or every event after them
        // would appear to have changed content.
        $lastContentMarkdown = null;
        foreach (array_reverse($record['versions']) as $v) {
            if (!($v['event_only'] ?? false)) {
                $lastContentMarkdown = $v['markdown'] ?? null;
                break;
            }
        }
        $contentChanged = $action === 'delete'
            || ($lastContentMarkdown === null && $markdown !== '')
            || $lastContentMarkdown !== $markdown;

        // A plain re-save with unchanged content is not worth a timeline entry:
        // event-only entries count against max_versions, so habitual no-op saves
        // would slowly evict real content versions from the history.
        if (!$contentChanged && $action === 'update') {
            return [];
        }

        $isoNow = gmdate('c', $timestamp);
        $title  = $this->resolveTitle($item, $metadata);

        $entry = [
            'id' => $this->generateVersionId(),
            'action' => $action,
            'created_at' => $isoNow,
            'updated_at' => $isoNow,
            'username' => $username,
            'user_label' => $this->resolveUserLabel($username),
            'status' => $item->status ?? null,
            'item_type' => $item->elementType ?? 'file',
            'title' => $title,
            'url' => $item->urlRelWoF ?? '/',
            'path' => $item->path ?? '',
            'path_without_type' => $item->pathWithoutType ?? '',
            'markdown' => $contentChanged ? $markdown : null,
            'metadata' => $contentChanged ? $metadata : [],
            'snapshot_files' => $options['snapshot_files'] ?? [],
            'restorable' => $options['restorable'] ?? true,
            'deleted_snapshot' => $action === 'delete',
            'event_only' => !$contentChanged,
        ];

        $forceNew = $options['force_new'] ?? false;
        $mergeIntoLast = $contentChanged
            && !$forceNew
            && $action === 'update'
            && !empty($record['versions'])
            && $this->shouldMergeIntoLastVersion($record['versions'], $username, $settings['group_hours']);

        if (!$contentChanged) {
            // Event-only entries always append (never merge events into content versions)
            $record['versions'][] = $entry;
        } elseif ($mergeIntoLast) {
            $lastIndex = array_key_last($record['versions']);
            $entry['id'] = $record['versions'][$lastIndex]['id'];
            $entry['created_at'] = $record['versions'][$lastIndex]['created_at'];
            $entry['diff_stats'] = $this->diff->compare(
                $this->markdownOfContentVersionBefore($record['versions'], $lastIndex) ?? '',
                $markdown
            )['stats'];
            $record['versions'][$lastIndex] = $entry;
        } else {
            $entry['diff_stats'] = $this->diff->compare($lastContentMarkdown ?? '', $markdown)['stats'];
            $record['versions'][] = $entry;
        }

        if (count($record['versions']) > $settings['max_versions']) {
            $record['versions'] = array_slice($record['versions'], -1 * $settings['max_versions']);
        }

        $record['page'] = [
            'pageid' => $pageId,
            'title' => $entry['title'],
            'url' => $entry['url'],
            'path' => $entry['path'],
            'path_without_type' => $entry['path_without_type'],
            'item_type' => $entry['item_type'],
            'status' => $entry['status'],
            'updated_at' => $isoNow,
        ];

        if ($action === 'delete') {
            $this->purgeExpiredTrashFromSettings($pluginSettings);

            $record['deleted'] = [
                'pageid' => $pageId,
                'version_id' => $entry['id'],
                'deleted_at' => $isoNow,
                'username' => $username,
                'user_label' => $entry['user_label'],
                'title' => $entry['title'],
                'url' => $entry['url'],
                'path' => $entry['path'],
                'item_type' => $entry['item_type'],
            ];
        }

        if (!$this->records->savePageRecord($pageId, $record)) {
            return [];
        }

        return $entry;
    }

    public function getPageSummariesByItem(object $item, array $metadata): array
    {
        $pageId = $this->resolvePageId($item, $metadata);
        $record = $this->records->loadPageRecord($pageId);
        $versions = [];

        $previousMarkdown = null;
        foreach ($record['versions'] as $entry) {
            $isEventOnly = $entry['event_only'] ?? false;

            if ($isEventOnly) {
                $diffStats = ['added' => 0, 'removed' => 0];
            } else {
                $diffStats = $entry['diff_stats'] ?? null;
                if (!is_array($diffStats)) {
                    // Legacy entries stored before diff stats were persisted
                    $diffStats = $this->diff->compare($previousMarkdown ?? '', $entry['markdown'] ?? '')['stats'];
                }
                $previousMarkdown = $entry['markdown'] ?? '';
            }

            $versions[] = [
                'id' => $entry['id'],
                'action' => $entry['action'],
                'created_at' => $entry['created_at'],
                'updated_at' => $entry['updated_at'] ?? $entry['created_at'],
                'username' => $entry['username'],
                'user_label' => $entry['user_label'] ?? $entry['username'],
                'status' => $entry['status'] ?? null,
                'title' => $entry['title'] ?? '',
                'url' => $entry['url'] ?? '/',
                'restorable' => $entry['restorable'] ?? true,
                'deleted_snapshot' => $entry['deleted_snapshot'] ?? false,
                'event_only' => $isEventOnly,
                'diff_stats' => $diffStats,
            ];
        }

        return [
            'pageid' => $pageId,
            'deleted' => $record['deleted'],
            'versions' => array_reverse($versions),
        ];
    }

    public function storeAssetDeletion(
        string $assetType,
        string $name,
        string $username,
        array $pluginSettings = []
    ): array {
        $settings = $this->getSettings($pluginSettings);
        $this->purgeExpiredTrashFromSettings($pluginSettings);

        return $this->assetVersions->storeDeletion(
            $assetType,
            $name,
            $username,
            $settings['max_versions'],
            $this->resolveUserLabel($username),
            $this->generateVersionId()
        );
    }

    public function storeMediaFilesDeletion(
        string $relativePath,
        string $username,
        array $pluginSettings = []
    ): array {
        $settings = $this->getSettings($pluginSettings);
        $this->purgeExpiredTrashFromSettings($pluginSettings);

        return $this->assetVersions->storeMediaFilesDeletion(
            $relativePath,
            $username,
            $settings['max_versions'],
            $this->resolveUserLabel($username),
            $this->generateVersionId()
        );
    }

    public function getVersionDetailByPageId(string $pageId, string $versionId): ?array
    {
        $record = $this->records->loadPageRecord($pageId);
        $versions = $record['versions'];
        $selectedIndex = $this->findVersionIndex($versions, $versionId);

        if ($selectedIndex === null) {
            return null;
        }

        $selected = $versions[$selectedIndex];
        $selectedContentIndex = $selected['event_only'] ?? false
            ? $this->findPreviousContentVersionIndex($versions, $selectedIndex, true)
            : $selectedIndex;
        $previousContentIndex = ($selected['event_only'] ?? false)
            ? $selectedContentIndex
            : $this->findPreviousContentVersionIndex($versions, $selectedIndex, false);

        $selectedMarkdown = $selectedContentIndex !== null
            ? (string) ($versions[$selectedContentIndex]['markdown'] ?? '')
            : '';
        $previous = $previousContentIndex !== null ? $versions[$previousContentIndex] : null;
        $diff = $this->diff->compare($previous['markdown'] ?? '', $selectedMarkdown);

        return [
            'version' => [
                'id' => $selected['id'],
                'action' => $selected['action'],
                'created_at' => $selected['created_at'],
                'updated_at' => $selected['updated_at'] ?? $selected['created_at'],
                'username' => $selected['username'],
                'user_label' => $selected['user_label'] ?? $selected['username'],
                'status' => $selected['status'] ?? null,
                'title' => $selected['title'] ?? '',
                'url' => $selected['url'] ?? '/',
                'markdown' => $selectedMarkdown,
                'metadata' => $selected['metadata'] ?? [],
                'restorable' => $selected['restorable'] ?? true,
                'deleted_snapshot' => $selected['deleted_snapshot'] ?? false,
                'event_only' => $selected['event_only'] ?? false,
            ],
            'compare_to' => [
                'label' => $previous ? ($previous['created_at'] ?? 'previous version') : 'empty document',
                'created_at' => $previous['created_at'] ?? null,
                'user_label' => $previous['user_label'] ?? $previous['username'] ?? null,
                'version_id' => $previous['id'] ?? null,
            ],
            'diff' => $diff,
        ];
    }

    private function findVersionIndex(array $versions, string $versionId): ?int
    {
        foreach ($versions as $index => $entry) {
            if (($entry['id'] ?? null) === $versionId) {
                return $index;
            }
        }

        return null;
    }

    private function markdownOfContentVersionBefore(array $versions, int $index): ?string
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (!($versions[$i]['event_only'] ?? false)) {
                return $versions[$i]['markdown'] ?? null;
            }
        }

        return null;
    }

    private function findPreviousContentVersionIndex(array $versions, int $startIndex, bool $includeStart): ?int
    {
        $index = $includeStart ? $startIndex : $startIndex - 1;

        for (; $index >= 0; $index--) {
            if (!($versions[$index]['event_only'] ?? false)) {
                return $index;
            }
        }

        return null;
    }

    public function restoreVersionToCurrentPage(
        object $item,
        array $currentMetadata,
        string $versionId,
        bool $canPublish = false,
        bool $canUnpublish = false
    ): array {
        $pageId = $this->resolvePageId($item, $currentMetadata);
        $record = $this->records->loadPageRecord($pageId);
        $version = $this->findVersion($record, $versionId);

        if (!$version) {
            return ['success' => false, 'message' => 'Version not found.'];
        }

        // Owning a page is enough to edit a draft. Publishing and unpublishing
        // are separate privileges; a contributor must not gain them by restoring.
        $mode = self::restoreWriteMode($version, $canPublish, $canUnpublish);
        if ($mode === null) {
            return ['success' => false, 'message' => 'That version has no content to restore.'];
        }

        $content = new Content();
        $markdownArray = $content->markdownTextToArray($version['markdown']);

        if ($mode === 'publish') {
            $result = $content->publishMarkdown($item, $markdownArray);
        } elseif ($mode === 'unpublish') {
            $result = $content->unpublishMarkdown($item, $markdownArray);
        } else {
            $result = $content->saveDraftMarkdown($item, $markdownArray);
        }

        if ($result !== true) {
            error_log('[versions] Restore failed for page ' . ($item->path ?? '?') . ': ' . (is_string($result) ? $result : 'unknown error'));
            return ['success' => false, 'message' => 'Version restore failed.'];
        }

        if (!empty($version['metadata'])) {
            $this->storage->updateYaml('contentFolder', '', $item->pathWithoutType . '.yaml', $version['metadata']);
        }

        return ['success' => true];
    }

    public function listDeletedEntries(array $pluginSettings = []): array
    {
        $settings = $this->getSettings($pluginSettings);
        $this->purgeExpiredTrash($settings);

        $entries = [];
        foreach ($this->records->loadAllPageRecords() as $record) {
            if (empty($record['deleted'])) {
                continue;
            }

            $deletedVersion = $this->findVersion($record, (string) ($record['deleted']['version_id'] ?? ''));
            $previewable = false;
            if (class_exists(\Plugins\preview\PreviewIntegration::class)
                && \Plugins\preview\PreviewIntegration::isAvailable()) {
                $trashPreview = \Plugins\preview\PreviewIntegration::trashPreviewResolver();
                if ($deletedVersion && $trashPreview !== null && $trashPreview->isFolderDeletion($deletedVersion)) {
                    $previewable = $trashPreview->resolveFolder(
                        $trashPreview->buildSnapshotDescriptors($deletedVersion['snapshot_files'] ?? [])
                    )['previewable'];
                } elseif ($deletedVersion) {
                    $previewable = true;
                }
            }

            $entries[] = [
                'record_type' => 'page',
                'record_id' => $record['deleted']['pageid'],
                'pageid' => $record['deleted']['pageid'],
                'version_id' => $record['deleted']['version_id'],
                'title' => $record['deleted']['title'],
                'url' => $record['deleted']['url'],
                'path' => $record['deleted']['path'],
                'item_type' => $record['deleted']['item_type'],
                'entry_kind' => TrashEntryKind::resolve($deletedVersion, 'page'),
                'deleted_at' => $record['deleted']['deleted_at'],
                'username' => $record['deleted']['username'],
                'user_label' => $record['deleted']['user_label'],
                'previewable' => $previewable,
            ];
        }

        $entries = array_merge($entries, $this->assetVersions->listDeletedEntries());

        usort($entries, static function ($a, $b) {
            return strcmp($b['deleted_at'], $a['deleted_at']);
        });

        return $entries;
    }

    /**
     * How a version may be written back.
     *
     * Null means the version has no markdown (a publish/unpublish event). Those
     * must not be restored as an empty page. Publish and unpublish are only
     * used when the caller holds that privilege; otherwise the text is saved
     * as a draft.
     */
    public static function restoreWriteMode(array $version, bool $canPublish, bool $canUnpublish): ?string
    {
        if (($version['event_only'] ?? false) || !is_string($version['markdown'] ?? null)) {
            return null;
        }

        $status = (string) ($version['status'] ?? '');
        if ($status === 'published' && $canPublish) {
            return 'publish';
        }
        if ($status === 'unpublished' && $canUnpublish) {
            return 'unpublish';
        }

        return 'draft';
    }

    public function restoreDeletedEntry(string $recordId, string $versionId, bool $force = false, string $recordType = 'page'): array
    {
        $recordType = $this->sanitizeRecordType($recordType);
        $record = $recordType === 'asset'
            ? $this->records->loadAssetRecord($recordId)
            : $this->records->loadPageRecord($recordId);
        $version = $this->findVersion($record, $versionId);

        if (!$version || empty($version['snapshot_files'])) {
            return ['success' => false, 'message' => 'Deleted version not found.'];
        }

        $activeId = (string) ($record['deleted']['version_id'] ?? '');
        if ($activeId === '' || $activeId !== $versionId) {
            return ['success' => false, 'message' => 'That version is not the active recycle-bin entry.'];
        }

        $conflicts = $this->findSnapshotConflicts($version['snapshot_files']);
        if (!$force && !empty($conflicts)) {
            return [
                'success' => false,
                'message' => 'A page or folder already exists at the original location.',
                'conflicts' => $conflicts,
            ];
        }

        // Check the whole group before reading its surviving bytes. A single
        // legacy filename can stand for live, thumbnail and original at once.
        $locations = [];
        foreach ($version['snapshot_files'] as $file) {
            if (is_string($file['snapshot_key'] ?? null)) {
                $locations[$file['snapshot_key']][] = $file['location'] ?? 'contentFolder';
            }
        }
        foreach ($locations as $group) {
            if (count($group) > 1) {
                return ['success' => false, 'message' => 'Shared snapshot for ' . implode(', ', $group)
                    . '. Regenerate the image variants or recover them from a separate backup.'];
            }
        }

        $operations = [];
        foreach ($version['snapshot_files'] as $file) {
            $filePath = str_replace('\\', '/', (string) ($file['path'] ?? ''));
            if (!$this->isValidSnapshotPath($filePath)) {
                return ['success' => false, 'message' => 'Invalid file path in snapshot.'];
            }

            $location = $file['location'] ?? 'contentFolder';
            $content = $this->assetVersions->readSnapshotFileContent($file);
            if ($content === null) {
                return ['success' => false, 'message' => 'A deleted snapshot is missing, unreadable or damaged.'];
            }

            $directory = !empty($file['directory']) ? $filePath : dirname($filePath);
            $folder = ($directory !== '.' && $directory !== '') ? $directory : '';
            $filename = !empty($file['directory']) ? null : basename($filePath);

            $operations[] = [
                'location' => $location,
                'directory' => $directory,
                'folder' => $folder,
                'filename' => $filename,
                'content' => $content,
            ];
        }

        $writtenFiles = [];
        $createdDirectories = [];

        try {
            foreach ($operations as $operation) {
                $location = $operation['location'];
                $directory = $operation['directory'];

                if ($directory !== '.' && $directory !== '' && !$this->directoryExists($location, $directory)) {
                    if (!$this->storage->createFolder($location, $directory)) {
                        throw new \RuntimeException('Failed to create restore directory.');
                    }
                    $createdDirectories[] = [
                        'location' => $location,
                        'path' => $directory,
                    ];
                }

                if ($operation['filename'] === null) {
                    continue;
                }
                $previous = $this->readOccupiedBytes($location, $operation['folder'], $operation['filename']);
                if ($previous === false) {
                    throw new \RuntimeException('Could not read the file that would be overwritten.');
                }

                $writtenFiles[] = [
                    'location' => $location,
                    'folder' => $operation['folder'],
                    'filename' => $operation['filename'],
                    'previous' => $previous,
                ];
                if (!$this->storage->writeFile($location, $operation['folder'], $operation['filename'], $operation['content'])
                    || $this->readOccupiedBytes($location, $operation['folder'], $operation['filename']) !== $operation['content']) {
                    throw new \RuntimeException('Failed to write restored file.');
                }
            }

            $record['deleted'] = null;
            if ($recordType === 'asset') {
                $saved = $this->removeAssetVersion($recordId, $versionId, $record);
            } else {
                $saved = $this->records->savePageRecord($recordId, $record);
            }
            if (!$saved) {
                throw new \RuntimeException('Failed to update recycle bin.');
            }
        } catch (\Throwable $e) {
            $this->rollbackRestoreFiles($writtenFiles, $createdDirectories);
            return ['success' => false, 'message' => 'Deleted version could not be restored completely.'];
        }

        return ['success' => true];
    }

    public function deleteTrashEntry(string $recordId, string $recordType = 'page'): bool
    {
        return $this->records->deleteTrashEntry($recordId, $this->sanitizeRecordType($recordType));
    }

    public function pruneAssetVersions(string $recordId, int $limit): void
    {
        $this->assetVersions->prune($recordId, $limit);
    }

    /**
     * Undo a single asset trash snapshot (e.g. when the wrapped delete request
     * failed) without destroying older versions of the same record.
     */
    public function rollbackAssetTrashEntry(string $recordId, string $versionId, ?array $previousDeleted = null): void
    {
        $record = $this->records->loadAssetRecord($recordId);
        $record['deleted'] = $previousDeleted;
        if (!$this->removeAssetVersion($recordId, $versionId, $record)) {
            error_log('[versions] Failed to roll back asset record ' . $recordId);
        }
    }

    private function removeAssetVersion(string $recordId, string $versionId, array $record): bool
    {
        $record['versions'] = array_values(array_filter(
            $record['versions'],
            static fn ($version) => ($version['id'] ?? null) !== $versionId
        ));
        if (empty($record['versions']) && $record['deleted'] === null) {
            return $this->records->deleteTrashEntry($recordId, 'asset');
        }
        if (!$this->records->saveAssetRecord($recordId, $record)) {
            return false;
        }
        $this->assetVersions->cleanupVersionSnapshots($recordId, $versionId);
        return true;
    }

    public function emptyTrash(array $pluginSettings = []): array
    {
        $deleted = 0;
        foreach ($this->listDeletedEntries($pluginSettings) as $entry) {
            if ($this->deleteTrashEntry($entry['record_id'], $entry['record_type'] ?? 'page')) {
                $deleted++;
            }
        }

        return ['deleted' => $deleted];
    }

    private function purgeExpiredTrashFromSettings(array $pluginSettings = []): void
    {
        $this->purgeExpiredTrash($this->getSettings($pluginSettings));
    }

    public function purgeExpiredTrash(array $settings): int
    {
        $deleted = 0;
        $retentionDays = $settings['retention_days'];
        $threshold = strtotime('-' . $retentionDays . ' days');

        foreach ($this->records->loadAllRecords() as $record) {
            if (empty($record['deleted']['deleted_at'])) {
                continue;
            }

            $deletedTime = strtotime($record['deleted']['deleted_at']);
            if ($deletedTime === false || $deletedTime > $threshold) {
                continue;
            }

            $recordId = $record['deleted']['record_id'] ?? $record['deleted']['pageid'] ?? null;
            $recordType = $record['deleted']['record_type'] ?? 'page';
            if ($recordId && $this->deleteTrashEntry($recordId, $recordType)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    public function createSnapshotFiles(object $item): array
    {
        return $this->snapshots->createSnapshotFiles($item);
    }

    public function getTrashVersionDetail(string $recordId, string $versionId, string $recordType = 'page'): ?array
    {
        $recordType = $this->sanitizeRecordType($recordType);
        if ($recordType === 'asset') {
            return $this->assetVersions->getVersionDetail($recordId, $versionId);
        }

        $detail = $this->getVersionDetailByPageId($recordId, $versionId);
        if (!$detail) {
            return null;
        }

        $record = $this->records->loadPageRecord($recordId);
        $version = $this->findVersion($record, $versionId);
        if (!$version) {
            return $detail;
        }

        return $this->applyTrashPreviewMeta($detail, $version);
    }

    private function applyTrashPreviewMeta(array $detail, array $version): array
    {
        if (!class_exists(\Plugins\preview\PreviewIntegration::class)
            || !\Plugins\preview\PreviewIntegration::isAvailable()
            || !isset($detail['version']) || !is_array($detail['version'])) {
            $detail['version']['previewable'] = false;

            return $detail;
        }

        $trashPreview = \Plugins\preview\PreviewIntegration::trashPreviewResolver();
        if ($trashPreview === null) {
            $detail['version']['previewable'] = false;

            return $detail;
        }

        if ($trashPreview->isFolderDeletion($version)) {
            $preview = $trashPreview->resolveFolder(
                $trashPreview->buildSnapshotDescriptors($version['snapshot_files'] ?? [])
            );
            $detail['version']['previewable'] = $preview['previewable'];
            $detail['version']['preview_kind'] = $preview['kind'] ?? null;
            $detail['version']['preview_files'] = $preview['files'] ?? null;
            $detail['version']['preview_file_count'] = $preview['file_count'] ?? null;

            if ($preview['previewable'] ?? false) {
                $detail['version']['markdown'] = sprintf(
                    '%d file(s) captured in this folder snapshot.',
                    $preview['file_count'] ?? count($preview['files'] ?? [])
                );
            }

            return $detail;
        }

        $detail['version']['previewable'] = true;
        $detail['version']['preview_kind'] = 'page';

        return $detail;
    }

    public function createTrashDownloadPackage(string $recordId, string $versionId, string $recordType = 'page'): ?array
    {
        $recordType = $this->sanitizeRecordType($recordType);
        $record = $recordType === 'asset'
            ? $this->records->loadAssetRecord($recordId)
            : $this->records->loadPageRecord($recordId);
        $version = $this->findVersion($record, $versionId);

        return $version ? $this->downloads->createPackage($recordId, $recordType, $version) : null;
    }

    public function createTrashPreviewFile(string $recordId, string $versionId): ?array
    {
        $record = $this->records->loadAssetRecord($recordId);
        $version = $this->findVersion($record, $versionId);

        return $version ? $this->downloads->createPreviewFile($version) : null;
    }

    public function readCurrentMarkdown(object $item): string
    {
        $content = new Content();
        $markdownArray = $content->getDraftMarkdown($item);

        return $content->markdownArrayToText($markdownArray);
    }

    private function findVersion(array $record, string $versionId): ?array
    {
        foreach ($record['versions'] as $version) {
            if (($version['id'] ?? null) === $versionId) {
                return $version;
            }
        }

        return null;
    }

    private function resolvePageId(object $item, array $metadata): string
    {
        if (!empty($metadata['meta']['pageid'])) {
            return (string) $metadata['meta']['pageid'];
        }

        return sha1(($item->pathWithoutType ?? $item->path ?? 'unknown') . '|' . ($item->urlRelWoF ?? '/'));
    }

    private function resolveTitle(object $item, array $metadata): string
    {
        $title = $metadata['meta']['title'] ?? null;
        if (is_string($title) && trim($title) !== '') {
            return trim($title);
        }

        $navtitle = $metadata['meta']['navtitle'] ?? null;
        if (is_string($navtitle) && trim($navtitle) !== '') {
            return trim($navtitle);
        }

        return $item->name ?? $item->slug ?? 'Untitled';
    }

    private function resolveUserLabel(string $username): string
    {
        $user = new User();
        if ($user->setUser($username)) {
            $fullName = $user->getFullName();
            if ($fullName) {
                return $fullName . ' (' . $username . ')';
            }
        }

        return $username;
    }

    /**
     * Bytes already at the destination, or null when the path is new.
     * False means the existing file could not be read, so the restore must stop.
     */
    private function readOccupiedBytes(string $location, string $folder, string $filename): string|false|null
    {
        $relative = ($folder !== '' && $folder !== '.')
            ? $folder . '/' . $filename
            : $filename;
        $path = $this->resolveStoragePath($location, $relative);
        if ($path === null || !is_file($path)) {
            return null;
        }

        $bytes = file_get_contents($path);

        return $bytes === false ? false : $bytes;
    }

    private function rollbackRestoreFiles(array $writtenFiles, array $createdDirectories): void
    {
        foreach (array_reverse($writtenFiles) as $file) {
            if (is_string($file['previous'] ?? null)) {
                $this->storage->writeFile($file['location'], $file['folder'], $file['filename'], $file['previous']);
                continue;
            }

            $this->storage->deleteFile($file['location'], $file['folder'], $file['filename']);
        }

        foreach (array_reverse($createdDirectories) as $directory) {
            $this->removeDirectoryIfEmpty($directory['location'], $directory['path']);
        }
    }

    private function directoryExists(string $location, string $path): bool
    {
        $fullPath = $this->resolveStoragePath($location, $path);
        return $fullPath !== null && is_dir($fullPath);
    }

    private function removeDirectoryIfEmpty(string $location, string $path): void
    {
        $fullPath = $this->resolveStoragePath($location, $path);
        if ($fullPath === null || !is_dir($fullPath)) {
            return;
        }

        @rmdir($fullPath);
    }

    private function resolveStoragePath(string $location, string $path = ''): ?string
    {
        $basePath = $this->storage->getFolderPath($location);
        if (!is_string($basePath) || $basePath === '') {
            return null;
        }

        $trimmedPath = trim(str_replace('/', DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        $resolvedBasePath = rtrim($basePath, DIRECTORY_SEPARATOR);

        return $trimmedPath === ''
            ? $resolvedBasePath
            : $resolvedBasePath . DIRECTORY_SEPARATOR . $trimmedPath;
    }

    private function findSnapshotConflicts(array $snapshotFiles): array
    {
        return $this->snapshots->findSnapshotConflicts($snapshotFiles);
    }

    private function shouldMergeIntoLastVersion(array $versions, string $username, int $groupHours): bool
    {
        $last = end($versions);
        if (!$last) {
            return false;
        }

        if (($last['action'] ?? null) !== 'update') {
            return false;
        }

        if (($last['username'] ?? null) !== $username) {
            return false;
        }

        $lastTimestamp = (int) ($last['updated_at'] ? strtotime($last['updated_at']) : strtotime($last['created_at'] ?? 'now'));
        if (!$lastTimestamp) {
            return false;
        }

        return (time() - $lastTimestamp) < ($groupHours * 3600);
    }

    private function generateVersionId(): string
    {
        return 'version_' . bin2hex(random_bytes(12));
    }

    private function isValidSnapshotPath(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        // Reject null bytes
        if (strpos($path, "\0") !== false) {
            return false;
        }

        // Reject absolute paths
        if (str_starts_with($path, '/')) {
            return false;
        }

        // Reject path traversal segments
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function sanitizeRecordType(string $recordType): string
    {
        return $recordType === 'asset' ? 'asset' : 'page';
    }

    private function sanitizeInteger($value, int $min, int $max, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        $value = (int) $value;
        if ($value < $min) {
            return $min;
        }
        if ($value > $max) {
            return $max;
        }

        return $value;
    }

}
