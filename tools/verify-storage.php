<?php
declare(strict_types=1);

// Offline. No application bootstrap, credentials or database connection.
if (PHP_SAPI !== 'cli' || $argc !== 2 || !is_dir($argv[1])) {
    fwrite(STDERR, "Usage: php verify-storage.php DIRECTORY < files.json\n");
    exit(2);
}
$rows = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (!is_array($rows) || !array_is_list($rows)) {
    throw new RuntimeException('Expected a JSON array of Box file metadata.');
}
$checked = 0;
$failed = 0;
$bytes = 0;
$seen = [];
foreach ($rows as $row) {
    $name = (string)($row['storage_path'] ?? '');
    $sha = (string)($row['checksum_sha256'] ?? '');
    $size = filter_var($row['size_bytes'] ?? null, FILTER_VALIDATE_INT);
    $path = $argv[1] . DIRECTORY_SEPARATOR . $name;
    if (in_array($name, ['', '.', '..'], true) || isset($seen[$name]) || preg_match('~[\\\\/:\x00-\x1f]~', $name)
        || $size === false || !is_file($path) || is_link($path) || filesize($path) !== $size
        || !preg_match('/^[a-f0-9]{64}$/D', $sha) || !hash_equals($sha, (string)hash_file('sha256', $path))) {
        $failed++;
        continue;
    }
    $seen[$name] = true;
    $checked++;
    $bytes += $size;
}
echo json_encode(compact('checked', 'failed', 'bytes'), JSON_THROW_ON_ERROR), PHP_EOL;
exit($failed ? 1 : 0);
