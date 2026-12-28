<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || is_dir('/run/secrets/shinede')
    || ($argv[1] ?? '') !== 'pgsql'
    || !preg_match('/^wb_test_[a-f0-9]{12}$/D', $argv[2] ?? '')
    || !filter_var($argv[3] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 10000, 'max_range' => 65535]])
    || !isset($argv[4])) {
    throw new RuntimeException('Requires a disposable local PostgreSQL database.');
}
$cfg = ['DB_TYPE' => $argv[1], 'DB_NAME' => $argv[2], 'DB_HOST' => '127.0.0.1',
        'DB_PORT' => $argv[3], 'DB_USER' => $argv[4], 'DB_PASS' => getenv('WB_TEST_PASSWORD') ?: ''];
foreach ($cfg as $key => $value) {
    putenv("BOX_$key=$value");
}

$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $argv[2];
$files = $root . DIRECTORY_SEPARATOR . 'files';
$state = $root . DIRECTORY_SEPARATOR . 'state';
$check(mkdir($root, 0700) && mkdir($files, 0700) && mkdir($state, 0700), 'Fresh private fixture');
putenv("UPLOAD_DIR=$files");
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../services/BoxFileService.php';
require_once __DIR__ . '/../tools/prune-trash.php';

$db = db();
$db->exec("SET lock_timeout = '2s'");
$service = new BoxFileService($db);
$auth = ['user' => ['id' => 1]];
$upload = static function (string $body) use ($files, $service, $auth, $check): array {
    $tmp = tempnam($files, 'fixture');
    $check($tmp !== false && file_put_contents($tmp, $body) === strlen($body), 'Write fixture');
    $file = $service->finishUpload($tmp, 'test.txt', strlen($body), $auth, random_public_id());
    return [$file['id'], $service->physicalPath($file)];
};
$age = static function (int $id) use ($db, $check): void {
    $stmt = $db->prepare("UPDATE box_files SET deleted_at = CURRENT_TIMESTAMP - INTERVAL '31 days'
                          WHERE id = ? AND deleted_at IS NOT NULL");
    $stmt->execute([$id]);
    $check($stmt->rowCount() === 1, 'Age trashed file');
};
$counts = static function (int $id) use ($db): array {
    $stmt = $db->prepare('SELECT (SELECT COUNT(*) FROM box_files WHERE id = ?),
                                 (SELECT COUNT(*) FROM box_shares WHERE file_id = ?),
                                 (SELECT COUNT(*) FROM box_download_events WHERE file_id = ?)');
    $stmt->execute([$id, $id, $id]);
    return array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
};
$run = static fn(bool $apply): array => (new BoxTrashPurge($db, $files, $state))->run($apply);

[$active, $activePath] = $upload('active');
[$recent, $recentPath] = $upload('recent');
$service->deleteFile($recent);
[$again, $againPath] = $upload('restored');
$service->deleteFile($again);
$age($again);
$service->restoreFile($again);
$service->deleteFile($again);

[$old, $oldPath] = $upload('expired');
$share = $service->createShare($old, [], $auth);
$service->recordDownload($service->getDownloadFileByShare($share['token']));
$service->deleteFile($old);
$age($old);
$check($counts($old) === [1, 1, 1], 'Fixture includes a share and a download event');
$preview = $run(false);
$check($preview['eligible'] === 1 && $preview['removed'] === 0 && $preview['errors'] === 0
    && $counts($old) === [1, 1, 1] && file_get_contents($oldPath) === 'expired', 'Read-only preview');

$other = ShinedeDatabase::connect('box', $cfg);
$other->beginTransaction();
try {
    $lock = $other->prepare('SELECT id FROM box_files WHERE id = ? FOR UPDATE');
    $lock->execute([$old]);
    $check((int)$lock->fetchColumn() === $old, 'Concurrent row lock');
    $busy = $run(true);
    $check($busy['removed'] === 0 && $busy['errors'] === 0 && $counts($old) === [1, 1, 1]
        && file_get_contents($oldPath) === 'expired', 'Skip locked row without touching the file');
} finally {
    $other->rollBack();
}

$result = $run(true);
clearstatcache();
$check($result['removed'] === 1 && $result['removed_bytes'] === strlen('expired') && $result['errors'] === 0
    && $counts($old) === [0, 0, 0] && !file_exists($oldPath), 'Purge expired file and cascade');
$repeat = $run(true);
$check($repeat['eligible'] === 0 && $repeat['removed'] === 0 && $repeat['removed_bytes'] === 0
    && $repeat['errors'] === 0, 'Idempotent purge');
$check($service->getFileById($active)['id'] === $active && file_get_contents($activePath) === 'active', 'Active preserved');
$trash = array_column($service->listFiles(true), 'id');
$check(in_array($recent, $trash, true) && file_get_contents($recentPath) === 'recent', 'Recent trash preserved');
$check(in_array($again, $trash, true) && file_get_contents($againPath) === 'restored', 'Re-trashing resets retention');

// Interrupted immediately before and immediately after the catalog commit.
$job = new BoxTrashPurge($db, $files, $state);
$identity = new ReflectionMethod($job, 'identity');
$record = new ReflectionMethod($job, 'record');
$ticket = static function (int $id, string $path) use ($state, $job, $identity, $record): void {
    $record->invoke($job, $state . DIRECTORY_SEPARATOR . $id . '.json',
        basename($path), $identity->invoke($job, $path));
};
$ticket($active, $activePath);
[$orphan, $orphanPath] = $upload('reclaim');
$service->deleteFile($orphan);
$age($orphan);
$ticket($orphan, $orphanPath);
$db->exec("DELETE FROM box_files WHERE id = " . (int)$orphan);
$check($run(false)['pending'] === 2 && is_file($orphanPath), 'Preview leaves receipts alone');
$recovered = $run(true);
$check($recovered['recovered'] === 2 && $recovered['errors'] === 0 && $recovered['removed'] === 1
    && is_file($activePath) && !is_file($orphanPath), 'Only the committed delete may be completed');

// A 100 GiB transfer can start, but one extra byte must be refused before writing its first block.
require_once __DIR__ . '/../services/ChunkUploadService.php';
$chunkService = new ChunkUploadService($service);
$accept = new ReflectionMethod($chunkService, 'acceptPart');
$limit = 100 * 1024 * 1024 * 1024;
$MAX_FILE_MB = 102400;
$block = str_repeat('x', 1048576);
$first = $root . DIRECTORY_SEPARATOR . 'chunk';
file_put_contents($first, $block);
$data = ['name' => 'modpack.zip', 'upload' => bin2hex(random_bytes(16)), 'offset' => 0,
    'total' => (string)$limit, 'sha256' => hash('sha256', $block)];
$ack = $accept->invoke($chunkService, $data, $first, $auth);
$check($ack['offset'] === strlen($block), '100 GiB accepted');
$data['total'] = (string)($limit + 1);
$rejected = false;
try {
    $accept->invoke($chunkService, $data, $first, $auth);
} catch (InvalidArgumentException) {
    $rejected = true;
}
$check($rejected, '100 GiB plus one byte rejected');
echo "Box recovery and 100 GiB declaration boundary OK\n";

[$bad, $badPath] = $upload('original');
$service->deleteFile($bad);
$age($bad);
$check(file_put_contents($badPath, 'short') === 5, 'Simulate size mismatch');
clearstatcache();
$failed = $run(true);
$check($failed['errors'] >= 1 && $failed['removed'] === 0 && $counts($bad) === [1, 0, 0]
    && file_get_contents($badPath) === 'short', 'Refuse mismatched file without data loss');
echo "Box trash retention, preview, row lock, cascade, idempotence and size mismatch OK\n";
