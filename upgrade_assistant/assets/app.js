/* Upgrade Assistant for Zen Cart | GPL 2.0 | github.com/CcMarc/UpgradeAssistant */
(() => {
  'use strict';

  const T = JSON.parse(document.getElementById('ua-text').textContent);
  const META = JSON.parse(document.getElementById('ua-meta').textContent);
  const main = document.getElementById('main');
  const STAGES = ['store', 'check', 'map', 'package', 'handoff'];
  let chunkSize = 2 * 1024 * 1024;
  let version = '';

  const t = (key, ...args) => {
    let i = 0;
    return (T[key] ?? key).replace(/%s/g, () => String(args[i++] ?? ''));
  };
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const num = (n) => Number(n).toLocaleString();

  const ICON = {
    waiting: '<circle cx="12" cy="12" r="9"/>',
    working: '<circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 1 9 9"/>',
    done: '<circle cx="12" cy="12" r="10"/><path d="M7.5 12.5l3 3 6-6.5"/>',
    needs: '<circle cx="12" cy="12" r="10"/><path d="M12 7v6M12 16.5v.5"/>',
    skipped: '<circle cx="12" cy="12" r="9"/><path d="M8 12h8"/>',
    failed: '<circle cx="12" cy="12" r="10"/><path d="M8.5 8.5l7 7M15.5 8.5l-7 7"/>',
  };
  const icon = (state) => `<svg class="icon ${state}" viewBox="0 0 24 24" aria-hidden="true">${ICON[state] || ICON.waiting}</svg>`;
  const GLYPH = {
    server: '<rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/>',
    folder: '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
    zip: '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5M10 9h1M10 12h1M10 15h1"/>',
    upload: '<path d="M12 16V4M7 9l5-5 5 5M4 20h16"/>',
    ai: '<path d="M12 3l1.8 4.6L18.5 9.4l-4.7 1.8L12 16l-1.8-4.8L5.5 9.4l4.7-1.8z"/><path d="M19 15l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z"/>',
    person: '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>',
  };
  const glyph = (name) => `<svg viewBox="0 0 24 24" aria-hidden="true">${GLYPH[name]}</svg>`;

  async function api(action, body, extra = {}) {
    const opts = { method: body === undefined ? 'GET' : 'POST', headers: { 'X-UA': '1' } };
    if (body instanceof Blob) {
      opts.body = body;
      opts.headers['Content-Type'] = 'application/octet-stream';
    } else if (body !== undefined) {
      opts.body = JSON.stringify(body);
      opts.headers['Content-Type'] = 'application/json';
    }
    const query = new URLSearchParams({ a: action, ...extra });
    let res;
    try {
      res = await fetch('api.php?' + query, opts);
    } catch (e) {
      return { ok: false, error: t('error.generic'), code: 'network' };
    }
    try {
      return await res.json();
    } catch (e) {
      return { ok: false, error: t('error.generic'), code: 'http_' + res.status };
    }
  }

  function storeChip() {
    const chip = document.querySelector('[data-store-chip]');
    if (!chip) return;
    chip.hidden = !version;
    chip.textContent = version ? t('confirm.version', version) : '';
  }

  function route(current) {
    storeChip();
    const at = STAGES.indexOf(current);
    document.querySelectorAll('.route li').forEach((li, i) => {
      li.dataset.state = i < at ? 'done' : i === at ? 'current' : 'todo';
      if (i === at) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
    });
  }

  function show(stage, html, after) {
    const swap = () => {
      route(stage);
      main.innerHTML = `<div class="enter">${html}</div>`;
      if (after) after(main);
      const h1 = main.querySelector('h1');
      if (h1) { h1.tabIndex = -1; h1.focus({ preventScroll: true }); }
      window.scrollTo({ top: 0 });
    };
    if (document.startViewTransition && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
      document.startViewTransition(swap);
    } else {
      swap();
    }
  }

  /* Welcome */
  async function welcome() {
    const state = await api('state');
    if (!state.ok) return blocked(state.error);
    chunkSize = state.chunk || chunkSize;
    if (state.job) {
      version = state.version;
      return state.job.finished ? result() : working();
    }
    const ready = state.checks.every((c) => c.ok || !c.need);
    const checks = state.checks.map((c) => `<li>${icon(c.ok ? 'done' : (c.need ? 'failed' : 'skipped'))}<span class="label">${esc(c.label)}</span></li>`).join('');
    show('store', `
      <h1>${esc(t('welcome.heading'))}</h1>
      <p class="lead">${esc(t('welcome.lead'))}</p>
      <section>
        <h2>${esc(t('welcome.checks'))}</h2>
        <ul class="status-list">${checks}</ul>
        ${ready ? '' : `<p class="error">${esc(t('welcome.blocked'))}</p>`}
      </section>
      <div class="actions"><button class="btn big" data-start ${ready ? '' : 'disabled'}>${esc(t('welcome.start'))}</button></div>
    `, (el) => {
      el.querySelector('[data-start]')?.addEventListener('click', () => chooseStore(state.checks));
    });
  }

  function blocked(message) {
    show('store', `<h1>${esc(t('title'))}</h1><p class="lead">${esc(message)}</p>`);
  }

  /* Where is the old store */
  function chooseStore(checks) {
    const ftpOk = (checks || []).find((c) => c.key === 'ftp')?.ok !== false;
    const choice = (key, g, title, hint, body) => `
      <div class="choice" data-choice="${key}" aria-expanded="false">
        <button type="button" class="choice-head" aria-controls="cb-${key}">${glyph(g)}<span><strong>${esc(title)}</strong><span>${esc(hint)}</span></span></button>
        <div class="choice-body" id="cb-${key}">${body}</div>
      </div>`;
    const ftp = `
      <form data-ftp autocomplete="off">
        <div class="field"><span class="label-text">${esc(t('store.proto'))}</span>
          <div class="seg" role="radiogroup">
            <label><input type="radio" name="proto" value="sftp" checked><span>SFTP</span></label>
            <label><input type="radio" name="proto" value="ftp"${ftpOk ? '' : ' disabled'}><span>FTP</span></label>
          </div>
          <span class="quiet-text" data-ftp-note hidden>${esc(t('store.ftp_note'))}</span>
        </div>
        <div class="field"><label for="f-host">${esc(t('store.host'))}</label><input id="f-host" name="host" required placeholder="${esc(t('store.host_ph'))}" spellcheck="false" autocapitalize="off"></div>
        <div class="field-row">
          <div class="field"><label for="f-user">${esc(t('store.user'))}</label><input id="f-user" name="user" required spellcheck="false" autocapitalize="off"></div>
          <div class="field"><label for="f-port">${esc(t('store.port'))}</label><input id="f-port" name="port" inputmode="numeric" value="22"></div>
        </div>
        <div class="field"><label for="f-pass">${esc(t('store.pass'))}</label><input id="f-pass" name="pass" type="password"></div>
        <details class="more"><summary>${esc(t('store.more'))}</summary>
          <div class="field"><label for="f-rpath">${esc(t('store.remote_path'))}</label><input id="f-rpath" name="rpath" placeholder="/var/www/html" spellcheck="false" autocapitalize="off"><span class="quiet-text">${esc(t('store.remote_path_hint'))}</span></div>
        <div class="field" data-keyfield><label for="f-key">${esc(t('store.key'))}</label><input id="f-key" type="file"><span class="quiet-text">${esc(t('store.key_hint'))}</span></div>
        </details>
        <button class="btn">${esc(t('store.connect'))}</button>
        <p class="error" role="alert"></p>
      </form>`;
    const local = `
      <p class="quiet-text" data-searching>${esc(t('store.searching'))}</p>
      <ul class="found" data-found></ul>
      <form data-local>
        <div class="field"><label for="f-path">${esc(t('store.path'))}</label><input id="f-path" name="path" placeholder="${esc(t('store.path_ph'))}" spellcheck="false" autocapitalize="off"></div>
        <button class="btn">${esc(t('store.use'))}</button>
        <p class="error" role="alert"></p>
      </form>`;
    const zip = `${dropZone('store', t('store.drop'))}<p class="error" role="alert"></p>`;
    show('store', `
      <h1>${esc(t('store.heading'))}</h1>
      <div class="choices">
        ${choice('ftp', 'server', t('store.ftp'), t('store.ftp_hint'), ftp)}
        ${choice('local', 'folder', t('store.local'), t('store.local_hint'), local)}
        ${choice('zip', 'zip', t('store.zip'), t('store.zip_hint'), zip)}
      </div>
    `, (el) => {
      let searched = false;
      el.querySelectorAll('.choice-head').forEach((head) => head.addEventListener('click', () => {
        const box = head.parentElement;
        const open = box.getAttribute('aria-expanded') === 'true';
        el.querySelectorAll('.choice').forEach((c) => c.setAttribute('aria-expanded', 'false'));
        box.setAttribute('aria-expanded', open ? 'false' : 'true');
        if (!open) box.querySelector('input')?.focus();
        if (!open && box.dataset.choice === 'local' && !searched) {
          searched = true;
          discover(box);
        }
      }));
      const ftpForm = el.querySelector('[data-ftp]');
      let keyText = '';
      ftpForm?.querySelectorAll('input[name="proto"]').forEach((r) => r.addEventListener('change', () => {
        const sftp = ftpForm.proto.value === 'sftp';
        if (sftp && ftpForm.port.value === '21') ftpForm.port.value = '22';
        if (!sftp && ftpForm.port.value === '22') ftpForm.port.value = '21';
        ftpForm.querySelector('[data-keyfield]').hidden = !sftp;
        ftpForm.querySelector('[data-ftp-note]').hidden = sftp;
      }));
      ftpForm?.querySelector('#f-key')?.addEventListener('change', async (ev) => {
        const file = ev.target.files[0];
        keyText = file && file.size < 32768 ? await file.text() : '';
      });
      ftpForm?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const f = ev.target;
        const sftp = f.proto.value === 'sftp';
        await busy(f, () => api('ftp', { proto: f.proto.value, host: f.host.value.trim(), user: f.user.value.trim(), pass: f.pass.value, key: sftp ? keyText : '', path: f.rpath.value.trim(), port: Number(f.port.value) || (sftp ? 22 : 21) }), confirmStore);
      });
      el.querySelector('[data-local]')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        await busy(ev.target, () => api('local', { path: ev.target.path.value }), confirmStore);
      });
      wireDrop(el.querySelector('[data-choice="zip"]'), 'store', (res) => confirmStore(res));
    });
  }

  async function busy(form, call, done) {
    const btn = form.querySelector('.btn');
    const err = form.querySelector('.error');
    btn.disabled = true;
    err.textContent = '';
    const res = await call();
    btn.disabled = false;
    if (!res.ok) { err.textContent = res.error; return; }
    done(res);
  }

  async function discover(box) {
    const res = await api('discover');
    const list = box.querySelector('[data-found]');
    box.querySelector('[data-searching]').remove();
    const found = res.ok ? res.found : [];
    if (!found.length) {
      list.outerHTML = `<p class="quiet-text">${esc(t('store.found_none'))}</p>`;
      return;
    }
    list.innerHTML = found.map((f) => `<li><button type="button" data-path="${esc(f.path)}"><span class="path">${esc(f.path)}</span><span class="ver">${esc(t('confirm.version', f.version))}</span></button></li>`).join('');
    list.querySelectorAll('button').forEach((b) => b.addEventListener('click', async () => {
      const form = box.querySelector('[data-local]');
      form.path.value = b.dataset.path;
      await busy(form, () => api('local', { path: b.dataset.path }), confirmStore);
    }));
  }

  function dropZone(kind, label) {
    return `<label class="drop" data-drop="${kind}">${glyph('upload')}<span data-drop-label>${esc(label)}</span><input type="file" accept=".zip,.sql,.gz,application/zip,application/gzip"></label>`;
  }

  function wireDrop(scope, kind, done) {
    const zone = scope?.querySelector(`[data-drop="${kind}"]`);
    if (!zone) return;
    const input = zone.querySelector('input');
    const label = zone.querySelector('[data-drop-label]');
    const err = scope.querySelector('.error');
    const original = label.textContent;
    const go = async (file) => {
      if (!file) return;
      err.textContent = '';
      err.parentElement.querySelectorAll('.report, .error + div').forEach((n) => n.remove());
      const res = await upload(kind, file, (sent, total) => { label.textContent = t('store.uploading', sizeText(sent), sizeText(total)); });
      label.textContent = original;
      input.value = '';
      if (!res.ok) {
        err.textContent = res.error;
        if (['error.not_backup', 'error.not_a_zip', 'error.not_release', 'error.no_store'].includes(res.code)) {
          const head = Array.from(new Uint8Array(await file.slice(0, 16).arrayBuffer()), (b) => b.toString(16).padStart(2, '0')).join(' ');
          const ext = (file.name.match(/\.([a-z0-9]{1,8})$/i) || ['', ''])[1].toLowerCase();
          const panel = reportPanel({ step: 'upload_' + kind, code: res.code, type: ext, size: file.size, head });
          const holder = document.createElement('div');
          holder.innerHTML = `<div class="actions"><button type="button" class="btn quiet" data-report>${esc(t('problem.report'))}</button></div>${panel.html}`;
          err.after(holder);
          panel.wire(holder);
        }
        return;
      }
      done(res);
    };
    input.addEventListener('change', () => go(input.files[0]));
    ['dragenter', 'dragover'].forEach((e) => zone.addEventListener(e, (ev) => { ev.preventDefault(); zone.classList.add('over'); }));
    ['dragleave', 'drop'].forEach((e) => zone.addEventListener(e, () => zone.classList.remove('over')));
    zone.addEventListener('drop', (ev) => { ev.preventDefault(); go(ev.dataTransfer.files[0]); });
  }

  function sizeText(bytes) {
    return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
  }

  async function upload(kind, file, progress) {
    const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
    const total = Math.max(1, Math.ceil(file.size / chunkSize));
    let res = { ok: false, error: t('error.upload') };
    for (let i = 0; i < total; i++) {
      const part = file.slice(i * chunkSize, Math.min(file.size, (i + 1) * chunkSize));
      res = await api('chunk', part, { kind, id, i: String(i), n: String(total), name: file.name });
      if (!res.ok) return res;
      progress(Math.min(file.size, (i + 1) * chunkSize), file.size);
    }
    return res;
  }

  /* Confirm */
  function confirmStore(res) {
    const stores = res.stores;
    let chosen = stores[0];
    const card = (s) => `
      <div class="store-card">
        <div class="big">${esc(t('confirm.version', s.version))}</div>
        ${s.files ? `<p>${esc(t('confirm.files', num(s.files)))}</p>` : ''}
        <p class="path">${esc(t('confirm.where', [res.where, s.prefix].filter(Boolean).join(s.prefix && s.prefix.startsWith('/') ? ':' : '/').replace(/\/+$/, '/')))}</p>
      </div>`;
    const picker = stores.length > 1 ? `<ul class="found">${stores.map((s, i) => `<li><button type="button" data-i="${i}" aria-pressed="${i === 0}"><span class="path">${esc(s.prefix || '/')}</span><span class="ver">${esc(t('confirm.version', s.version))}</span></button></li>`).join('')}</ul>` : '';
    show('store', `
      <h1>${esc(t('confirm.heading'))}</h1>
      ${picker}
      <div data-card>${card(chosen)}</div>
      <div class="actions">
        <button class="btn big" data-yes>${esc(t('confirm.yes'))}</button>
        <button class="btn quiet" data-back>${esc(t('confirm.change'))}</button>
      </div>
      <p class="error" role="alert"></p>
    `, (el) => {
      el.querySelectorAll('[data-i]').forEach((b) => b.addEventListener('click', () => {
        chosen = stores[Number(b.dataset.i)];
        el.querySelectorAll('[data-i]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
        el.querySelector('[data-card]').innerHTML = card(chosen);
      }));
      el.querySelector('[data-back]').addEventListener('click', () => welcome());
      el.querySelector('[data-yes]').addEventListener('click', async (ev) => {
        ev.target.disabled = true;
        const r = await api('confirm', { prefix: chosen.prefix });
        if (!r.ok) { el.querySelector('.error').textContent = r.error; ev.target.disabled = false; return; }
        version = chosen.version;
        working();
      });
    });
  }

  /* Working */
  function working() {
    show('check', `
      <h1>${esc(t('work.heading'))}</h1>
      <p class="lead">${esc(t('work.lead'))}</p>
      <ul class="status-list steps" data-steps>${['collect', 'release', 'database', 'compare', 'map', 'package'].map((k, i) => `<li data-status="${i === 0 ? 'working' : 'waiting'}">${icon(i === 0 ? 'working' : 'waiting')}<span class="label">${esc(k === 'release' ? t('step.release', version) : t('step.' + k))}</span><span class="note"></span></li>`).join('')}</ul>
      <div data-ask></div>
    `, () => loop());
  }

  function renderSteps(status) {
    const list = main.querySelector('[data-steps]');
    if (!list) return;
    list.innerHTML = status.steps.map((s) => {
      const bar = (s.key === 'compare' || s.key === 'collect') && s.status === 'working' && s.total
        ? `<div class="bar" role="progressbar" aria-valuemin="0" aria-valuemax="${s.total}" aria-valuenow="${s.done}"><span data-pct="${Math.round((s.done / s.total) * 100)}"></span></div>` : '';
      return `<li data-status="${s.status}">${icon(s.status)}<span class="label">${esc(s.label)}${bar}</span><span class="note">${esc(s.note || '')}</span></li>`;
    }).join('');
    list.querySelectorAll('[data-pct]').forEach((bar) => { bar.style.width = bar.dataset.pct + '%'; });
    const stageOf = { collect: 'check', release: 'check', database: 'check', compare: 'map', map: 'map', package: 'package' };
    const current = status.steps.find((s) => s.status !== 'done' && s.status !== 'skipped');
    route(current ? stageOf[current.key] : 'package');
  }

  async function loop() {
    for (;;) {
      const status = await api('run', {});
      if (!status.ok) { problem({ step: 'run', code: status.code || 'error.generic' }, status.error); return; }
      renderSteps(status);
      if (status.problem) { problem(status.problem, t(status.problem.code)); return; }
      if (status.ask) { ask(status.ask); return; }
      if (status.finished) { setTimeout(result, 500); return; }
    }
  }

  function ask(need) {
    const box = main.querySelector('[data-ask]');
    if (need.kind === 'release') {
      box.innerHTML = `<div class="ask">
        <h2>${esc(t('ask.release.heading', need.version))}</h2>
        <p>${esc(t('ask.release.lead'))}</p>
        <p><a href="${esc(need.link)}" rel="noopener noreferrer" target="_blank">${esc(t('ask.release.link', need.version))}</a>${need.old ? ` ${esc(t('ask.release.old'))}` : ''}</p>
        ${dropZone('release', t('store.drop'))}
        <p class="error" role="alert"></p>
      </div>`;
      wireDrop(box, 'release', () => { box.innerHTML = ''; loop(); });
    } else if (need.kind === 'database') {
      box.innerHTML = `<div class="ask">
        <h2>${esc(t('ask.database.heading'))}</h2>
        <p>${esc(t('ask.database.lead'))}</p>
        <p class="quiet-text">${esc(t('ask.database.note'))}</p>
        ${dropZone('database', t('ask.database.drop'))}
        <p class="error" role="alert"></p>
        <div class="actions"><button class="btn quiet" data-skip>${esc(t('ask.skip'))}</button><span class="quiet-text">${esc(t('ask.skip_database'))}</span></div>
      </div>`;
      wireDrop(box, 'database', () => { box.innerHTML = ''; loop(); });
      box.querySelector('[data-skip]').addEventListener('click', async () => {
        await api('skip', { kind: 'database' });
        box.innerHTML = '';
        loop();
      });
    }
    box.querySelector('h2')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function reportPanel(details) {
    const report = {
      app: META.version, php: META.php, ...details,
      browser: navigator.userAgent.replace(/\d+\.\d+\.\d+(\.\d+)?/g, (v) => v.split('.').slice(0, 2).join('.')),
    };
    const body = '```json\n' + JSON.stringify(report, null, 2) + '\n```';
    const url = `${META.repo}/issues/new?` + new URLSearchParams({ title: `Problem at ${report.step}: ${report.code}`, body });
    const html = `<div class="report" hidden>
        <p>${esc(t('problem.report_lead'))}</p>
        <pre>${esc(JSON.stringify(report, null, 2))}</pre>
        <p>${esc(t('problem.diagnostic_lead'))}</p>
        <div class="actions"><a class="btn" href="${esc(url)}" target="_blank" rel="noopener noreferrer">${esc(t('problem.open_github'))}</a><a class="btn quiet" href="api.php?a=diagnostic" download>${esc(t('problem.diagnostic'))}</a><button type="button" class="btn quiet" data-copy-report>${esc(t('problem.copy'))}</button></div>
      </div>`;
    const wire = (scope) => {
      scope.querySelector('[data-report]')?.addEventListener('click', () => { scope.querySelector('.report').hidden = false; });
      scope.querySelector('[data-copy-report]')?.addEventListener('click', (ev) => copy(body, ev.target, t('problem.copy')));
    };
    return { html, wire };
  }

  function problem(p, message) {
    const box = main.querySelector('[data-ask]') || main;
    const panel = reportPanel({ step: p.step || '', code: p.code || '', detail: p.detail || '' });
    box.innerHTML = `<div class="ask">
      <h2>${esc(t('problem.heading'))}</h2>
      <p>${esc(message || t('error.generic'))}</p>
      <div class="actions"><button class="btn" data-retry>${esc(t('problem.retry'))}</button><button class="btn quiet" data-report>${esc(t('problem.report'))}</button></div>
      ${panel.html}
    </div>`;
    box.querySelector('[data-retry]').addEventListener('click', async () => { await api('retry', {}); box.innerHTML = ''; loop(); });
    panel.wire(box);
  }

  /* Result */
  async function result() {
    const res = await api('result');
    if (!res.ok) return problem({ step: 'result', code: res.code }, res.error);
    const r = res.report;
    version = res.version;
    const c = r.counts;
    const tables = c.database ? c.database.tables : null;
    const line = (n, label) => `<li class="${n ? '' : 'zero'}"><b>${num(n)}</b> ${esc(label)}</li>`;
    const plural = (n, one, many) => (n === 1 ? t(one) : t(many, num(n)));
    const typeLabel = (type) => t('type.' + type);

    const dropped = new Set(res.dropped || []);
    const when = (d) => new Date(d + 'T12:00:00Z').toLocaleDateString(undefined, { month: 'short', year: 'numeric' });
    const features = r.features.map((f) => {
      const parts = [];
      if (f.files.length) parts.push(plural(f.files.length, 'result.file', 'result.files'));
      if ((f.tables || []).length) parts.push(plural(f.tables.length, 'result.table', 'result.tables_n'));
      if ((f.settings || []).length) parts.push(plural(f.settings.length, 'result.setting', 'result.settings_n'));
      const rows = f.files.map((p) => `<li><span class="path">${esc(p)}</span></li>`).join('')
        + (f.tables || []).map((x) => `<li><span class="kind">${esc(t('kit.table'))}</span><span class="path">${esc(x)}</span></li>`).join('')
        + (f.admin_pages || []).map((x) => `<li><span class="kind">${esc(t('kit.admin_page'))}</span><span class="path">${esc(x)}</span></li>`).join('')
        + (f.settings || []).map((x) => `<li><span class="kind">${esc(t('kit.setting'))}</span><span class="path">${esc(x)}</span></li>`).join('');
      const name = f.additions ? t('result.additions', f.name) : f.name;
      if (f.plugin) parts.unshift(f.plugin);
      if (f.changed) parts.push(t('result.changed', when(f.changed)));
      const off = dropped.has(f.id);
      return `<li class="feature${off ? ' off' : ''}" data-id="${esc(f.id)}"><details><summary><h3>${esc(name)}</h3><span class="tag">${esc(typeLabel(f.type))}</span><span class="meta">${esc(parts.join(', '))}</span><button type="button" class="drop-btn" data-drop aria-pressed="${off}">${esc(t(off ? 'result.undrop' : 'result.drop'))}</button></summary><ul class="feature-files">${rows}</ul></details></li>`;
    }).join('');

    const loose = Object.entries(r.loose || {}).flatMap(([, paths]) => paths);
    const looseHtml = loose.length ? `<li><details><summary><h3>${esc(t('result.other_files'))}</h3><span class="tag">${esc(String(loose.length))}</span></summary><ul class="feature-files">${loose.map((p) => `<li><span class="path">${esc(p)}</span></li>`).join('')}</ul></details></li>` : '';

    const fileRow = (path, e) => `<li><span class="path">${esc(path)}</span><span class="delta"><span class="plus">+${num(e.added)}</span><span class="minus">−${num(e.removed)}</span></span>${r.secret.includes(path) ? '' : `<button class="btn quiet" data-compare="${esc(path)}">${esc(t('result.compare'))}</button>`}</li>`;
    const edited = Object.entries(r.edited).map(([p, e]) => fileRow(p, e)).join('');
    const overrides = Object.entries(r.overrides).map(([p, e]) => fileRow(p, e)).join('');

    let db;
    if (!r.database) {
      db = `<p class="quiet-text">${esc(t('result.no_database'))}</p>`;
    } else {
      const x = r.database.extra;
      const tableRows = Object.entries(x.tables).map(([name, cols]) => `<li><span class="path">${esc(name)}</span><span class="quiet-text">${esc(plural(cols.length, 'result.column', 'result.columns_n'))}</span></li>`).join('');
      const colRows = Object.entries(x.columns).map(([table, cols]) => `<li><span class="path">${esc(table)}: ${esc(cols.join(', '))}</span></li>`).join('');
      const cs = r.database.charset;
      db = `${tableRows ? `<ul class="file-list">${tableRows}</ul>` : ''}
        ${colRows ? `<h3 class="sub">${esc(t('result.columns'))}</h3><ul class="file-list">${colRows}</ul>` : ''}
        ${cs && !cs.startsWith('utf8mb4') ? `<p class="callout">${esc(t('result.charset', cs))}</p>` : ''}`;
    }

    const notes = [];
    if (c.plugins) notes.push(plural(c.plugins, 'result.plugin', 'result.plugins'));
    if (c.backups) notes.push(plural(c.backups, 'result.backup', 'result.backups'));
    if (c.secret) notes.push(plural(c.secret, 'result.secret', 'result.secrets'));
    if (c.line_endings) notes.push(plural(c.line_endings, 'result.line_ending', 'result.line_endings'));
    if (c.missing) notes.push(plural(c.missing, 'result.missing_one', 'result.missing'));

    show('map', `
      <h1>${esc(t('result.heading'))}</h1>
      <ul class="findings">
        ${line(c.features, t('result.features'))}
        ${line(c.edited, t('result.edited'))}
        ${tables === null ? '' : line(tables, t('result.tables'))}
      </ul>
      <div class="actions"><button class="btn big" data-next>${esc(t('result.next'))}</button></div>
      <p class="help-line">${esc(t('result.help'))} <a href="api.php?a=diagnostic" download>${esc(t('result.help_link'))}</a> ${esc(t('result.help_and'))} <a href="${esc(META.repo)}/issues/new" target="_blank" rel="noopener noreferrer">${esc(t('result.help_share'))}</a>. ${esc(t('result.help_note'))}</p>
      ${r.features.length || loose.length ? `<section><h2>${esc(t('result.features_heading'))}</h2><p class="quiet-text">${esc(t('result.features_note'))} ${esc(t('result.drop_hint'))}</p><p class="callout" data-dropped-note hidden></p><ul class="feature-list">${features}${looseHtml}</ul></section>` : ''}
      ${edited ? `<section><h2>${esc(t('result.edited_heading'))}</h2><ul class="file-list">${edited}</ul></section>` : ''}
      ${overrides ? `<section><h2>${esc(t('result.overrides_heading'))}</h2><ul class="file-list">${overrides}</ul></section>` : ''}
      <section><h2>${esc(t('result.database_heading'))}</h2>${db}</section>
      ${notes.length ? `<section><h2>${esc(t('result.more_heading'))}</h2><ul class="notes">${notes.map((n) => `<li>${esc(n)}</li>`).join('')}</ul></section>` : ''}
    `, (el) => {
      requestAnimationFrame(() => requestAnimationFrame(() => el.querySelector('.findings')?.classList.add('shown')));
      const note = el.querySelector('[data-dropped-note]');
      const names = () => [...el.querySelectorAll('.feature.off h3')].map((h) => h.textContent);
      const showNote = () => {
        const list = names();
        if (note) { note.hidden = list.length === 0; note.textContent = t('result.dropped_note', list.join(', ')); }
      };
      showNote();
      el.querySelectorAll('[data-drop]').forEach((b) => b.addEventListener('click', async (ev) => {
        ev.preventDefault();
        ev.stopPropagation();
        const li = b.closest('.feature');
        const drop = !li.classList.contains('off');
        b.disabled = true;
        const r2 = await api('choose', { id: li.dataset.id, drop });
        b.disabled = false;
        if (!r2.ok) return;
        li.querySelector('.refs')?.remove();
        if (drop) {
          const warn = document.createElement('p');
          warn.className = 'refs' + (r2.refs ? ' warn' : '');
          warn.textContent = r2.refs ? plural(r2.refs, 'result.refs_warn_one', 'result.refs_warn') : t('result.refs_none');
          li.append(warn);
        }
        li.classList.toggle('off', drop);
        b.setAttribute('aria-pressed', String(drop));
        b.textContent = t(drop ? 'result.undrop' : 'result.drop');
        showNote();
      }));
      el.querySelector('[data-next]').addEventListener('click', async (ev) => {
        ev.target.disabled = true;
        const built = await api('build', {});
        ev.target.disabled = false;
        if (!built.ok) { problem({ step: 'build', code: built.code }, built.error); return; }
        handoff({ ...res, package_size: built.package_size });
      });
      el.querySelectorAll('[data-compare]').forEach((b) => b.addEventListener('click', () => compare(b.dataset.compare)));
    });
  }

  async function compare(path) {
    const dlg = document.getElementById('compare');
    dlg.querySelector('#compare-title').textContent = path;
    dlg.querySelector('[data-left]').textContent = t('compare.zen_cart', version);
    const body = dlg.querySelector('.compare-body');
    body.innerHTML = '';
    dlg.showModal();
    const res = await api('compare', undefined, { path });
    if (!res.ok || res.binary) { body.innerHTML = `<p class="pad">${esc(res.binary ? t('compare.binary') : res.error)}</p>`; return; }
    const cell = (cls, text) => `<div class="${cls}">${esc(text ?? '')}</div>`;
    body.innerHTML = `<div class="diff">${res.rows.map((row) => {
      if (row.t === 'skip') return `<div class="gap">${esc(t('compare.hidden', num(row.n)))}</div>`;
      const left = row.t === 'change' || row.t === 'del' ? 'del' : '';
      const right = row.t === 'change' || row.t === 'add' ? 'add' : '';
      return cell('num', row.l === null ? '' : row.l + 1) + cell(left, row.a) + cell('num', row.r === null ? '' : row.r + 1) + cell(right, row.b);
    }).join('')}</div>`;
  }
  document.querySelector('#compare [data-close]').addEventListener('click', () => document.getElementById('compare').close());

  function copy(text, button, label) {
    navigator.clipboard?.writeText(text).then(() => {
      button.textContent = t('handoff.copied');
      setTimeout(() => { button.textContent = label; }, 2000);
    });
  }

  /* Hand off */
  function handoff(res) {
    show('handoff', `
      <h1>${esc(t('handoff.heading'))}</h1>
      <div class="download">
        <a class="btn big" href="api.php?a=download" download>${esc(t('handoff.download'))}</a>
        <p class="quiet-text">${esc(res.package_size)}</p>
      </div>
      <div class="ways">
        <section class="way">
          <h2>${glyph('ai')}${esc(t('handoff.ai'))}</h2>
          <ol class="how"><li>${esc(t('handoff.ai_1'))}</li><li>${esc(t('handoff.ai_2'))}</li><li>${esc(t('handoff.ai_3'))}</li></ol>
          <div class="prompt"><pre data-prompt tabindex="0">${esc(res.prompt)}</pre><div class="prompt-bar"><button class="btn" data-copy>${esc(t('handoff.copy'))}</button></div></div>
          <p class="safe">${esc(t('handoff.ai_safe'))}</p>
        </section>
        <section class="way">
          <h2>${glyph('person')}${esc(t('handoff.dev'))}</h2>
          <p>${esc(t('handoff.dev_1'))}</p>
        </section>
      </div>
      <div class="actions" data-finish-box><button class="btn quiet" data-finish>${esc(t('handoff.finish'))}</button></div>
    `, (el) => {
      el.querySelector('[data-copy]').addEventListener('click', (ev) => copy(res.prompt, ev.target, t('handoff.copy')));
      el.querySelector('[data-finish]').addEventListener('click', () => {
        const box = el.querySelector('[data-finish-box]');
        box.innerHTML = `<p class="flush">${esc(t('finish.confirm'))}</p><button class="btn" data-sure>${esc(t('handoff.finish'))}</button>`;
        box.querySelector('[data-sure]').addEventListener('click', finish);
      });
    });
  }

  async function finish() {
    const res = await api('finish', {});
    const left = (res.left || []).join(', ');
    show('handoff', `
      <h1>${esc(t('finish.heading'))}</h1>
      <p class="lead">${esc(t('finish.lead'))}</p>
      ${res.removed === false ? `<p class="callout">${esc(t('finish.partial', left))}</p>` : ''}
    `);
    document.querySelectorAll('.route li').forEach((li) => { li.dataset.state = 'done'; });
    document.querySelector('[data-remove-box]').hidden = true;
  }

  const removeBox = document.querySelector('[data-remove-box]');
  const removeLink = () => {
    removeBox.innerHTML = `<button type="button" class="link-btn" data-remove>${esc(t('remove.link'))}</button>`;
    removeBox.querySelector('[data-remove]').addEventListener('click', () => {
      removeBox.innerHTML = `<p>${esc(t('remove.confirm'))}</p><div class="remove-actions"><button type="button" class="btn small" data-remove-yes>${esc(t('remove.yes'))}</button><button type="button" class="link-btn" data-remove-no>${esc(t('remove.no'))}</button></div>`;
      removeBox.querySelector('[data-remove-yes]').addEventListener('click', finish);
      removeBox.querySelector('[data-remove-no]').addEventListener('click', removeLink);
    });
  };
  removeLink();

  if (META.blocked) {
    removeBox.hidden = true;
    blocked(t(META.blocked));
  } else {
    welcome();
  }
})();
