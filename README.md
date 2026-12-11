# Zero-Bloat PHP Playground

A fast, privacy-first, interactive **PHP 8.4** learning environment and tutorial platform that executes PHP code **100% client-side in the browser via WebAssembly**—with zero ads, zero student tracking cookies, zero external CDNs, and zero login walls.

* **Live Demo:** [https://it-india.org/php/](https://it-india.org/php/)

---

## Key Features

* **100% Client-Side PHP 8.4 Execution:** Runs PHP 8.4.1 (with 22 extensions including PDO, JSON, PCRE, bcmath, mbstring/ctype, tokenizer, and session) inside a dedicated Web Worker (`worker.js`) so scripts never freeze the UI.
* **Sandboxed Output & Infinite-Loop Protection:** Renders HTML output inside an isolated `<iframe sandbox="allow-scripts">` via `srcdoc`, caps input at 50 KB, and terminates runaway scripts automatically after 3 seconds.
* **Distraction-Free Learning Workspace:**
  * Collapsible, searchable module and lesson sidebar with instant switching.
  * **Study Mode** for side-by-side chapter reading without editor clutter.
  * **Resizable Tutorial Pane** (drag bar + double-click reset) plus per-pane minimize and maximize controls.
  * Floating non-blocking progress card during the initial ~7 MB WebAssembly engine download.
* **SEO-Friendly URLs & Server-Side Rendering:** Clean `?lesson=ID` query URLs with server-rendered titles, meta descriptions, canonical tags, and tutorial HTML in `index.php` for search engine indexing, while preserving instant SPA navigation for students.
* **Built-In Admin Panel & Sitemap Generator:** Password-protected CMS (`admin.php`) with CSRF protection, session rate limiting, folder/lesson ordering, live Markdown tutorial preview, and one-click static `sitemap.xml` generation.
* **Safe Zero-`innerHTML` Markdown Renderer:** Custom dependency-free Markdown parser in both `app.js` and `admin.js` that builds DOM nodes strictly via `createElement` and `createTextNode`.

---

## Directory Structure

Keep `data/` **outside** your public web root so the SQLite database and `config.php` are never directly reachable over HTTP:

```text
├── .gitignore
├── README.md
├── data/
│   └── php-playground/          # Private directory (above public web root)
│       ├── config.example.php   # Sanitized configuration template
│       ├── config.php           # Local admin password hash (gitignored)
│       ├── db.php               # Hardened SQLite PDO connection helper
│       ├── seed.php             # Initial curriculum seeder
│       └── lessons.sqlite       # SQLite curriculum database
└── public/
    └── php/                     # Public web directory (e.g., [https://example.com/php/](https://example.com/php/))
        ├── index.php            # SSR lesson landing page & workspace UI
        ├── style.css            # Responsive split-pane & Study Mode styles
        ├── app.js               # Workspace controller, router & Markdown renderer
        ├── worker.js            # Dedicated Web Worker for php-wasm
        ├── api.php              # Read-only JSON endpoint for lesson tree
        ├── admin.php            # Password-protected lesson & sitemap manager
        ├── admin.js             # Admin UI & live Markdown preview helper
        └── vendor/              # Self-hosted php-wasm (.mjs & .wasm) runtime files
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
git clone [https://github.com/AdminArorA007/php-playground.git](https://github.com/AdminArorA007/php-playground.git)
cd php-playground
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
* `public/php/` (so `admin.php` can atomically write `public/php/sitemap.xml`)

### 4. Web Server & Content-Security-Policy (CSP)

Point your virtual host's document root to `public/` (so `/php/` maps to `public/php/` and `data/` remains unreachable above the web root).

If your reverse proxy or CDN overrides response headers, ensure the `Content-Security-Policy` on `/php/*` matches `index.php` so Emscripten/WebAssembly can compile and run inside the Web Worker:

* `script-src 'self' 'unsafe-inline' 'unsafe-eval' 'wasm-unsafe-eval'`
* `worker-src 'self' blob:`
* `connect-src 'self' blob: data:`
* `frame-src 'self' blob: data:`

*(Note: If deploying behind Cloudflare, avoid enabling **Bot Fight Mode** on `/php/*`, as background Web Worker requests for the `.wasm` binary can trigger HTML challenge pages.)*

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