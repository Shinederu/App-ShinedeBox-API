<?php
declare(strict_types=1);

// Private CLI only. The database and file store cannot commit atomically.
// Keep a durable receipt before DELETE and reclaim the file only after COMMIT.
if (PHP_SAPI !== 'cli') {
    exit(64);
}

final class BoxTrashPurge
{
    private const LOCK = 1445990153;
    private const DUE = "deleted_at IS NOT NULL AND deleted_at <= LOCALTIMESTAMP - INTERVAL '30 days'";

    public function __construct(private PDO $db, private string $files, private string $state)
    {
        foreach ([$files, $state] as $path) {
            if (!is_dir($path) || is_link($path) || realpath($path) !== $path || !is_readable($path)) {
                throw new RuntimeException('invalid_directory');
            }
        }
        if ($state === $files || basename($files) !== 'files' || PHP_INT_SIZE < 8
            || $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()) {
            throw new RuntimeException('invalid_context');
        }
    }

    private function path(string $name): string
    {
        if (!preg_match('~^[0-9]{8}-[0-9]{6}-[a-f0-9]{16}(?:\.[^/\\\\:\x00-\x1f]+)?$~D', $name)) {
            throw new RuntimeException('unexpected_name');
        }
        return $this->files . DIRECTORY_SEPARATOR . $name;
    }

    private function identity(string $path): array
    {
        clearstatcache(true, $path);
        $s = @lstat($path);
        if (!$s || ($s['mode'] & 0170000) !== 0100000 || $s['nlink'] !== 1
            || is_link($path) || realpath($path) !== $path || $s['dev'] !== stat($this->files)['dev']) {
            throw new RuntimeException('unsafe_file');
        }
        return array_intersect_key($s, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
    }

    private function syncDirectory(string $dir): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return;
        }
        $stream = fopen($dir, 'r');
        try {
            if (!fsync($stream)) {
                throw new RuntimeException('directory_sync_failed');
            }
        } finally {
            fclose($stream);
        }
    }

    private function record(string $receipt, string $name, array $identity): void
    {
        $json = json_encode(['name' => $name, 'identity' => $identity], JSON_THROW_ON_ERROR);
        $tmp = tempnam($this->state, 'writing-');
        if (!$tmp || dirname($tmp) !== $this->state || !($stream = @fopen($tmp, 'wb'))) {
            throw new RuntimeException('receipt_unavailable');
        }
        try {
            if (fwrite($stream, $json) !== strlen($json) || !fsync($stream)) {
                throw new RuntimeException('receipt_write_failed');
            }
        } finally {
            fclose($stream);
        }
        if (file_exists($receipt) || is_link($receipt) || !rename($tmp, $receipt)) {
            throw new RuntimeException('receipt_pending');
        }
        $this->syncDirectory($this->state);
    }

    private function finish(string $receipt, array &$report, bool $recovery): void
    {
        if (!is_file($receipt) || is_link($receipt) || filesize($receipt) > 4096) {
            throw new RuntimeException('invalid_receipt');
        }
        $ticket = json_decode(file_get_contents($receipt), true, flags: JSON_THROW_ON_ERROR);
        $name = $ticket['name'];
        $path = $this->path($name);
        $check = $this->db->prepare('SELECT 1 FROM box.box_files WHERE storage_path = ? OR stored_name = ? LIMIT 1');
        $check->execute([$name, $name]);
        if (!$check->fetchColumn()) {
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {
                if ($this->identity($path) !== $ticket['identity'] || !@unlink($path)) {
                    throw new RuntimeException('changed_or_busy');
                }
                $report['removed']++;
                $report['removed_bytes'] += $ticket['identity']['size'];
            }
            $this->syncDirectory($this->files);
        } elseif (!$recovery) {
            throw new RuntimeException('still_referenced');
        }
        // If the transaction rolled back, discard only its receipt, never the file.
        if (!@unlink($receipt)) {
            throw new RuntimeException('receipt_cleanup');
        }
        $this->syncDirectory($this->state);
        if ($recovery) {
            $report['recovered']++;
        }
    }

    private function purge(int $id, bool $apply, array &$report): void
    {
        $this->db->beginTransaction();
        if (!$apply) {
            $this->db->exec('SET TRANSACTION READ ONLY');
        }
        $sql = 'SELECT stored_name, storage_path, size_bytes FROM box.box_files WHERE id = ? AND '
            . self::DUE . ($apply ? ' FOR UPDATE SKIP LOCKED' : '');
        $query = $this->db->prepare($sql);
        $query->execute([$id]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $this->db->rollBack();
            $report['skipped']++;
            return;
        }
        $name = $row['storage_path'];
        $identity = $this->identity($this->path($name));
        $duplicates = $this->db->prepare('SELECT 1 FROM box.box_files WHERE id <> ? AND (storage_path = ? OR stored_name = ?) LIMIT 1');
        $duplicates->execute([$id, $name, $name]);
        if ($name !== $row['stored_name'] || $identity['size'] !== (int)$row['size_bytes'] || $duplicates->fetchColumn()) {
            throw new RuntimeException('catalog_mismatch');
        }
        $report['eligible']++;
        $report['eligible_bytes'] += $identity['size'];
        if (!$apply) {
            $this->db->rollBack();
            return;
        }
        $receipt = $this->state . DIRECTORY_SEPARATOR . $id . '.json';
        $this->record($receipt, $name, $identity);
        $delete = $this->db->prepare('DELETE FROM box.box_files WHERE id = ? AND ' . self::DUE);
        $delete->execute([$id]);
        if ($delete->rowCount() !== 1) {
            throw new RuntimeException('changed');
        }
        $this->db->commit();
        $this->finish($receipt, $report, false);
    }

    public function run(bool $apply): array
    {
        $report = ['apply' => $apply, 'eligible' => 0, 'eligible_bytes' => 0, 'removed' => 0,
            'removed_bytes' => 0, 'pending' => 0, 'recovered' => 0, 'skipped' => 0, 'errors' => 0];
        if (!$this->db->query('SELECT pg_try_advisory_lock(' . self::LOCK . ')')->fetchColumn()) {
            throw new RuntimeException('already_running');
        }
        try {
            if ($apply && (!is_writable($this->files) || !is_writable($this->state))) {
                throw new RuntimeException('not_writable');
            }
            foreach (new DirectoryIterator($this->state) as $entry) {
                if (preg_match('/^[1-9][0-9]*\.json$/D', $entry->getFilename())) {
                    $report['pending']++;
                    if ($apply) {
                        try {
                            $this->finish($entry->getPathname(), $report, true);
                        } catch (Throwable) {
                            $report['errors']++;
                        }
                    }
                }
            }
            $ids = $this->db->query('SELECT id FROM box.box_files WHERE ' . self::DUE . ' ORDER BY deleted_at, id')
                ->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                try {
                    $this->purge((int)$id, $apply, $report);
                } catch (Throwable) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    $report['errors']++;
                }
            }
        } finally {
            $this->db->query('SELECT pg_advisory_unlock(' . self::LOCK . ')');
        }
        return $report;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (!in_array(array_slice($argv, 1), [[], ['--apply']], true)) {
        exit(64);
    }
    umask(0077);
    try {
        require_once '/ShinedeDatabase.php';
        $db = ShinedeDatabase::connect('box', []);
        if (!$db->query("SELECT current_database() = 'ShinedeCore' AND current_user = 'prod_api_box'")->fetchColumn()) {
            throw new RuntimeException('unexpected_target');
        }
        $db->exec("SET lock_timeout = '5s'; SET statement_timeout = '60s'");
        $job = new BoxTrashPurge($db, '/box/files', '/state');
        $report = $job->run($argc === 2);
        echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
        exit($report['errors'] ? 1 : 0);
    } catch (Throwable) {
        fwrite(STDERR, "Box trash maintenance unavailable\n");
        exit(1);
    }
}
