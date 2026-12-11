document.addEventListener('DOMContentLoaded', () => {
  const typeSelect = document.getElementById('node-type');
  const scriptFields = document.querySelectorAll('.script-only-fields');
  const parentSelect = document.getElementById('parent-id');
  const blockedRaw = document.body.getAttribute('data-blocked-parents');
  const blockedIds = new Set(blockedRaw ? blockedRaw.split(',').filter(Boolean) : []);

  const explanationEl = document.getElementById('node-explanation');
  const previewBtn = document.getElementById('preview-tutorial-btn');
  const previewPanel = document.getElementById('tutorial-preview-panel');
  const previewContent = document.getElementById('tutorial-preview-content');

  let previewVisible = false;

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

  function renderAdminPreview() {
    if (!previewContent || !explanationEl) return;
    previewContent.innerHTML = '';

    const trimmed = explanationEl.value.trim();
    if (!trimmed) {
      const empty = document.createElement('p');
      empty.className = 'preview-empty';
      empty.textContent = 'Nothing to preview yet. Write some Markdown above and click Preview.';
      previewContent.appendChild(empty);
      return;
    }

    const lines = trimmed.replace(/\r\n/g, '\n').split('\n');
    let i = 0;

    while (i < lines.length) {
      const line = lines[i];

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
        previewContent.appendChild(pre);
        continue;
      }

      if (line.trim() === '') {
        i++;
        continue;
      }

      const headingMatch = line.match(/^(#{1,3})\s+(.*)$/);
      if (headingMatch) {
        const level = headingMatch[1].length;
        const h = document.createElement(`h${level}`);
        appendInlineMarkdown(h, headingMatch[2]);
        previewContent.appendChild(h);
        i++;
        continue;
      }

      if (line.trim().startsWith('> ')) {
        const quoteLines = [];
        while (i < lines.length && lines[i].trim().startsWith('> ')) {
          quoteLines.push(lines[i].trim().slice(2));
          i++;
        }
        const bq = document.createElement('blockquote');
        appendInlineMarkdown(bq, quoteLines.join(' '));
        previewContent.appendChild(bq);
        continue;
      }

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
        previewContent.appendChild(ol);
        continue;
      }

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
        previewContent.appendChild(ul);
        continue;
      }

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
      previewContent.appendChild(p);
    }
  }

  function setPreviewState(show) {
    previewVisible = show;
    if (previewPanel) {
      previewPanel.hidden = !show;
    }
    if (previewBtn) {
      previewBtn.textContent = show ? 'Hide Preview' : 'Preview';
      previewBtn.setAttribute('aria-expanded', show ? 'true' : 'false');
    }
    if (show) {
      renderAdminPreview();
    }
  }

  if (previewBtn && previewPanel) {
    previewBtn.addEventListener('click', () => {
      const next = !previewVisible;
      setPreviewState(next);
      if (next) {
        previewPanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      }
    });
  }

  if (explanationEl) {
    explanationEl.addEventListener('input', () => {
      if (previewVisible) {
        renderAdminPreview();
      }
    });
  }

  if (parentSelect && blockedIds.size > 0) {
    Array.from(parentSelect.options).forEach((opt) => {
      if (blockedIds.has(opt.value)) {
        opt.disabled = true;
      }
    });
  }

  function syncScriptFields() {
    if (!typeSelect) return;
    const isScript = typeSelect.value === 'script';
    scriptFields.forEach((el) => {
      if (el.id === 'tutorial-preview-panel') {
        el.hidden = !isScript || !previewVisible;
      } else {
        el.hidden = !isScript;
      }
    });
  }

  if (typeSelect) {
    typeSelect.addEventListener('change', syncScriptFields);
    syncScriptFields();
  }

  document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (e) => {
      const msg = form.getAttribute('data-confirm');
      if (msg && !window.confirm(msg)) {
        e.preventDefault();
      }
    });
  });
});