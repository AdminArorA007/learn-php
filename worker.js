globalThis.window = globalThis;

let currentId = 0;

self.addEventListener('unhandledrejection', (e) => {
  self.postMessage({
    type: 'result',
    id: currentId,
    output: '',
    errors: 'Engine error: ' + (e.reason?.message || e.reason)
  });
});

if (typeof globalThis.document === 'undefined') {
  const vendorBase = new URL('./vendor/', self.location.href).href;
  globalThis.document = {
    URL: self.location.href,
    baseURI: self.location.href,
    location: self.location,
    currentScript: { src: `${vendorBase}php8.4-web.mjs` },
    head: { appendChild() {}, removeChild() {} },
    body: { appendChild() {}, removeChild() {} },
    createElement(tag) {
      return {
        tagName: String(tag).toUpperCase(),
        style: {},
        setAttribute() {},
        appendChild() {},
        addEventListener() {}
      };
    },
    getElementsByTagName() { return []; },
    querySelector() { return null; },
    querySelectorAll() { return []; },
    addEventListener() {},
    removeEventListener() {}
  };
}

let PhpWebClass = null;

async function getPhpWeb() {
  if (!PhpWebClass) {
    const mod = await import('./vendor/PhpWeb.mjs');
    PhpWebClass = mod.PhpWeb;
  }
  return PhpWebClass;
}

async function createPhpInstance() {
  const PhpWeb = await getPhpWeb();
  const php = new PhpWeb({
    locateFile: (file) => new URL(`./vendor/${file}`, self.location.href).href
  });

  await new Promise((resolve, reject) => {
    const onReady = () => {
      php.removeEventListener('error', onBootError);
      resolve();
    };
    const onBootError = (e) => {
      php.removeEventListener('ready', onReady);
      const msg = Array.isArray(e?.detail) ? e.detail.join('') : 'Failed to initialize PHP runtime.';
      reject(new Error(msg));
    };
    php.addEventListener('ready', onReady, { once: true });
    php.addEventListener('error', onBootError, { once: true });
  });

  return php;
}

function buildRequestBootstrap(request) {
  const safePayload = {
    method: request?.method === 'POST' ? 'POST' : 'GET',
    get: request?.get && typeof request.get === 'object' ? request.get : {},
    post: request?.post && typeof request.post === 'object' ? request.post : {}
  };

  const escapedJson = JSON.stringify(safePayload)
    .replace(/\\/g, '\\\\')
    .replace(/'/g, "\\'");

  return (
    `<?php $__req = json_decode('${escapedJson}', true) ?: []; ` +
    `$_SERVER['REQUEST_METHOD'] = ($__req['method'] ?? 'GET') === 'POST' ? 'POST' : 'GET'; ` +
    `$_GET = is_array($__req['get'] ?? null) ? $__req['get'] : []; ` +
    `$_POST = is_array($__req['post'] ?? null) ? $__req['post'] : []; ` +
    `$_REQUEST = array_merge($_GET, $_POST); ` +
    `unset($__req); ?>`
  );
}

self.onmessage = async (event) => {
  const msg = event.data || {};

  if (msg.type === 'warmup') {
    try {
      await createPhpInstance();
      self.postMessage({ type: 'warmup-done' });
    } catch (err) {
      self.postMessage({
        type: 'warmup-error',
        errors: err?.message || 'Failed to load PHP engine.'
      });
    }
    return;
  }

  const { id, code, request } = msg;
  if (typeof code !== 'string') return;
  currentId = id;

  const stdout = [];
  const stderr = [];

  try {
    const php = await createPhpInstance();

    php.addEventListener('output', (e) => {
      if (Array.isArray(e.detail)) stdout.push(...e.detail);
    });

    php.addEventListener('error', (e) => {
      if (Array.isArray(e.detail)) stderr.push(...e.detail);
    });

    // Engine is ready; tell app.js to start the 3-second execution timer now
    self.postMessage({ type: 'run-started', id });

    const fullCode = buildRequestBootstrap(request) + code;
    await php.run(fullCode);

    self.postMessage({
      type: 'result',
      id,
      output: stdout.join(''),
      errors: stderr.join('').trim()
    });
  } catch (err) {
    self.postMessage({
      type: 'result',
      id,
      output: stdout.join(''),
      errors: err?.message || 'Execution failed.'
    });
  }
};