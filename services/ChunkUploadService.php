<?php
declare(strict_types=1);

final class ChunkUploadService
{
    private const CHUNK = 1048576;

    public function __construct(private BoxFileService $files)
    {
    }

    /**
     * Each offset is acknowledged only after the write. A lost acknowledgement can
     * be retried with the same identifier and piece, even after the final INSERT.
     */
    public function receive(array $data, array $file, array $auth): array
    {
        $tmp = (string)($file['tmp_name'] ?? '');
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            throw new InvalidArgumentException('Envoi de bloc invalide.');
        }
        return $this->acceptPart($data, $tmp, $auth);
    }

    private function acceptPart(array $data, string $tmp, array $auth): array
    {
        global $MAX_FILE_MB, $UPLOAD_DIR;

        $owner = (int)($auth['user']['id'] ?? 0);
        $upload = (string)($data['upload'] ?? '');
        $name = (string)($data['name'] ?? '');
        $offset = filter_var($data['offset'] ?? null, FILTER_VALIDATE_INT);
        $total = filter_var($data['total'] ?? null, FILTER_VALIDATE_INT);
        $sha = (string)($data['sha256'] ?? '');
        if (!$owner || !preg_match('/^[a-f0-9]{32}$/D', $upload) || !is_safe_display_name($name)
            || is_double_ext_danger($name) || !is_extension_allowed(get_ext($name))
            || $total === false || $total <= 0 || $total > max(1, $MAX_FILE_MB) * 1048576
            || $offset === false || $offset < 0 || $offset >= $total || $offset % self::CHUNK !== 0) {
            throw new InvalidArgumentException('Envoi invalide ou taille interdite.');
        }
        $length = min(self::CHUNK, $total - $offset);
        if (filesize($tmp) !== $length || !hash_equals((string)hash_file('sha256', $tmp), $sha)) {
            throw new InvalidArgumentException('Bloc incomplet ou altéré.');
        }
        $key = hash('sha256', "$owner:$upload:$total:$name");
        $receipt = substr($key, 0, 26);
        $incoming = dirname($UPLOAD_DIR) . DIRECTORY_SEPARATOR . '.incoming';
        if (!is_dir($incoming) && !@mkdir($incoming, 0700, true) && !is_dir($incoming)) {
            throw new RuntimeException('Dossier temporaire indisponible.');
        }
        $path = $incoming . DIRECTORY_SEPARATOR . $key . '.part';
        // A bounded set of locks also protects the rename/final-ack interval.
        $lock = fopen($incoming . DIRECTORY_SEPARATOR . substr($key, 0, 2) . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Verrou indisponible.');
        }
        try {
            if ($published = $this->files->uploadedFile($receipt)) {
                return ['offset' => $total, 'file' => $published];
            }
            $out = fopen($path, 'c+b');
            if (!$out) {
                throw new RuntimeException('Écriture indisponible.');
            }
            try {
                $size = fstat($out)['size'];
                if ($size > $total) {
                    throw new RuntimeException('Taille incohérente.');
                }
                if ($size !== $total && $size % self::CHUNK !== 0) {
                    // Interrupted while writing. Only complete pieces were acknowledged.
                    $size -= $size % self::CHUNK;
                    if (!ftruncate($out, $size)) {
                        throw new RuntimeException('Reprise impossible.');
                    }
                }
                if ($offset > $size) {
                    return ['offset' => $size];
                }
                if (fseek($out, $offset) !== 0) {
                    throw new RuntimeException('Position invalide.');
                }
                if ($offset < $size) {
                    if (!hash_equals($sha, hash('sha256', (string)fread($out, $length)))) {
                        throw new InvalidArgumentException('Contenu différent à cette position.');
                    }
                } else {
                    $in = fopen($tmp, 'rb');
                    try {
                        if (stream_copy_to_stream($in, $out) !== $length || !fflush($out)) {
                            throw new RuntimeException('Échec d’écriture. Vérifiez l’espace disponible.');
                        }
                    } finally {
                        fclose($in);
                    }
                    $size += $length;
                }
            } finally {
                fclose($out);
            }
            if ($size < $total) {
                return ['offset' => $size];
            }
            clearstatcache(true, $path);
            return ['offset' => $total, 'file' => $this->files->finishUpload($path, $name, $total, $auth, $receipt)];
        } finally {
            fclose($lock);
        }
    }
}
