<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(64);
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function runTool(string $files, int $status = 0, string $option = ''): array
{
    $args = [PHP_BINARY, '-n', __DIR__ . '/../tools/prune-incoming.php', $files];
    if ($option !== '') {
        $args[] = $option;
    }
    $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'start CLI');
    $output = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === $status, 'exit status: ' . $output . $err);
    return $status === 64 ? [] : json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function oldFile(string $path, string $content = 'partial'): void
{
    check(file_put_contents($path, $content) === strlen($content), 'create fixture');
    check(touch($path, time() - 15 * 86400), 'age fixture');
}

$root = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'box-prune-' . bin2hex(random_bytes(10));
check(mkdir($root, 0700), 'private fixture');
$files = $root . DIRECTORY_SEPARATOR . 'files';
$incoming = $root . DIRECTORY_SEPARATOR . '.incoming';
$name = str_repeat('ab', 32) . '.part';
$old = $incoming . DIRECTORY_SEPARATOR . $name;
$fresh = $incoming . DIRECTORY_SEPARATOR . str_repeat('ac', 32) . '.part';
$guard = $incoming . DIRECTORY_SEPARATOR . 'ab.lock';
$other = $files . DIRECTORY_SEPARATOR . $name;
$nested = $incoming . DIRECTORY_SEPARATOR . 'nested';
$unrelated = $nested . DIRECTORY_SEPARATOR . $name;
$wrong = [$old . '.bak', $incoming . DIRECTORY_SEPARATOR . str_repeat('DE', 32) . '.part',
          $incoming . DIRECTORY_SEPARATOR . 'short.part'];
$linked = false;
try {
    check(mkdir($files, 0700), 'files');
    oldFile($other);
    check(runTool($files, 0, '--apply')['absent'] && !file_exists($incoming), 'no directory created');
    runTool($root, 1, '--apply');
    runTool($files, 64, '--force');
    if (@symlink($files, $incoming)) {
        $linked = true;
        runTool($files, 1, '--apply');
        check(is_file($other), 'linked directory');
        check(PHP_OS_FAMILY === 'Windows' ? rmdir($incoming) : unlink($incoming), 'unlink directory link');
    } else {
        check(PHP_OS_FAMILY === 'Windows', 'symlink fixture');
    }
    check(mkdir($incoming, 0700) && mkdir($nested, 0700), 'incoming');
    oldFile($old);
    oldFile($fresh);
    touch($fresh, time() - 13 * 86400);
    oldFile($unrelated);
    foreach ($wrong as $path) {
        oldFile($path);
    }
    check(runTool($files, 1, '--apply')['unsafe'] === 1 && !file_exists($guard), 'missing lock');
    if ($linked) {
        check(symlink($other, $guard), 'linked lock fixture');
        check(runTool($files, 1, '--apply')['unsafe'] === 1 && is_file($old), 'linked lock');
        unlink($guard);
    }
    oldFile($guard, '');
    $report = runTool($files);
    check(!$report['apply'] && $report['recent'] === 1 && $report['eligible'] === 1
        && $report['eligible_bytes'] === 7 && !$report['removed'] && is_file($old), 'preview only');

    $lock = fopen($guard, 'c');
    check(flock($lock, LOCK_EX | LOCK_NB), 'simulate active upload');
    try {
        check(runTool($files, 0, '--apply')['busy'] === 1 && is_file($old), 'busy lock');
    } finally {
        fclose($lock);
    }
    $report = runTool($files, 0, '--apply');
    clearstatcache(true);
    check($report['removed'] === 1 && $report['removed_bytes'] === 7 && !file_exists($old), 'old only');
    check(runTool($files, 0, '--apply')['eligible'] === 0, 'idempotent');
    foreach ([$other, $guard, $fresh, $unrelated, ...$wrong] as $path) {
        check(is_file($path), 'unrelated file preserved');
    }
    check(link($other, $old), 'hard link fixture');
    check(runTool($files, 1, '--apply')['unsafe'] === 1 && is_file($old), 'hard link preserved');
    unlink($old);
    if ($linked) {
        check(symlink($other, $old), 'linked part fixture');
        check(runTool($files, 1, '--apply')['unsafe'] === 1 && is_link($old), 'linked part preserved');
        unlink($old);
    }
    check(mkdir($old, 0700), 'directory fixture');
    check(runTool($files, 1, '--apply')['unsafe'] === 1 && is_dir($old), 'directory preserved');
    rmdir($old);
    check(file_get_contents($other) === 'partial', 'stored file unchanged');
    echo "OK Box prune, ", $linked ? 'symlinks tested' : 'symlinks unavailable on Windows', PHP_EOL;
} finally {
    // Never follow a test directory link during teardown.
    if (is_link($incoming)) {
        PHP_OS_FAMILY === 'Windows' ? rmdir($incoming) : unlink($incoming);
    } elseif (is_dir($incoming)) {
        foreach ([$old, $fresh, $guard, $unrelated, ...$wrong] as $path) {
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($old)) {
            rmdir($old);
        }
        if (is_dir($nested)) {
            rmdir($nested);
        }
        rmdir($incoming);
    }
    if (is_file($other)) {
        unlink($other);
    }
    if (is_dir($files)) {
        rmdir($files);
    }
    rmdir($root);
}
