<?php
declare(strict_types=1);

// Standalone maintenance tool. Never load the application, its secrets or the database.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!in_array($argc, [2, 3], true) || ($argc === 3 && $argv[2] !== '--apply')) {
    fwrite(STDERR, "Usage: php tools/prune-incoming.php /absolute/path/files [--apply]\n");
    exit(64);
}

function directoryInfo(string $path): array
{
    clearstatcache(true);
    $st = @lstat($path);
    if (!$st || ($st['mode'] & 0170000) !== 0040000 || is_link($path) || realpath($path) !== $path) {
        throw new RuntimeException('unsafe_directory');
    }
    return $st;
}

function singleFile(string $name, int $device): ?array
{
    clearstatcache(true, $name);
    $st = @lstat($name);
    if (!$st || ($st['mode'] & 0170000) !== 0100000 || $st['nlink'] !== 1
        || $st['dev'] !== $device || is_link($name)) {
        return null;
    }
    return $st;
}

function sameEntry(array $before, array $after): bool
{
    return $before['dev'] === $after['dev'] && $before['ino'] === $after['ino'];
}

function inspectPart(string $name, string $path, array $dir, int $cutoff, array &$report): void
{
    $part = singleFile($name, $dir['dev']);
    if (!$part) {
        $report['unsafe']++;
        return;
    }
    // Last write of an upload chunk. Backup reads must not renew an abandoned transfer.
    if ($part['mtime'] >= $cutoff) {
        $report['recent']++;
        return;
    }

    // Same lock as ChunkUploadService. Never create, truncate or remove a lock.
    $key = substr($name, 0, 2) . '.lock';
    $before = singleFile($key, $dir['dev']);
    if (!$before || $before['size'] !== 0 || !($lock = @fopen($key, 'rb'))) {
        $report['unsafe']++;
        return;
    }
    try {
        if (!@flock($lock, LOCK_EX | LOCK_NB, $blocked)) {
            $report[$blocked ? 'busy' : 'errors']++;
            return;
        }
        $held = fstat($lock);
        $current = singleFile($key, $dir['dev']);
        if (!$held || !$current || $current['size'] !== 0
            || !sameEntry($before, $held) || !sameEntry($held, $current)
            || !sameEntry($dir, directoryInfo($path))) {
            $report['unsafe']++;
            return;
        }
        // The uploader can publish or append between the scan and the lock.
        $fresh = singleFile($name, $dir['dev']);
        if (!$fresh || !sameEntry($part, $fresh) || $fresh['size'] !== $part['size']
            || $fresh['mtime'] !== $part['mtime'] || $fresh['ctime'] !== $part['ctime']
            || $fresh['mtime'] >= $cutoff) {
            $report['changed']++;
            return;
        }
        $report['eligible']++;
        $report['eligible_bytes'] += $fresh['size'];
        if ($report['apply']) {
            if (@unlink($name)) {
                $report['removed']++;
                $report['removed_bytes'] += $fresh['size'];
            } else {
                $report['errors']++;
            }
        }
    } finally {
        fclose($lock);
    }
}

function scanIncoming(string $files, array &$report): void
{
    if (basename($files) !== 'files') {
        throw new RuntimeException('invalid_root');
    }
    $storage = directoryInfo($files);
    $path = dirname($files) . DIRECTORY_SEPARATOR . '.incoming';
    if (@lstat($path) === false && !is_link($path) && is_readable(dirname($files))) {
        $report['absent'] = true;
        return;
    }
    $dir = directoryInfo($path);
    // Pin all relative operations to the directory that we have validated.
    if ($storage['dev'] !== $dir['dev'] || sameEntry($storage, $dir)
        || !@chdir($path) || !sameEntry($dir, stat('.')) || !($handle = @opendir('.'))) {
        throw new RuntimeException('invalid_incoming');
    }
    $cutoff = time() - 14 * 86400;
    try {
        while (($name = readdir($handle)) !== false) {
            if (preg_match('/^[0-9a-f]{64}\.part$/D', $name)) {
                inspectPart($name, $path, $dir, $cutoff, $report);
            }
        }
    } finally {
        closedir($handle);
    }
}

$report = [
    'apply' => $argc === 3, 'absent' => false, 'recent' => 0, 'busy' => 0, 'changed' => 0,
    'eligible' => 0, 'eligible_bytes' => 0, 'removed' => 0, 'removed_bytes' => 0,
    'unsafe' => 0, 'errors' => 0,
];
try {
    scanIncoming($argv[1], $report);
} catch (Throwable) {
    $report['errors']++;
}
echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
exit(($report['errors'] || $report['unsafe']) ? 1 : 0);
