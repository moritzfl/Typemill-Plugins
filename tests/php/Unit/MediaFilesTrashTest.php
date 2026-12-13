<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Plugins\versions\Models\AssetVersionStore;
use Plugins\versions\Models\LineDiff;
use Plugins\versions\Models\VersionRecordRepository;
use Plugins\versions\Models\VersionStore;
use Plugins\versions\Models\ExportOptions;
use Plugins\versions\Models\PageSnapshotService;
use Plugins\versions\Models\SnapshotTooLargeException;
use Typemill\Models\StorageWrapper;

class MediaFilesTrashTest extends TestCase
{
    private string $fileRoot = '';
    private string $dataRoot = '';

    protected function tearDown(): void
    {
        if ($this->fileRoot !== '' && is_dir(dirname($this->fileRoot))) {
            $this->removeDir(dirname($this->fileRoot));
        }
    }

    public function testStoreMediaFilesDeletionSnapshotsNestedFile(): void
    {
        $this->setUpRoots();
        $target = $this->fileRoot . '/docs/readme.txt';
        mkdir(dirname($target), 0775, true);
        file_put_contents($target, 'hello trash');

        $store = $this->makeStore();
        $result = $store->storeMediaFilesDeletion('docs/readme.txt', 'admin', 10, 'Admin', 'version_test123');

        $this->assertTrue($result['success']);
        $entries = $store->listDeletedEntries();
        $this->assertCount(1, $entries);
        $this->assertStringContainsString('docs/readme.txt', $entries[0]['path']);
        $this->assertStringContainsString('media/files/docs/readme.txt', $entries[0]['url']);
        $this->assertTrue($entries[0]['previewable']);
        $detail = $store->getVersionDetail((string) $result['record_id'], (string) $result['version_id']);
        $this->assertNotNull($detail);
        $this->assertSame('text', $detail['version']['preview_kind']);
        $this->assertSame('readme.txt', $detail['version']['preview_filename']);
        $this->assertStringContainsString('hello trash', $detail['version']['markdown']);
    }

    public function testStoreMediaFilesDeletionSnapshotsFolder(): void
    {
        $this->setUpRoots();
        mkdir($this->fileRoot . '/bundle/sub', 0775, true);
        file_put_contents($this->fileRoot . '/bundle/a.txt', 'a');
        file_put_contents($this->fileRoot . '/bundle/sub/b.txt', 'b');

        $store = $this->makeStore();
        $result = $store->storeMediaFilesDeletion('bundle', 'admin', 10, 'Admin', 'version_folder1');

        $this->assertTrue($result['success']);

        $entries = $store->listDeletedEntries();
        $detail = $store->getVersionDetail((string) $result['record_id'], (string) $result['version_id']);
        $this->assertNotNull($detail);
        $record = $this->loadRecord((string) $result['record_id']);
        $version = $record['versions'][0];
        $this->assertCount(2, $version['snapshot_files']);
        $this->assertSame('folder', $version['metadata']['element_type']);
        $this->assertTrue($entries[0]['previewable'] ?? false);
        $this->assertSame('folder', $detail['version']['preview_kind']);
        $this->assertSame(2, $detail['version']['preview_file_count']);
        $this->assertSame('bundle/a.txt', $detail['version']['preview_files'][0]['path']);
        $this->assertSame('bundle/sub/b.txt', $detail['version']['preview_files'][1]['path']);
    }

    public function testRejectsInvalidPath(): void
    {
        $this->setUpRoots();
        $store = $this->makeStore();
        $result = $store->storeMediaFilesDeletion('../secret', 'admin', 10, 'Admin', 'version_bad1');

        $this->assertFalse($result['success']);
    }

    public function testImageVariantsRoundTripThroughRelocatedExport(): void
    {
        if (!class_exists(\ZipArchive::class)) { self::markTestSkipped('ZIP required'); }
        $this->setUpRoots();
        $source = new TestFileFolderStorage($this->fileRoot, $this->dataRoot);
        $images = ['liveFolder' => 'LIVE', 'thumbsFolder' => 'THUMB', 'originalFolder' => "ORIGINAL\xff"];
        foreach ($images as $folder => $bytes) {
            $source->writeFile($folder, '', 'same.jpg', $bytes);
        }
        $result = $this->makeStore()->storeDeletion('image', 'same.jpg', 'admin', 1, 'Admin', 'version_img');
        self::assertTrue($result['success']);
        $export = (new VersionStore($source))->exportAllHistory(new ExportOptions([], true));
        $new = dirname($this->fileRoot) . '/restored';
        mkdir($new);
        file_put_contents("$new/backup.zip", $export['content']);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$new/backup.zip"));
        self::assertSame($zip->numFiles - 1, json_decode($zip->getFromName('manifest.json'), true)['total_files']);
        $zip->extractTo("$new/data");
        $zip->close();
        $this->removeDir($this->dataRoot);
        $target = new TestFileFolderStorage("$new/files", "$new/data");
        $restore = (new VersionStore($target))->restoreDeletedEntry($result['record_id'], 'version_img', false, 'asset');
        self::assertTrue($restore['success']);
        foreach ($images as $folder => $bytes) {
            self::assertSame($bytes, $target->getFile($folder, '', 'same.jpg'));
        }
    }

    public function testLegacyPathsRebaseAndCollisionsFailClosed(): void
    {
        $this->setUpRoots();
        $storage = new TestFileFolderStorage($this->fileRoot, $this->dataRoot);
        $repo = new VersionRecordRepository($storage);
        $store = new VersionStore($storage);
        $storage->writeFile('dataFolder', 'versions/snapshots/legacy/v1', 'a.jpg', 'original');
        $file = ['path' => 'a.jpg', 'snapshot_path' => '/old/versions/snapshots/legacy/v1/a.jpg'];
        $record = ['versions' => [['id' => 'v1', 'snapshot_files' => [
            $file + ['location' => 'liveFolder'], $file + ['location' => 'thumbsFolder'], $file + ['location' => 'originalFolder'],
        ]]], 'deleted' => ['version_id' => 'v1']];
        self::assertTrue($repo->saveAssetRecord('legacy', $record));
        $restore = $store->restoreDeletedEntry('legacy', 'v1', true, 'asset');
        self::assertFalse($restore['success']);
        self::assertStringContainsString('liveFolder, thumbsFolder, originalFolder', $restore['message']);
        self::assertFalse($storage->checkFile('liveFolder', '', 'a.jpg'));
        $record['versions'][0]['snapshot_files'] = [$file + ['location' => 'originalFolder', 'size' => 8]];
        self::assertTrue($repo->saveAssetRecord('legacy', $record));
        $storage->writeFile('dataFolder', 'versions/snapshots/legacy/v1', 'a.jpg', 'short');
        self::assertFalse($store->restoreDeletedEntry('legacy', 'v1', false, 'asset')['success']);
        $storage->writeFile('dataFolder', 'versions/snapshots/legacy/v1', 'a.jpg', 'original');
        self::assertTrue($store->restoreDeletedEntry('legacy', 'v1', false, 'asset')['success']);
        self::assertSame('original', $storage->getFile('originalFolder', '', 'a.jpg'));
    }

    public function testOneFileAndEmptyFoldersRemainFolders(): void
    {
        $this->setUpRoots();
        $storage = new TestFileFolderStorage($this->fileRoot, $this->dataRoot);
        $store = new VersionStore($storage);
        $storage->writeFile('fileFolder', 'bundle/sub', 'one.txt', 'one');
        $storage->createFolder('fileFolder', 'empty');
        foreach (['bundle' => 'bundle/sub/one.txt', 'empty' => 'empty/'] as $folder => $member) {
            $result = $this->makeStore()->storeMediaFilesDeletion($folder, 'admin', 1, 'Admin', 'v1');
            $id = $result['record_id'];
            $this->removeDir("$this->fileRoot/$folder");
            $download = $store->createTrashDownloadPackage($id, 'v1', 'asset');
            self::assertSame('application/zip', $download['mime_type']);
            self::assertStringContainsString($member, $download['content']);
            self::assertTrue($store->restoreDeletedEntry($id, 'v1', false, 'asset')['success']);
            self::assertDirectoryExists("$this->fileRoot/$folder");
        }
        self::assertSame('one', $storage->getFile('fileFolder', 'bundle/sub', 'one.txt'));
    }

    public function testIncompleteFolderCannotOverwriteOrConsumeTrash(): void
    {
        $this->setUpRoots();
        $storage = new TestFileFolderStorage($this->fileRoot, $this->dataRoot);
        $storage->writeFile('fileFolder', 'bundle', 'empty', '');
        $storage->writeFile('fileFolder', 'bundle/sub', 'photo', 'old');
        $result = $this->makeStore()->storeMediaFilesDeletion('bundle', 'admin', 1, 'Admin', 'version_folder');
        $id = $result['record_id'];
        $store = new VersionStore($storage);
        $download = $store->createTrashDownloadPackage($id, 'version_folder', 'asset');
        self::assertSame('application/zip', $download['mime_type']);
        self::assertStringContainsString('bundle/empty', $download['content']);
        self::assertStringContainsString('bundle/sub/photo', $download['content']);
        $storage->writeFile('fileFolder', 'bundle', 'empty', 'keep');
        $path = "$this->dataRoot/versions/snapshots/$id/version_folder/fileFolder/bundle/sub/photo";
        unlink($path);
        self::assertFalse($store->restoreDeletedEntry($id, 'version_folder', true, 'asset')['success']);
        self::assertNull($store->createTrashDownloadPackage($id, 'version_folder', 'asset'));
        self::assertNull($store->exportAllHistory(new ExportOptions([], true)));
        self::assertNotNull($store->exportAllHistory(new ExportOptions([], false)));
        file_put_contents($path, 'bad');
        self::assertNull($store->exportAllHistory(new ExportOptions([], true)));
        self::assertFalse($store->restoreDeletedEntry($id, 'version_folder', true, 'asset')['success']);
        self::assertSame('keep', $storage->getFile('fileFolder', 'bundle', 'empty'));
        file_put_contents($path, 'old');
        self::assertTrue($store->restoreDeletedEntry($id, 'version_folder', true, 'asset')['success']);
        self::assertSame('', $storage->getFile('fileFolder', 'bundle', 'empty'));
    }

    public function testRollbackAtRetentionLimitKeepsPreviousPayload(): void
    {
        $this->setUpRoots();
        $storage = new TestFileFolderStorage($this->fileRoot, $this->dataRoot);
        $assets = $this->makeStore();
        $store = new VersionStore($storage);
        $storage->writeFile('fileFolder', '', 'same.txt', 'first');
        $assets->storeMediaFilesDeletion('same.txt', 'admin', 1, 'Admin', 'version_old');
        $storage->writeFile('fileFolder', '', 'same.txt', 'second');
        $new = $assets->storeMediaFilesDeletion('same.txt', 'admin', 1, 'Admin', 'version_new');
        $store->rollbackAssetTrashEntry($new['record_id'], 'version_new', $new['previous_deleted']);
        self::assertTrue($store->restoreDeletedEntry($new['record_id'], 'version_old', true, 'asset')['success']);
        self::assertSame('first', $storage->getFile('fileFolder', '', 'same.txt'));
    }

    public function testFailedRecordRemovalRollsBackForcedRestoreAndAllowsRetry(): void
    {
        $this->setUpRoots();
        $storage = new class($this->fileRoot, $this->dataRoot) extends TestFileFolderStorage {
            public bool $fail = true;
            public function deleteFile(string $location, string $folder, string $filename): bool
            {
                if ($location === 'dataFolder' && $this->fail) {
                    return false;
                }
                return parent::deleteFile($location, $folder, $filename);
            }
        };
        $storage->writeFile('fileFolder', 'bundle', 'one.txt', 'first');
        $storage->writeFile('fileFolder', 'bundle', 'two.txt', 'second');
        $result = $this->makeStore()->storeMediaFilesDeletion('bundle', 'admin', 1, 'Admin', 'v1');
        $id = $result['record_id'];
        $storage->writeFile('fileFolder', 'bundle', 'one.txt', 'replacement');
        $storage->deleteFile('fileFolder', 'bundle', 'two.txt');
        $store = new VersionStore($storage);
        self::assertFalse($store->restoreDeletedEntry($id, 'v1', true, 'asset')['success']);
        self::assertSame('replacement', $storage->getFile('fileFolder', 'bundle', 'one.txt'));
        self::assertFalse($storage->checkFile('fileFolder', 'bundle', 'two.txt'));
        $storage->fail = false;
        self::assertTrue($store->restoreDeletedEntry($id, 'v1', true, 'asset')['success']);
        self::assertSame('first', $storage->getFile('fileFolder', 'bundle', 'one.txt'));
        self::assertSame('second', $storage->getFile('fileFolder', 'bundle', 'two.txt'));
    }

    public function testAbortedCaptureLeavesNoCopies(): void
    {
        $this->setUpRoots();
        $storage = new TestFileFolderStorage($this->fileRoot, $this->dataRoot);
        $records = new class($storage) extends VersionRecordRepository {
            public function saveAssetRecord(string $recordId, array $record): bool { return false; }
        };
        $assets = new AssetVersionStore($storage, $records, new LineDiff());
        $storage->writeFile('fileFolder', '', 'keep.txt', 'data');
        self::assertFalse($assets->storeDeletion('file', 'keep.txt', 'admin', 1, 'Admin', 'version_bad')['success']);
        self::assertSame([], glob("$this->dataRoot/versions/snapshots/*"));
        for ($i = 0; $i <= 500; $i++) {
            $storage->writeFile('fileFolder', 'large', "$i.txt", 'x');
        }
        try {
            $assets->storeMediaFilesDeletion('large', 'admin', 1, 'Admin', 'version_large');
            self::fail('Oversize snapshot accepted');
        } catch (SnapshotTooLargeException) {
            self::assertSame([], glob("$this->dataRoot/versions/snapshots/*"));
        }
    }

    public function testBinaryFolderRoundTripAndFailedEncodingPreserveHistory(): void
    {
        $this->setUpRoots();
        $storage = new TestFileFolderStorage($this->fileRoot, $this->dataRoot);
        $storage->writeFile('contentFolder', 'news', 'asset.png', "\x89PNG");
        $snapshot = (new PageSnapshotService($storage))->snapshotFolderFiles('news');
        $repo = new VersionRecordRepository($storage);
        $record = ['versions' => [['id' => 'v1', 'snapshot_files' => $snapshot]], 'deleted' => ['version_id' => 'v1']];
        self::assertTrue($repo->savePageRecord('abc', $record));
        self::assertFalse($repo->savePageRecord('abc', $record + ['bad' => "\xff"]));
        $storage->deleteFile('contentFolder', 'news', 'asset.png');
        self::assertTrue((new VersionStore($storage))->restoreDeletedEntry('abc', 'v1')['success']);
        self::assertSame("\x89PNG", $storage->getFile('contentFolder', 'news', 'asset.png'));
    }

    private function setUpRoots(): void
    {
        $base = sys_get_temp_dir() . '/tm_media_trash_' . uniqid('', true);
        $this->fileRoot = $base . '/files';
        $this->dataRoot = $base . '/data';
        mkdir($this->fileRoot, 0775, true);
        mkdir($this->dataRoot . '/versions/assets', 0775, true);
        mkdir($this->dataRoot . '/versions/snapshots', 0775, true);
    }

    private function makeStore(): AssetVersionStore
    {
        $storage = new TestFileFolderStorage($this->fileRoot, $this->dataRoot);
        $records = new VersionRecordRepository($storage, 'versions');

        return new AssetVersionStore($storage, $records, new LineDiff());
    }

    private function loadRecord(string $recordId): array
    {
        $path = $this->dataRoot . '/versions/assets/' . $recordId . '.json';
        $raw = file_get_contents($path);
        $this->assertNotFalse($raw);

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    private function removeDir(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}

class TestFileFolderStorage extends StorageWrapper
{
    public function __construct(private string $fileRoot, private string $dataRoot)
    {
        parent::__construct('\Typemill\Models\Storage');
    }

    public function createFolder(string $location, string $path): bool
    {
        $full = rtrim($this->getFolderPath($location), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
        if (is_dir($full)) {
            return true;
        }

        return mkdir($full, 0775, true);
    }

    public function getFolderPath(string $location, string $sub = ''): string
    {
        $base = match ($location) {
            'fileFolder' => $this->fileRoot,
            'dataFolder' => $this->dataRoot,
            default => dirname($this->fileRoot) . '/' . $location,
        };

        if ($sub !== '') {
            $base .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sub);
        }

        return rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    public function writeFile(string $location, string $folder, string $filename, string $content): bool
    {
        $dir = rtrim($this->getFolderPath($location), DIRECTORY_SEPARATOR);
        if ($folder !== '') {
            $dir .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder);
        }
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            return false;
        }

        return file_put_contents($dir . DIRECTORY_SEPARATOR . $filename, $content) !== false;
    }

    public function getFile(string $location, string $folder, string $filename): string|false
    {
        $dir = rtrim($this->getFolderPath($location), DIRECTORY_SEPARATOR);
        if ($folder !== '') {
            $dir .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder);
        }
        $path = $dir . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path)) {
            return false;
        }

        $content = file_get_contents($path);

        return $content === false ? false : $content;
    }

    public function checkFile(string $location, string $folder, string $filename): bool
    {
        $dir = rtrim($this->getFolderPath($location), DIRECTORY_SEPARATOR);
        if ($folder !== '') {
            $dir .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder);
        }

        return is_file($dir . DIRECTORY_SEPARATOR . $filename);
    }

    public function deleteFile(string $location, string $folder, string $filename): bool
    {
        return unlink($this->getFolderPath($location, $folder) . $filename);
    }
}
