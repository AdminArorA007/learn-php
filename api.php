<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache, must-revalidate');

$method =$_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' &&$method !== 'HEAD') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

require_once __DIR__ . '/../../data/php-playground/db.php';

try {
    $pdo = pg_get_db();
    $rows =$pdo->query('
        SELECT id, parent_id, type, title, code, explanation, sort_order, is_enabled
        FROM nodes
        ORDER BY parent_id ASC, sort_order ASC, id ASC
    ')->fetchAll();

    $byId = [];
    foreach ($rows as $row) {$byId[(int) $row['id']] =$row;
    }

    $isEffectivelyEnabled = static function (int$id) use (&$byId): bool {$seen = [];
        $curr =$id;
        while ($curr !== 0 && isset($byId[$curr])) {
            if (isset($seen[$curr])) {
                return false;
            }
            $seen[$curr] = true;
            if ((int) $byId[$curr]['is_enabled'] !== 1) { return false; }$curr = (int) ($byId[$curr]['parent_id'] ?? 0);
        }
        return true;
    };

    $nodes = [];
    foreach ($rows as $row) {$id = (int) $row['id'];$enabled = $isEffectivelyEnabled($id);
        $isScript = ($enabled && $row['type'] === 'script');$nodes[] = [
            'id'          => $id,
            'parent_id'   => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'type'        => $row['type'],
            'title'       => $row['title'],
            'code'        => $isScript ? $row['code'] : '',
            'explanation' => $isScript ? $row['explanation'] : '',
            'sort_order'  => (int) $row['sort_order'],
            'is_enabled'  => $enabled ? 1 : 0,
        ];
    }

    echo json_encode(['nodes' => $nodes], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load lessons']);
}