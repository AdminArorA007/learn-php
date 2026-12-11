# Zero-Bloat PHP Playground

A fast, privacy-first, interactive **PHP 8.4** learning environment and tutorial platform that executes PHP code **100% client-side in the browser via WebAssembly**—with zero ads, zero student tracking cookies, zero external CDNs, and zero login walls.

* **Live Demo:** [https://it-india.org/php/](https://it-india.org/php/)

---

## Visual Tour & Workspace Features

### 1. Default Four-Pane Learning Workspace
![Default Workspace Layout](ss1.jpg)

The default desktop view combines a searchable curriculum sidebar on the left with a live **PHP Code** editor, an isolated **Output** preview (`PHP 8.4.1`), and a formatted **Tutorial / Explanation** pane below. Selecting any lesson loads its starter code, executes it automatically in the browser via WebAssembly, and opens the corresponding chapter notes.

### 2. Study Mode (Side-by-Side Chapter Reader)
![Study Mode](ss2.jpg)

Clicking **Study Mode** in the top header hides the code editor and output panes so students can read long-form tutorials comfortably while keeping the module navigation tree open on the left. Clicking through chapters in the sidebar preserves Study Mode for uninterrupted sequential reading.

### 3. One-Click Layout Reset (`Restore Panes`)
![Restore Panes Button](ss3.jpg)

Whenever the workspace layout is customized—such as entering Study Mode, collapsing the sidebar, minimizing/maximizing panes, or dragging the tutorial divider—the **Restore Panes** button highlights in emerald green. Clicking it (or pressing `Esc`) immediately resets all panes back to the default four-pane split layout.

### 4. Draggable Tutorial Pane Divider
![Draggable Tutorial Divider](ss4.jpg)

A horizontal drag bar separates the top coding panes from the bottom tutorial pane, highlighting in green on hover or drag. Students can drag the divider up or down to adjust reading height on desktop or touch screens, or double-click it to snap back to the default `36vh` height.

### 5. Distraction-Free Full-Screen Tutorial View
![Distraction-Free Tutorial View](ss5.jpg)

Toggling **Lessons** off while in **Study Mode** collapses the left sidebar and expands the tutorial across the entire viewport. This creates a clean, full-screen reading layout with syntax-styled code blocks and constrained `82ch` line length for effortless reading.

### 6. Maximized Output Focus Mode
![Maximized Output Pane](ss6.jpg)

Each pane header bar includes minimize (`—`) and maximize (`⛶`) controls. Maximizing the **Output** pane expands the sandboxed `<iframe>` across the full workspace so students can inspect HTML forms, tables, and rendered layouts without scrolling constraints.

### 7. Maximized PHP Code Focus Mode
![Maximized PHP Code Pane](ss7.jpg)

Maximizing the **PHP Code** pane gives full-screen room for writing and testing longer scripts using `Tab` indentation and `Ctrl + Enter` (or `Cmd + Enter`) execution. Clicking the restore icon in the top-right corner of the pane bar—or pressing `Esc`—returns immediately to the split view.

---

## Key Features

* **100% Client-Side PHP 8.4 Execution:** Runs PHP 8.4.1 (with 22 extensions including PDO, JSON, PCRE, bcmath, ctype, tokenizer, and session) inside a dedicated Web Worker (`worker.js`) so scripts never freeze the UI.
* **Sandboxed Output & Infinite-Loop Protection:** Renders HTML output inside an isolated `<iframe sandbox="allow-scripts">` via `srcdoc`, caps input at 50 KB, and terminates runaway scripts automatically after 3 seconds.
* **SEO-Friendly URLs & Server-Side Rendering:** Clean `?lesson=ID` query URLs with server-rendered titles, meta descriptions, canonical tags, and tutorial HTML in `index.php` for search engine indexing, while preserving instant SPA navigation for students.
* **Built-In Admin Panel & Sitemap Generator:** Password-protected CMS (`admin.php`) with CSRF protection, session rate limiting, folder/lesson ordering, live Markdown tutorial preview, and one-click static `sitemap.xml` generation.
* **Safe Zero-`innerHTML` Markdown Renderer:** Custom dependency-free Markdown parser in both `app.js` and `admin.js` that builds DOM nodes strictly via `createElement` and `createTextNode`.

---

## Directory Structure

In production, keep `data/` **outside** your public web root so the SQLite database and `config.php` are never directly reachable over HTTP:

```text
├── .gitignore
├── README.md
├── index.php                # SSR lesson landing page & workspace UI
├── style.css                # Responsive split-pane & Study Mode styles
├── app.js                   # Workspace controller, router & Markdown renderer
├── worker.js                # Dedicated Web Worker for php-wasm
├── api.php                  # Read-only JSON endpoint for lesson tree
├── admin.php                # Password-protected lesson & sitemap manager
├── admin.js                 # Admin UI & live Markdown preview helper
├── admin.css                # Admin stylesheet
├── vendor/                  # Self-hosted php-wasm (.mjs & .wasm) runtime files
└── data/
    └── php-playground/      # Private directory (move above public web root in production)
        ├── config.example.php
        ├── config.php       # Local admin password hash (gitignored)
        ├── db.php           # Hardened SQLite PDO connection helper
        ├── seed.php         # Initial curriculum seeder
        └── lessons.sqlite   # SQLite curriculum database
```

---

## Requirements

* **Server-side:** PHP **8.1+** with the `pdo_sqlite` extension enabled (used only for serving `index.php`, `api.php`, and `admin.php`).
* **Web server:** Caddy, Nginx, Apache, or PHP's built-in development server.
* **Client-side:** Any modern desktop or mobile browser with WebAssembly and Web Workers enabled.

---

## Quick Setup & Deployment

> **Cloudflare Warning:** Do **not** enable **Bot Fight Mode** on the domain or path hosting this app—it intercepts background Web Worker requests for the `.wasm` runtime with HTML challenge pages, causing the playground to crash (and can take several hours to wear off even after being disabled).

### 1. Clone the Repository

```bash
git clone https://github.com/AdminArorA007/learn-php.git
cd learn-php
```

### 2. Configure the Admin Password

Copy the example configuration file and generate a bcrypt/Argon2 password hash:

```bash
cp data/php-playground/config.example.php data/php-playground/config.php
php -r "echo password_hash('ReplaceWithAStrongPassword', PASSWORD_DEFAULT) . PHP_EOL;"
```

Paste the generated hash into `PG_ADMIN_PASSWORD_HASH` inside `data/php-playground/config.php`.

### 3. Initialize the Database & Permissions

If `data/php-playground/lessons.sqlite` does not exist yet, run `seed.php` from the command line:

```bash
php data/php-playground/seed.php
```

Ensure your web server user (for example, `www-data`) has read/write permissions on:

* `data/php-playground/` and `data/php-playground/lessons.sqlite` (for SQLite WAL/journal writes and admin edits)
* Your public web directory (so `admin.php` can atomically write `sitemap.xml`)

### 4. Web Server & Content-Security-Policy (CSP)

When deploying to production, place `data/` above your web root and update the `require_once` path to `db.php` in `index.php`, `api.php`, and `admin.php` to match your directory layout.

If your reverse proxy or CDN overrides response headers, ensure the `Content-Security-Policy` matches `index.php` so Emscripten/WebAssembly can compile and run inside the Web Worker:

* `script-src 'self' 'unsafe-inline' 'unsafe-eval' 'wasm-unsafe-eval'`
* `worker-src 'self' blob:`
* `connect-src 'self' blob: data:`
* `frame-src 'self' blob: data:`

---

## Keyboard Shortcuts & Controls

| Shortcut / Action | Behavior |
| :--- | :--- |
| **`Ctrl + Enter`** / **`Cmd + Enter`** | Run the current PHP script immediately |
| **`Tab`** (inside code editor) | Insert 4 spaces |
| **`Esc`** | Exit maximized pane focus mode or exit Study Mode |
| **Double-click tutorial divider** | Reset tutorial pane height to default (`36vh`) |
| **Click minimized pane bar** | Expand minimized Code, Output, or Tutorial pane |

---

## Security Architecture

* **Execution Isolation:** All student PHP output is rendered inside `<iframe id="preview" sandbox="allow-scripts">` via `srcdoc`, preventing student JavaScript from accessing the parent DOM, admin session cookies, or `localStorage`.
* **Strict Admin Hardening:** `admin.php` enforces `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `noindex, nofollow` robots headers, `Strict` + `HttpOnly` session cookies (`pg_admin_sess`), constant-time CSRF token verification (`hash_equals`), session ID regeneration on login, and a 30-second lockout after 5 failed login attempts.
* **XSS-Safe Rendering:** Both server-side (`pg_render_tutorial_html`) and client-side (`renderTutorialMarkdown`) tutorial renderers escape all untrusted text and never inject raw HTML.
