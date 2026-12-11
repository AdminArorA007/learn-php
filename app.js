const toggleSidebarBtn = document.getElementById('toggle-sidebar');
const studyModeBtn = document.getElementById('study-mode-btn');
const restorePanesBtn = document.getElementById('restore-panes-btn');
const runBtn = document.getElementById('run-btn');
const autorunChk = document.getElementById('autorun-chk');
const lessonTitleEl = document.getElementById('lesson-title');
const statusEl = document.getElementById('status');
const treeSearchEl = document.getElementById('tree-search');
const lessonTreeEl = document.getElementById('lesson-tree');
const panesGridEl = document.getElementById('panes-grid');
const codeEl = document.getElementById('code');
const errorBox = document.getElementById('error-box');
const preview = document.getElementById('preview');
const tutorialResizerEl = document.getElementById('tutorial-resizer');
const tutorialBadgeEl = document.getElementById('tutorial-badge');
const tutorialScrollEl = document.getElementById('tutorial-scroll');
const tutorialContentEl = document.getElementById('tutorial-content');

const engineLoaderEl = document.getElementById('engine-loader');
const engineLoaderTitleEl = document.getElementById('engine-loader-title');
const engineLoaderPctEl = document.getElementById('engine-loader-pct');
const engineLoaderTrackEl = document.getElementById('engine-loader-track');
const engineLoaderBarEl = document.getElementById('engine-loader-bar');
const engineLoaderSubEl = document.getElementById('engine-loader-sub');

const paneEls = {
  code: document.getElementById('pane-code'),
  output: document.getElementById('pane-output'),
  tutorial: document.getElementById('pane-tutorial')
};

const LOAD_TIMEOUT_MS = 30000;
const EXEC_TIMEOUT_MS = 3000;
const MAX_CODE_BYTES = 50000;
const LOADER_SHOW_DELAY_MS = 1500;
const BASE_PAGE_TITLE = 'Zero-Bloat PHP Playground';

let worker = null;
let currentRunId = 0;
let activeTimer = null;
let engineReady = false;
let pendingAutoRun = false;
let allNodes = [];
let activeLessonId = null;

// Floating engine loader state
let loaderDelayTimer = null;
let loaderProgressTimer = null;
let loaderHideTimer = null;
let loaderStartTime = 0;
let loaderPercent = 0;
let hasExplicitProgress = false;

// Layout state
let studyMode = false;
let maximizedPane = null; // 'code' | 'output' | 'tutorial' | null
const minimizedState = {
  code: false,
  output: false,
  tutorial: true
};

if (window.innerWidth <= 820) {
  document.body.classList.add('sidebar-collapsed');
}

function clearLoaderTimers() {
  if (loaderDelayTimer) {
    clearTimeout(loaderDelayTimer);
    loaderDelayTimer = null;
  }
  if (loaderProgressTimer) {
    clearInterval(loaderProgressTimer);
    loaderProgressTimer = null;
  }
  if (loaderHideTimer) {
    clearTimeout(loaderHideTimer);
    loaderHideTimer = null;
  }
}

function setEngineLoaderProgress(pct, titleText, subText) {
  const clamped = Math.max(0, Math.min(100, Math.round(pct)));
  loaderPercent = clamped;

  if (engineLoaderBarEl) {
    engineLoaderBarEl.style.width = `${clamped}%`;
  }
  if (engineLoaderPctEl) {
    engineLoaderPctEl.textContent = `${clamped}%`;
  }
  if (engineLoaderTrackEl) {
    engineLoaderTrackEl.setAttribute('aria-valuenow', String(clamped));
  }
  if (titleText && engineLoaderTitleEl) {
    engineLoaderTitleEl.textContent = titleText;
  }
  if (subText && engineLoaderSubEl) {
    engineLoaderSubEl.textContent = subText;
  }
}

function hideEngineLoader() {
  clearLoaderTimers();
  if (engineLoaderEl) {
    engineLoaderEl.hidden = true;
  }
}

function startEngineLoader() {
  if (!engineLoaderEl || engineReady) return;
  clearLoaderTimers();
  loaderStartTime = Date.now();
  hasExplicitProgress = false;
  setEngineLoaderProgress(0, 'Loading PHP Compiler.....', 'You can read the tutorial while this finishes.');
  // Only reveal the floating card if loading takes longer than 1.5s (avoids flicker on cached visits)
  loaderDelayTimer = setTimeout(() => {
    if (engineReady) return;
    engineLoaderEl.hidden = false;
    loaderProgressTimer = setInterval(() => {
      if (engineReady || hasExplicitProgress) return;
      const elapsedSec = (Date.now() - loaderStartTime) / 1000;
      const simulated = Math.min(92, Math.round(92 * (1 - Math.exp(-elapsedSec / 4.5))));
      if (simulated > loaderPercent) {
        const stageTitle = simulated >= 70 ? 'Initializing PHP 8.4 ....' : 'Loading PHP Compiler......';
        setEngineLoaderProgress(simulated, stageTitle);
      }
    }, 200);
  }, LOADER_SHOW_DELAY_MS);
}

function finishEngineLoader() {
  if (!engineLoaderEl) return;
  const wasVisible = !engineLoaderEl.hidden;
  clearLoaderTimers();
  if (!wasVisible) {
    engineLoaderEl.hidden = true;
    return;
  }
  setEngineLoaderProgress(100, 'PHP 8.4 Engine Ready!');
  loaderHideTimer = setTimeout(() => {
    engineLoaderEl.hidden = true;
    loaderHideTimer = null;
  }, 260);
}

function syncPaneLayout() {
  document.body.classList.toggle('study-mode', studyMode);
  if (studyModeBtn) {
    studyModeBtn.classList.toggle('is-study-active', studyMode);
    studyModeBtn.setAttribute('aria-pressed', studyMode ? 'true' : 'false');
  }
  if (maximizedPane) {
    document.body.setAttribute('data-maximized', maximizedPane);
  } else {
    document.body.removeAttribute('data-maximized');
  }
  for (const name of ['code', 'output', 'tutorial']) {
    const pane = paneEls[name];
    const isMax = maximizedPane === name;
    const isMin = !studyMode && !isMax && minimizedState[name];
    pane.classList.toggle('is-maximized', isMax);
    pane.classList.toggle('is-minimized', isMin);
    const minBtn = pane.querySelector('[data-action="minimize"]');
    const maxBtn = pane.querySelector('[data-action="maximize"]');
    if (minBtn) {
      minBtn.innerHTML = isMin ? '&#43;' : '&#8212;';
      minBtn.title = isMin ? `Expand ${name}` : `Minimize ${name}`;
    }
    if (maxBtn) {
      maxBtn.innerHTML = isMax ? '&#10064;' : '&#9974;';
      maxBtn.title = isMax ? 'Restore split view (Esc)' : `Maximize ${name}`;
    }
  }

  panesGridEl.classList.toggle('code-minimized', !studyMode && !maximizedPane && minimizedState.code);
  panesGridEl.classList.toggle('output-minimized', !studyMode && !maximizedPane && minimizedState.output);

  if (restorePanesBtn) {
    let isCustom = false;
    if (studyMode) isCustom = true;
    if (maximizedPane) isCustom = true;
    if (minimizedState.code) isCustom = true;
    if (minimizedState.output) isCustom = true;
    if (paneEls.tutorial.style.height) isCustom = true;
    if (window.innerWidth > 820 && document.body.classList.contains('sidebar-collapsed')) {
      isCustom = true;
    }
    restorePanesBtn.classList.toggle('is-highlighted', isCustom);
  }
}

function toggleStudyMode() {
  studyMode = !studyMode;
  if (studyMode) {
    maximizedPane = null;
    minimizedState.tutorial = false;
    document.body.classList.remove('sidebar-collapsed');
  }
  syncPaneLayout();
}

function restoreAllPanes() {
  studyMode = false;
  maximizedPane = null;
  minimizedState.code = false;
  minimizedState.output = false;
  minimizedState.tutorial = false;
  paneEls.tutorial.style.height = '';
  if (window.innerWidth > 820) {
    document.body.classList.remove('sidebar-collapsed');
  }
  syncPaneLayout();
}

toggleSidebarBtn.addEventListener('click', () => {
  if (maximizedPane) {
    maximizedPane = null;
  }
  document.body.classList.toggle('sidebar-collapsed');
  syncPaneLayout();
});

if (studyModeBtn) {
  studyModeBtn.addEventListener('click', toggleStudyMode);
}

if (restorePanesBtn) {
  restorePanesBtn.addEventListener('click', restoreAllPanes);
}

function toggleMinimize(name) {
  if (studyMode) {
    studyMode = false;
  }
  if (maximizedPane === name) {
    maximizedPane = null;
  }

  const nextVal = !minimizedState[name];
  minimizedState[name] = nextVal;

  // Keep at least one top pane open (Code or Output)
  if (name === 'code' && nextVal && minimizedState.output) {
    minimizedState.output = false;
  } else if (name === 'output' && nextVal && minimizedState.code) {
    minimizedState.code = false;
  }

  syncPaneLayout();
}

function toggleMaximize(name) {
  studyMode = false;
  if (maximizedPane === name) {
    maximizedPane = null;
  } else {
    maximizedPane = name;
    minimizedState[name] = false;
  }
  syncPaneLayout();
}

document.querySelectorAll('.pane-btn').forEach((btn) => {
  btn.addEventListener('click', (e) => {
    e.stopPropagation();
    const action = btn.getAttribute('data-action');
    const pane = btn.getAttribute('data-pane');
    if (!pane) return;
    if (action === 'minimize') toggleMinimize(pane);
    if (action === 'maximize') toggleMaximize(pane);
  });
});

// Clicking any minimized pane bar expands it immediately
['code', 'output', 'tutorial'].forEach((name) => {
  const bar = document.querySelector(`[data-pane-bar="${name}"]`);
  if (!bar) return;
  bar.addEventListener('click', () => {
    if (!studyMode && !maximizedPane && minimizedState[name]) {
      minimizedState[name] = false;
      syncPaneLayout();
    }
  });
});

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    if (maximizedPane) {
      maximizedPane = null;
      syncPaneLayout();
    } else if (studyMode) {
      studyMode = false;
      syncPaneLayout();
    }
  }
});

// Draggable vertical resizer for the bottom Tutorial Pane
if (tutorialResizerEl) {
  let activePointerId = null;

  function stopTutorialResize() {
    if (activePointerId === null) return;
    activePointerId = null;
    document.body.classList.remove('is-resizing-tutorial');
    syncPaneLayout();
  }

  tutorialResizerEl.addEventListener('pointerdown', (e) => {
    if (studyMode || maximizedPane || minimizedState.tutorial) return;
    e.preventDefault();
    activePointerId = e.pointerId;
    tutorialResizerEl.setPointerCapture(e.pointerId);
    document.body.classList.add('is-resizing-tutorial');
  });

  tutorialResizerEl.addEventListener('pointermove', (e) => {
    if (e.pointerId !== activePointerId) return;
    const minHeight = 110;
    const maxHeight = Math.max(200, Math.floor(window.innerHeight * 0.75));
    const desired = window.innerHeight - e.clientY;
    const clamped = Math.min(maxHeight, Math.max(minHeight, desired));
    paneEls.tutorial.style.height = `${clamped}px`;
  });

  tutorialResizerEl.addEventListener('pointerup', stopTutorialResize);
  tutorialResizerEl.addEventListener('pointercancel', stopTutorialResize);

  tutorialResizerEl.addEventListener('dblclick', () => {
    paneEls.tutorial.style.height = '';
    syncPaneLayout();
  });
}

// Safe, zero-dependency Markdown renderer (uses textContent only, never innerHTML)
function appendInlineMarkdown(parent, text) {
  const tokenRegex = /(`[^`]+`|\*\*[^*]+\*\*|\*[^*]+\*)/g;
  let lastIdx = 0;
  let match;

  while ((match = tokenRegex.exec(text)) !== null) {
    if (match.index > lastIdx) {
      parent.appendChild(document.createTextNode(text.slice(lastIdx, match.index)));
    }
    const token = match[0];
    if (token.startsWith('`') && token.endsWith('`')) {
      const code = document.createElement('code');
      code.textContent = token.slice(1, -1);
      parent.appendChild(code);
    } else if (token.startsWith('**') && token.endsWith('**')) {
      const strong = document.createElement('strong');
      strong.textContent = token.slice(2, -2);
      parent.appendChild(strong);
    } else if (token.startsWith('*') && token.endsWith('*')) {
      const em = document.createElement('em');
      em.textContent = token.slice(1, -1);
      parent.appendChild(em);
    }
    lastIdx = tokenRegex.lastIndex;
  }

  if (lastIdx < text.length) {
    parent.appendChild(document.createTextNode(text.slice(lastIdx)));
  }
}

function renderTutorialMarkdown(markdown) {
  tutorialContentEl.innerHTML = '';
  const raw = markdown ? String(markdown) : '';
  const trimmed = raw.trim();

  if (!trimmed) {
    const empty = document.createElement('p');
    empty.className = 'tutorial-empty';
    empty.textContent = 'No tutorial notes have been added for this lesson yet.';
    tutorialContentEl.appendChild(empty);
    tutorialBadgeEl.textContent = '(Empty)';
    return false;
  }

  tutorialBadgeEl.textContent = '';
  const lines = trimmed.replace(/\r\n/g, '\n').split('\n');
  let i = 0;

  while (i < lines.length) {
    const line = lines[i];

    // Fenced code block
    if (line.trim().startsWith('```')) {
      const codeLines = [];
      i++;
      while (i < lines.length && !lines[i].trim().startsWith('```')) {
        codeLines.push(lines[i]);
        i++;
      }
      if (i < lines.length) i++;
      const pre = document.createElement('pre');
      const code = document.createElement('code');
      code.textContent = codeLines.join('\n');
      pre.appendChild(code);
      tutorialContentEl.appendChild(pre);
      continue;
    }

    if (line.trim() === '') {
      i++;
      continue;
    }

    // Headings
    const headingMatch = line.match(/^(#{1,3})\s+(.*)$/);
    if (headingMatch) {
      const level = headingMatch[1].length;
      const h = document.createElement(`h${level}`);
      appendInlineMarkdown(h, headingMatch[2]);
      tutorialContentEl.appendChild(h);
      i++;
      continue;
    }

    // Blockquote
    if (line.trim().startsWith('> ')) {
      const quoteLines = [];
      while (i < lines.length && lines[i].trim().startsWith('> ')) {
        quoteLines.push(lines[i].trim().slice(2));
        i++;
      }
      const bq = document.createElement('blockquote');
      appendInlineMarkdown(bq, quoteLines.join(' '));
      tutorialContentEl.appendChild(bq);
      continue;
    }

    // Ordered list (with optional indented sub-bullets)
    if (/^\d+\.\s+/.test(line.trim())) {
      const ol = document.createElement('ol');
      while (i < lines.length && /^\d+\.\s+/.test(lines[i].trim())) {
        const li = document.createElement('li');
        appendInlineMarkdown(li, lines[i].trim().replace(/^\d+\.\s+/, ''));
        i++;

        if (i < lines.length && /^\s+[-*•]\s+/.test(lines[i])) {
          const subUl = document.createElement('ul');
          while (i < lines.length && /^\s+[-*•]\s+/.test(lines[i])) {
            const subLi = document.createElement('li');
            appendInlineMarkdown(subLi, lines[i].trim().replace(/^[-*•]\s+/, ''));
            subUl.appendChild(subLi);
            i++;
          }
          li.appendChild(subUl);
        }
        ol.appendChild(li);
      }
      tutorialContentEl.appendChild(ol);
      continue;
    }

    // Unordered list (with optional indented sub-bullets)
    if (/^[-*•]\s+/.test(line.trim())) {
      const ul = document.createElement('ul');
      while (i < lines.length && /^[-*•]\s+/.test(lines[i].trim())) {
        const li = document.createElement('li');
        appendInlineMarkdown(li, lines[i].trim().replace(/^[-*•]\s+/, ''));
        i++;

        if (i < lines.length && /^\s+[-*•]\s+/.test(lines[i])) {
          const subUl = document.createElement('ul');
          while (i < lines.length && /^\s+[-*•]\s+/.test(lines[i])) {
            const subLi = document.createElement('li');
            appendInlineMarkdown(subLi, lines[i].trim().replace(/^[-*•]\s+/, ''));
            subUl.appendChild(subLi);
            i++;
          }
          li.appendChild(subUl);
        }
        ul.appendChild(li);
      }
      tutorialContentEl.appendChild(ul);
      continue;
    }

    // Paragraph
    const paraLines = [];
    while (
      i < lines.length &&
      lines[i].trim() !== '' &&
      !lines[i].trim().startsWith('```') &&
      !lines[i].trim().startsWith('> ') &&
      !/^#{1,3}\s+/.test(lines[i]) &&
      !/^\d+\.\s+/.test(lines[i].trim()) &&
      !/^[-*•]\s+/.test(lines[i].trim())
    ) {
      paraLines.push(lines[i].trim());
      i++;
    }
    const p = document.createElement('p');
    appendInlineMarkdown(p, paraLines.join(' '));
    tutorialContentEl.appendChild(p);
  }

  return true;
}

function clearActiveTimer() {
  if (activeTimer) {
    clearTimeout(activeTimer);
    activeTimer = null;
  }
}

function showError(message) {
  if (!message) {
    errorBox.hidden = true;
    errorBox.textContent = '';
    return;
  }
  hideEngineLoader();
  errorBox.textContent = message;
  errorBox.hidden = false;
}

function resetWorker() {
  clearActiveTimer();
  hideEngineLoader();
  engineReady = false;
  pendingAutoRun = false;
  if (worker) {
    worker.terminate();
    worker = null;
  }
}

function getWorker() {
  if (!worker) {
    worker = new Worker('./worker.js', { type: 'module' });

    worker.onmessage = (event) => {
      const data = event.data ? event.data : {};

      if (data.type === 'warmup-progress') {
        hasExplicitProgress = true;
        if (engineLoaderEl && !engineReady) {
          engineLoaderEl.hidden = false;
        }
        const pct = typeof data.percent === 'number' ? data.percent : 0;
        setEngineLoaderProgress(
          pct,
          pct >= 95 ? 'Initializing PHP 8.4 WebAssembly...' : 'Loading PHP Compiler....'
        );
        return;
      }

      if (data.type === 'warmup-done') {
        engineReady = true;
        finishEngineLoader();
        if (currentRunId === 0) {
          statusEl.textContent = 'Ready (PHP 8.4)';
        }
        if (pendingAutoRun) {
          pendingAutoRun = false;
          if (autorunChk.checked) runCode();
        }
        return;
      }

      if (data.type === 'warmup-error') {
        const errMsg = data.errors ? String(data.errors) : 'Failed to load the PHP WebAssembly engine.';
        resetWorker();
        pendingAutoRun = false;
        runBtn.disabled = false;
        statusEl.textContent = 'Engine load warning';
        showError(errMsg);
        return;
      }

      if (data.id !== currentRunId) return;

      if (data.type === 'run-started') {
        if (!engineReady) {
          engineReady = true;
          finishEngineLoader();
        }
        clearActiveTimer();
        statusEl.textContent = 'Running...';
        activeTimer = setTimeout(() => {
          if (data.id !== currentRunId) return;
          resetWorker();
          runBtn.disabled = false;
          statusEl.textContent = 'Timed out';
          preview.srcdoc = '';
          showError('Stopped: Script took longer than 3 seconds (check for infinite loops).');
        }, EXEC_TIMEOUT_MS);
        return;
      }

      if (data.type === 'result') {
        clearActiveTimer();
        runBtn.disabled = false;
        statusEl.textContent = 'Done';
        preview.srcdoc = data.output ? data.output : '';
        showError(data.errors);
      }
    };

    worker.onerror = () => {
      resetWorker();
      runBtn.disabled = false;
      statusEl.textContent = 'Worker error';
      showError('Failed to load the PHP WebAssembly engine.');
    };
  }
  return worker;
}

function runCode() {
  pendingAutoRun = false;
  const code = codeEl.value;

  if (new Blob([code]).size > MAX_CODE_BYTES) {
    showError('Code exceeds the 50 KB limit.');
    return;
  }

  const runId = ++currentRunId;
  runBtn.disabled = true;
  statusEl.textContent = engineReady ? 'Running...' : 'Loading PHP engine...';
  showError('');
  clearActiveTimer();

  const activeWorker = getWorker();
  if (!engineReady) {
    startEngineLoader();
  }

  activeTimer = setTimeout(() => {
    if (runId !== currentRunId) return;
    resetWorker();
    runBtn.disabled = false;
    statusEl.textContent = 'Load timed out';
    showError('Stopped: PHP engine took longer than 30 seconds to download.');
  }, LOAD_TIMEOUT_MS);

  activeWorker.postMessage({ id: runId, code });
}

function updateLessonUrlAndMeta(node, historyMode) {
  const nextUrl = `?lesson=${node.id}`;
  document.title = `${node.title} — ${BASE_PAGE_TITLE}`;

const canonicalEl = document.querySelector('link[rel="canonical"]');
  if (canonicalEl) {
    canonicalEl.setAttribute('href', new URL(nextUrl, window.location.href).href);
  }

  if (historyMode === 'push') {
    window.history.pushState({ lessonId: node.id }, '', nextUrl);
  } else if (historyMode === 'replace') {
    window.history.replaceState({ lessonId: node.id }, '', nextUrl);
  }
}

function selectLesson(node, shouldRun, historyMode = 'push') {
  if (!node || node.type !== 'script' || node.is_enabled !== 1) return;

  activeLessonId = node.id;
  lessonTitleEl.textContent = node.title;
  codeEl.value = node.code ? node.code : '';
  updateLessonUrlAndMeta(node, historyMode);

  const hasTutorial = renderTutorialMarkdown(node.explanation ? node.explanation : '');
  tutorialScrollEl.scrollTop = 0;

  // Keep Study Mode intact if active; otherwise reset maximized state and open tutorial if notes exist
  maximizedPane = null;
  minimizedState.code = false;
  minimizedState.output = false;
  minimizedState.tutorial = studyMode ? false : !hasTutorial;
  syncPaneLayout();

  document.querySelectorAll('.tree-script-link.active').forEach((el) => {
    el.classList.remove('active');
  });
  const activeLink = lessonTreeEl.querySelector(`.tree-script-link[data-id="${node.id}"]`);
  if (activeLink) activeLink.classList.add('active');

  if (window.innerWidth <= 820) {
    document.body.classList.add('sidebar-collapsed');
    syncPaneLayout();
  }

  if (shouldRun && autorunChk.checked) {
    if (engineReady) {
      runCode();
    } else {
      pendingAutoRun = true;
    }
  } else {
    pendingAutoRun = false;
  }
}

function buildTreeDOM(nodes, query) {
  lessonTreeEl.innerHTML = '';
  const term = query.trim().toLowerCase();

  const byParent = new Map();
  for (const n of nodes) {
    const pid = (n.parent_id !== null && n.parent_id !== undefined) ? n.parent_id : 0;
    if (!byParent.has(pid)) byParent.set(pid, []);
    byParent.get(pid).push(n);
  }

  function matchesFilter(node) {
    if (!term) return true;
    if (node.title.toLowerCase().includes(term)) return true;
    if (node.type === 'folder') {
      const children = byParent.get(node.id);
      return children ? children.some(matchesFilter) : false;
    }
    return false;
  }

  function renderBranch(parentId, ancestorMatched = false) {
    const rawList = byParent.get(parentId);
    const list = rawList ? rawList.filter((node) => ancestorMatched || matchesFilter(node)) : [];
    const frag = document.createDocumentFragment();

    for (const node of list) {
      const enabled = node.is_enabled === 1;

      if (node.type === 'folder') {
        const wrapper = document.createElement('div');
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'tree-folder-btn';
        btn.disabled = !enabled;

        const arrow = document.createElement('span');
        const folderCollapsed = !enabled && !term;
        arrow.textContent = folderCollapsed ? '▸' : '▾';

        const label = document.createElement('span');
        label.className = 'tree-label';
        label.textContent = node.title;

        btn.append(arrow, label);

        if (!enabled) {
          const badge = document.createElement('span');
          badge.className = 'soon-badge';
          badge.textContent = 'Soon';
          btn.appendChild(badge);
        }

        const childrenBox = document.createElement('div');
        childrenBox.className = 'tree-children' + (folderCollapsed ? ' collapsed' : '');
        childrenBox.appendChild(renderBranch(node.id, ancestorMatched || (term && node.title.toLowerCase().includes(term))));

        if (enabled) {
          btn.addEventListener('click', () => {
            const isCollapsed = childrenBox.classList.toggle('collapsed');
            arrow.textContent = isCollapsed ? '▸' : '▾';
          });
        }

        wrapper.append(btn, childrenBox);
        frag.appendChild(wrapper);
      } else if (enabled) {
        const link = document.createElement('a');
        link.href = `?lesson=${node.id}`;
        link.className = 'tree-script-link' + (node.id === activeLessonId ? ' active' : '');
        link.dataset.id = String(node.id);

        const icon = document.createElement('span');
        icon.textContent = '•';

        const label = document.createElement('span');
        label.className = 'tree-label';
        label.textContent = node.title;

        link.append(icon, label);
        link.addEventListener('click', (e) => {
          if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) {
            return;
          }
          e.preventDefault();
          selectLesson(node, true, 'push');
        });

        frag.appendChild(link);
      } else {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'tree-script-btn';
        btn.dataset.id = String(node.id);
        btn.disabled = true;

        const icon = document.createElement('span');
        icon.textContent = '○';

        const label = document.createElement('span');
        label.className = 'tree-label';
        label.textContent = node.title;

        const badge = document.createElement('span');
        badge.className = 'soon-badge';
        badge.textContent = 'Soon';

        btn.append(icon, label, badge);
        frag.appendChild(btn);
      }
    }
    return frag;
  }

  const rootFrag = renderBranch(0, false);
  if (!rootFrag.childNodes.length) {
    const empty = document.createElement('div');
    empty.className = 'tree-empty';
    empty.textContent = term ? 'No matching lessons.' : 'No lessons available yet.';
    lessonTreeEl.appendChild(empty);
    return;
  }

  lessonTreeEl.appendChild(rootFrag);
}

function getRequestedLessonIdFromLocation() {
  const params = new URLSearchParams(window.location.search);
  const queryVal = params.get('lesson');
  if (queryVal && /^\d+$/.test(queryVal)) {
    return Number(queryVal);
  }
  const hashMatch = window.location.hash.match(/^#lesson=(\d+)$/);
  if (hashMatch) {
    return Number(hashMatch[1]);
  }
  return 0;
}

window.addEventListener('popstate', () => {
  const requestedId = getRequestedLessonIdFromLocation();
  if (!requestedId) return;
  const lesson = allNodes.find((n) => n.id === requestedId && n.type === 'script' && n.is_enabled === 1);
  if (lesson) {
    selectLesson(lesson, true, 'none');
  }
});

async function loadLessons() {
  try {
    const res = await fetch('./api.php', { cache: 'no-store' });
    if (!res.ok) throw new Error('HTTP ' + res.status);
    const data = await res.json();
    allNodes = Array.isArray(data.nodes) ? data.nodes : [];
    buildTreeDOM(allNodes, '');

    const requestedId = getRequestedLessonIdFromLocation();
    let initialLesson = allNodes.find((n) => n.id === requestedId && n.type === 'script' && n.is_enabled === 1);
    if (!initialLesson) {
      initialLesson = allNodes.find((n) => n.type === 'script' && n.is_enabled === 1);
    }

    if (initialLesson) {
      selectLesson(initialLesson, true, 'replace');
    } else {
      renderTutorialMarkdown('');
      syncPaneLayout();
    }
  } catch {
    lessonTreeEl.innerHTML = '<div class="tree-empty">Could not load lessons list.</div>';
  }
}

treeSearchEl.addEventListener('input', () => {
  buildTreeDOM(allNodes, treeSearchEl.value);
});

runBtn.addEventListener('click', runCode);

codeEl.addEventListener('keydown', (event) => {
  const isMod = event.ctrlKey ? true : event.metaKey;
  if (isMod && event.key === 'Enter') {
    event.preventDefault();
    if (!runBtn.disabled) runCode();
    return;
  }

  if (event.key === 'Tab') {
    event.preventDefault();
    const start = codeEl.selectionStart;
    const end = codeEl.selectionEnd;
    codeEl.value = codeEl.value.substring(0, start) + '    ' + codeEl.value.substring(end);
    codeEl.selectionStart = codeEl.selectionEnd = start + 4;
  }
});

syncPaneLayout();
startEngineLoader();
getWorker().postMessage({ type: 'warmup' });
loadLessons();
