<?php
declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
// Single CSP for /php/ — must match the Caddy /php/* handle. Both headers are enforced, so they must be identical.
// php-wasm needs unsafe-inline + unsafe-eval + wasm-unsafe-eval (Emscripten creates inline script/style, uses eval/new Function, and compiles WASM).
// worker-src/child-src + connect-src blob: are needed for Worker + .wasm fetch. Beacon (static.cloudflareinsights.com) is intentionally NOT allowed — it's only Cloudflare analytics, blocking it is harmless.
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' 'wasm-unsafe-eval'; script-src-elem 'self' 'unsafe-inline'; script-src-attr 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; style-src-elem 'self' 'unsafe-inline'; style-src-attr 'self' 'unsafe-inline'; worker-src 'self' blob:; child-src 'self' blob:; connect-src 'self' blob: data:; img-src 'self' data: blob: https:; font-src 'self' data:; media-src 'self' data: blob:; frame-src 'self' blob: data:; object-src 'none'; base-uri 'self'; form-action 'self';");

require_once __DIR__ . '/../../data/php-playground/db.php';

function pg_e(string $val): string
{
    return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pg_detect_base_url(): string
{
    if (defined('PG_BASE_URL') && is_string(PG_BASE_URL) && PG_BASE_URL !== '') {
        return rtrim(PG_BASE_URL, '/') . '/';
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $isHttps ? 'https' : 'http';

    $rawHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $host = preg_match('/^(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.-]+)(?::\d+)?$/', $rawHost) ? $rawHost : 'localhost';

    $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
    $path = rtrim($scriptDir, '/') . '/';

    return "{$scheme}://{$host}{$path}";
}

function pg_render_inline_md(string $text): string
{
    $parts = preg_split('/(`[^`]+`|\*\*[^*]+\*\*|\*[^*]+\*)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return pg_e($text);
    }

    $out = '';
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }
        $len = strlen($part);
        if ($len >= 2 && $part[0] === '`' && $part[$len - 1] === '`') {
            $out .= '<code>' . pg_e(substr($part, 1, -1)) . '</code>';
        } elseif ($len >= 4 && substr($part, 0, 2) === '**' && substr($part, -2) === '**') {
            $out .= '<strong>' . pg_e(substr($part, 2, -2)) . '</strong>';
        } elseif ($len >= 2 && $part[0] === '*' && $part[$len - 1] === '*') {
            $out .= '<em>' . pg_e(substr($part, 1, -1)) . '</em>';
        } else {
            $out .= pg_e($part);
        }
    }
    return $out;
}

function pg_render_tutorial_html(string $markdown): string
{
    $trimmed = trim($markdown);
    if ($trimmed === '') {
        return '<p class="tutorial-empty">No tutorial notes have been added for this lesson yet.</p>';
    }

    $lines = preg_split('/\r\n|\r|\n/', $trimmed) ?: [];
    $total = count($lines);
    $i = 0;
    $html = '';

    while ($i < $total) {
        $line = $lines[$i];
        $trimLine = trim($line);

        if (str_starts_with($trimLine, '```')) {
            $codeLines = [];$i++;
            while ($i <$total && !str_starts_with(trim($lines[$i]), '```')) {
                $codeLines[] = $lines[$i];
                $i++;
            }
            if ($i < $total) {
                $i++;
            }
            $html .= '<pre><code>' . pg_e(implode("\n", $codeLines)) . '</code></pre>';
            continue;
        }

        if ($trimLine === '') {
            $i++;
            continue;
        }

        if (preg_match('/^(#{1,3})\s+(.*)$/', $line, $m)) {
            $lvl = strlen($m[1]);
            $html .= "<h{$lvl}>" . pg_render_inline_md($m[2]) . "</h{$lvl}>";
            $i++;
            continue;
        }

        if (str_starts_with($trimLine, '> ')) {
            $quoteLines = [];
            while ($i < $total && str_starts_with(trim($lines[$i]), '> ')) {
                $quoteLines[] = substr(trim($lines[$i]), 2);
                $i++;
            }
            $html .= '<blockquote>' . pg_render_inline_md(implode(' ', $quoteLines)) . '</blockquote>';
            continue;
        }

        if (preg_match('/^\d+\.\s+/', $trimLine)) {
            $html .= '<ol>';
            while ($i < $total && preg_match('/^\d+\.\s+/', trim($lines[$i]))) {
                $itemText = preg_replace('/^\d+\.\s+/', '', trim($lines[$i])) ?? '';
                $html .= '<li>' . pg_render_inline_md($itemText);
                $i++;

                if ($i < $total && preg_match('/^\s+[-*•]\s+/', $lines[$i])) {
                    $html .= '<ul>';
                    while ($i < $total && preg_match('/^\s+[-*•]\s+/', $lines[$i])) {
                        $subText = preg_replace('/^[-*•]\s+/', '', trim($lines[$i])) ?? '';
                        $html .= '<li>' . pg_render_inline_md($subText) . '</li>';
                        $i++;
                    }
                    $html .= '</ul>';
                }
                $html .= '</li>';
            }
            $html .= '</ol>';
            continue;
        }

        if (preg_match('/^[-*•]\s+/', $trimLine)) {
            $html .= '<ul>';
            while ($i < $total && preg_match('/^[-*•]\s+/', trim($lines[$i]))) {
                $itemText = preg_replace('/^[-*•]\s+/', '', trim($lines[$i])) ?? '';
                $html .= '<li>' . pg_render_inline_md($itemText);
                $i++;

                if ($i < $total && preg_match('/^\s+[-*•]\s+/', $lines[$i])) {
                    $html .= '<ul>';
                    while ($i < $total && preg_match('/^\s+[-*•]\s+/', $lines[$i])) {
                        $subText = preg_replace('/^[-*•]\s+/', '', trim($lines[$i])) ?? '';
                        $html .= '<li>' . pg_render_inline_md($subText) . '</li>';
                        $i++;
                    }
                    $html .= '</ul>';
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
            continue;
        }

        $paraLines = [];
        while (
            $i < $total &&
            trim($lines[$i]) !== '' &&
            !str_starts_with(trim($lines[$i]), '```') &&
            !str_starts_with(trim($lines[$i]), '> ') &&
            !preg_match('/^#{1,3}\s+/', $lines[$i]) &&
            !preg_match('/^\d+\.\s+/', trim($lines[$i])) &&
            !preg_match('/^[-*•]\s+/', trim($lines[$i]))
        ) {
            $paraLines[] = trim($lines[$i]);$i++;
        }
        $html .= '<p>' . pg_render_inline_md(implode(' ', $paraLines)) . '</p>';
    }

    return $html;
}

function pg_build_meta_description(string $title, string$explanation): string
{
    $plain = preg_replace('/```[\s\S]*?```/', ' ', $explanation) ?? $explanation;
    $plain = preg_replace('/[#>*`_\-\[\]]+/', ' ', $plain) ?? $plain;
    $plain = trim((string) preg_replace('/\s+/', ' ', $plain));

    if ($plain === '') {
        return "Run and learn {$title} interactively in PHP 8.4 directly inside your browser.";
    }

    if (mb_strlen($plain) > 158) {
        $plain = rtrim(mb_substr($plain, 0, 155)) . '...';
    }
    return $plain;
}

$activeLesson = null;
$rawLessonParam = $_GET['lesson'] ?? '';
$requestedId = (is_string($rawLessonParam) && ctype_digit($rawLessonParam)) ? (int) $rawLessonParam : 0;

try {
    $pdo = pg_get_db();
    $rows = $pdo->query('SELECT id, parent_id, type, title, code, explanation, is_enabled FROM nodes')->fetchAll();

    $byId = [];
    foreach ($rows as $r) {
        $byId[(int) $r['id']] = $r;
    }

    if ($requestedId > 0 && isset($byId[$requestedId]) && $byId[$requestedId]['type'] === 'script') {
        $seen = [];
        $curr = $requestedId;
        $enabled = true;
        while ($curr !== 0 && isset($byId[$curr])) {
            if (isset($seen[$curr]) || (int) $byId[$curr]['is_enabled'] !== 1) {
                $enabled = false;
                break;
            }
            $seen[$curr] = true;
            $curr = (int) ($byId[$curr]['parent_id'] ?? 0);
        }
        if ($enabled) {
            $activeLesson = $byId[$requestedId];
        }
    }
} catch (Throwable $e) {
    $activeLesson = null;
}

$baseUrl = pg_detect_base_url();
if ($activeLesson !== null) {
    $lessonId = (int) $activeLesson['id'];
    $lessonTitle = (string) $activeLesson['title'];
    $pageTitle = $lessonTitle . ' — Zero-Bloat PHP Playground';
    $canonicalUrl = $baseUrl . '?lesson=' . $lessonId;
    $metaDescription = pg_build_meta_description($lessonTitle, (string) $activeLesson['explanation']);
    $initialCode = (string) $activeLesson['code'];
    $initialTutorialHtml = pg_render_tutorial_html((string) $activeLesson['explanation']);
    $hasInitialTutorial = trim((string) $activeLesson['explanation']) !== '';
} else {
    $lessonTitle = '';
    $pageTitle = 'Zero-Bloat PHP Playground — Learn & Run PHP 8.4 in Your Browser';
    $canonicalUrl = $baseUrl;
    $metaDescription = 'Interactive PHP 8.4 playground and step-by-step tutorials running 100% locally in your browser via WebAssembly. Zero ads, zero cookies, zero login walls.';
    $initialCode = "<?php\necho \"<h2>Hello from PHP \" . phpversion() . \"</h2>\";\necho \"<p>Pick any lesson from the left sidebar to run it instantly!</p>\";\n?>";
    $initialTutorialHtml = '<p class="tutorial-empty">Select any lesson from the left sidebar to view its explanation.</p>';
    $hasInitialTutorial = false;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= pg_e($pageTitle) ?></title>
  <meta name="description" content="<?= pg_e($metaDescription) ?>">
  <link rel="canonical" href="<?= pg_e($canonicalUrl) ?>">
  <link rel="stylesheet" href="./style.css">
</head>
<body>
  <header>
    <button id="toggle-sidebar" class="icon-btn" type="button" title="Toggle Lessons Sidebar">&#9776; Lessons</button>
    <button id="run-btn" type="button">Run PHP</button>
    <label class="autorun-label" title="Run automatically when you select a lesson">
      <input id="autorun-chk" type="checkbox" checked> Auto-run
    </label>
    <span id="lesson-title"><?= pg_e($lessonTitle) ?></span>
    <span id="status">Loading PHP 8.4 engine...</span>
    <div class="header-right">
      <span class="hint">Ctrl+Enter: Run &bull; Esc: Restore</span>
      <button id="study-mode-btn" class="icon-btn" type="button" title="Study Mode: Read tutorials side-by-side with the lesson tree">Study Mode</button>
      <button id="restore-panes-btn" class="icon-btn" type="button" title="Restore all panes to default layout">Restore Panes</button>
    </div>
  </header>

  <div class="app-body">
    <div class="top-workspace" id="top-workspace">
      <aside id="sidebar" aria-label="PHP Lessons Tree">
        <div class="sidebar-top">
          <input id="tree-search" type="search" placeholder="Filter lessons..." aria-label="Filter lessons">
        </div>
        <div id="lesson-tree">
          <div class="tree-empty">Loading lessons...</div>
        </div>
      </aside>

      <div class="panes-grid" id="panes-grid">
        <section id="pane-code" class="pane" aria-label="PHP Code Pane">
          <div class="pane-bar" data-pane-bar="code">
            <span class="pane-title">PHP Code</span>
            <div class="pane-controls">
              <button type="button" class="pane-btn" data-action="minimize" data-pane="code" title="Minimize PHP Code">&#8212;</button>
              <button type="button" class="pane-btn" data-action="maximize" data-pane="code" title="Maximize PHP Code">&#9974;</button>
            </div>
          </div>
          <textarea id="code" spellcheck="false" aria-label="PHP Code Editor"><?= pg_e($initialCode) ?></textarea>
        </section>

        <section id="pane-output" class="pane" aria-label="Output Pane">
          <div class="pane-bar" data-pane-bar="output">
            <span class="pane-title">Output</span>
            <div class="pane-controls">
              <button type="button" class="pane-btn" data-action="minimize" data-pane="output" title="Minimize Output">&#8212;</button>
              <button type="button" class="pane-btn" data-action="maximize" data-pane="output" title="Maximize Output">&#9974;</button>
            </div>
          </div>
          <div class="output-pane">
            <pre id="error-box" hidden></pre>
            <div id="engine-loader" class="engine-loader" role="status" aria-live="polite" hidden>
              <div class="engine-loader-card">
                <div class="engine-loader-top">
                  <span id="engine-loader-title" class="engine-loader-title">Downloading PHP 8.4 Engine...</span>
                  <span id="engine-loader-pct" class="engine-loader-pct">0%</span>
                </div>
                <div id="engine-loader-track" class="engine-loader-track" role="progressbar" aria-label="PHP engine loading progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                  <div id="engine-loader-bar" class="engine-loader-bar"></div>
                </div>
                <p id="engine-loader-sub" class="engine-loader-sub">First-time download (~7 MB). You can read the tutorial while this finishes.</p>
              </div>
            </div>
            <iframe id="preview" sandbox="allow-scripts" title="PHP Output"></iframe>
          </div>
        </section>
      </div>
    </div>

    <section id="pane-tutorial" class="pane tutorial-pane" aria-label="Tutorial Explanation Pane">
      <div id="tutorial-resizer" class="tutorial-resizer" role="separator" aria-orientation="horizontal" aria-label="Resize tutorial pane" title="Drag up or down to resize tutorial pane"></div>
      <div class="pane-bar" data-pane-bar="tutorial">
        <span class="pane-title">Tutorial / Explanation</span>
        <span id="tutorial-badge" class="pane-sub"><?= ($activeLesson !== null && !$hasInitialTutorial) ? '(Empty)' : '' ?></span>
        <div class="pane-controls">
          <button type="button" class="pane-btn" data-action="minimize" data-pane="tutorial" title="Minimize Tutorial">&#8212;</button>
          <button type="button" class="pane-btn" data-action="maximize" data-pane="tutorial" title="Maximize Tutorial">&#9974;</button>
        </div>
      </div>
      <div id="tutorial-scroll" class="tutorial-scroll">
        <div id="tutorial-content" class="tutorial-content"><?= $initialTutorialHtml ?></div>
      </div>
    </section>
  </div>

  <script type="module" src="./app.js"></script>
</body>
</html>