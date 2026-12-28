<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || is_dir('/run/secrets/shinede')
    || !in_array($argv[1] ?? '', ['mysql', 'pgsql'], true)
    || !preg_match('/^wb_test_[a-f0-9]{12}$/D', $argv[2] ?? '')
    || (int)($argv[3] ?? 0) < 10000 || !isset($argv[4])) {
    throw new RuntimeException('Requires a disposable local database.');
}
foreach (['TYPE' => $argv[1], 'NAME' => $argv[2], 'HOST' => '127.0.0.1', 'PORT' => $argv[3],
          'USER' => $argv[4], 'PASS' => getenv('WB_TEST_PASSWORD') ?: ''] as $key => $value) {
    putenv("BOX_DB_$key=$value");
}
function expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $argv[2] . DIRECTORY_SEPARATOR . 'files';
putenv("UPLOAD_DIR=$dir");
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../services/BoxFileService.php';
$db = db();
$service = new BoxFileService($db);
$auth = ['user' => ['id' => 1]];
function rejects(callable $action): void
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Expected rejection');
}
$input = tempnam($dir, 'tmp');
file_put_contents($input, 'abc');
$file = $service->finishUpload($input, 'tést.txt', 3, $auth, random_public_id());
$id = $file['id'];
$path = $service->physicalPath($file);
expect(count($service->listFiles()) === 1, 'List');
$share = $service->createShare($id, ['max_downloads' => 1], $auth);
$listing = $service->listing();
expect($listing['stats'] === $service->stats() && $listing['stats']['total_size'] === 3
    && $listing['stats']['active_share_count'] === 1, 'Active listing aggregate');
$request = $service->getDownloadFileByShare($share['token']);
$service->recordDownload($request);
rejects(fn() => $service->recordDownload($request));
expect($service->stats()['total_downloads'] === 1, 'Download count rollback');
expect($service->listing()['stats'] === $service->stats()
    && $service->listing()['stats']['active_share_count'] === 0, 'Exhausted link omitted from aggregate');
$revoked = $service->createShare($id, [], $auth)['token'];
$request = $service->getDownloadFileByShare($revoked);
$service->revokeShare($revoked);
rejects(fn() => $service->recordDownload($request));
$live = $service->createShare($id, [], $auth)['token'];
$service->deleteFile($id);
expect(count($service->listFiles(true)) === 1 && !$service->listFiles(), 'Trash');
$empty = ['file_count' => 0, 'total_size' => 0, 'total_downloads' => 0, 'active_share_count' => 0];
expect($service->listing() === ['files' => [], 'stats' => $empty]
    && $service->listing(true)['stats'] === $empty, 'Trash and empty listing agree on active counters');
file_put_contents($path, 'def');
rejects(fn() => $service->restoreFile($id));
file_put_contents($path, 'abc');
$service->restoreFile($id);
rejects(fn() => $service->getPublicShare($revoked));
rejects(fn() => $service->getPublicShare($live));
$link = $service->createShare($id, [], $auth)['token'];
$db->exec(file_get_contents(__DIR__ . '/../sql/restore-' . ($argv[1] === 'pgsql' ? 'postgresql' : 'mysql') . '.sql'));
rejects(fn() => $service->getPublicShare($link));
expect($service->stats()['active_share_count'] === 0, 'Restored share');
echo "Box • upload, download quota, revocation, trash, integrity, restoration OK\n";

require_once __DIR__ . '/../services/ChunkUploadService.php';
$chunks = new ChunkUploadService($service);
$part = new ReflectionMethod($chunks, 'acceptPart');
$size = 1048576;
$source = random_bytes($size * 3 + 173);
$upload = bin2hex(random_bytes(16));
$send = function (int $offset, bool $bad = false) use ($size, $part, $chunks, $source, $upload, $auth, $dir) {
    $data = substr($source, $offset, $size);
    $tmp = tempnam($dir, 'piece');
    file_put_contents($tmp, $data);
    try {
        return $part->invoke($chunks, [
            'offset' => $offset, 'name' => 'fixture.bin', 'upload' => $upload, 'total' => strlen($source),
            'sha256' => $bad ? 'bad' : hash('sha256', $data),
        ], $tmp, $auth);
    } finally {
        unlink($tmp);
    }
};
expect($send(0)['offset'] === $size, 'First offset');
expect($send($size * 2)['offset'] === $size, 'Skipped offset');
expect($send(0)['offset'] === $size, 'Lost acknowledgement');
rejects(fn() => $send($size, true));
expect($send($size)['offset'] === $size * 2, 'Second offset');
expect($send($size * 2)['offset'] === $size * 3, 'Third offset');
$last = $send($size * 3);
expect($last['offset'] === strlen($source) && $last['file']['id'] === $send($size * 3)['file']['id'], 'Final replay');
expect($last['file']['checksum_sha256'] === hash('sha256', $source), 'Reassembled SHA-256');
echo "Box • resumable upload, skipped/corrupt chunks and acknowledgement replay OK\n";
