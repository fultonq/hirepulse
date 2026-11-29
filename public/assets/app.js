/*
 * HirePulse web client.
 *
 * Security notes:
 *  - All DOM is built with createElement/textContent via h(); server data is never
 *    interpreted as HTML (no innerHTML), so stored values cannot inject markup.
 *  - No inline scripts/styles: runs under a strict Content-Security-Policy.
 *  - Every mutating request carries the session's CSRF token; the server enforces it,
 *    along with authentication, RBAC and session expiry. Hiding UI here is cosmetic only.
 */
'use strict';

(() => {
  const state = { csrf: null, user: null, meta: null, session: null };
  const app = document.getElementById('app');
  let idleTimer = null;

  // ---------------------------------------------------------------- DOM helpers

  function h(tag, attrs, ...children) {
    const el = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs || {})) {
      if (value === null || value === undefined || value === false) continue;
      if (key === 'class') el.className = value;
      else if (key.startsWith('on') && typeof value === 'function') el.addEventListener(key.slice(2), value);
      else if (key === 'value' && (tag === 'input' || tag === 'select' || tag === 'textarea')) el.value = value;
      else if (value === true) el.setAttribute(key, '');
      else el.setAttribute(key, String(value));
    }
    for (const child of children.flat(Infinity)) {
      if (child === null || child === undefined || child === false) continue;
      el.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }
    return el;
  }

  /** replaceChildren() that skips null/false (replaceChildren would render them as text). */
  function put(el, ...children) {
    el.replaceChildren(...children.flat(Infinity).filter((c) => c !== null && c !== undefined && c !== false));
  }

  const labelize = (s) => (s ? String(s).charAt(0).toUpperCase() + String(s).slice(1).replace(/_/g, ' ') : '');

  function fmtDate(value, withTime = true) {
    if (!value) return '—';
    const d = new Date(String(value).replace(' ', 'T') + (String(value).endsWith('Z') ? '' : 'Z'));
    if (Number.isNaN(d.getTime())) return String(value);
    return withTime ? d.toLocaleString() : d.toLocaleDateString();
  }

  function daysSince(value) {
    const d = new Date(String(value).replace(' ', 'T') + 'Z');
    const days = Math.floor((Date.now() - d.getTime()) / 86400000);
    return days <= 0 ? 'today' : `${days}d`;
  }

  const badge = (text, kind) => h('span', { class: `badge ${kind || text}` }, labelize(text));

  function toast(message, kind = 'info') {
    const el = h('div', { class: `toast ${kind}` }, message);
    document.getElementById('toasts').append(el);
    setTimeout(() => el.remove(), kind === 'error' ? 7000 : 3500);
  }

  function can(permission) {
    return !permission || (state.user && state.user.permissions.includes(permission));
  }

  // ---------------------------------------------------------------- API client

  class ApiError extends Error {
    constructor(status, body) {
      super((body && body.error) || `Request failed (${status})`);
      this.status = status;
      this.code = body && body.code;
      this.details = (body && body.details) || {};
      this.handled = false;
    }
  }

  async function refreshSession() {
    const res = await fetch('/api/session', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const data = await res.json();
    state.csrf = data.csrf_token;
    state.user = data.user;
    state.session = data.session;
    return data;
  }

  async function api(method, path, body) {
    const headers = { Accept: 'application/json' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (method !== 'GET') headers['X-CSRF-Token'] = state.csrf || '';

    const res = await fetch(path, {
      method,
      headers,
      credentials: 'same-origin',
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    let data = null;
    if (res.status !== 204) {
      try { data = await res.json(); } catch { data = null; }
    }
    if (res.ok) {
      resetIdleTimer();
      return data;
    }

    const err = new ApiError(res.status, data);
    if (res.status === 401 && path !== '/api/login' && path !== '/api/me/password') {
      err.handled = true;
      await refreshSession().catch(() => {});
      state.user = null;
      renderLogin(err.code === 'session_expired' || err.code === 'session_revoked' ? err.message : 'Please sign in.');
    } else if (err.code === 'password_change_required') {
      err.handled = true;
      if (state.user) state.user.must_change_password = true;
      renderPasswordChange(true);
    } else if (err.code === 'csrf_failed') {
      await refreshSession().catch(() => {});
      err.message = 'Your session was refreshed. Please try again.';
    }
    throw err;
  }

  function reportError(err) {
    if (err && err.handled) return;
    toast(err && err.message ? err.message : 'Something went wrong', 'error');
    if (!(err instanceof ApiError)) console.error(err); // eslint-disable-line no-console
  }

  /** Client-side mirror of the server idle timeout so the UI signs out visibly. */
  function resetIdleTimer() {
    clearTimeout(idleTimer);
    if (!state.user || !state.session) return;
    idleTimer = setTimeout(async () => {
      await refreshSession().catch(() => {});
      if (!state.user) renderLogin('You were signed out after a period of inactivity.');
    }, (state.session.idle_timeout_seconds + 5) * 1000);
  }

  // ---------------------------------------------------------------- Components

  function table(columns, rows, emptyText = 'Nothing here yet.') {
    if (!rows.length) return h('div', { class: 'table-wrap' }, h('div', { class: 'empty' }, emptyText));
    return h('div', { class: 'table-wrap' },
      h('table', null,
        h('thead', null, h('tr', null, columns.map((c) => h('th', { class: c.class, scope: 'col' }, c.label)))),
        h('tbody', null, rows.map((row) => h('tr', null, columns.map((c) => h('td', { class: c.class }, c.render(row))))))));
  }

  function pager(meta, onPage) {
    if (!meta || meta.total <= meta.limit) return null;
    const from = meta.total === 0 ? 0 : meta.offset + 1;
    const to = Math.min(meta.offset + meta.limit, meta.total);
    return h('div', { class: 'pager' },
      `${from}–${to} of ${meta.total}`,
      h('button', { class: 'small', disabled: meta.offset === 0, onclick: () => onPage(Math.max(0, meta.offset - meta.limit)) }, 'Previous'),
      h('button', { class: 'small', disabled: to >= meta.total, onclick: () => onPage(meta.offset + meta.limit) }, 'Next'));
  }

  function openDialog(title, body, footer) {
    const dialog = h('dialog', { 'aria-label': title },
      h('div', { class: 'dlg-head' }, h('h2', null, title), h('button', { class: 'link', 'aria-label': 'Close', onclick: () => dialog.close() }, '✕')),
      h('div', { class: 'dlg-body' }, body),
      footer ? h('div', { class: 'dlg-foot' }, footer) : null);
    dialog.addEventListener('close', () => dialog.remove());
    document.body.append(dialog);
    dialog.showModal();
    return dialog;
  }

  function confirmDialog(message, confirmLabel = 'Confirm', danger = false) {
    return new Promise((resolve) => {
      let result = false;
      const dialog = openDialog('Please confirm', h('p', null, message), [
        h('button', { onclick: () => dialog.close() }, 'Cancel'),
        h('button', { class: danger ? 'primary danger' : 'primary', onclick: () => { result = true; dialog.close(); } }, confirmLabel),
      ]);
      dialog.addEventListener('close', () => resolve(result));
    });
  }

  /**
   * Generic form dialog. fields: [{name, label, type, options, required, help, max, min}]
   * onSubmit(values) may throw ApiError; field-level server errors are shown inline.
   */
  function formDialog({ title, fields, initial = {}, submitLabel = 'Save', onSubmit }) {
    return new Promise((resolve) => {
      let result = null;
      const inputs = {};
      const wrappers = {};
      const formError = h('div', { class: 'form-error', hidden: true });

      const controls = fields.map((f) => {
        const id = `f-${f.name}-${Math.random().toString(36).slice(2, 8)}`;
        const value = initial[f.name] ?? f.default ?? '';
        let input;
        if (f.type === 'textarea') {
          input = h('textarea', { id, name: f.name, required: f.required, maxlength: f.max }, value);
        } else if (f.type === 'select') {
          input = h('select', { id, name: f.name, required: f.required },
            f.required ? null : h('option', { value: '' }, '— None —'),
            f.options.map(([v, label]) => {
              const opt = h('option', { value: String(v) }, label);
              if (String(v) === String(value)) opt.selected = true;
              return opt;
            }));
        } else {
          input = h('input', {
            id, name: f.name, type: f.type || 'text', value: value === null ? '' : String(value),
            required: f.required, maxlength: f.max, min: f.min, max: f.type === 'number' ? f.maxValue : null,
            autocomplete: f.autocomplete || (f.type === 'password' ? 'new-password' : 'off'),
          });
        }
        inputs[f.name] = input;
        const wrapper = h('div', { class: 'field' }, h('label', { for: id }, f.label + (f.required ? ' *' : '')), input,
          f.help ? h('div', { class: 'help' }, f.help) : null);
        wrappers[f.name] = wrapper;
        return wrapper;
      });

      const submit = h('button', { class: 'primary', type: 'submit' }, submitLabel);
      const form = h('form', { novalidate: true }, formError, controls);
      const dialog = openDialog(title, form, [h('button', { type: 'button', onclick: () => dialog.close() }, 'Cancel'), submit]);
      submit.setAttribute('form', form.id = `form-${Math.random().toString(36).slice(2, 8)}`);

      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        formError.hidden = true;
        for (const w of Object.values(wrappers)) {
          w.classList.remove('invalid');
          w.querySelector('.error')?.remove();
        }
        const values = {};
        for (const f of fields) {
          let v = inputs[f.name].value;
          if (f.type !== 'password' && f.type !== 'textarea') v = v.trim();
          if (f.type === 'number' || f.integer) v = v === '' ? null : Number.parseInt(v, 10);
          else if (v === '' && !f.required) v = null;
          if (f.required && (v === '' || v === null || Number.isNaN(v))) {
            return showFieldError(f.name, `${f.label} is required`);
          }
          values[f.name] = v;
        }
        submit.disabled = true;
        try {
          result = await onSubmit(values);
          dialog.close();
        } catch (err) {
          if (err.handled) { dialog.close(); return; }
          const field = err.details && err.details.field;
          if (field && wrappers[field]) showFieldError(field, err.message);
          else { formError.textContent = err.message; formError.hidden = false; }
        } finally {
          submit.disabled = false;
        }
      });

      function showFieldError(name, message) {
        wrappers[name].classList.add('invalid');
        wrappers[name].append(h('div', { class: 'error' }, message));
        inputs[name].focus();
      }

      dialog.addEventListener('close', () => resolve(result));
      setTimeout(() => (fields.length ? inputs[fields[0].name].focus() : null), 0);
    });
  }

  function pageHead(title, ...actions) {
    return h('div', { class: 'page-head' }, h('h1', null, title), h('div', { class: 'actions' }, actions));
  }

  function hashParams() {
    const q = location.hash.split('?')[1] || '';
    return new URLSearchParams(q);
  }

  // ---------------------------------------------------------------- Auth screens

  function renderLogin(message) {
    clearTimeout(idleTimer);
    const error = h('div', { class: 'form-error', hidden: true });
    const username = h('input', { id: 'login-user', name: 'username', autocomplete: 'username', required: true });
    const password = h('input', { id: 'login-pass', name: 'password', type: 'password', autocomplete: 'current-password', required: true });
    const submit = h('button', { class: 'primary', type: 'submit' }, 'Sign in');
    const form = h('form', null,
      message ? h('div', { class: 'notice' }, message) : null, error,
      h('div', { class: 'field' }, h('label', { for: 'login-user' }, 'Username or email'), username),
      h('div', { class: 'field' }, h('label', { for: 'login-pass' }, 'Password'), password),
      submit);
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      error.hidden = true;
      submit.disabled = true;
      try {
        if (!state.csrf) await refreshSession();
        const res = await api('POST', '/api/login', { username: username.value.trim(), password: password.value });
        state.user = res.user;
        state.csrf = res.csrf_token;
        password.value = '';
        await start();
      } catch (err) {
        error.textContent = err.message;
        error.hidden = false;
      } finally {
        submit.disabled = false;
      }
    });
    put(app, h('div', { class: 'auth' }, h('div', { class: 'card' },
      h('div', { class: 'brand' }, h('img', { src: '/assets/favicon.svg', alt: '' }), 'HirePulse'), form)));
    username.focus();
  }

  function passwordForm(forced, onDone) {
    const error = h('div', { class: 'form-error', hidden: true });
    const make = (id, label, ac) => h('div', { class: 'field' }, h('label', { for: id }, label),
      h('input', { id, type: 'password', autocomplete: ac, required: true }));
    const form = h('form', null,
      forced ? h('div', { class: 'notice' }, 'You must choose a new password before continuing.') : null,
      error,
      make('pw-current', forced ? 'Temporary password' : 'Current password', 'current-password'),
      make('pw-new', 'New password', 'new-password'),
      make('pw-confirm', 'Confirm new password', 'new-password'),
      h('p', { class: 'help muted small' }, '14–128 characters, with upper-case, lower-case and a number. Must not contain your username or email.'),
      h('button', { class: 'primary', type: 'submit' }, 'Change password'));
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      error.hidden = true;
      const current = form.querySelector('#pw-current').value;
      const next = form.querySelector('#pw-new').value;
      if (next !== form.querySelector('#pw-confirm').value) {
        error.textContent = 'The new passwords do not match.';
        error.hidden = false;
        return;
      }
      try {
        const res = await api('POST', '/api/me/password', { current_password: current, new_password: next });
        state.user = res.user;
        state.csrf = res.csrf_token;
        form.reset();
        toast('Password changed. Other sessions were signed out.');
        onDone();
      } catch (err) {
        if (err.handled) return;
        error.textContent = err.message;
        error.hidden = false;
      }
    });
    return form;
  }

  function renderPasswordChange(forced) {
    put(app, h('div', { class: 'auth' }, h('div', { class: 'card' },
      h('div', { class: 'brand' }, h('img', { src: '/assets/favicon.svg', alt: '' }), 'HirePulse'),
      passwordForm(forced, () => start()),
      h('p', null, h('button', { class: 'link', onclick: logout }, 'Sign out')))));
  }

  async function logout() {
    try { await api('POST', '/api/logout'); } catch { /* already signed out */ }
    state.user = null;
    await refreshSession().catch(() => {});
    location.hash = '';
    renderLogin('You have signed out.');
  }

  // ---------------------------------------------------------------- Shell & routing

  const routes = {
    dashboard: { title: 'Dashboard', perm: 'reports.read', render: viewDashboard },
    positions: { title: 'Positions', perm: 'positions.read', render: viewPositions },
    candidates: { title: 'Candidates', perm: 'candidates.read', render: viewCandidates },
    departments: { title: 'Departments', perm: 'departments.read', render: viewDepartments },
    templates: { title: 'Templates', perm: 'templates.read', render: viewTemplates },
    users: { title: 'Users', perm: 'users.read', render: viewUsers },
    approvals: { title: 'Role approvals', perm: 'roles.request', render: viewApprovals },
    audit: { title: 'Audit log', perm: 'audit.read', render: viewAudit },
    account: { title: 'My account', perm: null, render: viewAccount },
  };

  function renderShell(active) {
    const nav = h('nav', { class: 'nav', 'aria-label': 'Main' },
      Object.entries(routes).filter(([, r]) => can(r.perm)).map(([name, r]) =>
        h('a', { href: `#/${name}`, 'aria-current': name === active ? 'page' : null }, r.title)));
    const main = h('main', { class: 'main', id: 'main', tabindex: '-1' });
    put(app, h('div', { class: 'shell' },
      h('aside', { class: 'sidebar' },
        h('a', { class: 'brand', href: '#/dashboard' }, h('img', { src: '/assets/favicon.svg', alt: '' }), 'HirePulse'),
        nav,
        h('div', { class: 'userbox' },
          h('div', { class: 'name' }, state.user.display_name),
          h('div', { class: 'muted small' }, `${state.user.username} · ${labelize(state.user.role)}`),
          h('button', { class: 'link', onclick: logout }, 'Sign out'))),
      main));
    return main;
  }

  async function route() {
    document.querySelectorAll('dialog[open]').forEach((d) => d.close());
    if (!state.user) return renderLogin();
    if (state.user.must_change_password) return renderPasswordChange(true);
    let name = location.hash.replace(/^#\/?/, '').split('?')[0] || 'dashboard';
    if (!routes[name] || !can(routes[name].perm)) {
      name = Object.keys(routes).find((n) => can(routes[n].perm));
    }
    document.title = `${routes[name].title} · HirePulse`;
    const main = renderShell(name);
    main.append(h('p', { class: 'muted' }, 'Loading…'));
    try {
      await routes[name].render(main);
    } catch (err) {
      if (err.handled) return;
      put(main, h('div', { class: 'form-error' }, err.message || 'Failed to load this page.'));
    }
  }

  async function start() {
    if (!state.user) return renderLogin();
    if (state.user.must_change_password) return renderPasswordChange(true);
    state.meta = (await api('GET', '/api/meta')).data;
    resetIdleTimer();
    await route();
  }

  window.addEventListener('hashchange', () => { if (state.user) route().catch(reportError); });

  // ---------------------------------------------------------------- Views

  async function viewDashboard(main) {
    const r = (await api('GET', '/api/reports/pipeline')).data;
    const max = Math.max(1, ...Object.values(r.stages));
    const stat = (label, value) => h('div', { class: 'card stat' }, h('div', { class: 'value' }, value), h('div', { class: 'label' }, label));
    put(main, 
      pageHead('Dashboard'),
      h('div', { class: 'grid stats' },
        stat('Active candidates', r.active_candidates),
        stat('Applications (30 days)', r.applications_last_30_days),
        stat('Open positions', r.positions.open),
        stat('Avg. days to hire', r.avg_days_to_hire ?? '—'),
        stat('Hire rate (closed)', r.hire_rate === null ? '—' : `${Math.round(r.hire_rate * 100)}%`)),
      h('div', { class: 'grid two-col' },
        h('div', { class: 'card' }, h('h2', null, 'Pipeline by stage'),
          h('div', { class: 'funnel' }, Object.entries(r.stages).map(([stage, count]) => {
            const bar = h('span');
            bar.style.width = `${(count / max) * 100}%`;
            return h('div', { class: 'funnel-row' }, h('div', null, labelize(stage)),
              h('div', { class: 'funnel-bar', role: 'img', 'aria-label': `${labelize(stage)}: ${count}` }, bar),
              h('div', { class: 'num' }, count));
          }))),
        h('div', null, h('h2', null, 'Departments'),
          table([
            { label: 'Department', render: (d) => d.name },
            { label: 'Open positions', class: 'num', render: (d) => d.open_positions },
            { label: 'Active candidates', class: 'num', render: (d) => d.active_candidates },
            { label: 'Hires', class: 'num', render: (d) => d.hires },
          ], r.departments, 'No departments yet.'))));
  }

  async function loadAll(path) {
    return (await api('GET', `${path}${path.includes('?') ? '&' : '?'}limit=200`)).data;
  }

  async function viewPositions(main) {
    const params = { q: '', status: '', department_id: '', offset: 0 };
    const departments = await loadAll('/api/departments');
    const managers = can('positions.write') ? (await api('GET', '/api/meta/hiring-managers')).data : [];
    const listHost = h('div');

    const fields = () => [
      { name: 'title', label: 'Title', required: true, max: 160 },
      { name: 'department_id', label: 'Department', type: 'select', required: true, integer: true, options: departments.map((d) => [d.id, d.name]) },
      { name: 'status', label: 'Status', type: 'select', required: true, options: state.meta.position_statuses.map((s) => [s, labelize(s)]), default: 'draft' },
      { name: 'headcount', label: 'Headcount', type: 'number', required: true, min: 1, maxValue: 500, default: 1 },
      { name: 'location', label: 'Location', max: 120 },
      { name: 'hiring_manager_id', label: 'Hiring manager', type: 'select', integer: true, options: managers.map((m) => [m.id, `${m.display_name} (${labelize(m.role)})`]) },
      { name: 'description', label: 'Description', type: 'textarea', max: 10000 },
    ];

    async function edit(position) {
      if (!departments.length) return toast('Create a department first.', 'error');
      const saved = await formDialog({
        title: position ? 'Edit position' : 'New position',
        fields: fields(),
        initial: position || {},
        onSubmit: (v) => (position ? api('PATCH', `/api/positions/${position.id}`, v) : api('POST', '/api/positions', v)),
      });
      if (saved) { toast(position ? 'Position updated' : 'Position created'); load(); }
    }

    async function remove(position) {
      if (!(await confirmDialog(`Delete the position “${position.title}”? This cannot be undone.`, 'Delete', true))) return;
      try { await api('DELETE', `/api/positions/${position.id}`); toast('Position deleted'); load(); } catch (e) { reportError(e); }
    }

    async function load() {
      const qs = new URLSearchParams({ limit: 50, offset: params.offset });
      for (const k of ['q', 'status', 'department_id']) if (params[k]) qs.set(k, params[k]);
      const res = await api('GET', `/api/positions?${qs}`);
      put(listHost, 
        table([
          { label: 'Title', render: (p) => h('strong', null, p.title) },
          { label: 'Department', render: (p) => p.department_name },
          { label: 'Status', render: (p) => badge(p.status) },
          { label: 'Hired / headcount', class: 'num', render: (p) => `${p.hired_count} / ${p.headcount}` },
          { label: 'Candidates', class: 'num', render: (p) => (can('candidates.read')
            ? h('a', { href: `#/candidates?position_id=${p.id}` }, String(p.candidate_count)) : p.candidate_count) },
          { label: 'Hiring manager', render: (p) => p.hiring_manager_name || '—' },
          { label: '', render: (p) => (can('positions.write') ? h('div', { class: 'actions' },
            h('button', { class: 'small', onclick: () => edit(p) }, 'Edit'),
            h('button', { class: 'small danger', onclick: () => remove(p) }, 'Delete')) : null) },
        ], res.data, 'No positions match.'),
        pager(res.meta, (offset) => { params.offset = offset; load().catch(reportError); }));
    }

    const search = h('input', { type: 'search', placeholder: 'Search titles…', 'aria-label': 'Search positions' });
    search.addEventListener('input', debounce(() => { params.q = search.value.trim(); params.offset = 0; load().catch(reportError); }));
    const status = h('select', { 'aria-label': 'Filter by status', onchange: (e) => { params.status = e.target.value; params.offset = 0; load().catch(reportError); } },
      h('option', { value: '' }, 'All statuses'), state.meta.position_statuses.map((s) => h('option', { value: s }, labelize(s))));
    const dept = h('select', { 'aria-label': 'Filter by department', onchange: (e) => { params.department_id = e.target.value; params.offset = 0; load().catch(reportError); } },
      h('option', { value: '' }, 'All departments'), departments.map((d) => h('option', { value: d.id }, d.name)));

    put(main, 
      pageHead('Positions', can('positions.write') ? h('button', { class: 'primary', onclick: () => edit(null) }, 'New position') : null),
      h('div', { class: 'toolbar' }, search, status, dept),
      listHost);
    await load();
  }

  async function viewCandidates(main) {
    const initial = hashParams();
    const params = { q: '', stage: '', position_id: initial.get('position_id') || '', offset: 0, view: 'table' };
    const positions = await loadAll('/api/positions');
    const openPositions = positions.filter((p) => p.status === 'open');
    const listHost = h('div');

    async function add() {
      if (!openPositions.length) return toast('There are no open positions to add candidates to.', 'error');
      const saved = await formDialog({
        title: 'Add candidate',
        fields: candidateFields(openPositions),
        initial: { position_id: params.position_id || '' },
        onSubmit: (v) => api('POST', '/api/candidates', v),
      });
      if (saved) { toast('Candidate added'); load(); }
    }

    async function load() {
      const qs = new URLSearchParams({ limit: params.view === 'board' ? 200 : 50, offset: params.view === 'board' ? 0 : params.offset });
      for (const k of ['q', 'stage', 'position_id']) if (params[k]) qs.set(k, params[k]);
      const res = await api('GET', `/api/candidates?${qs}`);
      const open = (c) => candidateDetail(c.id, () => load().catch(reportError));

      if (params.view === 'board') {
        put(listHost, h('div', { class: 'board' }, state.meta.stages.map((stage) => {
          const items = res.data.filter((c) => c.current_stage === stage);
          return h('section', { class: 'column', 'aria-label': labelize(stage) },
            h('h3', null, labelize(stage), h('span', null, String(items.length))),
            items.map((c) => h('button', { class: 'cand', onclick: () => open(c) },
              h('div', null, h('strong', null, `${c.first_name} ${c.last_name}`)),
              h('div', { class: 'sub' }, c.position_title),
              h('div', { class: 'sub' }, `In stage ${daysSince(c.stage_entered_at)}`))));
        })), res.meta.total > res.data.length ? h('p', { class: 'muted small' }, `Showing ${res.data.length} of ${res.meta.total}. Filter by position to narrow the board.`) : null);
        return;
      }
      put(listHost, 
        table([
          { label: 'Name', render: (c) => h('button', { class: 'link', onclick: () => open(c) }, `${c.first_name} ${c.last_name}`) },
          { label: 'Email', render: (c) => c.email },
          { label: 'Position', render: (c) => c.position_title },
          { label: 'Stage', render: (c) => badge(c.current_stage) },
          { label: 'In stage', render: (c) => daysSince(c.stage_entered_at) },
          { label: 'Applied', render: (c) => fmtDate(c.created_at, false) },
        ], res.data, 'No candidates match.'),
        pager(res.meta, (offset) => { params.offset = offset; load().catch(reportError); }));
    }

    const reload = () => { params.offset = 0; load().catch(reportError); };
    const search = h('input', { type: 'search', placeholder: 'Search name or email…', 'aria-label': 'Search candidates' });
    search.addEventListener('input', debounce(() => { params.q = search.value.trim(); reload(); }));
    const position = h('select', { 'aria-label': 'Filter by position', onchange: (e) => { params.position_id = e.target.value; reload(); } },
      h('option', { value: '' }, 'All positions'),
      positions.map((p) => { const o = h('option', { value: p.id }, `${p.title} — ${p.department_name}`); if (String(p.id) === params.position_id) o.selected = true; return o; }));
    const stage = h('select', { 'aria-label': 'Filter by stage', onchange: (e) => { params.stage = e.target.value; reload(); } },
      h('option', { value: '' }, 'All stages'), state.meta.stages.map((s) => h('option', { value: s }, labelize(s))));
    const viewToggle = h('button', { onclick: () => {
      params.view = params.view === 'table' ? 'board' : 'table';
      viewToggle.textContent = params.view === 'table' ? 'Board view' : 'Table view';
      stage.disabled = params.view === 'board';
      if (params.view === 'board') { params.stage = ''; stage.value = ''; }
      reload();
    } }, 'Board view');

    put(main, 
      pageHead('Candidates', viewToggle, can('candidates.write') ? h('button', { class: 'primary', onclick: add }, 'Add candidate') : null),
      h('div', { class: 'toolbar' }, search, position, stage),
      listHost);
    await load();
  }

  function candidateFields(positions) {
    return [
      { name: 'position_id', label: 'Position', type: 'select', required: true, integer: true, options: positions.map((p) => [p.id, `${p.title} — ${p.department_name}`]) },
      { name: 'first_name', label: 'First name', required: true, max: 100, autocomplete: 'off' },
      { name: 'last_name', label: 'Last name', required: true, max: 100 },
      { name: 'email', label: 'Email', type: 'email', required: true, max: 254 },
      { name: 'phone', label: 'Phone', type: 'tel', max: 32 },
      { name: 'source', label: 'Source', max: 100, help: 'e.g. Referral, LinkedIn, Careers page' },
      { name: 'notes', label: 'Notes', type: 'textarea', max: 10000 },
    ];
  }

  async function candidateDetail(id, onChange) {
    let c;
    let events;
    try {
      [c, events] = await Promise.all([
        api('GET', `/api/candidates/${id}`).then((r) => r.data),
        api('GET', `/api/candidates/${id}/events`).then((r) => r.data),
      ]);
    } catch (e) { return reportError(e); }

    const allowed = (state.meta.transitions[c.current_stage] || []);
    const moveTo = async (stage) => {
      const result = await formDialog({
        title: `Move to ${labelize(stage)}`,
        fields: [{ name: 'note', label: 'Note (optional)', type: 'textarea', max: 1000 }],
        submitLabel: `Move to ${labelize(stage)}`,
        onSubmit: (v) => api('POST', `/api/candidates/${id}/stage`, { stage, note: v.note }),
      });
      if (result) { dialog.close(); toast(`Moved to ${labelize(stage)}`); onChange(); }
    };
    const edit = async () => {
      const positions = (await loadAll('/api/positions?status=open'));
      if (!positions.some((p) => p.id === c.position_id)) positions.unshift({ id: c.position_id, title: c.position_title, department_name: 'current' });
      const saved = await formDialog({ title: 'Edit candidate', fields: candidateFields(positions), initial: c, onSubmit: (v) => api('PATCH', `/api/candidates/${id}`, v) });
      if (saved) { dialog.close(); toast('Candidate updated'); onChange(); }
    };
    const remove = async () => {
      if (!(await confirmDialog(`Permanently delete ${c.first_name} ${c.last_name} and their history? Use this for data-deletion requests.`, 'Delete', true))) return;
      try { await api('DELETE', `/api/candidates/${id}`); dialog.close(); toast('Candidate deleted'); onChange(); } catch (e) { reportError(e); }
    };

    const dialog = openDialog(`${c.first_name} ${c.last_name}`, [
      h('dl', { class: 'details' },
        h('dt', null, 'Stage'), h('dd', null, badge(c.current_stage), ` since ${fmtDate(c.stage_entered_at)}`),
        h('dt', null, 'Position'), h('dd', null, c.position_title),
        h('dt', null, 'Email'), h('dd', null, c.email),
        h('dt', null, 'Phone'), h('dd', null, c.phone || '—'),
        h('dt', null, 'Source'), h('dd', null, c.source || '—'),
        h('dt', null, 'Applied'), h('dd', null, fmtDate(c.created_at))),
      c.notes ? [h('h3', null, 'Notes'), h('pre', { class: 'body' }, c.notes)] : null,
      can('candidates.advance') && allowed.length ? [h('h3', null, 'Move stage'),
        h('div', { class: 'actions' }, allowed.map((s) => h('button', { class: 'small', onclick: () => moveTo(s) }, labelize(s)))), h('br')] : null,
      h('h3', null, 'History'),
      h('ol', { class: 'timeline' }, events.map((e) => h('li', null,
        h('div', null, h('strong', null, e.from_stage ? `${labelize(e.from_stage)} → ${labelize(e.to_stage)}` : `Created in ${labelize(e.to_stage)}`)),
        h('div', { class: 'muted small' }, `${fmtDate(e.entered_at)}${e.actor_name ? ` · ${e.actor_name}` : ''}`),
        e.note ? h('div', null, e.note) : null))),
    ], [
      can('candidates.delete') ? h('button', { class: 'danger', onclick: remove }, 'Delete') : null,
      can('candidates.write') ? h('button', { onclick: edit }, 'Edit') : null,
      h('button', { class: 'primary', onclick: () => dialog.close() }, 'Close'),
    ]);
  }

  async function viewDepartments(main) {
    const listHost = h('div');
    const fields = [
      { name: 'name', label: 'Name', required: true, max: 120 },
      { name: 'description', label: 'Description', type: 'textarea', max: 2000 },
    ];
    async function edit(d) {
      const saved = await formDialog({ title: d ? 'Edit department' : 'New department', fields, initial: d || {},
        onSubmit: (v) => (d ? api('PATCH', `/api/departments/${d.id}`, v) : api('POST', '/api/departments', v)) });
      if (saved) { toast(d ? 'Department updated' : 'Department created'); load(); }
    }
    async function remove(d) {
      if (!(await confirmDialog(`Delete the department “${d.name}”?`, 'Delete', true))) return;
      try { await api('DELETE', `/api/departments/${d.id}`); toast('Department deleted'); load(); } catch (e) { reportError(e); }
    }
    async function load() {
      const rows = await loadAll('/api/departments');
      put(listHost, table([
        { label: 'Name', render: (d) => h('strong', null, d.name) },
        { label: 'Description', render: (d) => d.description || '—' },
        { label: 'Open positions', class: 'num', render: (d) => d.open_positions },
        { label: '', render: (d) => (can('departments.write') ? h('div', { class: 'actions' },
          h('button', { class: 'small', onclick: () => edit(d) }, 'Edit'),
          h('button', { class: 'small danger', onclick: () => remove(d) }, 'Delete')) : null) },
      ], rows, 'No departments yet.'));
    }
    put(main, pageHead('Departments', can('departments.write') ? h('button', { class: 'primary', onclick: () => edit(null) }, 'New department') : null), listHost);
    await load();
  }

  async function viewTemplates(main) {
    const listHost = h('div');
    const fields = () => [
      { name: 'name', label: 'Name', required: true, max: 120 },
      { name: 'category', label: 'Category', type: 'select', required: true, options: state.meta.template_categories.map((c) => [c, labelize(c)]), default: 'other' },
      { name: 'subject', label: 'Subject', max: 255 },
      { name: 'body', label: 'Body', type: 'textarea', required: true, max: 20000, help: 'Placeholders such as {{first_name}} and {{position}} are kept as written.' },
    ];
    async function edit(t) {
      const saved = await formDialog({ title: t ? 'Edit template' : 'New template', fields: fields(), initial: t || {},
        onSubmit: (v) => (t ? api('PATCH', `/api/templates/${t.id}`, v) : api('POST', '/api/templates', v)) });
      if (saved) { toast(t ? 'Template updated' : 'Template created'); load(); }
    }
    async function remove(t) {
      if (!(await confirmDialog(`Delete the template “${t.name}”?`, 'Delete', true))) return;
      try { await api('DELETE', `/api/templates/${t.id}`); toast('Template deleted'); load(); } catch (e) { reportError(e); }
    }
    function preview(t) {
      const dlg = openDialog(t.name, [h('p', null, badge(t.category, 'other'), ' ', h('strong', null, t.subject || '(no subject)')), h('pre', { class: 'body' }, t.body)],
        [h('button', { class: 'primary', onclick: () => dlg.close() }, 'Close')]);
    }
    async function load() {
      const rows = await loadAll('/api/templates');
      put(listHost, table([
        { label: 'Name', render: (t) => h('button', { class: 'link', onclick: () => preview(t) }, t.name) },
        { label: 'Category', render: (t) => badge(t.category, 'other') },
        { label: 'Subject', render: (t) => t.subject || '—' },
        { label: 'Updated', render: (t) => fmtDate(t.updated_at) },
        { label: '', render: (t) => (can('templates.write') ? h('div', { class: 'actions' },
          h('button', { class: 'small', onclick: () => edit(t) }, 'Edit'),
          h('button', { class: 'small danger', onclick: () => remove(t) }, 'Delete')) : null) },
      ], rows, 'No templates yet.'));
    }
    put(main, pageHead('Templates', can('templates.write') ? h('button', { class: 'primary', onclick: () => edit(null) }, 'New template') : null), listHost);
    await load();
  }

  async function viewUsers(main) {
    const listHost = h('div');
    const params = { q: '', offset: 0 };
    const roleOptions = state.meta.roles.map((r) => [r, labelize(r)]);

    async function create() {
      const saved = await formDialog({
        title: 'New user',
        fields: [
          { name: 'username', label: 'Username', required: true, max: 64, help: 'Lower-case letters, digits, dot, underscore or hyphen.' },
          { name: 'display_name', label: 'Display name', required: true, max: 120 },
          { name: 'email', label: 'Email', type: 'email', required: true, max: 254 },
          { name: 'role', label: 'Role', type: 'select', required: true, options: roleOptions, default: 'viewer',
            help: 'Accounts start as Viewer. Any other role is submitted for approval by a second administrator.' },
          { name: 'temporary_password', label: 'Temporary password', type: 'password', required: true, max: 128,
            help: '14+ characters with upper-case, lower-case and a number. The user must change it at first sign-in.' },
        ],
        onSubmit: (v) => api('POST', '/api/users', v),
      });
      if (saved) { toast(saved.data.pending_role ? 'User created; role change awaiting approval' : 'User created'); load(); }
    }
    async function edit(u) {
      const saved = await formDialog({ title: `Edit ${u.username}`, initial: u,
        fields: [{ name: 'display_name', label: 'Display name', required: true, max: 120 }, { name: 'email', label: 'Email', type: 'email', required: true, max: 254 }],
        onSubmit: (v) => api('PATCH', `/api/users/${u.id}`, v) });
      if (saved) { toast('User updated'); load(); }
    }
    async function toggleActive(u) {
      const verb = u.is_active ? 'Deactivate' : 'Reactivate';
      if (!(await confirmDialog(`${verb} ${u.display_name}?${u.is_active ? ' They will be signed out immediately.' : ''}`, verb, u.is_active))) return;
      try { await api('PATCH', `/api/users/${u.id}`, { is_active: !u.is_active }); toast(`User ${verb.toLowerCase()}d`); load(); } catch (e) { reportError(e); }
    }
    async function resetPassword(u) {
      const done = await formDialog({ title: `Reset password for ${u.username}`, submitLabel: 'Reset password',
        fields: [{ name: 'temporary_password', label: 'Temporary password', type: 'password', required: true, max: 128, help: 'The user will be signed out and must change it at next sign-in.' }],
        onSubmit: (v) => api('POST', `/api/users/${u.id}/password`, v).then(() => true) });
      if (done) toast('Password reset');
    }
    async function requestRole(u) {
      const saved = await formDialog({ title: `Request role change for ${u.username}`, submitLabel: 'Submit for approval',
        fields: [
          { name: 'role', label: 'New role', type: 'select', required: true, options: roleOptions.filter(([r]) => r !== u.role) },
          { name: 'reason', label: 'Reason', max: 500 },
        ],
        onSubmit: (v) => api('POST', '/api/role-requests', { user_id: u.id, role: v.role, reason: v.reason }) });
      if (saved) { toast('Role change submitted for approval'); load(); }
    }
    async function load() {
      const qs = new URLSearchParams({ limit: 50, offset: params.offset });
      if (params.q) qs.set('q', params.q);
      const res = await api('GET', `/api/users?${qs}`);
      put(listHost, table([
        { label: 'User', render: (u) => [h('strong', null, u.display_name), h('div', { class: 'muted small' }, u.username)] },
        { label: 'Email', render: (u) => u.email },
        { label: 'Role', render: (u) => [badge(u.role), u.pending_role ? h('div', { class: 'small muted' }, `→ ${labelize(u.pending_role)} pending`) : null] },
        { label: 'Status', render: (u) => badge(u.is_active ? 'active' : 'inactive') },
        { label: 'Last sign-in', render: (u) => fmtDate(u.last_login_at) },
        { label: '', render: (u) => (can('users.write') ? h('div', { class: 'actions' },
          h('button', { class: 'small', onclick: () => edit(u) }, 'Edit'),
          u.id !== state.user.id ? [
            h('button', { class: 'small', disabled: Boolean(u.pending_role) || !u.is_active, onclick: () => requestRole(u) }, 'Change role'),
            h('button', { class: 'small', onclick: () => resetPassword(u) }, 'Reset password'),
            h('button', { class: 'small danger', onclick: () => toggleActive(u) }, u.is_active ? 'Deactivate' : 'Reactivate'),
          ] : null) : null) },
      ], res.data, 'No users match.'), pager(res.meta, (offset) => { params.offset = offset; load().catch(reportError); }));
    }
    const search = h('input', { type: 'search', placeholder: 'Search users…', 'aria-label': 'Search users' });
    search.addEventListener('input', debounce(() => { params.q = search.value.trim(); params.offset = 0; load().catch(reportError); }));
    put(main, pageHead('Users', can('users.write') ? h('button', { class: 'primary', onclick: create }, 'New user') : null),
      h('div', { class: 'toolbar' }, search), listHost);
    await load();
  }

  async function viewApprovals(main) {
    const pendingHost = h('div');
    const historyHost = h('div');
    async function decide(r, action) {
      const verb = action === 'approve' ? 'Approve' : (r.requested_by === state.user.id ? 'Cancel' : 'Reject');
      if (!(await confirmDialog(`${verb} changing ${r.display_name} from ${labelize(r.previous_role)} to ${labelize(r.requested_role)}?`, verb, action !== 'approve'))) return;
      try { await api('POST', `/api/role-requests/${r.id}/${action}`); toast(`Request ${verb.toLowerCase()}${verb.endsWith('e') ? 'd' : 'ed'}`); load(); } catch (e) { reportError(e); }
    }
    async function load() {
      const [pending, all] = await Promise.all([
        api('GET', '/api/role-requests?status=pending').then((r) => r.data),
        api('GET', '/api/role-requests?limit=50').then((r) => r.data.filter((x) => x.status !== 'pending')),
      ]);
      put(pendingHost, table([
        { label: 'User', render: (r) => [h('strong', null, r.display_name), h('div', { class: 'muted small' }, r.username)] },
        { label: 'Change', render: (r) => `${labelize(r.previous_role)} → ${labelize(r.requested_role)}` },
        { label: 'Reason', render: (r) => r.reason || '—' },
        { label: 'Requested', render: (r) => [r.requested_by_name || '—', h('div', { class: 'muted small' }, fmtDate(r.created_at))] },
        { label: '', render: (r) => {
          const own = r.requested_by === state.user.id || r.user_id === state.user.id;
          return h('div', { class: 'actions' },
            can('roles.approve') ? h('button', { class: 'small primary', disabled: own, title: own ? 'A different administrator must approve this request' : null, onclick: () => decide(r, 'approve') }, 'Approve') : null,
            can('roles.approve') ? h('button', { class: 'small danger', onclick: () => decide(r, 'reject') }, r.requested_by === state.user.id ? 'Cancel' : 'Reject') : null);
        } },
      ], pending, 'No pending requests.'));
      put(historyHost, table([
        { label: 'User', render: (r) => r.display_name },
        { label: 'Change', render: (r) => `${labelize(r.previous_role)} → ${labelize(r.requested_role)}` },
        { label: 'Status', render: (r) => badge(r.status) },
        { label: 'Requested by', render: (r) => r.requested_by_name || '—' },
        { label: 'Decided by', render: (r) => r.decided_by_name || '—' },
        { label: 'Decided', render: (r) => fmtDate(r.decided_at) },
      ], all, 'No decisions yet.'));
    }
    put(main, pageHead('Role approvals'),
      h('p', { class: 'muted' }, 'Role changes take effect only after approval by an administrator other than the requester and the affected user.'),
      h('h2', null, 'Pending'), pendingHost, h('br'), h('h2', null, 'Recent decisions'), historyHost);
    await load();
  }

  async function viewAudit(main) {
    const params = { entity_type: '', action: '', offset: 0 };
    const listHost = h('div');
    async function load() {
      const qs = new URLSearchParams({ limit: 100, offset: params.offset });
      if (params.entity_type) qs.set('entity_type', params.entity_type);
      if (params.action) qs.set('action', params.action);
      const res = await api('GET', `/api/audit?${qs}`);
      put(listHost, table([
        { label: 'When', render: (a) => fmtDate(a.created_at) },
        { label: 'Actor', render: (a) => a.actor_username || (a.actor_id ? `#${a.actor_id}` : 'system') },
        { label: 'Action', render: (a) => h('code', null, a.action) },
        { label: 'Entity', render: (a) => `${a.entity_type}${a.entity_id ? ` #${a.entity_id}` : ''}` },
        { label: 'Details', render: (a) => (a.metadata ? h('code', { class: 'meta' }, JSON.stringify(a.metadata)) : '—') },
        { label: 'IP', render: (a) => a.ip || '—' },
      ], res.data, 'No audit entries match.'), pager(res.meta, (offset) => { params.offset = offset; load().catch(reportError); }));
    }
    const entity = h('select', { 'aria-label': 'Filter by entity', onchange: (e) => { params.entity_type = e.target.value; params.offset = 0; load().catch(reportError); } },
      h('option', { value: '' }, 'All entities'),
      ['user', 'role_request', 'department', 'position', 'candidate', 'template'].map((t) => h('option', { value: t }, labelize(t))));
    const action = h('input', { type: 'search', placeholder: 'Exact action, e.g. auth.login_failed', 'aria-label': 'Filter by action' });
    action.addEventListener('input', debounce(() => { params.action = action.value.trim(); params.offset = 0; load().catch(reportError); }));
    put(main, pageHead('Audit log'), h('div', { class: 'toolbar' }, entity, action), listHost);
    await load();
  }

  async function viewAccount(main) {
    const u = state.user;
    put(main, pageHead('My account'),
      h('div', { class: 'grid two-col' },
        h('div', { class: 'card' }, h('h2', null, 'Profile'),
          h('dl', { class: 'details' },
            h('dt', null, 'Name'), h('dd', null, u.display_name),
            h('dt', null, 'Username'), h('dd', null, u.username),
            h('dt', null, 'Email'), h('dd', null, u.email),
            h('dt', null, 'Role'), h('dd', null, badge(u.role))),
          h('p', { class: 'muted small' }, `Sessions expire after ${Math.round(state.session.idle_timeout_seconds / 60)} minutes of inactivity and ${Math.round(state.session.absolute_timeout_seconds / 3600)} hours in total.`)),
        h('div', { class: 'card' }, h('h2', null, 'Change password'), passwordForm(false, () => {}))));
  }

  function debounce(fn, ms = 300) {
    let t;
    return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), ms); };
  }

  // ---------------------------------------------------------------- Boot

  refreshSession()
    .then(() => start())
    .catch((err) => {
      if (err && err.handled) return;
      put(app, h('div', { class: 'auth' }, h('div', { class: 'card' },
        h('h1', null, 'HirePulse is unavailable'),
        h('p', { class: 'muted' }, 'The service could not be reached. Please try again shortly.'),
        h('button', { class: 'primary', onclick: () => location.reload() }, 'Retry'))));
    });
})();
