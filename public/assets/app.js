// Presentation only (GUI-DESIGN.md §4): help toggles, advanced mode,
// disable confirmation. No data ever goes to the server from here.

// Per-field help toggle: each ⓘ button toggles its row's .help div.
document.querySelectorAll('.help-toggle').forEach(btn => {
  btn.addEventListener('click', () => {
    const help = btn.closest('.field-row')?.querySelector('.help');
    if (help) help.hidden = !help.hidden;
  });
});

// "full help" switch: opens/closes every help div; persists per browser.
const fullHelp = document.getElementById('full-help-toggle');
if (fullHelp) {
  const KEY = 'llmch...Help';
  const apply = (on) => document.querySelectorAll('.help').forEach(h => h.hidden = !on);
  fullHelp.checked = localStorage.getItem(KEY) === '1';
  apply(fullHelp.checked);
  fullHelp.addEventListener('change', () => {
    localStorage.setItem(KEY, fullHelp.checked ? '1' : '0');
    apply(fullHelp.checked);
  });
}

// "advanced mode" switch: shows .advanced rows — but an advanced row set
// away from its default (.non-default) is NEVER hidden, so a setting in
// effect cannot disappear from the form.
const advMode = document.getElementById('advanced-toggle');
if (advMode) {
  const KEY = 'llmch...de';
  const apply = (on) => {
    document.querySelectorAll('.field-row.advanced').forEach(row => {
      row.hidden = !on && !row.classList.contains('non-default');
    });
    // a group whose rows are all hidden loses its heading too
    document.querySelectorAll('details').forEach(d => {
      const rows = d.querySelectorAll(':scope > .field-row');
      if (rows.length) d.hidden = [...rows].every(r => r.hidden);
    });
  };
  advMode.checked = localStorage.getItem(KEY) === '1';
  apply(advMode.checked);
  advMode.addEventListener('change', () => {
    localStorage.setItem(KEY, advMode.checked ? '1' : '0');
    apply(advMode.checked);
  });
}

// Disabling a RUNNING preset asks first; Cancel aborts the submit entirely.
// Without JS there is no dialog and the server's stop-then-disable runs
// unconditionally — the accepted degraded path.
document.querySelectorAll('form.disable-form[data-running="1"]').forEach(form => {
  form.addEventListener('submit', (e) => {
    if (!confirm('Stop it now?')) e.preventDefault();
  });
});

// Dashboard auto-refresh (GUI-DESIGN.md §3): poll a server-rendered HTML
// partial and rewrite the two panel bodies in place. Row markup stays in
// PHP (one renderer for first paint and every refresh); meta-refresh in
// the page head remains the no-JS fallback.
const memorySection = document.getElementById('memory-section');
const loadedBody = document.getElementById('loaded-tbody');
const availableBody = document.getElementById('available-tbody');
if (loadedBody && availableBody) {
  setInterval(async () => {
    try {
      const res = await fetch('/api/dashboard-panels');
      if (!res.ok) return;
      const data = await res.json();
      // A form the user is mid-click on must not vanish under them.
      if (!document.activeElement || !document.activeElement.closest('form')) {
        if (data.loaded_html) {
          loadedBody.innerHTML = data.loaded_html;
          bindTestForms(loadedBody);
        }
        if (data.available_html) availableBody.innerHTML = data.available_html;
        if (data.memory_html && memorySection) {
          memorySection.querySelector('h2').nextElementSibling?.remove();
          memorySection.insertAdjacentHTML('beforeend', data.memory_html);
        }
      }
    } catch (e) { /* network hiccup: leave the stale table; meta-refresh covers it */ }
  }, 3000);
}

// Test button: POST /presets/{id}/test, show the result inline. One real
// one-token generation per click, never automatic. ttft is really
// time-to-first-response-byte (the server notes it too).
function bindTestForms(scope) {
  scope.querySelectorAll('form.test-form:not([data-bound])').forEach(form => {
    form.dataset.bound = '1';
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const out = form.parentElement.querySelector('.test-result');
      const btn = form.querySelector('button');
      out.textContent = 'testing…';
      btn.disabled = true;
      try {
        const res = await fetch(form.action, { method: 'POST' });
        const data = await res.json();
        out.textContent = data.ok
          ? `ttft ${data.ttft_ms}ms, total ${data.total_ms}ms`
          : `error: ${data.error}`;
      } catch (e) {
        out.textContent = 'request failed';
      }
      btn.disabled = false;
    });
  });
}
bindTestForms(document);

// Engine picker popup (preset form): a <dialog> listing engine names only.
// Without JS the button still submits whatever engine_id the hidden input
// already has, so a preset with no JS just keeps its previous/default value
// — never a silently blank required field.
document.querySelectorAll('.engine-picker-open').forEach(btn => {
  const dialog = document.getElementById(btn.dataset.target);
  if (!dialog) return;
  btn.addEventListener('click', () => {
    if (typeof dialog.showModal === 'function') dialog.showModal();
  });
  dialog.querySelectorAll('.engine-pick').forEach(pick => {
    pick.addEventListener('click', () => {
      const hidden = document.getElementById('engine_id');
      const label  = btn.querySelector('.engine-picker-label');
      if (hidden) hidden.value = pick.dataset.engineId;
      if (label) label.textContent = pick.textContent;
      dialog.close();
    });
  });
  dialog.querySelectorAll('.engine-picker-close').forEach(close => {
    close.addEventListener('click', () => dialog.close());
  });
});

// Models table (Phase 12): client-side sort of whole tbody blocks, so a
// model's error/drawer rows travel with its main row. Only columns whose
// header is .sortable respond; data-sort holds the numeric sort key.
const modelsTable = document.getElementById('models-table');
if (modelsTable) {
  modelsTable.querySelectorAll('th.sortable').forEach(th => {
    th.addEventListener('click', () => {
      const head = [...modelsTable.querySelectorAll('thead th')];
      const col  = head.indexOf(th);
      const dir  = th.classList.contains('asc') ? -1 : 1;
      modelsTable.querySelectorAll('th.sortable').forEach(h => h.classList.remove('asc', 'desc'));
      th.classList.add(dir === 1 ? 'asc' : 'desc');
      const key = tb => {
        const cell = tb.querySelector('tr.model-row td:nth-child(' + (col + 1) + ')');
        if (!cell) return null;
        return cell.hasAttribute('data-sort') ? parseFloat(cell.getAttribute('data-sort')) : cell.textContent.trim();
      };
      const tbodies = [...modelsTable.querySelectorAll('tbody.model-block')];
      tbodies.sort((a, b) => {
        const ka = key(a), kb = key(b);
        if (typeof ka === 'number' && typeof kb === 'number' && !isNaN(ka) && !isNaN(kb)) return (ka - kb) * dir;
        return String(ka).localeCompare(String(kb), undefined, { numeric: true }) * dir;
      });
      // Detach, then re-append in sorted order (append preserves order).
      tbodies.forEach(tb => tb.remove());
      tbodies.forEach(tb => modelsTable.append(tb));
    });
  });
  // Clicking a model row opens/closes its drawer (§5), except when the
  // click was on a link (Used-by / New preset) or selected text.
  modelsTable.querySelectorAll('tr.model-row').forEach(row => {
    row.style.cursor = 'pointer';
    row.addEventListener('click', e => {
      if (e.target.closest('a') || window.getSelection().toString()) return;
      const drawer = row.parentElement.querySelector('details.drawer');
      if (drawer) drawer.open = !drawer.open;
    });
  });
}

// Preset form: live worst-case RAM figure in the "Context & memory" header.
// The server estimates from the posted (unsaved) form; no JS = the figure
// rendered at page load stays.
(() => {
  const span = document.getElementById('mem-estimate');
  const form = span && span.closest('form');
  if (!form) return;
  let timer = null, seq = 0;
  const refresh = () => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const mine = ++seq;
      try {
        const res = await fetch(span.dataset.url, { method: 'POST', body: new URLSearchParams(new FormData(form)) });
        const data = await res.json();
        if (mine === seq) {
          span.textContent = data.gb === null ? '?' : data.gb + ' GB';
          if (data.gb !== null && data.mapped !== null) {
            const mapped = document.createElement('span');
            mapped.className = 'mapped';
            mapped.dataset.tip = span.dataset.mappedTitle + (data.read ? ' ' + data.read : '');
            mapped.textContent = '+ ' + data.mapped + ' GB';
            span.append(' ', mapped);
            if (data.streams) {
              const warn = document.createElement('span');
              warn.className = 'streams';
              warn.title = span.dataset.streamsTitle;
              warn.textContent = '⚠';
              span.append(' ', warn);
            }
          }
        }
      } catch (e) { /* keep the last figure */ }
    }, 300);
  };
  form.addEventListener('input', refresh);
  form.addEventListener('change', refresh);
})();

// Binary path fields: when the user leaves the field (and on load), ask the
// server whether the path is a runnable binary and show a red note if not.
// A field may name a checkbox (data-disables) that is unusable until it is.
document.querySelectorAll('input[data-binary-check]').forEach(input => {
  const msg = input.parentElement.querySelector('.binary-msg');
  const dep = input.dataset.disables ? document.getElementById(input.dataset.disables) : null;
  let seq = 0;
  const check = async () => {
    const mine = ++seq;
    const path = input.value.trim();
    let problem = null;
    if (path !== '') {
      try {
        const res = await fetch('/api/binary-check', { method: 'POST', body: new URLSearchParams({ path }) });
        problem = (await res.json()).problem;
      } catch (e) { return; /* server unreachable: leave the note as rendered */ }
    }
    if (mine !== seq) return;
    if (msg) msg.textContent = problem || '';
    if (dep) {
      dep.disabled = problem !== null || path === '';
      if (dep.disabled) dep.checked = false;
    }
  };
  input.addEventListener('blur', check);
  input.addEventListener('change', check);
  if (input.value.trim() !== '') check();
});

// Size fields (FieldHints::POW2_STEP): the spinner arrows and Up/Down keys
// step through 1, 2, 3, 4, 6, 8, 12, 16, ... 1024, 1536, 2048, 3072, ...
// (2^k and 2^k + 2^(k-1)), clamped to min and to the max. ctx_size's max is
// the selected model's trained context (data-ctx on its <option>).
// Typed values are left alone.
document.querySelectorAll('input[data-pow2-step]').forEach(input => {
  const form = input.form;
  const maxOf = () => {
    if (input.dataset.maxFrom) {
      const sel = form && form.elements[input.dataset.maxFrom];
      const opt = sel && sel.selectedOptions && sel.selectedOptions[0];
      const ctx = opt ? parseInt(opt.dataset.ctx || '', 10) : NaN;
      if (ctx > 0) return ctx;
    }
    return input.max !== '' ? parseInt(input.max, 10) : 2 ** 31;
  };
  const step = (v, up) => {
    const min = input.min !== '' ? parseInt(input.min, 10) : 0;
    const max = maxOf();
    const seq = [];
    for (let p = 1; p <= max; p *= 2) {
      seq.push(p);
      if (p * 1.5 <= max && p >= 2) seq.push(p * 1.5);
    }
    seq.sort((a, b) => a - b);
    if (seq[seq.length - 1] !== max) seq.push(max);
    if (up) {
      const n = seq.find(x => x > v && x >= min);
      return n === undefined ? Math.min(Math.max(v, min), max) : n;
    }
    const lower = seq.filter(x => x < v && x >= min);
    return lower.length ? lower[lower.length - 1] : min;
  };
  let last = parseInt(input.value, 10) || 0;
  const set = v => {
    input.value = v;
    last = v;
    input.dispatchEvent(new Event('change', { bubbles: true }));
  };
  input.addEventListener('keydown', e => {
    if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
    e.preventDefault();
    set(step(parseInt(input.value, 10) || 0, e.key === 'ArrowUp'));
  });
  // Spinner clicks arrive as an input event moving the value by exactly 1.
  input.addEventListener('input', () => {
    const v = parseInt(input.value, 10);
    if (Number.isNaN(v)) return;
    if (Math.abs(v - last) === 1) {
      set(step(last, v > last));
    } else {
      last = v;
    }
  });
});

// Speculative settings: grey out a row (.inactive) while the method family
// that reads it is not ticked (data-active-field/-prefix, see
// FieldHints::ACTIVE_IF), and disable unticked draft-* methods while no
// draft model file is set. Greyed rows stay editable and are still saved.
(() => {
  const form = document.querySelector('form');
  if (!form) return;
  const rows = form.querySelectorAll('.field-row[data-active-field]');
  const draftBoxes = form.querySelectorAll('input[data-needs-draft]');
  if (!rows.length && !draftBoxes.length) return;
  const draftPath = form.querySelector('[name="model_draft_path"]');
  const update = () => {
    rows.forEach(row => {
      const name = 'args[' + row.dataset.activeField + '][]';
      const on = [...form.querySelectorAll('input[type=checkbox]')]
        .some(b => b.name === name && b.checked && b.value.startsWith(row.dataset.activePrefix));
      row.classList.toggle('inactive', !on);
    });
    const hasDraft = !!(draftPath && draftPath.value.trim() !== '');
    draftBoxes.forEach(b => {
      const off = !hasDraft && !b.checked;
      b.disabled = off;
      b.closest('label')?.classList.toggle('inactive', off);
    });
  };
  form.addEventListener('change', update);
  form.addEventListener('input', update);
  update();
})();

// Top-of-page status message (?msg=): CSS blinks it once (250 ms on, 250 ms
// off, then steady); after 10 s it fades out and collapses so the content
// below moves up. The ?msg= is dropped from the address so a reload does
// not replay it. In-body .flash errors are not touched.
document.querySelectorAll('.flash-top').forEach(box => {
  const url = new URL(location.href);
  if (url.searchParams.has('msg')) {
    url.searchParams.delete('msg');
    history.replaceState(null, '', url.pathname + url.search + url.hash);
  }
  setTimeout(() => {
    box.style.height = box.offsetHeight + 'px';
    void box.offsetHeight; // commit the explicit height before collapsing
    box.classList.add('flash-out');
    setTimeout(() => box.remove(), 1000);
  }, 10000);
});
