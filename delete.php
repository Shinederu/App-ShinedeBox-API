<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/services/BoxFileService.php';

try {
    require_admin();
    rate_limit('delete', 60, 60);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_error('Méthode non autorisée.', 405);
    }
    $data = request_data();
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    if ($id <= 0) {
        json_error('Parametre id requis.', 400);
    }

    $action = $data['action'] ?? 'delete';
    if ($action === 'restore') {
        json_success(['file' => (new BoxFileService())->restoreFile($id)]);
    }
    if ($action !== 'delete') {
        json_error('Action inconnue.', 400);
    }
    (new BoxFileService())->deleteFile($id);
    json_success();
} catch (Throwable $exception) {
    handle_api_exception($exception);
}
