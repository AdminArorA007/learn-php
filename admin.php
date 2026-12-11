<?php
declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none';");

$isHttps = (!empty($_SERVER['HTTPS']) &&$_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

$scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
$cookiePath = rtrim($scriptDir, '/') . '/';

session_name('pg_admin_sess');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => $cookiePath,
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

require_once __DIR__ . '/../../data/php-playground/db.php';

function admin_e(string $val): string
{
    return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_xml_e(string $val): string
{
    return htmlspecialchars($val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function admin_detect_base_url(): string
{
    if (defined('PG_BASE_URL') && is_string(PG_BASE_URL) && PG_BASE_URL !== '') {
        return rtrim(PG_BASE_URL, '/') . '/';
    }

    $isHttps = (!empty($_SERVER['HTTPS']) &&$_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme =$isHttps ? 'https' : 'http';

    $rawHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');$host = preg_match('/^(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.-]+)(?::\d+)?$/', $rawHost) ?$rawHost : 'localhost';

    $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
    $path = rtrim($scriptDir, '/') . '/';

    return "{$scheme}://{$host}{$path}";
}

function admin_csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function admin_verify_csrf(): bool
{
    $sent =$_POST['csrf_token'] ?? '';
    $expected =$_SESSION['csrf_token'] ?? '';
    return is_string($sent) && is_string($expected) &&$expected !== '' && hash_equals($expected,$sent);
}

function admin_verify_password(string $input): ?bool
{
    if (defined('PG_ADMIN_PASSWORD_HASH') && is_string(PG_ADMIN_PASSWORD_HASH) && PG_ADMIN_PASSWORD_HASH !== '') {
        return password_verify($input, PG_ADMIN_PASSWORD_HASH);
    }
    if (defined('ADMIN_PASSWORD_HASH') && is_string(ADMIN_PASSWORD_HASH) && ADMIN_PASSWORD_HASH !== '') {
        return password_verify($input, ADMIN_PASSWORD_HASH);
    }
    if (defined('PG_ADMIN_PASSWORD') && is_string(PG_ADMIN_PASSWORD) && PG_ADMIN_PASSWORD !== '') {
        return hash_equals(PG_ADMIN_PASSWORD, $input);
    }
    if (defined('ADMIN_PASSWORD') && is_string(ADMIN_PASSWORD) && ADMIN_PASSWORD !== '') {
        return hash_equals(ADMIN_PASSWORD, $input);
    }
    $envHash = getenv('PG_ADMIN_PASSWORD_HASH');
    if (is_string($envHash) &&$envHash !== '') {
        return password_verify($input,$envHash);
    }
    return null;
}

function admin_redirect(string $query = ''): never
{
    $target = 'admin.php' . ($query !== '' ? '?' .$query : '');
    header('Location: ' . $target, true, 303);
    exit;
}

function admin_flash(string $type, string$message): void
{
    $_SESSION['admin_flash'] = ['type' => $type, 'message' =>$message];
}

function admin_consume_flash(): ?array
{
    if (!isset($_SESSION['admin_flash']) || !is_array($_SESSION['admin_flash'])) {
        unset($_SESSION['admin_flash']);
        return null;
    }
    $flash =$_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
    return $flash;
}

function admin_detect_order_col(PDO $pdo): ?string
{
    $stmt =$pdo->query('PRAGMA table_info(nodes)');
    if ($stmt === false) {
        return null;
    }

    $cols =$stmt->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($cols, 'name');

    if (in_array('sort_order', $names, true)) {
        return 'sort_order';
    }

    if (in_array('position', $names, true)) {
        return 'position';
    }

    return null;
}

function admin_collect_descendants(array $childrenMap, int$rootId): array
{
    $blocked = [$rootId => true];
    $stack = [$rootId];
    while ($stack !== []) {
        $curr = array_pop($stack);
        foreach ($childrenMap[$curr] ?? [] as$child) {
            $cid = (int)$child['id'];
            if (!isset($blocked[$cid])) {
                $blocked[$cid] = true;
                $stack[] =$cid;
            }
        }
    }
    return array_keys($blocked);
}

function admin_generate_sitemap_file(PDO $pdo, ?string $orderCol): int
{
    $orderSql = $orderCol !== null ? "{$orderCol} ASC, id ASC" : 'id ASC';
    $rows =$pdo->query("SELECT id, parent_id, type, is_enabled FROM nodes ORDER BY {$orderSql}")->fetchAll();

    $byId = [];
    foreach ($rows as $row) {$byId[(int) $row['id']] =$row;
    }

    $isPubliclyActive = static function (int$nodeId) use ($byId): bool {$seen = [];
        $curr =$nodeId;
        while ($curr !== 0 && isset($byId[$curr])) {
            if (isset($seen[$curr]) || (int) $byId[$curr]['is_enabled'] !== 1) {
                return false;
            }
            $seen[$curr] = true;
            $curr = (int) ($byId[$curr]['parent_id'] ?? 0);
        }
        return true;
    };

    $baseUrl = admin_detect_base_url();$today = gmdate('Y-m-d');

    $urls = [
        [
            'loc'        => $baseUrl,
            'lastmod'    => $today,
            'changefreq' => 'weekly',
            'priority'   => '1.0',
        ],
    ];

    foreach ($rows as$row) {
        if (($row['type'] ?? '') !== 'script') {
            continue;
        }
        $id = (int)$row['id'];
        if (!$isPubliclyActive($id)) { continue; }$urls[] = [
            'loc'        => $baseUrl . '?lesson=' .$id,
            'lastmod'    => $today,
            'changefreq' => 'monthly',
            'priority'   => '0.8',
        ];
    }

    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    $xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach ($urls as $u) {$xml .= "  <url>\n";
        $xml .= '    <loc>' . admin_xml_e($u['loc']) . "</loc>\n";
        $xml .= '    <lastmod>' . admin_xml_e($u['lastmod']) . "</lastmod>\n";
        $xml .= '    <changefreq>' . admin_xml_e($u['changefreq']) . "</changefreq>\n";
        $xml .= '    <priority>' . admin_xml_e($u['priority']) . "</priority>\n";
        $xml .= "  </url>\n";
    }
    $xml .= "</urlset>\n";

    $dir = __DIR__;
    $dest =$dir . '/sitemap.xml';
    $tmp = tempnam($dir, 'sitemap_tmp_');
    if ($tmp === false) {
        throw new RuntimeException('Unable to create temporary file in ' . $dir);
    }

    if (file_put_contents($tmp,$xml, LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('Failed writing temporary sitemap file.');
    }

    @chmod($tmp, 0644);
    if (!rename($tmp,$dest)) {
        @unlink($tmp);
        throw new RuntimeException('Failed moving sitemap.xml into place. Check folder permissions.');
    }

    return count($urls);
}

$loginError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    if (!admin_verify_csrf()) {
        $loginError = 'Invalid security token. Please reload and try again.';
    } else {
        $attempts = (int) ($_SESSION['login_attempts'] ?? 0);
        $lastAttempt = (int) ($_SESSION['last_login_attempt'] ?? 0);
        if ($attempts >= 5 && (time() - $lastAttempt) < 30) {$loginError = 'Too many failed attempts. Please wait 30 seconds before trying again.';
        } else {
            $pass = (string) ($_POST['password'] ?? '');
            $check = admin_verify_password($pass);
            if ($check === null) {$loginError = 'Admin password is not configured in config.php.';
            } elseif ($check === true) {
                session_regenerate_id(true);
                $_SESSION['pg_admin_authed'] = true;
                $_SESSION['login_attempts'] = 0;
                admin_csrf_token();
                admin_redirect();
            } else {
                $_SESSION['login_attempts'] =$attempts + 1;
                $_SESSION['last_login_attempt'] = time();
                usleep(350000);
                $loginError = 'Incorrect password.';
            }
        }
    }
}

if (empty($_SESSION['pg_admin_authed'])) {$csrf = admin_csrf_token();
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Admin Login — Zero-Bloat PHP Playground</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      display: grid;
      place-items: center;
      background: #0f172a;
      color: #f3f4f6;
      font-family: system-ui, -apple-system, sans-serif;
      padding: 16px;
    }
    .login-card {
      width: 100%;
      max-width: 380px;
      background: #1e293b;
      border: 1px solid #334155;
      border-radius: 10px;
      padding: 24px;
    }
    h1 { margin: 0 0 6px; font-size: 1.2rem; }
    p { margin: 0 0 16px; color: #94a3b8; font-size: 0.9rem; }
    label { display: block; font-size: 0.85rem; margin-bottom: 6px; color: #cbd5e1; }
    input[type="password"] {
      width: 100%;
      padding: 10px 12px;
      border-radius: 6px;
      border: 1px solid #475569;
      background: #0f172a;
      color: #f8fafc;
      font-size: 0.95rem;
      margin-bottom: 14px;
    }
    button {
      width: 100%;
      padding: 10px 14px;
      border: none;
      border-radius: 6px;
      background: #10b981;
      color: #06281e;
      font-weight: 700;
      font-size: 0.95rem;
      cursor: pointer;
    }
    .err {
      background: #7f1d1d;
      border: 1px solid #ef4444;
      color: #fecaca;
      padding: 9px 12px;
      border-radius: 6px;
      font-size: 0.86rem;
      margin-bottom: 14px;
    }
  </style>
</head>
<body>
  <form class="login-card" method="post" action="admin.php">
    <h1>PHP Playground Admin</h1>
    <p>Sign in to manage folders, lessons, tutorials, and sitemap.xml.</p>
    <?php if ($loginError !== ''): ?>
      <div class="err"><?= admin_e($loginError) ?></div>
    <?php endif; ?>
    <input type="hidden" name="csrf_token" value="<?= admin_e($csrf) ?>">
    <input type="hidden" name="action" value="login">
    <label for="admin-pass">Admin Password</label>
    <input id="admin-pass" type="password" name="password" required autofocus>
    <button type="submit">Sign In</button>
  </form>
</body>
</html>
    <?php
    exit;
}

$pdo = pg_get_db();
$orderCol = admin_detect_order_col($pdo);
$csrf = admin_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!admin_verify_csrf()) {
        admin_flash('error', 'Security token expired. Please try again.');
        admin_redirect();
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        admin_redirect();
    }

    if ($action === 'generate_sitemap') {
        try {
            $count = admin_generate_sitemap_file($pdo, $orderCol);
            admin_flash('success', "Sitemap generated successfully ({$count} URLs written to sitemap.xml).");
        } catch (Throwable $e) {
            admin_flash('error', 'Sitemap error: ' . $e->getMessage());
        }
        $editParam = isset($_POST['return_edit']) && ctype_digit((string) $_POST['return_edit'])
            ? 'edit=' . (int) $_POST['return_edit']
            : '';
        admin_redirect($editParam);
    }

    if ($action === 'toggle') {
        $id = ctype_digit((string) ($_POST['id'] ?? '')) ? (int) $_POST['id'] : 0;
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE nodes SET is_enabled = CASE WHEN is_enabled = 1 THEN 0 ELSE 1 END WHERE id = :id');
            $stmt->execute([':id' => $id]);
            admin_flash('success', 'Visibility updated.');
        }
        $editParam = isset($_POST['return_edit']) && ctype_digit((string) $_POST['return_edit'])
            ? 'edit=' . (int) $_POST['return_edit']
            : '';
        admin_redirect($editParam);
    }

    if ($action === 'move' && $orderCol !== null) {
        $id = ctype_digit((string) ($_POST['id'] ?? '')) ? (int) $_POST['id'] : 0;
        $dir = (string) ($_POST['dir'] ?? '');
        if ($id > 0 && ($dir === 'up' || $dir === 'down')) {
            $curStmt = $pdo->prepare("SELECT id, parent_id, {$orderCol} AS ord FROM nodes WHERE id = :id");
            $curStmt->execute([':id' => $id]);
            $curr = $curStmt->fetch();

            if ($curr) {
                $pid = (int) ($curr['parent_id'] ?? 0);
                $sibStmt = $pdo->prepare("SELECT id, {$orderCol} AS ord FROM nodes WHERE COALESCE(parent_id, 0) = :pid ORDER BY {$orderCol} ASC, id ASC");
                $sibStmt->execute([':pid' => $pid]);
                $siblings = $sibStmt->fetchAll();

                // Normalize sequential order values first so swaps always work cleanly
                $pdo->beginTransaction();
                $upd = $pdo->prepare("UPDATE nodes SET {$orderCol} = :ord WHERE id = :id");
                foreach ($siblings as $idx => $sib) {
                    $upd->execute([':ord' => ($idx + 1) * 10, ':id' => (int) $sib['id']]);
                    $siblings[$idx]['ord'] = ($idx + 1) * 10;
                }

                $pos = null;
                foreach ($siblings as $idx => $sib) {
                    if ((int) $sib['id'] === $id) {
                        $pos = $idx;
                        break;
                    }
                }

                if ($pos !== null) {
                    $swapIdx = $dir === 'up' ? $pos - 1 : $pos + 1;
                    if (isset($siblings[$swapIdx])) {
                        $aId = (int) $siblings[$pos]['id'];
                        $aOrd = (int) $siblings[$pos]['ord'];
                        $bId = (int) $siblings[$swapIdx]['id'];
                        $bOrd = (int) $siblings[$swapIdx]['ord'];
                        $upd->execute([':ord' => $bOrd, ':id' => $aId]);
                        $upd->execute([':ord' => $aOrd, ':id' => $bId]);
                    }
                }
                $pdo->commit();
            }
        }
        $editParam = isset($_POST['return_edit']) && ctype_digit((string) $_POST['return_edit'])
            ? 'edit=' . (int) $_POST['return_edit']
            : '';
        admin_redirect($editParam);
    }

    if ($action === 'delete') {
        $id = ctype_digit((string) ($_POST['id'] ?? '')) ? (int) $_POST['id'] : 0;
        if ($id > 0) {
            $all = $pdo->query('SELECT id, parent_id FROM nodes')->fetchAll();
            $cMap = [];
            foreach ($all as $r) {
                $p = (int) ($r['parent_id'] ?? 0);
                $cMap[$p][] = $r;
            }
            $toDelete = admin_collect_descendants($cMap, $id);
            $placeholders = implode(',', array_fill(0, count($toDelete), '?'));
            $delStmt = $pdo->prepare("DELETE FROM nodes WHERE id IN ({$placeholders})");
            $delStmt->execute($toDelete);
            admin_flash('success', 'Item deleted.');
        }
        admin_redirect();
    }

    if ($action === 'save') {
        $id = ctype_digit((string) ($_POST['id'] ?? '')) ? (int) $_POST['id'] : 0;
        $title = trim((string) ($_POST['title'] ?? ''));
        $type = ($_POST['type'] ?? '') === 'folder' ? 'folder' : 'script';
        $parentId = ctype_digit((string) ($_POST['parent_id'] ?? '0')) ? (int) $_POST['parent_id'] : 0;
        $isEnabled = isset($_POST['is_enabled']) ? 1 : 0;
        $code = $type === 'script' ? (string) ($_POST['code'] ?? '') : '';
        $explanation = $type === 'script' ? (string) ($_POST['explanation'] ?? '') : '';

        if ($title === '') {
            admin_flash('error', 'Title is required.');
            admin_redirect($id > 0 ? 'edit=' . $id : '');
        }

        // Prevent circular folder loops
        if ($id > 0) {
            $all = $pdo->query('SELECT id, parent_id FROM nodes')->fetchAll();
            $cMap = [];
            foreach ($all as $r) {
                $p = (int) ($r['parent_id'] ?? 0);
                $cMap[$p][] = $r;
            }
            $blocked = admin_collect_descendants($cMap, $id);
            if (in_array($parentId, $blocked, true)) {
                admin_flash('error', 'A folder cannot be moved inside itself or its own subfolder.');
                admin_redirect('edit=' . $id);
            }
        }

        if ($id > 0) {
            $stmt = $pdo->prepare(
                'UPDATE nodes
                 SET parent_id = :pid, type = :type, title = :title, code = :code, explanation = :exp, is_enabled = :en
                 WHERE id = :id'
            );
            $stmt->execute([
                ':pid'   => $parentId,
                ':type'  => $type,
                ':title' => $title,
                ':code'  => $code,
                ':exp'   => $explanation,
                ':en'    => $isEnabled,
                ':id'    => $id,
            ]);
            admin_flash('success', 'Changes saved.');
            admin_redirect('edit=' . $id);
        } else {
            if ($orderCol !== null) {
                $maxStmt = $pdo->prepare("SELECT COALESCE(MAX({$orderCol}), 0) + 10 FROM nodes WHERE COALESCE(parent_id, 0) = :pid");
                $maxStmt->execute([':pid' => $parentId]);
                $nextOrder = (int) $maxStmt->fetchColumn();

                $stmt = $pdo->prepare(
                    "INSERT INTO nodes (parent_id, type, title, code, explanation, is_enabled, {$orderCol})
                     VALUES (:pid, :type, :title, :code, :exp, :en, :ord)"
                );
                $stmt->execute([
                    ':pid'   => $parentId,
                    ':type'  => $type,
                    ':title' => $title,
                    ':code'  => $code,
                    ':exp'   => $explanation,
                    ':en'    => $isEnabled,
                    ':ord'   => $nextOrder,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO nodes (parent_id, type, title, code, explanation, is_enabled)
                     VALUES (:pid, :type, :title, :code, :exp, :en)'
                );
                $stmt->execute([
                    ':pid'   => $parentId,
                    ':type'  => $type,
                    ':title' => $title,
                    ':code'  => $code,
                    ':exp'   => $explanation,
                    ':en'    => $isEnabled,
                ]);
            }
            $newId = (int) $pdo->lastInsertId();
            admin_flash('success', 'New item created.');
            admin_redirect('edit=' . $newId);
        }
    }
}

$orderSql = $orderCol !== null ? "{$orderCol} ASC, id ASC" : 'id ASC';
$allNodes = $pdo->query("SELECT id, parent_id, type, title, code, explanation, is_enabled FROM nodes ORDER BY {$orderSql}")->fetchAll();

$nodesById = [];
$childrenByParent = [];
foreach ($allNodes as $n) {
    $nid = (int) $n['id'];
    $pid = (int) ($n['parent_id'] ?? 0);
    $nodesById[$nid] = $n;
    $childrenByParent[$pid][] = $n;
}

$editId = isset($_GET['edit']) && ctype_digit((string) $_GET['edit']) ? (int) $_GET['edit'] : 0;
$editingNode = ($editId > 0 && isset($nodesById[$editId])) ? $nodesById[$editId] : null;
$blockedParentIds = $editingNode !== null ? admin_collect_descendants($childrenByParent, (int) $editingNode['id']) : [];

$formId = $editingNode ? (int) $editingNode['id'] : 0;
$formTitle = $editingNode ? (string) $editingNode['title'] : '';
$formType = $editingNode ? (string) $editingNode['type'] : 'script';
$formParentId = $editingNode ? (int) ($editingNode['parent_id'] ?? 0) : 0;
$formEnabled = $editingNode ? ((int) $editingNode['is_enabled'] === 1) : true;
$formCode = $editingNode ? (string) $editingNode['code'] : "<?php\n\n?>";
$formExplanation = $editingNode ? (string) $editingNode['explanation'] : '';

$flash = admin_consume_flash();
$sitemapPath = __DIR__ . '/sitemap.xml';
$sitemapExists = is_file($sitemapPath);
$sitemapUpdated = $sitemapExists ? gmdate('Y-m-d H:i', (int) filemtime($sitemapPath)) . ' UTC' : '';

function admin_render_folder_options(array $childrenByParent, int $parentId, int $depth, int $selectedId): void
{
    foreach ($childrenByParent[$parentId] ?? [] as $node) {
        if (($node['type'] ?? '') !== 'folder') {
            continue;
        }
        $id = (int) $node['id'];
        $prefix = str_repeat('— ', $depth);
        $sel = $id === $selectedId ? ' selected' : '';
        echo '<option value="' . $id . '"' . $sel . '>' . admin_e($prefix . (string) $node['title']) . "</option>\n";
        admin_render_folder_options($childrenByParent, $id, $depth + 1, $selectedId);
    }
}

function admin_render_tree(array $childrenByParent, int $parentId, int $editId, string $csrf, bool $canMove): void
{
    $list = $childrenByParent[$parentId] ?? [];
    if ($list === []) {
        return;
    }
    echo '<ul class="admin-tree-list">';
    foreach ($list as $node) {
        $id = (int) $node['id'];
        $isFolder = ($node['type'] ?? '') === 'folder';
        $enabled = (int) $node['is_enabled'] === 1;
        $isCurrent = $id === $editId;

        echo '<li class="admin-tree-item">';
        echo '<div class="admin-tree-row' . ($isCurrent ? ' is-editing' : '') . '">';
        echo '<a class="node-link" href="admin.php?edit=' . $id . '">';
        echo '<span class="node-icon">' . ($isFolder ? '&#128193;' : '&#128196;') . '</span>';
        echo '<span class="node-title">' . admin_e((string) $node['title']) . '</span>';
        echo '</a>';

        echo '<div class="row-actions">';
        echo '<form method="post" action="admin.php" class="inline-form">';
        echo '<input type="hidden" name="csrf_token" value="' . admin_e($csrf) . '">';
        echo '<input type="hidden" name="action" value="toggle">';
        echo '<input type="hidden" name="id" value="' . $id . '">';
        if ($editId > 0) {
            echo '<input type="hidden" name="return_edit" value="' . $editId . '">';
        }
        echo '<button type="submit" class="mini-btn ' . ($enabled ? 'btn-on' : 'btn-off') . '" title="Toggle visibility">' . ($enabled ? 'On' : 'Off') . '</button>';
        echo '</form>';

        if ($canMove) {
            echo '<form method="post" action="admin.php" class="inline-form">';
            echo '<input type="hidden" name="csrf_token" value="' . admin_e($csrf) . '">';
            echo '<input type="hidden" name="action" value="move">';
            echo '<input type="hidden" name="id" value="' . $id . '">';
            echo '<input type="hidden" name="dir" value="up">';
            if ($editId > 0) {
                echo '<input type="hidden" name="return_edit" value="' . $editId . '">';
            }
            echo '<button type="submit" class="mini-btn" title="Move up">&uarr;</button>';
            echo '</form>';

            echo '<form method="post" action="admin.php" class="inline-form">';
            echo '<input type="hidden" name="csrf_token" value="' . admin_e($csrf) . '">';
            echo '<input type="hidden" name="action" value="move">';
            echo '<input type="hidden" name="id" value="' . $id . '">';
            echo '<input type="hidden" name="dir" value="down">';
            if ($editId > 0) {
                echo '<input type="hidden" name="return_edit" value="' . $editId . '">';
            }
            echo '<button type="submit" class="mini-btn" title="Move down">&darr;</button>';
            echo '</form>';
        }

        $confirmMsg = $isFolder
            ? 'Delete this folder and ALL lessons inside it?'
            : 'Delete this lesson permanently?';
        echo '<form method="post" action="admin.php" class="inline-form" data-confirm="' . admin_e($confirmMsg) . '">';
        echo '<input type="hidden" name="csrf_token" value="' . admin_e($csrf) . '">';
        echo '<input type="hidden" name="action" value="delete">';
        echo '<input type="hidden" name="id" value="' . $id . '">';
        echo '<button type="submit" class="mini-btn btn-del" title="Delete">&times;</button>';
        echo '</form>';
        echo '</div>';
        echo '</div>';

        if ($isFolder) {
            admin_render_tree($childrenByParent, $id, $editId, $csrf, $canMove);
        }
        echo '</li>';
    }
    echo '</ul>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Admin — Zero-Bloat PHP Playground</title>
  <style>
    * { box-sizing: border-box; }
    html, body {
      margin: 0;
      height: 100%;
      background: #0f172a;
      color: #f3f4f6;
      font-family: system-ui, -apple-system, sans-serif;
    }
    body {
      display: flex;
      flex-direction: column;
      overflow: hidden;
    }
    header {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 9px 16px;
      background: #1e293b;
      border-bottom: 1px solid #334155;
      flex-shrink: 0;
      flex-wrap: wrap;
    }
    header h1 {
      margin: 0;
      font-size: 1rem;
      color: #f8fafc;
    }
    .hdr-link, .hdr-btn {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 6px 11px;
      border-radius: 6px;
      border: 1px solid #475569;
      background: #334155;
      color: #f1f5f9;
      font-size: 0.84rem;
      text-decoration: none;
      cursor: pointer;
    }
    .hdr-link:hover, .hdr-btn:hover { background: #475569; }
    .hdr-btn-primary {
      background: #10b981;
      border-color: #10b981;
      color: #06281e;
      font-weight: 700;
    }
    .hdr-btn-primary:hover { background: #34d399; }
    .hdr-btn-sitemap {
      background: #1d4ed8;
      border-color: #3b82f6;
      color: #eff6ff;
      font-weight: 600;
    }
    .hdr-btn-sitemap:hover { background: #2563eb; }
    .hdr-right {
      margin-left: auto;
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .sitemap-meta {
      font-size: 0.78rem;
      color: #94a3b8;
    }
    .sitemap-meta a {
      color: #93c5fd;
      text-decoration: none;
    }
    .sitemap-meta a:hover { text-decoration: underline; }
    .inline-form { display: inline; margin: 0; }

    .flash {
      padding: 9px 16px;
      font-size: 0.88rem;
      border-bottom: 1px solid #334155;
      flex-shrink: 0;
    }
    .flash-success { background: #064e3b; color: #a7f3d0; }
    .flash-error { background: #7f1d1d; color: #fecaca; }

    .admin-layout {
      display: flex;
      flex: 1;
      min-height: 0;
      overflow: hidden;
    }
    .tree-sidebar {
      width: 340px;
      flex-shrink: 0;
      background: #0b1120;
      border-right: 1px solid #334155;
      overflow-y: auto;
      padding: 10px 8px 24px;
    }
    .admin-tree-list {
      list-style: none;
      margin: 0;
      padding: 0;
    }
    .admin-tree-list .admin-tree-list {
      padding-left: 14px;
      border-left: 1px solid #1e293b;
      margin-left: 8px;
    }
    .admin-tree-row {
      display: flex;
      align-items: center;
      gap: 6px;
      padding: 5px 6px;
      border-radius: 5px;
      margin-bottom: 2px;
    }
    .admin-tree-row:hover { background: #1e293b; }
    .admin-tree-row.is-editing {
      background: #064e3b;
      outline: 1px solid #10b981;
    }
    .node-link {
      display: flex;
      align-items: center;
      gap: 6px;
      flex: 1;
      min-width: 0;
      color: #e2e8f0;
      text-decoration: none;
      font-size: 0.84rem;
    }
    .node-title {
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
    .row-actions {
      display: flex;
      align-items: center;
      gap: 3px;
      flex-shrink: 0;
    }
    .mini-btn {
      background: #1e293b;
      color: #cbd5e1;
      border: 1px solid #334155;
      border-radius: 4px;
      font-size: 0.72rem;
      padding: 2px 6px;
      cursor: pointer;
    }
    .mini-btn:hover { background: #334155; color: #fff; }
    .btn-on { background: #065f46; border-color: #10b981; color: #a7f3d0; }
    .btn-off { background: #1f2937; border-color: #4b5563; color: #9ca3af; }
    .btn-del:hover { background: #991b1b; border-color: #ef4444; color: #fecaca; }

    .editor-main {
      flex: 1;
      min-width: 0;
      overflow-y: auto;
      padding: 20px 26px 48px;
    }
    .editor-container {
      max-width: 920px;
    }
    .editor-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      margin-bottom: 16px;
    }
    .editor-header h2 {
      margin: 0;
      font-size: 1.15rem;
      color: #f8fafc;
    }
    .view-live-link {
      color: #93c5fd;
      font-size: 0.85rem;
      text-decoration: none;
    }
    .view-live-link:hover { text-decoration: underline; }

    .form-grid {
      display: grid;
      grid-template-columns: 1fr 160px 220px;
      gap: 12px;
      margin-bottom: 14px;
    }
    .field { margin-bottom: 14px; }
    .field label {
      display: block;
      font-size: 0.84rem;
      font-weight: 600;
      color: #cbd5e1;
      margin-bottom: 5px;
    }
    .field-hint {
      font-size: 0.78rem;
      color: #94a3b8;
      margin: -2px 0 6px;
    }
    input[type="text"], select, textarea {
      width: 100%;
      background: #0b1120;
      color: #f1f5f9;
      border: 1px solid #334155;
      border-radius: 6px;
      padding: 9px 11px;
      font-size: 0.9rem;
      outline: none;
    }
    input[type="text"]:focus, select:focus, textarea:focus {
      border-color: #10b981;
    }
    textarea {
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
      line-height: 1.5;
      resize: vertical;
    }
    textarea#node-code { min-height: 280px; }
    textarea#node-explanation { min-height: 440px; }

    .checkbox-row {
      display: flex;
      align-items: center;
      gap: 8px;
      margin-bottom: 16px;
      font-size: 0.9rem;
      color: #e2e8f0;
      cursor: pointer;
    }

    .form-actions {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
    }
    .save-btn {
      background: #10b981;
      color: #06281e;
      font-weight: 700;
      border: none;
      border-radius: 6px;
      padding: 10px 20px;
      font-size: 0.92rem;
      cursor: pointer;
    }
    .save-btn:hover { background: #34d399; }
    .preview-btn {
      background: #1e293b;
      color: #e2e8f0;
      border: 1px solid #475569;
      border-radius: 6px;
      padding: 10px 18px;
      font-size: 0.9rem;
      font-weight: 600;
      cursor: pointer;
    }
    .preview-btn:hover {
      background: #334155;
      border-color: #60a5fa;
      color: #ffffff;
    }

    /* Live Tutorial Preview Panel (matches student playground styles) */
    .preview-panel {
      margin-top: 20px;
      border: 1px solid #334155;
      border-radius: 8px;
      background: #0b1120;
      overflow: hidden;
    }
    .preview-panel-bar {
      padding: 8px 14px;
      background: #162032;
      border-bottom: 1px solid #2a3649;
      font-size: 0.78rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: #93c5fd;
    }
    .tutorial-content {
      max-width: 82ch;
      padding: 20px 24px;
      color: #e2e8f0;
      font-size: 0.96rem;
      line-height: 1.65;
    }
    .tutorial-content h1,
    .tutorial-content h2,
    .tutorial-content h3 {
      color: #f8fafc;
      margin: 1.1em 0 0.45em;
      line-height: 1.3;
    }
    .tutorial-content h1:first-child,
    .tutorial-content h2:first-child,
    .tutorial-content h3:first-child {
      margin-top: 0;
    }
    .tutorial-content h1 { font-size: 1.35rem; border-bottom: 1px solid #1e293b; padding-bottom: 6px; }
    .tutorial-content h2 { font-size: 1.15rem; color: #93c5fd; }
    .tutorial-content h3 { font-size: 1.02rem; color: #6ee7b7; }
    .tutorial-content p { margin: 0 0 0.85em; }
    .tutorial-content ul,
    .tutorial-content ol { margin: 0 0 0.9em; padding-left: 1.5em; }
    .tutorial-content li { margin-bottom: 0.35em; }
    .tutorial-content li > ul { margin-top: 0.3em; margin-bottom: 0.3em; }
    .tutorial-content strong { color: #ffffff; font-weight: 700; }
    .tutorial-content code {
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
      font-size: 0.88em;
      background: #1e293b;
      color: #7dd3fc;
      padding: 2px 6px;
      border-radius: 4px;
      border: 1px solid #334155;
    }
    .tutorial-content pre {
      background: #090d16;
      border: 1px solid #1e293b;
      border-radius: 6px;
      padding: 12px 14px;
      overflow-x: auto;
      margin: 0 0 1em;
    }
    .tutorial-content pre code {
      background: transparent;
      border: none;
      padding: 0;
      color: #e2e8f0;
      font-size: 0.88rem;
      line-height: 1.5;
    }
    .tutorial-content blockquote {
      margin: 0 0 0.9em;
      padding: 8px 14px;
      border-left: 3px solid #10b981;
      background: #111c2e;
      color: #cbd5e1;
      border-radius: 0 6px 6px 0;
    }
    .preview-empty {
      color: #64748b;
      font-style: italic;
    }

    @media (max-width: 900px) {
      body { overflow: auto; height: auto; }
      .admin-layout { flex-direction: column; overflow: visible; }
      .tree-sidebar { width: 100%; border-right: none; border-bottom: 1px solid #334155; max-height: 320px; }
      .form-grid { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body data-blocked-parents="<?= admin_e(implode(',', array_map('strval', $blockedParentIds))) ?>">
  <header>
    <h1>PHP Playground Admin</h1>
    <a class="hdr-link" href="./" target="_blank" rel="noopener">Open Playground</a>
    <a class="hdr-btn hdr-btn-primary" href="admin.php">+ New Item</a>

    <div class="hdr-right">
      <?php if ($sitemapExists): ?>
        <span class="sitemap-meta"><a href="./sitemap.xml" target="_blank" rel="noopener">sitemap.xml</a> (<?= admin_e($sitemapUpdated) ?>)</span>
      <?php endif; ?>
      <form method="post" action="admin.php" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?= admin_e($csrf) ?>">
        <input type="hidden" name="action" value="generate_sitemap">
        <?php if ($formId > 0): ?>
          <input type="hidden" name="return_edit" value="<?= $formId ?>">
        <?php endif; ?>
        <button type="submit" class="hdr-btn hdr-btn-sitemap" title="Generate static sitemap.xml from enabled lessons">Generate Sitemap</button>
      </form>
      <form method="post" action="admin.php" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?= admin_e($csrf) ?>">
        <input type="hidden" name="action" value="logout">
        <button type="submit" class="hdr-btn">Logout</button>
      </form>
    </div>
  </header>

  <?php if ($flash !== null): ?>
    <div class="flash <?= ($flash['type'] ?? '') === 'error' ? 'flash-error' : 'flash-success' ?>">
      <?= admin_e((string) ($flash['message'] ?? '')) ?>
    </div>
  <?php endif; ?>

  <div class="admin-layout">
    <aside class="tree-sidebar" aria-label="Lessons Tree">
      <?php if ($allNodes === []): ?>
        <p style="padding: 12px; color: #94a3b8; font-size: 0.85rem;">No items yet. Create your first folder or lesson on the right.</p>
      <?php else: ?>
        <?php admin_render_tree($childrenByParent, 0, $formId, $csrf, $orderCol !== null); ?>
      <?php endif; ?>
    </aside>

    <main class="editor-main">
      <div class="editor-container">
        <div class="editor-header">
          <h2><?= $formId > 0 ? 'Edit Item #' . $formId : 'Create New Folder or Lesson' ?></h2>
          <?php if ($formId > 0 && $formType === 'script'): ?>
            <a class="view-live-link" href="./?lesson=<?= $formId ?>" target="_blank" rel="noopener">Open Lesson URL (?lesson=<?= $formId ?>) &rarr;</a>
          <?php endif; ?>
        </div>

        <form method="post" action="admin.php">
          <input type="hidden" name="csrf_token" value="<?= admin_e($csrf) ?>">
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= $formId ?>">

          <div class="form-grid">
            <div class="field" style="margin-bottom: 0;">
              <label for="node-title">Title</label>
              <input id="node-title" type="text" name="title" value="<?= admin_e($formTitle) ?>" required>
            </div>

            <div class="field" style="margin-bottom: 0;">
              <label for="node-type">Type</label>
              <select id="node-type" name="type">
                <option value="script"<?= $formType === 'script' ? ' selected' : '' ?>>Script (Lesson)</option>
                <option value="folder"<?= $formType === 'folder' ? ' selected' : '' ?>>Folder (Module)</option>
              </select>
            </div>

            <div class="field" style="margin-bottom: 0;">
              <label for="parent-id">Parent Folder</label>
              <select id="parent-id" name="parent_id">
                <option value="0">(Top Level)</option>
                <?php admin_render_folder_options($childrenByParent, 0, 1, $formParentId); ?>
              </select>
            </div>
          </div>

          <label class="checkbox-row">
            <input type="checkbox" name="is_enabled" value="1"<?= $formEnabled ? ' checked' : '' ?>>
            Enabled (visible and runnable for students)
          </label>

          <div class="field script-only-fields">
            <label for="node-code">Starter PHP Code</label>
            <textarea id="node-code" name="code" spellcheck="false"><?= admin_e($formCode) ?></textarea>
          </div>

          <div class="field script-only-fields">
            <label for="node-explanation">Tutorial / Explanation for Students (Markdown)</label>
            <p class="field-hint">Supports <code># Headings</code>, <code>**bold**</code>, <code>*italic*</code>, <code>`inline code`</code>, numbered/bulleted lists, and <code>```php</code> code blocks.</p>
            <textarea id="node-explanation" name="explanation" spellcheck="true"><?= admin_e($formExplanation) ?></textarea>
          </div>

          <div class="form-actions">
            <button type="submit" class="save-btn">Save Changes</button>
            <button type="button" id="preview-tutorial-btn" class="preview-btn script-only-fields" aria-expanded="false">Preview</button>
          </div>

          <div id="tutorial-preview-panel" class="preview-panel script-only-fields" hidden>
            <div class="preview-panel-bar">Live Student Tutorial Preview</div>
            <div id="tutorial-preview-content" class="tutorial-content"></div>
          </div>
        </form>
      </div>
    </main>
  </div>

  <script src="./admin.js"></script>
</body>
</html>