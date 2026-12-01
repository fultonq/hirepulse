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
    dashboard: { title: 'Analytics', perm: 'reports.read', render: viewDashboard },
    'time-to-fill': { title: 'Time to fill', perm: 'reports.read', render: viewTimeToFill },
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

  // ---------------------------------------------------------------- Charts
  // Inline SVG built with createElementNS (CSP-safe, no innerHTML). Colours come from CSS
  // classes (.s1-.s4 -> --series-N), validated for CVD separation in light and dark mode.

  const SVGNS = 'http://www.w3.org/2000/svg';

  function s(tag, attrs, ...children) {
    const el = document.createElementNS(SVGNS, tag);
    for (const [key, value] of Object.entries(attrs || {})) {
      if (value !== null && value !== undefined && value !== false) el.setAttribute(key, String(value));
    }
    for (const child of children.flat(Infinity)) {
      if (child !== null && child !== undefined && child !== false) {
        el.append(child instanceof Node ? child : document.createTextNode(String(child)));
      }
    }
    return el;
  }

  const fmt = {
    int: (v) => (v === null || v === undefined ? '—' : Math.round(v).toLocaleString()),
    days: (v) => (v === null || v === undefined ? '—' : `${Number(v).toFixed(1)} days`),
    pct: (v) => (v === null || v === undefined ? '—' : `${(v * 100).toFixed(1)}%`),
    one: (v) => (v === null || v === undefined ? '—' : Number(v).toFixed(1)),
  };
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  function niceTicks(max, integer) {
    if (!(max > 0)) return [0, 1];
    const raw = max / 4;
    const mag = 10 ** Math.floor(Math.log10(raw));
    let step = [1, 2, 2.5, 5, 10].map((m) => m * mag).find((st) => st >= raw);
    if (integer) step = Math.max(1, Math.ceil(step));
    const ticks = [];
    for (let v = 0; v < max + step; v += step) ticks.push(Math.round(v * 1000) / 1000);
    return ticks;
  }

  const tickLabel = (v) => (v >= 10000 ? `${Math.round(v / 1000)}K` : v.toLocaleString());

  /** Re-render at the container's real pixel width (crisp text), and again on resize. */
  function responsive(draw, height) {
    const host = h('div', { class: 'chart' });
    host.style.height = `${height}px`;
    let lastWidth = 0;
    new ResizeObserver((entries) => {
      const width = Math.floor(entries[0].contentRect.width);
      if (width > 0 && Math.abs(width - lastWidth) > 4) {
        lastWidth = width;
        draw(host, width);
      }
    }).observe(host);
    return host;
  }

  function legend(series, shape) {
    if (series.length < 2) return null;
    return h('ul', { class: 'legend', 'aria-label': 'Legend' },
      series.map((se) => h('li', null, h('span', { class: `key-${shape} s${se.slot}`, 'aria-hidden': 'true' }), se.name)));
  }

  /** Shared tooltip: values lead (strong), series names follow; line keys, never boxes. */
  function showTip(tip, host, px, py, title, rows) {
    put(tip, h('div', { class: 'tip-title' }, title),
      rows.map((r) => h('div', { class: 'tip-row' },
        r.slot ? h('span', { class: `key-line s${r.slot}`, 'aria-hidden': 'true' }) : null,
        h('strong', null, r.value), r.name ? h('span', { class: 'muted' }, r.name) : null)));
    tip.hidden = false;
    const half = tip.offsetWidth / 2;
    tip.style.left = `${Math.max(half, Math.min(host.clientWidth - half, px))}px`;
    tip.style.top = `${Math.max(tip.offsetHeight + 6, py)}px`;
  }

  /**
   * Multi-series line chart. opts: {series:[{name, slot, values}], xLabels, xTitles, format,
   * integer, height, endLabels, ariaLabel}
   */
  function lineChart(opts) {
    const height = opts.height || 240;
    const draw = (host, width) => {
      const n = opts.xLabels.length;
      const m = { t: 14, r: opts.endLabels ? 56 : 18, b: 26, l: 46 };
      const iw = width - m.l - m.r;
      const ih = height - m.t - m.b;
      const values = opts.series.flatMap((se) => se.values).filter((v) => v !== null && v !== undefined);
      const ticks = niceTicks(Math.max(...values, 0), opts.integer);
      const top = ticks[ticks.length - 1] || 1;
      const x = (i) => m.l + (n <= 1 ? iw / 2 : (i * iw) / (n - 1));
      const y = (v) => m.t + ih - (v / top) * ih;

      const svg = s('svg', { width, height, viewBox: `0 0 ${width} ${height}`, class: 'chart-svg', role: 'img', 'aria-label': opts.ariaLabel, tabindex: 0 });
      ticks.forEach((t) => svg.append(
        s('line', { x1: m.l, x2: width - m.r, y1: y(t), y2: y(t), class: t === 0 ? 'axis' : 'grid' }),
        s('text', { x: m.l - 8, y: y(t), class: 'tick', 'text-anchor': 'end', 'dominant-baseline': 'middle' }, tickLabel(t)),
      ));
      const every = Math.max(1, Math.ceil(n / Math.floor(iw / 44)));
      opts.xLabels.forEach((label, i) => {
        if (i % every === 0 || i === n - 1) svg.append(s('text', { x: x(i), y: height - 6, class: 'tick', 'text-anchor': 'middle' }, label));
      });

      const ends = [];
      opts.series.forEach((se) => {
        let d = '';
        let pen = false;
        let last = null;
        se.values.forEach((v, i) => {
          if (v === null || v === undefined) { pen = false; return; }
          d += `${pen ? 'L' : 'M'}${x(i).toFixed(1)},${y(v).toFixed(1)}`;
          pen = true;
          last = i;
        });
        svg.append(s('path', { d, class: `line s${se.slot}` }));
        if (last !== null) {
          svg.append(s('circle', { cx: x(last), cy: y(se.values[last]), r: 4, class: `dot s${se.slot}` }));
          ends.push({ se, x: x(last), y: y(se.values[last]) });
        }
      });

      // Direct end labels only where they don't collide; otherwise the legend carries identity.
      if (opts.endLabels && ends.length) {
        const ys = ends.map((e) => e.y).sort((a, b) => a - b);
        const clear = ys.every((v, i) => i === 0 || v - ys[i - 1] >= 13);
        if (clear) ends.forEach((e) => svg.append(s('text', { x: e.x + 8, y: e.y, class: 'end-label', 'dominant-baseline': 'middle' }, e.se.name)));
      }

      const cross = s('line', { y1: m.t, y2: m.t + ih, class: 'crosshair', visibility: 'hidden' });
      const marks = opts.series.map((se) => s('circle', { r: 4, class: `dot s${se.slot}`, visibility: 'hidden' }));
      const overlay = s('rect', { x: m.l, y: m.t, width: iw, height: ih, class: 'hit' });
      svg.append(cross, ...marks, overlay);
      const tip = h('div', { class: 'chart-tip', hidden: true });
      let active = null;

      const show = (i) => {
        active = i;
        cross.setAttribute('x1', x(i));
        cross.setAttribute('x2', x(i));
        cross.setAttribute('visibility', 'visible');
        const rows = [];
        opts.series.forEach((se, k) => {
          const v = se.values[i];
          if (v === null || v === undefined) { marks[k].setAttribute('visibility', 'hidden'); return; }
          marks[k].setAttribute('cx', x(i));
          marks[k].setAttribute('cy', y(v));
          marks[k].setAttribute('visibility', 'visible');
          rows.push({ slot: opts.series.length > 1 ? se.slot : null, value: opts.format(v), name: opts.series.length > 1 ? se.name : null, raw: v });
        });
        rows.sort((a, b) => b.raw - a.raw);
        const topY = rows.length ? y(Math.max(...rows.map((r) => r.raw))) : m.t + ih / 2;
        showTip(tip, host, x(i), topY - 8, (opts.xTitles || opts.xLabels)[i], rows.length ? rows : [{ value: 'No data' }]);
      };
      const hide = () => {
        active = null;
        tip.hidden = true;
        cross.setAttribute('visibility', 'hidden');
        marks.forEach((mk) => mk.setAttribute('visibility', 'hidden'));
      };
      overlay.addEventListener('pointermove', (e) => {
        const px = e.clientX - svg.getBoundingClientRect().left;
        show(Math.max(0, Math.min(n - 1, Math.round(((px - m.l) / iw) * (n - 1)))));
      });
      overlay.addEventListener('pointerleave', hide);
      svg.addEventListener('focus', () => show(active ?? n - 1));
      svg.addEventListener('blur', hide);
      svg.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
          e.preventDefault();
          show(Math.max(0, Math.min(n - 1, (active ?? n - 1) + (e.key === 'ArrowLeft' ? -1 : 1))));
        } else if (e.key === 'Escape') hide();
      });
      put(host, svg, tip);
    };
    return h('div', null, legend(opts.series, 'line'), responsive(draw, height));
  }

  /** Single-series column chart. opts: {values, xLabels, xTitles, format, integer, height, slot, ariaLabel, labelMax} */
  function columnChart(opts) {
    const height = opts.height || 220;
    const draw = (host, width) => {
      const n = opts.values.length;
      const m = { t: 18, r: 12, b: 26, l: 46 };
      const iw = width - m.l - m.r;
      const ih = height - m.t - m.b;
      const ticks = niceTicks(Math.max(...opts.values, 0), opts.integer);
      const top = ticks[ticks.length - 1] || 1;
      const band = iw / n;
      const bw = Math.max(2, Math.min(24, band - 2));
      const y = (v) => m.t + ih - (v / top) * ih;

      const svg = s('svg', { width, height, viewBox: `0 0 ${width} ${height}`, class: 'chart-svg', role: 'img', 'aria-label': opts.ariaLabel, tabindex: 0 });
      ticks.forEach((t) => svg.append(
        s('line', { x1: m.l, x2: width - m.r, y1: y(t), y2: y(t), class: t === 0 ? 'axis' : 'grid' }),
        s('text', { x: m.l - 8, y: y(t), class: 'tick', 'text-anchor': 'end', 'dominant-baseline': 'middle' }, tickLabel(t)),
      ));
      const tip = h('div', { class: 'chart-tip', hidden: true });
      const bars = [];
      const every = Math.max(1, Math.ceil(n / Math.floor(iw / 48)));
      let active = null;
      const show = (i) => {
        active = i;
        bars.forEach((b, k) => b.classList.toggle('active', k === i));
        showTip(tip, host, m.l + band * i + band / 2, y(opts.values[i]) - 8, (opts.xTitles || opts.xLabels)[i], [{ value: opts.format(opts.values[i]) }]);
      };
      const hide = () => { active = null; tip.hidden = true; bars.forEach((b) => b.classList.remove('active')); };

      opts.values.forEach((v, i) => {
        const cx = m.l + band * i + band / 2;
        const bh = Math.max(0, m.t + ih - y(v));
        const r = Math.min(4, bh, bw / 2);
        const x0 = cx - bw / 2;
        const y0 = m.t + ih - bh;
        // 4px rounded data end, square at the baseline.
        const d = bh <= 0 ? '' : `M${x0},${m.t + ih}V${y0 + r}Q${x0},${y0} ${x0 + r},${y0}H${x0 + bw - r}Q${x0 + bw},${y0} ${x0 + bw},${y0 + r}V${m.t + ih}Z`;
        const partial = opts.partialLast && i === n - 1;
        const bar = s('path', { d, class: `bar s${opts.slot || 1}${partial ? ' partial' : ''}` });
        bars.push(bar);
        const hit = s('rect', { x: m.l + band * i, y: m.t, width: band, height: ih, class: 'hit' });
        hit.addEventListener('pointerenter', () => show(i));
        hit.addEventListener('pointerleave', hide);
        svg.append(bar, hit);
        if (i % every === 0 || i === n - 1) svg.append(s('text', { x: cx, y: height - 6, class: 'tick', 'text-anchor': 'middle' }, opts.xLabels[i]));
      });
      // Label only the latest and the peak value, never every bar.
      const peak = opts.values.indexOf(Math.max(...opts.values));
      [...new Set([peak, n - 1])].forEach((i) => {
        if (opts.values[i] > 0) svg.append(s('text', { x: m.l + band * i + band / 2, y: y(opts.values[i]) - 5, class: 'value-label', 'text-anchor': 'middle' }, opts.format(opts.values[i])));
      });
      svg.addEventListener('focus', () => show(active ?? n - 1));
      svg.addEventListener('blur', hide);
      svg.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
          e.preventDefault();
          show(Math.max(0, Math.min(n - 1, (active ?? n - 1) + (e.key === 'ArrowLeft' ? -1 : 1))));
        } else if (e.key === 'Escape') hide();
      });
      put(host, svg, tip);
    };
    return responsive(draw, height);
  }

  /** Ranked horizontal bars (one hue) with the figure printed beside each bar. */
  function barList(rows, { format = fmt.int, note, wide = false } = {}) {
    const max = Math.max(1, ...rows.map((r) => r.value || 0));
    if (!rows.length) return h('p', { class: 'muted' }, 'No data for this period.');
    return h('ul', { class: `bar-list${wide ? ' wide' : ''}` }, rows.map((r) => {
      const fill = h('span', { class: 'bar-fill s1' });
      fill.style.width = `${((r.value || 0) / max) * 100}%`;
      return h('li', null,
        h('span', { class: 'bar-name' }, r.label),
        h('span', { class: 'bar-track', role: 'img', 'aria-label': `${r.label}: ${format(r.value)}` }, fill),
        h('span', { class: 'bar-value' }, format(r.value), note ? h('span', { class: 'muted small' }, ` ${note(r)}`) : null));
    }));
  }

  function meter(value, total) {
    const fill = h('span', { class: 'meter-fill' });
    fill.style.width = `${total ? Math.min(100, (value / total) * 100) : 0}%`;
    return h('span', { class: 'meter', role: 'img', 'aria-label': `${value} of ${total}` }, fill);
  }

  function dataTable(caption, columns, rows) {
    return h('details', { class: 'data-table' }, h('summary', null, 'Show data table'),
      h('div', { class: 'table-wrap' }, h('table', null, h('caption', { class: 'sr-only' }, caption),
        h('thead', null, h('tr', null, columns.map((c) => h('th', { scope: 'col', class: c.num ? 'num' : null }, c.label)))),
        h('tbody', null, rows.map((r) => h('tr', null, columns.map((c) => h('td', { class: c.num ? 'num' : null }, c.render(r)))))))));
  }

  /** KPI tile: value plus change against the comparison period (arrow + text, never colour alone). */
  function kpiTile({ label, kpi, format, kind = 'count', upIsGood = true, hero = false, previousLabel, note }) {
    let delta = null;
    if (kpi.previous !== null && kpi.previous !== undefined && kpi.value !== null && kpi.value !== undefined) {
      const diff = kpi.value - kpi.previous;
      let amount;
      if (kind === 'rate') amount = `${Math.abs(diff * 100).toFixed(1)} pts`;
      else if (kind === 'days') amount = `${Math.abs(diff).toFixed(1)} days`;
      else amount = kpi.previous === 0 ? 'new' : `${Math.abs((diff / kpi.previous) * 100).toFixed(1)}%`;
      const dir = diff > 0 ? 'up' : diff < 0 ? 'down' : 'flat';
      const tone = dir === 'flat' ? 'flat' : (diff > 0) === upIsGood ? 'good' : 'bad';
      const arrow = dir === 'up' ? '▲' : dir === 'down' ? '▼' : '■';
      delta = h('div', { class: `delta ${tone}` },
        h('span', { 'aria-hidden': 'true' }, `${arrow} `),
        h('span', { class: 'sr-only' }, `${dir === 'up' ? 'Up' : dir === 'down' ? 'Down' : 'No change'} `),
        dir === 'flat' ? 'No change' : amount,
        h('span', { class: 'muted' }, ` vs ${previousLabel}: ${format(kpi.previous)}`));
    }
    return h('div', { class: `card stat${hero ? ' hero' : ''}` },
      h('div', { class: 'label' }, label),
      h('div', { class: 'value' }, format(kpi.value)),
      delta || (note ? h('div', { class: 'delta flat' }, h('span', { class: 'muted' }, note)) : null));
  }

  function section(title, subtitle, ...content) {
    return h('section', { class: 'dash-section' },
      h('div', { class: 'section-head' }, h('h2', null, title), subtitle ? h('p', { class: 'muted small' }, subtitle) : null),
      content);
  }

  function chartCard(title, subtitle, ...content) {
    return h('div', { class: 'card chart-card' }, h('h3', null, title), subtitle ? h('p', { class: 'muted small' }, subtitle) : null, content);
  }

  // ---------------------------------------------------------------- Dashboard

  async function viewDashboard(main) {
    const departments = await loadAll('/api/departments');
    const filters = { period: 'ytd', department_id: '' };
    const body = h('div', { class: 'dash-body' });

    const period = h('select', { 'aria-label': 'Period', onchange: (e) => { filters.period = e.target.value; load().catch(reportError); } });
    const dept = h('select', { 'aria-label': 'Department', onchange: (e) => { filters.department_id = e.target.value; load().catch(reportError); } },
      h('option', { value: '' }, 'All departments'), departments.map((d) => h('option', { value: d.id }, d.name)));

    function setPeriodOptions(years) {
      const current = new Date().getUTCFullYear();
      const options = [['ytd', `${current} year to date`], ['last12', 'Last 12 months'],
        ...years.filter((y) => y < current).sort((a, b) => b - a).map((y) => [`year:${y}`, String(y)]), ['all', 'All time']];
      put(period, options.map(([v, label]) => { const o = h('option', { value: v }, label); if (v === filters.period) o.selected = true; return o; }));
    }
    setPeriodOptions([]);

    async function load() {
      body.classList.add('loading'); // keep the previous render while refetching
      const qs = new URLSearchParams({ period: filters.period });
      if (filters.department_id) qs.set('department_id', filters.department_id);
      const d = (await api('GET', `/api/reports/analytics?${qs}`)).data;
      setPeriodOptions(d.yearly.map((y) => y.year));
      renderDashboard(body, d);
      body.classList.remove('loading');
    }

    put(main,
      pageHead('Hiring analytics'),
      h('div', { class: 'toolbar filters' }, period, dept),
      body);
    await load();
  }

  function renderDashboard(body, d) {
    const k = d.kpis;
    const prev = d.period.previous_label;
    const scope = d.department_id ? 'this department' : 'all departments';

    // KPI row (period-scoped), then a current-state snapshot.
    const kpis = h('div', { class: 'grid stats kpis' },
      kpiTile({ label: 'Hires', kpi: k.hires, format: fmt.int, hero: true, previousLabel: prev }),
      kpiTile({ label: 'Applications', kpi: k.applications, format: fmt.int, previousLabel: prev }),
      kpiTile({ label: 'Average time to hire', kpi: k.avg_days_to_hire, format: fmt.days, kind: 'days', upIsGood: false, previousLabel: prev }),
      kpiTile({ label: 'Offer acceptance', kpi: k.offer_acceptance_rate, format: fmt.pct, kind: 'rate', previousLabel: prev }),
      kpiTile({ label: 'Average time to fill', kpi: k.avg_days_to_fill, format: fmt.days, kind: 'days', upIsGood: false, previousLabel: prev }),
      kpiTile({ label: 'Hires per 100 applications', kpi: k.hires_per_100_applications, format: fmt.one, previousLabel: prev }),
      kpiTile({ label: 'Positions filled', kpi: k.positions_filled, format: fmt.int, previousLabel: prev }),
      kpiTile({ label: 'Open positions now', kpi: k.open_positions, format: fmt.int, note: `${fmt.int(k.active_candidates.value)} candidates in process` }));

    // Year over year: one line per year, coloured by recency (current year = slot 1). Last 4 years.
    const nowYear = new Date().getUTCFullYear();
    const years = d.yearly.map((y) => y.year).filter((y) => nowYear - y < 4).sort((a, b) => b - a);
    const byMonth = Object.fromEntries(d.monthly.map((m) => [m.month, m]));
    const nowMonth = new Date().getUTCMonth(); // the current, incomplete month (0-11)
    const yearSeries = (pick, cumulative) => years.map((y) => {
      let run = 0;
      const values = MONTHS.map((_, i) => {
        if (y === nowYear && i >= nowMonth) return null;
        const m = byMonth[`${y}-${String(i + 1).padStart(2, '0')}`];
        const v = m ? m[pick] : 0;
        run += v;
        return cumulative ? run : v;
      });
      return { name: y === nowYear ? `${y} (to ${MONTHS[Math.max(0, nowMonth - 1)]})` : String(y), slot: nowYear - y + 1, values, year: y };
    }).filter((se) => se.values.some((v) => v !== null));
    const cumHires = yearSeries('hires', true);
    const monthlyApps = yearSeries('applications', false);
    const yoyTable = (series, caption) => dataTable(caption,
      [{ label: 'Month', render: (r) => r.month }, ...series.map((se, i) => ({ label: String(se.year), num: true, render: (r) => fmt.int(r.values[i]) }))],
      MONTHS.map((mo, i) => ({ month: mo, values: series.map((se) => se.values[i]) })));

    const yearly = [...d.yearly].sort((a, b) => b.year - a.year);
    const yearlyByYear = Object.fromEntries(d.yearly.map((y) => [y.year, y]));
    const change = (y, key) => {
      const p = yearlyByYear[y.year - 1];
      // A year in progress is not comparable with a full year; the KPI tiles compare like for like.
      if (!y.complete || !p || !p[key] || y[key] === null) return null;
      const pct = ((y[key] - p[key]) / p[key]) * 100;
      return h('span', { class: 'muted small' }, ` ${pct >= 0 ? '+' : '−'}${Math.abs(pct).toFixed(0)}%`);
    };
    const yearlyTable = h('div', { class: 'table-wrap' }, h('table', null,
      h('caption', { class: 'sr-only' }, 'Year-over-year hiring comparison'),
      h('thead', null, h('tr', null, ['Year', 'Applications', 'Hires', 'Hires per 100 apps', 'Avg. time to hire', 'Offer acceptance', 'Positions opened', 'Positions filled', 'Avg. time to fill']
        .map((t, i) => h('th', { scope: 'col', class: i ? 'num' : null }, t)))),
      h('tbody', null, yearly.map((y) => h('tr', null,
        h('td', null, h('strong', null, String(y.year)), y.complete ? null : h('span', { class: 'muted small' }, ' to date')),
        h('td', { class: 'num' }, fmt.int(y.applications), change(y, 'applications')),
        h('td', { class: 'num' }, fmt.int(y.hires), change(y, 'hires')),
        h('td', { class: 'num' }, fmt.one(y.hires_per_100_applications)),
        h('td', { class: 'num' }, fmt.days(y.avg_days_to_hire)),
        h('td', { class: 'num' }, fmt.pct(y.offer_acceptance_rate)),
        h('td', { class: 'num' }, fmt.int(y.positions_opened)),
        h('td', { class: 'num' }, fmt.int(y.positions_filled)),
        h('td', { class: 'num' }, fmt.days(y.avg_days_to_fill)))))));

    // Quarterly trend over all years: hires (columns) and time to hire (line) - two charts, never two axes.
    const quarters = [];
    d.monthly.forEach((m) => {
      const q = `${m.month.slice(0, 4)} Q${Math.floor((Number(m.month.slice(5)) - 1) / 3) + 1}`;
      let row = quarters[quarters.length - 1];
      if (!row || row.q !== q) { row = { q, hires: 0, weighted: 0 }; quarters.push(row); }
      row.hires += m.hires;
      if (m.avg_days_to_hire !== null) row.weighted += m.avg_days_to_hire * m.hires;
    });
    quarters.forEach((q) => { q.days = q.hires ? Math.round((q.weighted / q.hires) * 10) / 10 : null; });
    const nowQuarter = `${nowYear} Q${Math.floor(nowMonth / 3) + 1}`;
    const lastInProgress = quarters.length > 0 && quarters[quarters.length - 1].q === nowQuarter;
    const qLabels = quarters.map((q) => (q.q.endsWith('Q1') ? q.q.slice(0, 4) : q.q.slice(5)));
    const qTitles = quarters.map((q, i) => (lastInProgress && i === quarters.length - 1 ? `${q.q} (in progress)` : q.q));

    // Funnel for the period's applicant cohort.
    const funnel = h('ul', { class: 'bar-list funnel-list' }, d.funnel.map((f) => {
      const fill = h('span', { class: 'bar-fill s1' });
      fill.style.width = `${d.funnel[0].reached ? (f.reached / d.funnel[0].reached) * 100 : 0}%`;
      return h('li', null, h('span', { class: 'bar-name' }, labelize(f.stage)),
        h('span', { class: 'bar-track', role: 'img', 'aria-label': `${labelize(f.stage)}: ${f.reached}` }, fill),
        h('span', { class: 'bar-value' }, fmt.int(f.reached),
          f.rate_from_previous === null ? null : h('span', { class: 'muted small' }, ` ${fmt.pct(f.rate_from_previous)} of previous`)));
    }));

    const deptRows = [...d.departments].sort((a, b) => b.hires - a.hires || b.applications - a.applications);
    const sources = d.sources;
    const positions = d.positions.items;

    put(body,
      h('p', { class: 'muted small period-note' }, `${d.period.label}${prev ? `, compared with ${prev}` : ''} · ${scope}`),
      kpis,

      section('Year over year', `Every year on record, ${scope}. Colours follow the year; the current year is blue.`,
        h('div', { class: 'grid two-col' },
          chartCard('Cumulative hires by month', 'Running total of hires through each year',
            lineChart({ series: cumHires, xLabels: MONTHS, format: fmt.int, integer: true, endLabels: true, ariaLabel: 'Cumulative hires by month, one line per year' }),
            yoyTable(cumHires, 'Cumulative hires by month and year')),
          chartCard('Applications by month', 'Monthly applications received',
            lineChart({ series: monthlyApps, xLabels: MONTHS, format: fmt.int, integer: true, endLabels: false, ariaLabel: 'Applications by month, one line per year' }),
            yoyTable(monthlyApps, 'Applications by month and year'))),
        h('h3', { class: 'table-title' }, 'Annual comparison'),
        yearlyTable),

      section('Trends by quarter', `All quarters on record, ${scope}`,
        h('div', { class: 'grid two-col' },
          chartCard('Hires per quarter', lastInProgress ? 'The faded final bar is the quarter in progress' : null,
            columnChart({ values: quarters.map((q) => q.hires), xLabels: qLabels, xTitles: qTitles, format: fmt.int, integer: true, partialLast: lastInProgress, ariaLabel: 'Hires per quarter' }),
            dataTable('Hires per quarter', [{ label: 'Quarter', render: (r) => (lastInProgress && r === quarters[quarters.length - 1] ? `${r.q} (in progress)` : r.q) }, { label: 'Hires', num: true, render: (r) => fmt.int(r.hires) }], quarters)),
          chartCard('Average time to hire', 'Days from application to hire, by quarter of hire',
            lineChart({ series: [{ name: 'Average days to hire', slot: 1, values: quarters.map((q) => q.days) }], xLabels: qLabels, xTitles: qTitles, format: fmt.days, ariaLabel: 'Average days to hire by quarter' }),
            dataTable('Average time to hire by quarter', [{ label: 'Quarter', render: (r) => r.q }, { label: 'Average days', num: true, render: (r) => fmt.one(r.days) }], quarters)))),

      section('By department', `${d.period.label}`,
        h('div', { class: 'grid two-col' },
          chartCard('Hires by department', null,
            barList(deptRows.map((r) => ({ label: r.name, value: r.hires, apps: r.applications })), { note: (r) => `of ${fmt.int(r.apps)} applications` })),
          chartCard('Hiring funnel', 'Of the people who applied in this period, how many reached each stage', funnel)),
        h('div', { class: 'table-wrap' }, h('table', null, h('caption', { class: 'sr-only' }, 'Department performance'),
          h('thead', null, h('tr', null, ['Department', 'Applications', 'Hires', 'Hires per 100 apps', 'Avg. time to hire', 'Offer acceptance', 'Open positions', 'In process']
            .map((t, i) => h('th', { scope: 'col', class: i ? 'num' : null }, t)))),
          h('tbody', null, deptRows.map((r) => h('tr', null,
            h('td', null, h('strong', null, r.name)),
            h('td', { class: 'num' }, fmt.int(r.applications)),
            h('td', { class: 'num' }, fmt.int(r.hires)),
            h('td', { class: 'num' }, fmt.one(r.hires_per_100_applications)),
            h('td', { class: 'num' }, fmt.days(r.avg_days_to_hire)),
            h('td', { class: 'num' }, fmt.pct(r.offer_acceptance_rate)),
            h('td', { class: 'num' }, fmt.int(r.open_positions)),
            h('td', { class: 'num' }, fmt.int(r.active_candidates)))))))),

      section('By source', `${d.period.label}: where hires come from`,
        h('div', { class: 'grid two-col' },
          chartCard('Hires by source', null,
            barList(sources.map((r) => ({ label: r.source, value: r.hires, rate: r.hires_per_100_applications })), { note: (r) => `${fmt.one(r.rate)} per 100 apps` })),
          chartCard('Applications by source', null,
            barList([...sources].sort((a, b) => b.applications - a.applications).map((r) => ({ label: r.source, value: r.applications })))))),

      section('Positions', `${d.positions.total} position${d.positions.total === 1 ? '' : 's'} open during ${d.period.label.toLowerCase()}${d.positions.total > positions.length ? ` (showing ${positions.length})` : ''}`,
        table([
          { label: 'Position', render: (p) => [h('strong', null, p.title), h('div', { class: 'muted small' }, p.department)] },
          // A position closed by reaching its headcount is a success, not a red "closed".
          { label: 'Status', render: (p) => (p.filled_at && p.status === 'closed' ? badge('filled') : badge(p.status)) },
          { label: 'Filled', render: (p) => h('div', { class: 'fill-cell' }, meter(p.hired, p.headcount), h('span', { class: 'small' }, `${p.hired} / ${p.headcount}`)) },
          { label: 'Applicants', class: 'num', render: (p) => fmt.int(p.applicants) },
          { label: 'In process', class: 'num', render: (p) => fmt.int(p.in_pipeline) },
          { label: 'Opened', render: (p) => fmtDate(p.opened_at, false) },
          { label: 'Time to fill', class: 'num', render: (p) => (p.days_to_fill !== null ? fmt.days(p.days_to_fill) : p.days_open !== null ? h('span', { class: 'muted' }, `open ${p.days_open} days`) : '—') },
        ], positions, 'No positions were open in this period.')));
  }

  // ---------------------------------------------------------------- Time to fill & bottlenecks

  const STAGE_SLOTS = { posting: 1, applied: 2, screening: 3, interview: 4, offer: 5 };

  /**
   * Horizontal stacked bars on one shared scale: one row per entity, one segment per stage
   * (2px surface gaps), the value printed inside a segment only where it fits, a legend,
   * and a hover/focus tooltip per segment.
   */
  function stackedBars(rows, stages, { format = fmt.one, unit = 'days' } = {}) {
    const max = Math.max(1, ...rows.map((r) => stages.reduce((sum, st) => sum + (r.values[st.key] || 0), 0)));
    const host = h('div', { class: 'stacked' });
    const tip = h('div', { class: 'chart-tip', hidden: true });
    const list = h('ul', { class: 'stacked-list' }, rows.map((r) => {
      const total = stages.reduce((sum, st) => sum + (r.values[st.key] || 0), 0);
      const track = h('span', { class: 'stacked-track', role: 'img', 'aria-label': `${r.label}: ${stages.map((st) => `${st.label} ${format(r.values[st.key])} ${unit}`).join(', ')}` });
      const fillWrap = h('span', { class: 'stacked-fill' });
      fillWrap.style.width = `${(total / max) * 100}%`;
      stages.forEach((st) => {
        const v = r.values[st.key] || 0;
        if (v <= 0) return;
        const seg = h('span', { class: `seg s${STAGE_SLOTS[st.key]}`, tabindex: 0 });
        seg.style.flexGrow = String(v);
        const label = h('span', { class: 'seg-label' }, format(v));
        seg.append(label);
        const show = () => {
          put(tip, h('div', { class: 'tip-title' }, r.label),
            h('div', { class: 'tip-row' }, h('span', { class: `key-rect s${STAGE_SLOTS[st.key]}`, 'aria-hidden': 'true' }),
              h('strong', null, `${format(v)} ${unit}`), h('span', { class: 'muted' }, `${st.label} · ${st.owner}`)));
          tip.hidden = false;
          const hb = host.getBoundingClientRect();
          const sb = seg.getBoundingClientRect();
          tip.style.left = `${Math.max(tip.offsetWidth / 2, Math.min(hb.width - tip.offsetWidth / 2, sb.left - hb.left + sb.width / 2))}px`;
          tip.style.top = `${sb.top - hb.top - 6}px`;
        };
        seg.addEventListener('pointerenter', show);
        seg.addEventListener('focus', show);
        seg.addEventListener('pointerleave', () => { tip.hidden = true; });
        seg.addEventListener('blur', () => { tip.hidden = true; });
        fillWrap.append(seg);
      });
      track.append(fillWrap);
      return h('li', null, h('span', { class: 'bar-name' }, r.label), track, h('span', { class: 'bar-value' }, `${format(total)} ${unit}`));
    }));
    put(host, list, tip);
    // Hide inside-labels that don't fit their segment (never clip a number).
    requestAnimationFrame(() => host.querySelectorAll('.seg').forEach((seg) => {
      const label = seg.querySelector('.seg-label');
      if (label && label.scrollWidth + 8 > seg.clientWidth) label.hidden = true;
    }));
    return h('div', null,
      h('ul', { class: 'legend', 'aria-label': 'Legend' }, stages.map((st) => h('li', null,
        h('span', { class: `key-rect s${STAGE_SLOTS[st.key]}`, 'aria-hidden': 'true' }), `${st.label} (${st.owner})`))),
      host);
  }

  /**
   * Kaplan–Meier step chart: share of positions still open by days since opening, with the 95%
   * confidence band as a 10% wash, tick marks where positions were censored (still open / closed
   * unfilled), hairline references at 30/60/90 days and 50%, and a crosshair tooltip.
   */
  function survivalChart(curve, { height = 280, references = [30, 60, 90] } = {}) {
    const lookup = (d) => {
      let p = { still_open: 1, ci_low: 1, ci_high: 1, at_risk: null };
      for (const pt of curve) { if (pt.t > d) break; p = pt; }
      return p;
    };
    const atRiskAfter = (d) => {
      let n = curve.length ? curve[0].at_risk : 0;
      for (const pt of curve) { if (pt.t > d) break; n = pt.at_risk - pt.events - pt.censored; }
      return n;
    };
    const lastT = curve.length ? curve[curve.length - 1].t : 0;
    const xMax = Math.max(120, Math.ceil((lastT + 5) / 30) * 30);

    const draw = (host, width) => {
      const m = { t: 18, r: 16, b: 30, l: 46 };
      const iw = width - m.l - m.r;
      const ih = height - m.t - m.b;
      const x = (d) => m.l + (d / xMax) * iw;
      const y = (v) => m.t + (1 - v) * ih;
      const svg = s('svg', { width, height, viewBox: `0 0 ${width} ${height}`, class: 'chart-svg', role: 'img', tabindex: 0,
        'aria-label': 'Share of positions still open by days since opening (Kaplan–Meier estimate with 95% confidence band)' });

      [0, 0.25, 0.5, 0.75, 1].forEach((v) => svg.append(
        s('line', { x1: m.l, x2: width - m.r, y1: y(v), y2: y(v), class: v === 0 ? 'axis' : 'grid' }),
        s('text', { x: m.l - 8, y: y(v), class: 'tick', 'text-anchor': 'end', 'dominant-baseline': 'middle' }, `${v * 100}%`)));
      for (let d = 0; d <= xMax; d += 30) svg.append(s('text', { x: x(d), y: height - 10, class: 'tick', 'text-anchor': 'middle' }, `${d}`));
      references.forEach((d) => {
        if (d < xMax) svg.append(s('line', { x1: x(d), x2: x(d), y1: m.t, y2: m.t + ih, class: 'ref' }),
          // Labels sit at the bottom of the plot, clear of the curve's early censoring ticks near 100%.
          s('text', { x: x(d) + 4, y: m.t + ih - 6, class: 'tick' }, `${d} days`));
      });

      // Step paths: horizontal to the event time, then vertical drop.
      const stepPath = (key) => {
        let d = `M${x(0)},${y(1)}`;
        curve.forEach((pt) => { if (pt[key] !== null) d += `H${x(pt.t).toFixed(1)}V${y(pt[key]).toFixed(1)}`; });
        return d + `H${x(Math.min(xMax, lastT)).toFixed(1)}`;
      };
      // Confidence band polygon: upper step forward, lower step back.
      const pts = [[0, 1, 1]];
      curve.forEach((pt) => { if (pt.ci_low !== null && pt.ci_high !== null) pts.push([pt.t, pt.ci_low, pt.ci_high]); });
      let upper = `M${x(0)},${y(1)}`;
      let lower = '';
      for (let i = 1; i < pts.length; i++) {
        upper += `H${x(pts[i][0])}V${y(pts[i][2])}`;
      }
      upper += `H${x(lastT)}`;
      for (let i = pts.length - 1; i >= 1; i--) {
        lower += `${i === pts.length - 1 ? `V${y(pts[i][1])}` : ''}H${x(pts[i][0])}V${y(pts[i - 1][1])}`;
      }
      svg.append(s('path', { d: `${upper}${lower}H${x(0)}Z`, class: 'band s1' }));
      svg.append(s('path', { d: stepPath('still_open'), class: 'line step s1' }));
      curve.filter((pt) => pt.censored > 0).forEach((pt) => svg.append(
        s('line', { x1: x(pt.t), x2: x(pt.t), y1: y(pt.still_open) - 5, y2: y(pt.still_open) + 5, class: 'censor s1' })));

      const cross = s('line', { y1: m.t, y2: m.t + ih, class: 'crosshair', visibility: 'hidden' });
      const mark = s('circle', { r: 4, class: 'dot s1', visibility: 'hidden' });
      const overlay = s('rect', { x: m.l, y: m.t, width: iw, height: ih, class: 'hit' });
      svg.append(cross, mark, overlay);
      const tip = h('div', { class: 'chart-tip', hidden: true });
      let active = null;
      const show = (day) => {
        active = Math.max(0, Math.min(xMax, Math.round(day)));
        const p = lookup(active);
        cross.setAttribute('x1', x(active)); cross.setAttribute('x2', x(active)); cross.setAttribute('visibility', 'visible');
        mark.setAttribute('cx', x(active)); mark.setAttribute('cy', y(p.still_open)); mark.setAttribute('visibility', 'visible');
        const band = p.ci_low !== null && p.ci_high !== null && p.ci_low !== p.ci_high
          ? `95% CI ${Math.round(p.ci_low * 100)}–${Math.round(p.ci_high * 100)}%` : null;
        showTip(tip, host, x(active), y(p.still_open) - 8, `Day ${active}`, [
          { value: `${(p.still_open * 100).toFixed(1)}% still open`, name: band },
          { value: `${((1 - p.still_open) * 100).toFixed(1)}% filled`, name: `${atRiskAfter(active)} still being followed` },
        ]);
      };
      const hide = () => { active = null; tip.hidden = true; cross.setAttribute('visibility', 'hidden'); mark.setAttribute('visibility', 'hidden'); };
      overlay.addEventListener('pointermove', (e) => show(((e.clientX - svg.getBoundingClientRect().left - m.l) / iw) * xMax));
      overlay.addEventListener('pointerleave', hide);
      svg.addEventListener('focus', () => show(active ?? 90));
      svg.addEventListener('blur', hide);
      svg.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') { e.preventDefault(); show((active ?? 90) + (e.key === 'ArrowLeft' ? -5 : 5)); }
        else if (e.key === 'Escape') hide();
      });
      put(host, svg, tip);
    };
    return h('div', null,
      h('ul', { class: 'legend', 'aria-label': 'Legend' },
        h('li', null, h('span', { class: 'key-line s1', 'aria-hidden': 'true' }), 'Estimated share still open'),
        h('li', null, h('span', { class: 'key-band s1', 'aria-hidden': 'true' }), '95% confidence band'),
        h('li', null, h('span', { class: 'key-tick s1', 'aria-hidden': 'true' }), 'Still open or closed unfilled (censored)')),
      responsive(draw, height));
  }

  const probability = (p) => (p === null || p === undefined ? '—' : p < 0.005 ? 'under 1%' : p > 0.995 ? 'over 99%' : `${Math.round(p * 100)}%`);

  function survivalSection(sv, periodLabel) {
    const at = Object.fromEntries(sv.at.map((a) => [a.day, a]));
    const tile = (label, value, note, hero = false) => h('div', { class: `card stat${hero ? ' hero' : ''}` },
      h('div', { class: 'label' }, label), h('div', { class: 'value' }, value),
      note ? h('div', { class: 'delta flat' }, h('span', { class: 'muted' }, note)) : null);
    const ci = (lo, hi, f = fmt.one) => (lo === null && hi === null ? 'confidence range not available'
      : `95% CI ${lo === null ? '—' : f(lo)}–${hi === null ? 'not reached' : f(hi)}`);
    const pctCi = (a) => (a ? `95% CI ${Math.round(a.filled_ci_low * 100)}–${Math.round(a.filled_ci_high * 100)}%` : null);
    const diff = sv.median_days !== null && sv.filled_only_median_days !== null ? sv.median_days - sv.filled_only_median_days : null;

    if (!sv.positions) {
      return section('Time to fill including open positions', null, h('p', { class: 'muted' }, 'No positions were opened in this period.'));
    }
    return section('Time to fill including open positions',
      `Kaplan–Meier estimate for the ${fmt.int(sv.positions)} positions opened in ${periodLabel.toLowerCase()}, followed until today. ` +
      `Positions still open (${fmt.int(sv.censored_open)}) or closed without filling (${fmt.int(sv.censored_closed_unfilled)}) count for as long as they were observed instead of being left out, ` +
      'so the estimate is not biased towards positions that filled quickly.',
      h('div', { class: 'grid stats kpis' },
        tile('Median time to fill', sv.median_days === null ? 'Not reached' : fmt.days(sv.median_days),
          sv.median_days === null ? 'fewer than half have filled so far' : ci(sv.median_ci_low, sv.median_ci_high)),
        tile('Median if open positions are ignored', fmt.days(sv.filled_only_median_days),
          diff === null ? 'filled positions only' : `filled positions only · ${diff >= 0 ? 'understates' : 'overstates'} by ${Math.abs(diff).toFixed(1)} days`),
        tile('Filled within 60 days', probability(at[60] && at[60].filled), pctCi(at[60])),
        tile('Filled within 90 days', probability(at[90] && at[90].filled), pctCi(at[90])),
        tile('Days until 75% / 90% are filled', `${sv.days_to_75_filled === null ? '—' : Math.round(sv.days_to_75_filled)} / ${sv.days_to_90_filled === null ? '—' : Math.round(sv.days_to_90_filled)}`,
          'not reached is shown as —')),
      h('div', { class: 'grid two-col' },
        chartCard('Share of positions still open', 'Horizontal axis: days since the position was opened',
          survivalChart(sv.curve),
          dataTable('Kaplan–Meier estimate', [
            { label: 'Day', num: true, render: (p) => fmt.one(p.t) },
            { label: 'At risk', num: true, render: (p) => fmt.int(p.at_risk) },
            { label: 'Filled', num: true, render: (p) => fmt.int(p.events) },
            { label: 'Censored', num: true, render: (p) => fmt.int(p.censored) },
            { label: 'Still open', num: true, render: (p) => `${(p.still_open * 100).toFixed(1)}%` },
            { label: '95% CI', num: true, render: (p) => (p.ci_low === null ? '—' : `${(p.ci_low * 100).toFixed(1)}–${p.ci_high === null ? '—' : (p.ci_high * 100).toFixed(1)}%`) },
          ], sv.curve)),
        chartCard('By department', 'Kaplan–Meier median and share filled by day 60 and 90',
          h('div', { class: 'table-wrap compact' }, h('table', null, h('caption', { class: 'sr-only' }, 'Kaplan–Meier by department'),
            h('thead', null, h('tr', null, ['Department', 'Positions', 'Median', 'By day 60', 'By day 90'].map((x, i) => h('th', { scope: 'col', class: i ? 'num' : null }, x)))),
            h('tbody', null, sv.departments.map((x) => h('tr', null,
              h('td', null, x.name, x.reliable ? null : h('div', { class: 'muted small' }, 'few positions: low confidence')),
              h('td', { class: 'num' }, `${fmt.int(x.positions)}`, h('div', { class: 'muted small' }, `${fmt.int(x.censored)} open/closed`)),
              h('td', { class: 'num' }, x.median_days === null ? 'not reached' : fmt.days(x.median_days)),
              h('td', { class: 'num' }, probability(x.filled_by_60)),
              h('td', { class: 'num' }, probability(x.filled_by_90))))))))),
      h('h3', { class: 'table-title' }, 'Open positions: chance of filling in the next 30 days'),
      h('p', { class: 'muted small' }, 'Based on how long similar positions took to fill across all years on record: the department\'s history when it has at least 10 positions, otherwise all departments. No estimate is given when too few positions were ever open this long.'),
      table([
        { label: 'Position', render: (f) => [h('strong', null, f.title), h('div', { class: 'muted small' }, f.department)] },
        { label: 'Status', render: (f) => badge(f.status) },
        { label: 'Open for', class: 'num', render: (f) => fmt.days(f.days_open) },
        { label: 'In process', class: 'num', render: (f) => fmt.int(f.in_process) },
        { label: 'Fills within 30 days', class: 'num', render: (f) => (f.basis === 'insufficient_data' ? h('span', { class: 'muted' }, 'not enough data') : h('strong', null, probability(f.fill_within_30_days))) },
        { label: 'Likely days remaining', class: 'num', render: (f) => (f.median_days_remaining === null ? '—' : fmt.days(f.median_days_remaining)) },
        { label: 'Based on', render: (f) => ({ department: 'Department history', all: 'All departments', insufficient_data: '—' })[f.basis] },
      ], sv.open_position_forecasts, 'No positions are open right now.'));
  }

  function flag(text) {
    return h('span', { class: 'badge pending' }, h('span', { 'aria-hidden': 'true' }, '⚠ '), text);
  }

  async function viewTimeToFill(main) {
    const departments = await loadAll('/api/departments');
    const filters = { period: 'all', department_id: '' };
    const body = h('div', { class: 'dash-body' });
    const period = h('select', { 'aria-label': 'Period', onchange: (e) => { filters.period = e.target.value; load().catch(reportError); } });
    const dept = h('select', { 'aria-label': 'Department', onchange: (e) => { filters.department_id = e.target.value; load().catch(reportError); } },
      h('option', { value: '' }, 'All departments'), departments.map((d) => h('option', { value: d.id }, d.name)));
    const current = new Date().getUTCFullYear();
    put(period, [['all', 'All time'], ['ytd', `${current} year to date`], ['last12', 'Last 12 months'],
      ...[1, 2, 3].map((n) => [`year:${current - n}`, String(current - n)])].map(([v, label]) => {
      const o = h('option', { value: v }, label);
      if (v === filters.period) o.selected = true;
      return o;
    }));

    async function load() {
      body.classList.add('loading');
      const qs = new URLSearchParams({ period: filters.period });
      if (filters.department_id) qs.set('department_id', filters.department_id);
      const d = (await api('GET', `/api/reports/time-to-fill?${qs}`)).data;
      renderTimeToFill(body, d);
      body.classList.remove('loading');
    }

    put(main, pageHead('Time to fill & bottlenecks'), h('div', { class: 'toolbar filters' }, period, dept), body);
    await load();
  }

  function renderTimeToFill(body, d) {
    const t = d.thresholds;
    const s = d.summary;
    const scope = d.department_id ? 'this department' : 'all departments';
    const stageMeta = d.stages.map((st) => ({ key: st.stage, label: st.label, owner: st.owner_label }));
    const tile = (label, value, note, hero = false, text = false) => h('div', { class: `card stat${hero ? ' hero' : ''}${text ? ' text' : ''}` },
      h('div', { class: 'label' }, label), h('div', { class: 'value' }, value),
      note ? h('div', { class: 'delta flat' }, h('span', { class: 'muted' }, note)) : null);
    const pctOf = (n, total) => (total ? ` (${Math.round((n / total) * 100)}%)` : '');

    const ownerRows = [...d.owners].sort((a, b) => b.avg_days - a.avg_days);
    const deptStages = d.departments.filter((x) => x.count > 0 || Object.values(x.stage_avg_days).some((v) => v !== null));

    put(body,
      h('p', { class: 'muted small period-note' },
        `${d.period.label} · ${scope} · thresholds: ${t.long_days}+ days for positions and departments, more than ${t.type_days} days for position types, stalled after ${t.stall_days} days in a stage`),

      h('div', { class: 'grid stats kpis' },
        tile(`Positions filled in ${t.long_days}+ days`, fmt.int(s.filled_over_long), `of ${fmt.int(s.positions_filled)} filled${pctOf(s.filled_over_long, s.positions_filled)}`, true),
        tile(`Open ${t.long_days}+ days now`, fmt.int(s.open_over_long), 'still unfilled'),
        tile(`Departments averaging ${t.long_days}+ days`, fmt.int(s.departments_avg_over_long), `of ${d.departments.length} departments`),
        tile(`Position types averaging over ${t.type_days} days`, fmt.int(s.types_avg_over_type_days), `of ${fmt.int(s.types_with_fills)} types filled`),
        tile('Average time to fill', fmt.days(s.avg_days_to_fill), `median ${fmt.days(s.median_days_to_fill)}`),
        tile('Biggest bottleneck', s.bottleneck.slowest_stage_label || '—',
          s.bottleneck.slowest_owner_label ? `${s.bottleneck.slowest_owner_label} · ${fmt.days(s.bottleneck.slowest_days)} on average` : null, false, true)),

      survivalSection(d.survival, d.period.label),

      section('Where the time goes', `Average wait in each step for the ${fmt.int(s.hires_analysed)} hires in ${d.period.label.toLowerCase()}, attributed to the owner of the next action. Posting is measured per position opened in the period.`,
        h('div', { class: 'grid two-col' },
          chartCard('Waiting time by owner', 'Sum of the average waits in the steps each owner is responsible for',
            barList(ownerRows.map((o) => ({ label: o.label, value: o.avg_days, share: o.share, stalled: o.stalled })),
              { format: fmt.days, wide: true, note: (r) => `${r.share === null ? '' : `${Math.round(r.share * 100)}%`}${r.stalled ? ` · ${r.stalled} stalled now` : ''}` })),
          chartCard('Average wait per step', 'All hires in the period',
            stackedBars([{ label: 'All hires', values: Object.fromEntries(d.stages.map((st) => [st.stage, st.avg])) }], stageMeta),
            h('div', { class: 'table-wrap compact' }, h('table', null, h('caption', { class: 'sr-only' }, 'Stage durations'),
              h('thead', null, h('tr', null, ['Step', 'Owner', 'Average', 'Median', '90th pct', 'Share'].map((x, i) => h('th', { scope: 'col', class: i > 1 ? 'num' : null }, x)))),
              h('tbody', null, d.stages.map((st) => h('tr', { class: st.stage === s.bottleneck.slowest_stage ? 'highlight' : null },
                h('td', null, h('span', { class: `key-rect s${STAGE_SLOTS[st.stage]}`, 'aria-hidden': 'true' }), ` ${st.label}`),
                h('td', null, st.owner_label),
                h('td', { class: 'num' }, fmt.one(st.avg)),
                h('td', { class: 'num' }, fmt.one(st.median)),
                h('td', { class: 'num' }, fmt.one(st.p90)),
                h('td', { class: 'num' }, st.share === null ? '—' : `${Math.round(st.share * 100)}%`)))))))),
        chartCard('Where each department loses time', 'Average days per step; the longest segment is that department\'s bottleneck',
          stackedBars(deptStages.map((x) => ({ label: x.name, values: x.stage_avg_days })), stageMeta),
          dataTable('Average days per step by department',
            [{ label: 'Department', render: (x) => x.name }, ...stageMeta.map((st) => ({ label: st.label, num: true, render: (x) => fmt.one(x.stage_avg_days[st.key]) })),
              { label: 'Bottleneck', render: (x) => x.slowest_stage_label ? `${x.slowest_stage_label} (${x.slowest_owner_label})` : '—' }],
            deptStages))),

      section(`Stalled right now`, `Candidates in process who have waited more than ${t.stall_days} days in their current stage (${fmt.int(s.stalled_candidates)} of ${fmt.int(s.active_candidates)} in process, ${scope})`,
        s.stalled_candidates === 0 ? h('p', { class: 'muted' }, 'No candidates are stalled.')
          : table([
            { label: 'Waiting in', render: (x) => x.label },
            { label: 'Waiting on', render: (x) => x.owner_label },
            { label: 'Candidates', class: 'num', render: (x) => fmt.int(x.count) },
            { label: 'Average wait', class: 'num', render: (x) => fmt.days(x.avg_days) },
            { label: 'Longest wait', class: 'num', render: (x) => fmt.days(x.oldest_days) },
          ], d.stalled.filter((x) => x.count > 0))),

      section('Departments', `Time from opening a position to filling it, ${d.period.label.toLowerCase()}`,
        table([
          { label: 'Department', render: (x) => [h('strong', null, x.name), x.avg_over_long ? [' ', flag(`${t.long_days}+ day average`)] : null] },
          { label: 'Filled', class: 'num', render: (x) => fmt.int(x.count) },
          { label: 'Average', class: 'num', render: (x) => fmt.days(x.avg) },
          { label: 'Median', class: 'num', render: (x) => fmt.days(x.median) },
          { label: 'Longest', class: 'num', render: (x) => fmt.days(x.max) },
          { label: `Filled in ${t.long_days}+ days`, class: 'num', render: (x) => (x.over_long ? h('strong', null, `${x.over_long}${pctOf(x.over_long, x.count)}`) : '0') },
          { label: `Open ${t.long_days}+ days`, class: 'num', render: (x) => fmt.int(x.open_over_long) },
          { label: 'Bottleneck', render: (x) => (x.slowest_stage_label ? [x.slowest_stage_label, h('div', { class: 'muted small' }, `${x.slowest_owner_label} · ${fmt.days(x.slowest_days)}`)] : '—') },
        ], d.departments, 'No departments.')),

      section('Position types', `Average time to fill by job title; flagged when it exceeds ${t.type_days} days`,
        table([
          { label: 'Position type', render: (x) => [h('strong', null, x.title), x.avg_over_type_days ? [' ', flag(`over ${t.type_days} days`)] : null, h('div', { class: 'muted small' }, x.departments.join(', '))] },
          { label: 'Filled', class: 'num', render: (x) => fmt.int(x.count) },
          { label: 'Average', class: 'num', render: (x) => fmt.days(x.avg) },
          { label: 'Median', class: 'num', render: (x) => fmt.days(x.median) },
          { label: 'Longest', class: 'num', render: (x) => fmt.days(x.max) },
          { label: `Over ${t.type_days} days`, class: 'num', render: (x) => `${x.over_type_days} of ${x.count}` },
        ], d.position_types, 'No positions were filled in this period.')),

      section(`Positions taking ${t.long_days} days or more`, `${fmt.int(d.slow_positions_total)} position${d.slow_positions_total === 1 ? '' : 's'}: filled in the period after ${t.long_days}+ days, or still open after ${t.long_days}+ days`,
        table([
          { label: 'Position', render: (x) => [h('strong', null, x.title), h('div', { class: 'muted small' }, x.department)] },
          { label: 'State', render: (x) => (x.state === 'filled' ? badge('filled') : badge(x.status || 'open')) },
          { label: 'Opened', render: (x) => fmtDate(x.opened_at, false) },
          { label: 'Filled', render: (x) => (x.filled_at ? fmtDate(x.filled_at, false) : h('span', { class: 'muted' }, `${x.in_process} in process`)) },
          { label: 'Days', class: 'num', render: (x) => h('strong', null, fmt.one(x.days)) },
          { label: 'Slowest step', render: (x) => (x.slowest_stage_label ? [x.slowest_stage_label, h('div', { class: 'muted small' }, `${x.slowest_owner_label} · ${fmt.days(x.slowest_days)}`)] : '—') },
        ], d.slow_positions, `No positions took ${t.long_days} days or more in this period.`)));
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
