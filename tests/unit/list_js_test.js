/**
 * ogm-eqa-admin.js, 2.10.0: the Posts list's Check, for a post never
 * checked — run for real against a small jQuery stand-in with a fake clock:
 * - A click: the start (only: typos, cell: 1), then the typos part (cell: 1);
 *   the reply's cell replaces the old one, the result is announced, focus
 *   moves to the new cell unless it went elsewhere. Nothing for notes.
 * - Reused: no part request. Running elsewhere (attach), a pending job, or a
 *   proxy that gave up: free status checks until the result is stored.
 * - A host kill (502) frees the lock with the check id; a refusal (the
 *   limit, an error, an expired session) is said in the cell, and the
 *   button works again.
 * - One check at a time: a second click waits ("Waiting…") until the first
 *   ends; a click on a button already waiting or running does nothing.
 * Run: node tests/unit/list_js_test.js   (or bash tests/run.sh)
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SRC = fs.readFileSync(process.env.EQA_SRC || path.join(__dirname, '..', '..', 'ogm-eqa-admin.js'), 'utf8');
let pass = 0, fail = 0;
function check(ok, label, detail) {
  if (ok) { pass++; return; }
  fail++; console.log('FAIL: ' + label + (detail !== undefined ? ' — ' + JSON.stringify(detail) : ''));
}

/* ---- Fake elements and a jQuery-like wrapper over them. ---- */
const DOC = {};
class Node {
  constructor(cls, attrs) { this.cls = new Set(cls ? [cls] : []); this.attrs = Object.assign({}, attrs || {}); this.textVal = ''; this.kids = {}; this.parent = null; this.focusCalls = []; this.replacedBy = null; }
  focus(opts) { this.focusCalls.push(opts || null); DOC.activeElement = this; }
  contains(n) { while (n) { if (n === this) return true; n = n.parent; } return false; }
}
class J {
  constructor(nodes) { this.nodes = nodes; }
  get length() { return this.nodes.length; }
  get(i) { return i === undefined ? this.nodes : this.nodes[i]; }
  each(fn) { this.nodes.forEach((n, i) => fn.call(n, i, n)); return this; }
  attr(k, v) { if (v === undefined) return this.nodes[0] ? this.nodes[0].attrs[k] : undefined; this.nodes.forEach((n) => { n.attrs[k] = String(v); }); return this; }
  removeAttr(k) { this.nodes.forEach((n) => { delete n.attrs[k]; }); return this; }
  find(sel) { return new J(this.nodes.map((n) => n.kids[sel]).filter(Boolean)); }
  closest(sel) { const c = sel.replace(/^\./, ''); const out = []; for (const n of this.nodes) { let p = n; while (p && !p.cls.has(c)) p = p.parent; if (p) out.push(p); } return new J(out); }
  text(v) { if (v === undefined) return this.nodes[0] ? this.nodes[0].textVal : ''; this.nodes.forEach((n) => { n.textVal = String(v); }); return this; }
  addClass(c) { this.nodes.forEach((n) => n.cls.add(c)); return this; }
  removeClass(c) { this.nodes.forEach((n) => n.cls.delete(c)); return this; }
  toggleClass(c, on) { this.nodes.forEach((n) => (on ? n.cls.add(c) : n.cls.delete(c))); return this; }
  hasClass(c) { return this.nodes.some((n) => n.cls.has(c)); }
  prop() { return undefined; }
  filter(fn) { return new J(this.nodes.filter((n, i) => fn.call(n, i, n))); }
  first() { return new J(this.nodes.slice(0, 1)); }
  replaceWith(j) {
    for (const n of this.nodes) {
      n.replacedBy = j.nodes[0] || null;
      detach(n);
    }
    return this;
  }
}
/** Out of the page: no longer found by $('.ogm-eqa-col'), and focus inside it is dropped, as the browser does. */
function detach(n) {
  if (DOC.cells) DOC.cells = DOC.cells.filter((c) => c !== n);
  if (n.contains(DOC.activeElement)) DOC.activeElement = DOC.body;
}

/** A never-checked cell as posts_column_html() prints it, in the page. */
function makeCell(id, title) {
  const col = new Node('ogm-eqa-col', { 'data-post-id': String(id), 'data-title': title });
  const btn = new Node('ogm-eqa-col-check'); btn.parent = col;
  const status = new Node('ogm-eqa-col-status'); status.parent = col;
  col.kids['.ogm-eqa-col-check'] = btn;
  col.kids['.ogm-eqa-col-status'] = status;
  if (DOC.cells) DOC.cells.push(col);
  return { col, btn, status };
}
/** A Quick Edit save: core removes the row and inserts the server's new one — a fresh never-checked cell. */
function quickEdit(cell, title) {
  detach(cell.col);
  return makeCell(Number(cell.col.attrs['data-post-id']), title || cell.col.attrs['data-title']);
}

/* ---- The environment: replies queued per action; { hold: true } waits for release(). ---- */
function makeEnv(replies) {
  for (const k of Object.keys(DOC)) delete DOC[k];
  DOC.body = new Node('body');
  DOC.activeElement = DOC.body;
  DOC.cells = [];
  const handlers = {}, calls = [], held = [], spoken = [], parsed = [];
  const clock = { now: 1_800_000_000_000, timers: [], seq: 0 };
  const doc = { on(ev, sel, fn) { if (typeof sel === 'function') { fn = sel; sel = ''; } handlers[ev + ' ' + sel] = fn; return doc; } };
  function $(x) {
    if (typeof x === 'function') { x($); return; }
    if (x === DOC) return doc;
    if (x instanceof J) return x;
    if (x instanceof Node) return new J([x]);
    if (Array.isArray(x)) return new J(x);
    if (x === '.ogm-eqa-col') return new J(DOC.cells.slice());
    return new J([]); // no box, no editor, no Settings on the Posts list
  }
  $.trim = (s) => String(s == null ? '' : s).trim();
  $.inArray = (v, a) => a.indexOf(v);
  $.isArray = Array.isArray;
  $.isEmptyObject = (o) => Object.keys(o).length === 0;
  $.extend = (...a) => Object.assign(...a);
  $.each = (o, fn) => { for (const k of Object.keys(o)) if (fn.call(o[k], k, o[k]) === false) break; return o; };
  $.parseHTML = (html) => { const n = new Node('parsed', { html }); parsed.push(n); return [n]; };
  function deferred() { return { done(cb) { this.d = cb; return this; }, fail(cb) { this.f = cb; return this; }, always(cb) { this.a = cb; return this; } }; }
  function settle(d, reply) {
    if (reply.done !== undefined) { d.d && d.d(reply.done); } else { d.f && d.f(reply.xhr || {}, reply.textStatus || 'error'); }
    d.a && d.a();
  }
  $.ajax = (o) => {
    calls.push(Object.assign({ _timeout: o.timeout }, o.data));
    const q = replies[o.data.action] || [];
    const reply = q.shift() || { xhr: { status: 500, responseText: 'no reply scripted' } };
    const d = deferred();
    if (reply.hold) held.push({ action: o.data.action, d }); else queueMicrotask(() => settle(d, reply));
    return d;
  };
  $.post = (url, data) => $.ajax({ url, data });
  const win = { wp: { a11y: { speak: (m) => spoken.push(m) } } };
  const sandbox = {
    jQuery: $, document: DOC, console, window: win, wp: win.wp,
    OGM_EQA: { ajax_url: '/ajax', check_nonce: 'cn' },
    Date: { now: () => clock.now },
    setTimeout: (fn, ms) => { const id = ++clock.seq; clock.timers.push({ id, at: clock.now + (ms || 0), fn }); return id; },
    clearTimeout: (id) => { clock.timers = clock.timers.filter((t) => t.id !== id); },
  };
  vm.runInNewContext(SRC, sandbox);
  const flush = () => new Promise((r) => setImmediate(r));
  return {
    handlers, calls, held, spoken, parsed, clock,
    acts: () => calls.map((c) => c.action),
    async click(cell) { handlers['click .ogm-eqa-col-check'].call(cell.btn, { preventDefault() {} }); await flush(); },
    async release(action, reply) { const i = held.findIndex((h) => h.action === action); const h = held.splice(i, 1)[0]; settle(h.d, reply); await flush(); },
    async run(ms) {
      const end = clock.now + ms;
      await flush();
      for (;;) {
        clock.timers.sort((a, b) => a.at - b.at || a.id - b.id);
        const t = clock.timers[0];
        if (!t || t.at > end) break;
        clock.timers.shift();
        clock.now = Math.max(clock.now, t.at);
        t.fn();
        await flush();
      }
      clock.now = end;
    },
  };
}

const ID = 'c'.repeat(32);
const CELL = (inner) => '<span class="ogm-eqa-col" data-post-id="42">' + inner + '</span>';
const FIX2 = CELL('<span class="ogm-eqa-badge ogm-eqa-badge-bad">2 to fix</span>');
const START = (how, extra) => ({ done: { success: true, data: Object.assign({ check_id: how === 'run' ? ID : '', parts: { typos: how, notes: 'skip' }, messages: {} }, extra || {}) } });
const PART = (extra) => ({ done: { success: true, data: Object.assign({ status: 'issues', issues: 2, cell: FIX2, cell_text: '2 to fix' }, extra || {}) } });
const STATUS = (pending, extra) => ({ done: { success: true, data: Object.assign({ typos: { pending }, notes: { pending: false } }, pending ? {} : { cell: FIX2, cell_text: '2 to fix' }, extra || {}) } });

(async () => {
  /* ---- one click: start, then the typos part; the new cell replaces the old ---- */
  {
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [{ hold: true }] });
    const a = makeCell(42, 'Council approves parking fee');
    DOC.activeElement = a.btn; // a keyboard user pressed it
    await env.click(a);
    const st = env.calls[0];
    check(st.action === 'ogm_eqa_check' && st.only === 'typos' && st.cell === 1 && String(st.post_id) === '42' && st.nonce === 'cn' && st.notes === undefined, 'click: the start asks for typos only and the new cell', st);
    check(a.btn.attrs['aria-disabled'] === 'true' && a.status.textVal === 'Checking…', 'click: the button aria-disabled (focus stays on it), "Checking…"', [a.btn.attrs, a.status.textVal]);
    const p = env.calls[1];
    check(p && p.action === 'ogm_eqa_check_typos' && p.check_id === ID && p.cell === 1 && p._timeout === 210000, 'then the typos part, with the check id and the box\'s long timeout', p);
    check(DOC.activeElement === a.btn, 'focus is still on the button while it runs');
    await env.release('ogm_eqa_check_typos', PART());
    check(a.col.replacedBy && a.col.replacedBy.attrs.html === FIX2, 'done: the reply\'s cell replaces the old one', a.col.replacedBy && a.col.replacedBy.attrs);
    check(env.spoken.slice(-1)[0] === 'Council approves parking fee: 2 to fix', 'done: announced with the post\'s title', env.spoken);
    const n = a.col.replacedBy;
    check(DOC.activeElement === n && n.attrs.tabindex === '-1' && n.focusCalls.length === 1 && n.focusCalls[0] && n.focusCalls[0].preventScroll === true, 'done: focus moves to the new cell (no scroll), as the button is gone', [n.attrs, n.focusCalls]);
    check(env.acts().join() === 'ogm_eqa_check,ogm_eqa_check_typos', 'nothing for notes, no status checks', env.acts());
  }

  /* ---- focus gone elsewhere: left there ---- */
  {
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [{ hold: true }] });
    const a = makeCell(42, 'A');
    const other = new Node('row-title');
    DOC.activeElement = a.btn;
    await env.click(a);
    DOC.activeElement = other; // the user moved on
    await env.release('ogm_eqa_check_typos', PART());
    check(DOC.activeElement === other && a.col.replacedBy.focusCalls.length === 0, 'focus elsewhere: not taken back', a.col.replacedBy.focusCalls);
  }

  /* ---- reused: nothing more sent ---- */
  {
    const env = makeEnv({ ogm_eqa_check: [START('reuse', { cell: FIX2, cell_text: '2 to fix' })] });
    const a = makeCell(42, 'A');
    await env.click(a);
    check(env.acts().join() === 'ogm_eqa_check' && a.col.replacedBy && a.col.replacedBy.attrs.html === FIX2, 'reused: the start\'s cell, no part request', env.acts());
  }

  /* ---- another check of the post running (attach): status checks until it's stored ---- */
  {
    const env = makeEnv({ ogm_eqa_check: [START('attach')], ogm_eqa_check_status: [STATUS(true), STATUS(false)] });
    const a = makeCell(42, 'A');
    await env.click(a);
    check(env.acts().join() === 'ogm_eqa_check' && a.status.textVal === 'Still checking…', 'attach: no part request; "Still checking…"', [env.acts(), a.status.textVal]);
    await env.run(3000);
    const s = env.calls[1];
    check(s && s.action === 'ogm_eqa_check_status' && s.cell === 1 && s._timeout === 60000, 'attach: a status check after 3 s, asking for the cell', s);
    check(!a.col.replacedBy, 'attach: still pending — the cell stays');
    await env.run(3000);
    check(a.col.replacedBy && a.col.replacedBy.attrs.html === FIX2 && env.acts().length === 3, 'attach: the next status check has it', env.acts());
  }

  /* ---- an OpenAI background job: the part says pending ---- */
  {
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [{ done: { success: true, data: { pending: true, cell: 'x' } } }], ogm_eqa_check_status: [STATUS(false)] });
    const a = makeCell(42, 'A');
    await env.click(a);
    check(!a.col.replacedBy && a.status.textVal === 'Still checking…', 'pending: the cell stays, "Still checking…"');
    await env.run(3000);
    check(a.col.replacedBy && a.col.replacedBy.attrs.html === FIX2, 'pending: the status check that collects it replaces the cell');
  }

  /* ---- a proxy gave up (504, timeout): status checks take over ---- */
  for (const [label, reply] of [['504', { xhr: { status: 504 } }], ['timeout', { xhr: { status: 0 }, textStatus: 'timeout' }]]) {
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [reply], ogm_eqa_check_status: [{ xhr: { status: 503 } }, STATUS(false)] });
    const a = makeCell(42, 'A');
    await env.click(a);
    await env.run(3000);
    check(!a.col.replacedBy, label + ': a failed status check is repeated');
    await env.run(3000);
    check(a.col.replacedBy && a.col.replacedBy.attrs.html === FIX2 && !env.acts().includes('ogm_eqa_release_lock'), label + ': then the result', env.acts());
  }

  /* ---- a host kill (502): the lock freed with the check id; the button again ---- */
  {
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_release_lock: [{ done: { success: true } }] });
    const a = makeCell(42, 'A');
    await env.click(a);
    env.clock.now += 41000;
    await env.release('ogm_eqa_check_typos', { xhr: { status: 502 } });
    const r = env.calls.find((c) => c.action === 'ogm_eqa_release_lock');
    check(r && r.kind === 'typos' && r.check_id === ID && String(r.post_id) === '42', '502: frees the typos lock with this check\'s id', r);
    check(/^Your server stopped this request after 41 seconds/.test(a.status.textVal) && a.status.cls.has('is-error'), '502: says the server stopped it, and how long it ran', a.status.textVal);
    check(a.btn.attrs['aria-disabled'] === undefined && !a.col.replacedBy, '502: the button works again; the cell stays', a.btn.attrs);
    check(/^A: Your server stopped/.test(env.spoken.slice(-1)[0] || ''), '502: announced', env.spoken);
  }

  /* ---- refusals: said in the cell ---- */
  {
    const msg = 'This post was checked 9 times in the last 20 minutes. You can check it again at 3:40 pm.';
    const env = makeEnv({ ogm_eqa_check: [{ xhr: { status: 429, responseJSON: { success: false, data: { limited: true, message: msg } } } }] });
    const a = makeCell(42, 'A');
    await env.click(a);
    check(a.status.textVal === msg && a.status.cls.has('is-error') && a.btn.attrs['aria-disabled'] === undefined && env.acts().join() === 'ogm_eqa_check', 'limit: the message in the cell, nothing sent, the button again', [a.status.textVal, env.acts()]);
  }
  {
    const env = makeEnv({ ogm_eqa_check: [{ done: { success: false, data: { message: 'Add an OpenAI API key in Copydesk → Settings first.' } } }] });
    const a = makeCell(42, 'A');
    await env.click(a);
    check(a.status.textVal === 'Add an OpenAI API key in Copydesk → Settings first.', 'a start refused (no key, password, budget…): its message', a.status.textVal);
  }
  {
    // 2.10.1 review: a 409 on the part — another editor's Check of the post a
    // moment later is the newer check, and runs the same typos — waits for
    // its result with status checks, rather than saying "expired".
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [{ xhr: { status: 409, responseJSON: { success: false, data: { message: 'This check has expired — click Check this post again.' } } } }], ogm_eqa_check_status: [STATUS(true), STATUS(false)] });
    const a = makeCell(42, 'A');
    await env.click(a);
    check(a.status.textVal === 'Still checking…' && !a.status.cls.has('is-error') && !a.col.replacedBy, 'a part superseded (409): "Still checking…", not an error', a.status.textVal);
    await env.run(6000);
    check(a.col.replacedBy && a.col.replacedBy.attrs.html === FIX2 && env.acts().filter((x) => x === 'ogm_eqa_check_status').length === 2, 'a part superseded: the newer check\'s result, from status checks', env.acts());
  }
  {
    // …and when that newer check never ran (its page closed): nothing stored,
    // the status reply's cell still offers Check — said, and Check again.
    const UNCHECKED = '<span class="ogm-eqa-col" data-post-id="42" data-title="A"><button type="button" class="button button-small ogm-eqa-col-check">Check</button><span class="ogm-eqa-col-status"></span></span>';
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [{ xhr: { status: 409, responseJSON: { success: false, data: { message: 'x' } } } }], ogm_eqa_check_status: [{ done: { success: true, data: { typos: { pending: false }, cell: UNCHECKED, cell_text: '' } } }] });
    const a = makeCell(42, 'A');
    await env.click(a);
    await env.run(3000);
    check(a.status.textVal === 'Not checked — click Check to try again.' && a.btn.attrs['aria-disabled'] === undefined && !a.col.replacedBy, 'a reply whose cell is still unchecked: said, the button again', [a.status.textVal, a.btn.attrs]);
    check(env.spoken.slice(-1)[0] === 'A: Not checked — click Check to try again.', 'and announced', env.spoken);
  }
  {
    const env = makeEnv({ ogm_eqa_check: [{ xhr: { status: 400, responseText: '-1' } }] });
    const a = makeCell(42, 'A');
    await env.click(a);
    check(a.status.textVal === 'Your session expired. Reload the page and try again.', 'an expired session: says so', a.status.textVal);
  }
  {
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [{ done: { success: true, data: { status: 'clean' } } }] });
    const a = makeCell(42, 'A');
    await env.click(a);
    check(a.status.textVal === 'Checked — reload the page to see the result.' && !a.col.replacedBy, 'a reply with no cell: says to reload', a.status.textVal);
  }

  /* ---- one at a time ---- */
  {
    const env = makeEnv({ ogm_eqa_check: [START('run'), START('run')], ogm_eqa_check_typos: [{ hold: true }, PART()] });
    const a = makeCell(42, 'A'), b = makeCell(43, 'B');
    await env.click(a);
    await env.click(b);
    check(b.status.textVal === 'Waiting…' && b.btn.attrs['aria-disabled'] === 'true', 'a second click while one runs: "Waiting…"', b.status.textVal);
    check(env.acts().join() === 'ogm_eqa_check,ogm_eqa_check_typos', 'nothing sent for it yet', env.acts());
    await env.click(a);
    check(env.acts().length === 2, 'a click on a button already running: nothing', env.acts());
    await env.click(b);
    check(env.acts().length === 2, 'a click on a button waiting: nothing');
    await env.release('ogm_eqa_check_typos', PART());
    check(a.col.replacedBy && b.status.textVal === 'Checking…', 'the first ends, the second starts', b.status.textVal);
    check(env.acts().join() === 'ogm_eqa_check,ogm_eqa_check_typos,ogm_eqa_check,ogm_eqa_check_typos' && String(env.calls[2].post_id) === '43', 'its own start and part, after the first', env.acts());
    check(b.col.replacedBy, 'and its cell replaced too');
  }
  {
    // A refusal ends the turn too: the next waiting check goes.
    const env = makeEnv({ ogm_eqa_check: [{ hold: true }, START('reuse', { cell: FIX2 })] });
    const a = makeCell(42, 'A'), b = makeCell(43, 'B');
    await env.click(a);
    await env.click(b);
    await env.release('ogm_eqa_check', { xhr: { status: 429, responseJSON: { success: false, data: { limited: true, message: 'Limit.' } } } });
    check(a.status.textVal === 'Limit.' && b.col.replacedBy, 'a refusal ends its turn: the next check goes', [a.status.textVal, env.acts()]);
    // …and the refused button can be pressed again.
    env.calls.length = 0;
    await env.click(a);
    check(env.acts().join() === 'ogm_eqa_check', 'the refused button: a new start', env.acts());
  }

  /* ---- Quick Edit redraws a row while its check waits or runs (2.10.1 review) ---- */
  {
    // Running: the result goes to the row on the page, not the removed one.
    const env = makeEnv({ ogm_eqa_check: [START('run')], ogm_eqa_check_typos: [{ hold: true }] });
    const a = makeCell(42, 'Old title');
    DOC.activeElement = a.btn;
    await env.click(a);
    const a2 = quickEdit(a, 'New title');
    check(DOC.activeElement === DOC.body, 'quick edit: the old row gone (focus with it)');
    await env.click(a2);
    check(env.acts().join() === 'ogm_eqa_check,ogm_eqa_check_typos' && a2.btn.attrs['aria-disabled'] === 'true' && a2.status.textVal === 'Checking…', 'quick edit: Check on the redrawn row joins the running check — nothing new sent', [env.acts(), a2.status.textVal]);
    await env.release('ogm_eqa_check_typos', PART());
    check(a2.col.replacedBy && a2.col.replacedBy.attrs.html === FIX2, 'quick edit: the result replaces the redrawn row\'s cell', a2.col.replacedBy && a2.col.replacedBy.attrs);
    check(env.spoken.slice(-1)[0] === 'New title: 2 to fix', 'quick edit: announced with the row\'s new title', env.spoken);
    check(DOC.activeElement === a2.col.replacedBy, 'quick edit: focus, lost with the old row, goes to the new cell');
  }
  {
    // Waiting: its turn starts on the redrawn row.
    const env = makeEnv({ ogm_eqa_check: [START('run'), START('run')], ogm_eqa_check_typos: [{ hold: true }, { hold: true }] });
    const a = makeCell(42, 'A'), b = makeCell(43, 'B');
    await env.click(a);
    await env.click(b);
    const b2 = quickEdit(b);
    check(b2.status.textVal === '' && b2.btn.attrs['aria-disabled'] === undefined, 'quick edit while waiting: the server\'s new row offers Check');
    await env.click(b2);
    check(b2.status.textVal === 'Waiting…' && b2.btn.attrs['aria-disabled'] === 'true' && env.acts().length === 2, 'its Check joins the waiting check: "Waiting…", nothing sent', [b2.status.textVal, env.acts()]);
    await env.release('ogm_eqa_check_typos', PART());
    check(b2.status.textVal === 'Checking…' && env.acts().filter((x) => x === 'ogm_eqa_check').length === 2, 'then its turn, once — shown on the redrawn row', [b2.status.textVal, env.acts()]);
    await env.release('ogm_eqa_check_typos', PART());
    check(b2.col.replacedBy && !b.col.replacedBy, 'its result on the redrawn row');
  }
  {
    // Redrawn while waiting and not clicked: when its turn comes, the redrawn
    // row's button goes off too, with "Checking…" — it doesn't look free.
    const env = makeEnv({ ogm_eqa_check: [START('run'), START('run')], ogm_eqa_check_typos: [{ hold: true }, { hold: true }] });
    const a = makeCell(42, 'A'), b = makeCell(43, 'B');
    await env.click(a);
    await env.click(b);
    const b2 = quickEdit(b);
    await env.release('ogm_eqa_check_typos', PART());
    check(b2.btn.attrs['aria-disabled'] === 'true' && b2.status.textVal === 'Checking…', 'redrawn while waiting, not clicked: its button off and "Checking…" on its turn', [b2.btn.attrs, b2.status.textVal]);
  }
  {
    // Stopped (a host kill): said on the redrawn row, whose Check works again.
    const env = makeEnv({ ogm_eqa_check: [START('run'), START('reuse', { cell: FIX2 })], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_release_lock: [{ done: { success: true } }] });
    const a = makeCell(42, 'A');
    await env.click(a);
    const a2 = quickEdit(a, 'A renamed');
    await env.release('ogm_eqa_check_typos', { xhr: { status: 502 } });
    check(/^Your server stopped/.test(a2.status.textVal) && a2.status.cls.has('is-error') && a2.btn.attrs['aria-disabled'] === undefined, 'stopped after a quick edit: said on the redrawn row, its button on', [a2.status.textVal, a2.btn.attrs]);
    check(/^A renamed: Your server stopped/.test(env.spoken.slice(-1)[0] || ''), 'stopped after a quick edit: spoken with the row\'s new title', env.spoken);
    await env.click(a2);
    check(env.acts().filter((x) => x === 'ogm_eqa_check').length === 2 && a2.col.replacedBy, 'and its Check starts a new check', env.acts());
  }

  /* ---- status checks give up after a while ---- */
  {
    const statuses = Array.from({ length: 205 }, () => STATUS(true));
    const env = makeEnv({ ogm_eqa_check: [START('attach')], ogm_eqa_check_status: statuses });
    const a = makeCell(42, 'A');
    await env.click(a);
    await env.run(3000 * 205);
    const n = env.acts().filter((x) => x === 'ogm_eqa_check_status').length;
    check(n === 199 && a.status.textVal === 'Still working — reload the page in a minute to see the result.' && a.btn.attrs['aria-disabled'] === undefined, 'a job that never ends: the status checks stop (as the box\'s), and say to reload', [n, a.status.textVal]);
  }

  console.log(`list_js_test: ${pass} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})();
