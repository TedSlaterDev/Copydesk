/**
 * ogm-eqa-admin.js (2.0.0; 2.1.0 adds Copy, the blanks line and the save
 * watch) — the Copydesk box — run for real against a small
 * jQuery stand-in with a fake clock:
 * - One click: a start request, then typos and notes as two requests sent
 *   side by side; each section fills in when its own part finishes.
 * - Reused / skipped parts send nothing; the per-post limit (429) shows a
 *   line and keeps the button off until the retry time.
 * - A proxy that gives up (timeout, 0, 503, 504, 524) or an OpenAI
 *   background job → free status checks until the result is stored; status
 *   never "finishes" a part whose own request is still open.
 * - A host kill (502) frees that part's lock with the check id; the other
 *   part is unaffected.
 * - A part still running when the page loads is picked up.
 * Run: node tests/unit/admin_js_test.js   (or bash tests/run.sh)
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

/* ---- A tiny DOM: elements with explicit find() maps, and collections. ---- */
const CHAIN = ['text', 'html', 'addClass', 'removeClass', 'toggleClass', 'prop', 'attr', 'removeAttr', 'data', 'each', 'find', 'closest', 'empty', 'append', 'val', 'css', 'trigger'];
class El {
  constructor(cls, attrs) {
    this.cls = new Set(cls ? [cls] : []); this.attrs = attrs || {}; this.map = {}; this.store = {};
    this.texts = []; this.htmlVal = ''; this.props = {}; this.propLog = []; this.parent = null;
  }
  get length() { return 1; }
  find(sel) { const v = this.map[sel]; return v ? (typeof v === 'function' ? v() : v) : new Coll([]); }
  closest(sel) { let p = this; while (p) { if (p.cls.has(sel.replace(/^\./, ''))) return p; p = p.parent; } return new Coll([]); }
  text(v) { if (v === undefined) return this.texts[this.texts.length - 1] || ''; this.texts.push(String(v)); return this; }
  html(v) { if (v === undefined) return this.htmlVal; this.htmlVal = v; return this; }
  attr(k, v) { if (v === undefined) return this.attrs[k]; this.attrs[k] = v; return this; }
  removeAttr(k) { delete this.attrs[k]; return this; }
  data(k, v) { if (v !== undefined) { this.store[k] = v; return this; } return k in this.store ? this.store[k] : this.attrs['data-' + k]; }
  prop(k, v) { if (v === undefined) return this.props[k]; this.props[k] = v; this.propLog.push([k, v]); return this; }
  addClass(c) { this.cls.add(c); return this; }
  removeClass(c) { this.cls.delete(c); return this; }
  toggleClass(c, on) { on ? this.cls.add(c) : this.cls.delete(c); return this; }
  hasClass(c) { return this.cls.has(c); }
  each(fn) { fn.call(this, 0, this); return this; }
  empty() { return this; } append() { return this; } val() { return ''; }
  css(k, v) { this.styles = this.styles || {}; if (v === undefined) return this.styles[k]; this.styles[k] = v; return this; }
  trigger(ev) { (this.triggered = this.triggered || []).push(ev); return this; }
  get() { return this; }
}
class Coll {
  constructor(els) { this.els = els; }
  get length() { return this.els.length; }
  each(fn) { this.els.forEach((e, i) => fn.call(e, i, e)); return this; }
}
for (const m of CHAIN) {
  if (Coll.prototype[m]) continue;
  Coll.prototype[m] = function (...a) {
    if (!this.els.length) return (m === 'text' || m === 'html' || m === 'attr' || m === 'data' || m === 'prop' || m === 'val') && a.length < (m === 'text' || m === 'html' || m === 'val' ? 1 : 2) ? undefined : this;
    const r = this.els.map((e) => e[m](...a));
    return r[0] === this.els[0] ? this : r[0];
  };
}
Coll.prototype.hasClass = function (c) { return this.els.some((e) => e.hasClass(c)); };
Coll.prototype.get = function (i) { return i === undefined ? this.els : this.els[i]; };

/**
 * A notes body that, like the browser, gets new elements each time its HTML
 * is set (2.6.1): a card's Copy button, then the "More suggestions" fold and
 * its summary. body.kids holds the current ones.
 */
function liveBody(sec) {
  const body = sec.bodyEl;
  const build = () => {
    const det = new El('ogm-eqa-more'), sum = new El('ogm-eqa-more-toggle'), copy = new El('ogm-eqa-copy');
    for (const el of [sum, copy]) { el.focused = 0; el.focus = function () { this.focused++; DOC.activeElement = this; }; }
    body.map['details.ogm-eqa-more'] = det;
    body.map['summary, button, a[href]'] = new Coll([copy, sum]);
    body.kids = { det, sum, copy };
  };
  const set = body.html.bind(body);
  body.html = function (v) { if (v === undefined) return set(); set(v); build(); return this; };
  build();
  return body;
}

/** The box as render_meta_box prints it. parts: which sections exist; pending: sections with data-pending. */
function makeBox(opts) {
  opts = opts || {};
  const parts = opts.parts || ['typos', 'notes'];
  const box = new El('ogm-eqa-box', Object.assign({ 'data-post-id': 42 }, opts.usual !== undefined ? { 'data-usual': typeof opts.usual === 'string' ? opts.usual : JSON.stringify(opts.usual) } : {}));
  const btn = new El('ogm-eqa-check', opts.retryIn ? { 'data-retry-in': String(opts.retryIn) } : {});
  if (opts.retryIn) btn.props.disabled = true;
  // 2.7.1: the progress bar (in place of the spinner; page.spin is the bar)
  const spin = new El('ogm-eqa-progress');
  spin.props.hidden = true;
  const track = new El('ogm-eqa-progress-track', { role: 'progressbar', 'aria-valuenow': '0' });
  const fill = new El('ogm-eqa-progress-fill');
  const note = new El('ogm-eqa-progress-note');
  const status = new El('ogm-eqa-status');
  const limit = new El('ogm-eqa-limit');
  limit.props.hidden = !opts.retryIn;
  const blanks = new El('ogm-eqa-blanks');
  blanks.props.hidden = true;
  // 2.8.0: the row with "Check the saved version anyway", hidden until a click is held.
  const anywayRow = new El('ogm-eqa-anyway-row');
  anywayRow.props.hidden = true;
  const anyway = new El('ogm-eqa-anyway');
  anyway.parent = anywayRow;
  if (opts.autosaveSaves) box.attrs['data-autosave-saves'] = '1';
  if (opts.retryIn) limit.texts.push(opts.limitText || 'This post was checked 3 times in the last 20 minutes. You can check it again at 3:40 pm.');
  const secs = {};
  for (const p of parts) {
    const s = new El('ogm-eqa-section', Object.assign({ 'data-part': p }, (opts.pending || []).includes(p) ? { 'data-pending': '1' } : {},
      opts.since && opts.since[p] !== undefined ? { 'data-since': String(opts.since[p]) } : {}));
    s.parent = box;
    s.statusEl = new El('ogm-eqa-section-status'); s.bodyEl = new El('ogm-eqa-section-body'); s.doneEl = new El('ogm-eqa-section-done');
    s.badgeEl = new El('ogm-eqa-section-badge'); s.map['.ogm-eqa-section-badge'] = s.badgeEl; // 2.6.0: the pill in the title
    s.bodyEl.htmlVal = '<p class="ogm-eqa-empty">Not checked yet.</p>';
    s.map['.ogm-eqa-section-status'] = s.statusEl; s.map['.ogm-eqa-section-body'] = s.bodyEl; s.map['.ogm-eqa-section-done'] = s.doneEl;
    s.statusEl.parent = s;
    if (p === 'videos') { // 2.13.0: its own button, spinner and held row
      s.btn = new El('ogm-eqa-find-videos', opts.videosRetry ? { 'data-retry-in': String(opts.videosRetry) } : {});
      if (opts.videosRetry) s.btn.props.disabled = true;
      s.spin = new El('spinner'); s.heldRow = new El('ogm-eqa-videos-anyway-row'); s.heldRow.props.hidden = true;
      s.held = new El('ogm-eqa-videos-anyway'); s.btn.parent = s; s.held.parent = s;
      s.lim = new El('ogm-eqa-videos-limit'); s.lim.props.hidden = !opts.videosRetry;
      s.map['.ogm-eqa-videos-limit'] = s.lim; s.heldRow.map['.ogm-eqa-videos-anyway'] = s.held;
      // As in a browser: focus on something that goes off or away falls to the page.
      for (const el of [s.btn, s.held, s.lim]) el.focus = function () { if (!this.props.disabled && !this.props.hidden) DOC.activeElement = this; };
      const drop = (el, key, holder) => { const set = holder.prop.bind(holder); holder.prop = function (k, v) { const r = set(k, v); if (k === key && v && DOC.activeElement === el) DOC.activeElement = DOC.body; return r; }; };
      drop(s.btn, 'disabled', s.btn); drop(s.held, 'hidden', s.heldRow); drop(s.lim, 'hidden', s.lim);
      s.map['.ogm-eqa-find-videos'] = s.btn; s.map['.spinner'] = s.spin; s.map['.ogm-eqa-videos-anyway-row'] = s.heldRow;
    }
    secs[p] = s;
    box.map['.ogm-eqa-section[data-part="' + p + '"]'] = s;
  }
  for (const e of [btn, spin, track, fill, note, status, limit, blanks, anywayRow]) e.parent = box;
  Object.assign(box.map, {
    '.ogm-eqa-check': btn, '.ogm-eqa-status': status, '.ogm-eqa-limit': limit, '.ogm-eqa-blanks': blanks, '.ogm-eqa-anyway-row': anywayRow,
    '.ogm-eqa-progress': spin, '.ogm-eqa-progress-track': track, '.ogm-eqa-progress-fill': fill, '.ogm-eqa-progress-note': note,
    '.ogm-eqa-section-status': () => new Coll(Object.values(secs).map((s) => s.statusEl)),
    '.ogm-eqa-section[data-pending="1"]': () => new Coll(Object.values(secs).filter((s) => s.attrs['data-pending'] === '1')),
  });
  return { box, btn, spin, track, fill, note, status, limit, blanks, secs, anywayRow, anyway };
}

/**
 * A note with suggested wording, as render_notes_html prints it: the Copy
 * button inside the wording (a 2.1–2.4 note), or with head = true in the
 * note's top line (2.6.0's paragraphs to add).
 */
function makeWording(page, text, head) {
  const note = new El('ogm-eqa-note');
  const top = new El('ogm-eqa-note-head');
  const wrap = new El('ogm-eqa-note-wording');
  const textEl = new El('ogm-eqa-note-wording-text');
  const btn = new El('ogm-eqa-copy', { 'aria-label': 'Copy suggested wording' });
  textEl.texts.push(text); btn.texts.push('Copy');
  note.map['.ogm-eqa-note-wording-text'] = textEl;
  wrap.map['.ogm-eqa-note-wording-text'] = textEl;
  note.parent = page.secs.notes; top.parent = note; wrap.parent = note; textEl.parent = wrap;
  btn.parent = head ? top : wrap;
  return { note, wrap, textEl, btn };
}

/* ---- jQuery stand-in. Replies are queued per action; { hold: true } waits for release(). ---- */
function makeEnv(replies, boxOpts, win, extra) {
  extra = extra || {};
  for (const k of Object.keys(DOC)) delete DOC[k];
  Object.assign(DOC, extra.doc || {});
  const page = makeBox(boxOpts);
  const handlers = {};
  const calls = [];
  const held = [];
  const clock = { now: 1_800_000_000_000, timers: [], seq: 0 };
  const doc = { on(ev, sel, fn) { if (typeof sel === 'function') { fn = sel; sel = ''; } handlers[ev + ' ' + sel] = fn; return doc; } };
  function $(x) {
    if (typeof x === 'function') { x($); return; }
    if (x === DOC) return doc;
    if (x instanceof El || x instanceof Coll) return x;
    if (x === '.ogm-eqa-box') return new Coll([page.box]);
    // 2.8.0: the classic editor's form, title and text (extra.classic: {title, content}).
    const cl = extra.classic;
    if (cl && x === 'form#post textarea#content') return new Coll([new El('content')]);
    if (cl && x === '#title') return { val: () => cl.title };
    if (cl && x === '#content') return { val: () => cl.content };
    if (x === '.ogm-eqa-box[data-autosave-saves="1"]') return new Coll(page.box.attrs['data-autosave-saves'] === '1' ? [page.box] : []);
    return new Coll([]);
  }
  $.trim = (s) => String(s == null ? '' : s).trim();
  $.inArray = (v, a) => a.indexOf(v);
  $.isArray = Array.isArray;
  $.isEmptyObject = (o) => Object.keys(o).length === 0;
  $.extend = (...a) => Object.assign(...a);
  $.each = (o, fn) => {
    if (Array.isArray(o)) { for (let i = 0; i < o.length; i++) if (fn.call(o[i], i, o[i]) === false) break; }
    else { for (const k of Object.keys(o)) if (fn.call(o[k], k, o[k]) === false) break; }
    return o;
  };
  function deferred() {
    return { done(cb) { this.d = cb; return this; }, fail(cb) { this.f = cb; return this; }, always(cb) { this.a = cb; return this; } };
  }
  function settle(d, reply) {
    if (reply.done !== undefined) { d.d && d.d(reply.done); }
    else { d.f && d.f(reply.xhr || {}, reply.textStatus || 'error'); }
    d.a && d.a();
  }
  $.ajax = (o) => {
    const data = o.data;
    calls.push(Object.assign({ _timeout: o.timeout }, data));
    const q = replies[data.action] || [];
    const reply = q.shift() || { xhr: { status: 500, responseText: 'no reply scripted' } };
    const d = deferred();
    if (reply.hold) held.push({ action: data.action, d });
    else queueMicrotask(() => settle(d, reply));
    return d;
  };
  $.post = (url, data) => $.ajax({ url, data });
  const sandbox = {
    jQuery: $, document: DOC, console,
    OGM_EQA: { ajax_url: '/ajax', check_nonce: 'cn', refresh_nonce: 'rn' },
    Date: { now: () => clock.now },
    setTimeout: (fn, ms) => { const id = ++clock.seq; clock.timers.push({ id, at: clock.now + (ms || 0), fn }); return id; },
    clearTimeout: (id) => { clock.timers = clock.timers.filter((t) => t.id !== id); },
  };
  if (win) sandbox.window = win, sandbox.wp = win.wp;
  if (extra.navigator) sandbox.navigator = extra.navigator;
  vm.runInNewContext(SRC, sandbox);
  const flush = () => new Promise((r) => setImmediate(r));
  const env = {
    page, handlers, calls, held, clock,
    posts: () => calls.map((c) => c.action),
    async click() { handlers['click .ogm-eqa-check'].call(page.btn, { preventDefault() {} }); await flush(); },
    // 2.8.0: "Check the saved version anyway", Write new notes, and document events.
    async anyway() { handlers['click .ogm-eqa-anyway'].call(page.anyway, { preventDefault() {} }); await flush(); },
    async newNotes() { const b = new El('ogm-eqa-new-notes'); b.parent = page.secs.notes; handlers['click .ogm-eqa-new-notes'].call(b, { preventDefault() {} }); await flush(); },
    fire(ev, ...args) { const h = handlers[ev + ' ']; if (h) h({ type: ev }, ...args); },
    async release(action, reply) {
      const i = held.findIndex((h) => h.action === action);
      const h = held.splice(i, 1)[0];
      settle(h.d, reply); await flush();
    },
    /** Advance the fake clock by ms, running timers as they come due. */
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
    async copy(w) { handlers['click .ogm-eqa-copy'].call(w.btn, { preventDefault() {} }); await flush(); await flush(); },
    say: (p) => page.secs[p].statusEl.text(),
    body: (p) => page.secs[p].bodyEl.html(),
    badge: (p) => page.secs[p].badgeEl.html(),
  };
  return env;
}
const DOC = {};

const ID = 'a'.repeat(32);
const START = (parts, extra) => ({ done: { success: true, data: Object.assign({ check_id: ID, parts, messages: {}, state: { limit: { limited: false, used: 1, max: 3 } } }, extra || {}) } });
const TYPOS = { done: { success: true, data: { status: 'issues', issues: 2, badge: '<span class="ogm-eqa-badge ogm-eqa-badge-bad">2 to fix</span>', html: '<span>2 to fix</span><ol></ol>' } } };
const NOTES = { done: { success: true, data: { status: 'done', count: 3, html: '<ul class="ogm-eqa-notes"></ul>' } } };
const WORKING_T = 'Checking typos and grammar…';
const WORKING_N = 'Writing notes… this can take up to a minute.';

(async () => {
  /* ============================================== a full, normal check === */
  let e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_check_notes: [{ hold: true }] });
  check(e.page.btn.prop('disabled') === false && e.page.limit.prop('hidden') === true, 'load: button on, no limit line');
  await e.click();
  check(JSON.stringify(e.posts()) === JSON.stringify(['ogm_eqa_check', 'ogm_eqa_check_typos', 'ogm_eqa_check_notes']), 'click: start, then both parts sent side by side (neither waits for the other)', e.posts());
  const [st, tp, np] = e.calls;
  check(st.nonce === 'cn' && st.post_id === 42 && st.check_id === undefined, 'start: nonce + post id');
  check(tp.check_id === ID && np.check_id === ID && tp.nonce === 'cn' && tp.post_id === 42, 'parts: carry the check id');
  check(tp._timeout === 210000 && np._timeout === 210000 && st._timeout === 30000, 'parts wait long enough for a direct request; start 30 s');
  check(e.say('typos') === WORKING_T && e.say('notes') === WORKING_N && e.page.secs.typos.hasClass('is-running') && e.page.btn.prop('disabled') === true && e.page.spin.hasClass('is-active'), 'while running: both sections say so; button off, the progress bar on');
  await e.release('ogm_eqa_check_notes', NOTES);
  check(e.body('notes').indexOf('ogm-eqa-notes') !== -1 && e.say('notes') === '' && !e.page.secs.notes.hasClass('is-running'), 'notes finished first: shown at once');
  check(e.say('typos') === WORKING_T && e.page.btn.prop('disabled') === true, '…while typos are still running (button stays off)');
  await e.release('ogm_eqa_check_typos', TYPOS);
  check(e.body('typos').indexOf('2 to fix') !== -1 && e.page.btn.prop('disabled') === false && !e.page.spin.hasClass('is-active'), 'both done: button back, the progress bar off');
  check(e.badge('typos') === TYPOS.done.data.badge && e.badge('notes') === '', 'both done (2.6.0): the typos pill set in its title; a reply without one leaves the notes title alone', [e.badge('typos'), e.badge('notes')]);
  await e.run(60000);
  check(e.posts().length === 3, 'nothing polled once both parts answered', e.posts());

  /* =================== 2.7.0: the editor's marks follow the fixes === */
  {
    const seen = [];
    let em;
    em = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_check_notes: [{ hold: true }] },
      undefined, { OGM_EQA_MARKS: { refresh() { seen.push(em.body('typos')); } } });
    await em.click();
    await em.release('ogm_eqa_check_notes', NOTES);
    check(seen.length === 0, '2.7.0: notes arriving leave the marks alone', seen);
    await em.release('ogm_eqa_check_typos', TYPOS);
    check(seen.length === 1 && seen[0] === TYPOS.done.data.html, '2.7.0: the marks are redrawn once, after the new fixes are in the box', seen);
    em = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [TYPOS] }, undefined, { OGM_EQA_MARKS: { refresh() { throw new Error('boom'); } } });
    await em.click();
    check(em.body('typos') === TYPOS.done.data.html && em.badge('typos') === TYPOS.done.data.badge && em.page.btn.prop('disabled') === false, '2.7.0: a failing marks script can\'t stop the box showing the result');
  }

  // Clicking again while a check is running does nothing.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' }), START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_check_notes: [{ hold: true }] });
  await e.click();
  e.page.btn.props.disabled = false; // even if the button were somehow on
  await e.click();
  check(e.posts().filter((a) => a === 'ogm_eqa_check').length === 1, 'a second click mid-check starts nothing');

  // The start request is in flight: a second click is ignored too.
  e = makeEnv({ ogm_eqa_check: [{ hold: true }] });
  await e.click();
  e.page.btn.props.disabled = false;
  await e.click();
  check(e.posts().length === 1, 'a second click while the start request is open starts nothing');

  /* ============================================= reuse / off / short === */
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' }, { state: { typos: { status: 'clean', html: '<span>Clean</span>' }, limit: null } })], ogm_eqa_check_notes: [NOTES] });
  await e.click();
  check(JSON.stringify(e.posts()) === JSON.stringify(['ogm_eqa_check', 'ogm_eqa_check_notes']), 'typos reused: no typos request', e.posts());
  check(e.body('typos') === '<span>Clean</span>' && e.say('typos') === 'Unchanged since the last check — no new request needed.', 'typos reused: the stored result, and why nothing was sent');
  check(e.body('notes').indexOf('ogm-eqa-notes') !== -1 && e.page.btn.prop('disabled') === false, 'notes ran alongside');

  e = makeEnv({ ogm_eqa_check: [{ done: { success: true, data: { check_id: '', parts: { typos: 'reuse', notes: 'off' }, messages: {}, state: { typos: { html: '<span>Clean</span>' }, notes: null } } } }] }, { parts: ['typos'] });
  await e.click();
  check(e.posts().length === 1 && e.body('typos') === '<span>Clean</span>' && e.page.btn.prop('disabled') === false && !e.page.spin.hasClass('is-active'), 'notes off, typos reused: nothing sent, button back at once');

  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'short' }, { messages: { notes: 'There isn’t enough here to review yet.' } })], ogm_eqa_check_typos: [TYPOS] });
  await e.click();
  check(e.say('notes') === 'There isn’t enough here to review yet.' && !e.page.secs.notes.statusEl.hasClass('is-error') && e.posts().length === 2, 'short post: the reason under Notes, no notes request');

  /* ===================================== 2.12.0: Reader connection === */
  {
    const READ = { badge: '<span class="ogm-eqa-badge ogm-eqa-badge-tone">Cooler than Heartfelt</span>', html: '<p>Why</p>', text: 'Reader connection: cooler than Heartfelt, 2 suggestions.' };
    const NOTES_C = { done: { success: true, data: { status: 'done', count: 3, html: '<ul class="ogm-eqa-notes"></ul>', connection: READ } } };
    const PARTS = { parts: ['typos', 'connection', 'notes'] };
    // The menu, as a <select> with a value; one per box.
    const menu = (env, saved) => {
      const m = new El('ogm-eqa-connection-level', { 'data-saved': saved || '0' });
      m.value = saved || '0'; m.parent = env.page.secs.connection;
      env.page.secs.connection.map['.ogm-eqa-connection-level'] = m;
      m.val = function (v) { if (v === undefined) return this.value; this.value = v; return this; };
      env.choose = async (v) => { m.value = v; env.handlers['change .ogm-eqa-connection-level'].call(m); await new Promise((r) => setImmediate(r)); };
      return m;
    };
    const SAVED = (level, conn) => ({ done: { success: true, data: { level, connection: conn || { badge: '', html: '<p>level ' + level + '</p>', text: '' } } } });

    // It fills in from the notes' reply, and sends nothing of its own.
    let c = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [TYPOS], ogm_eqa_check_notes: [{ hold: true }] }, PARTS);
    await c.click();
    check(c.say('connection') === 'Comes with Editor’s Notes…' && c.page.secs.connection.hasClass('is-running'), '2.12.0: while the notes are written, the section says it comes with them', c.say('connection'));
    await c.release('ogm_eqa_check_notes', NOTES_C);
    check(c.badge('connection') === READ.badge && c.body('connection') === READ.html && c.say('connection') === '' && !c.page.secs.connection.hasClass('is-running'), '2.12.0: the notes\' reply fills it in');
    check(c.page.secs.notes.doneEl.text() === 'Editor’s Notes: 3 notes. Reader connection: cooler than Heartfelt, 2 suggestions.', '2.12.0: read aloud once, with the notes', c.page.secs.notes.doneEl.text());
    check(c.posts().length === 3, '2.12.0: no request of its own', c.posts());

    // The notes request fails: the old reading stays, the section stops waiting.
    c = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [{ done: { success: false, data: { message: 'Nope.' } } }] }, PARTS);
    await c.click();
    check(c.say('connection') === 'Not read this time — see Editor’s Notes below.' && !c.page.secs.connection.hasClass('is-running') && c.say('notes') === 'Nope.', '2.12.1: a failed notes request says so where the reading would be', c.say('connection'));
    c = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' }), START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [{ done: { success: true, data: { status: 'error', html: '<p>bad</p>' } } }, NOTES_C] }, PARTS);
    await c.click();
    check(c.say('connection') === 'Not read this time — see Editor’s Notes below.', '2.12.1: …and when the AI returned an error', c.say('connection'));
    await c.click();
    check(c.say('connection') === '' && c.badge('connection') === READ.badge, '2.12.1: …and the next check that works clears it', c.say('connection'));

    // Write new notes refused by the limit: said by the button that was clicked.
    for (const [part, other] of [['connection', 'notes'], ['notes', 'connection']]) {
      c = makeEnv({ ogm_eqa_check: [{ xhr: { status: 429, responseJSON: { data: { limited: true, message: 'Checked 3 times.' } } } }] }, PARTS);
      const nb = new El('ogm-eqa-new-notes'); nb.parent = c.page.secs[part];
      c.handlers['click .ogm-eqa-new-notes'].call(nb, { preventDefault() {} });
      await c.run(2);
      check(c.calls[0].notes === 'new' && c.say(part) === 'Checked 3 times.' && c.say(other) === '', '2.12.1: the limit\'s refusal shows in ' + part + ', where the button is', [c.say(part), c.say(other)]);
    }

    // Off in Settings: no section, and the notes' reply has none.
    c = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [TYPOS], ogm_eqa_check_notes: [NOTES_C] });
    await c.click();
    check(c.body('notes').indexOf('ogm-eqa-notes') !== -1 && c.page.btn.prop('disabled') === false, '2.12.0: a box without the section is fine');

    // The menu saves as it's changed.
    c = makeEnv({ ogm_eqa_connection: [{ hold: true }] }, PARTS);
    let m = menu(c);
    await c.choose('2');
    check(c.calls[0].action === 'ogm_eqa_connection' && c.calls[0].level === '2' && c.calls[0].post_id === 42 && c.calls[0].nonce === 'cn' && c.say('connection') === 'Saving…', 'menu: saved at once, and says so', c.calls[0]);
    await c.release('ogm_eqa_connection', SAVED(2));
    check(c.say('connection') === 'Saved.' && c.body('connection') === '<p>level 2</p>' && m.attr('data-saved') === '2' && c.posts().length === 1, 'menu: saved, the section redrawn for the new level');

    // Quick choices (arrow keys): one request at a time, the newest last, the ones between skipped.
    c = makeEnv({ ogm_eqa_connection: [{ hold: true }, { hold: true }] }, PARTS);
    m = menu(c);
    await c.choose('1'); await c.choose('2'); await c.choose('3');
    check(c.posts().length === 1, 'menu: the second choice waits for the first to be saved', c.posts());
    await c.release('ogm_eqa_connection', SAVED(1));
    check(c.calls.length === 2 && c.calls[1].level === '3' && c.say('connection') === 'Saving…', 'menu: then the newest is saved', c.calls.map((x) => x.level));
    await c.release('ogm_eqa_connection', SAVED(3));
    check(c.say('connection') === 'Saved.' && c.calls.length === 2 && m.attr('data-saved') === '3', 'menu: ends on the last choice');
    // …and back to the one being saved: nothing more to send.
    c = makeEnv({ ogm_eqa_connection: [{ hold: true }] }, PARTS);
    m = menu(c);
    await c.choose('1'); await c.choose('2'); await c.choose('1');
    await c.release('ogm_eqa_connection', SAVED(1));
    check(c.calls.length === 1 && c.say('connection') === 'Saved.', 'menu: changed away and back while saving — one request');

    // A check clicked while it saves starts once it's saved.
    c = makeEnv({ ogm_eqa_connection: [{ hold: true }], ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [TYPOS], ogm_eqa_check_notes: [NOTES_C] }, PARTS);
    menu(c);
    await c.choose('5'); await c.click();
    check(JSON.stringify(c.posts()) === '["ogm_eqa_connection"]', 'menu + Check this post: the check waits', c.posts());
    await c.release('ogm_eqa_connection', SAVED(5));
    await c.run(10);
    check(JSON.stringify(c.posts()) === '["ogm_eqa_connection","ogm_eqa_check","ogm_eqa_check_typos","ogm_eqa_check_notes"]', 'menu + Check this post: …and starts by itself', c.posts());

    // Not saved: back to the stored choice, and the check that waited isn't started for the wrong level.
    for (const [bad, want] of [[{ xhr: { status: 500, responseJSON: { data: { message: 'Copydesk couldn’t save this. Please try again.' } } } }, 'Copydesk couldn’t save this. Please try again.'],
      [{ xhr: { status: 0 } }, 'Could not reach the server, so this may not have been saved. Reload the page to see the level this post has.'], [{ done: { success: false, data: {} } }, 'Not saved. Please choose it again.']]) {
      c = makeEnv({ ogm_eqa_connection: [{ hold: true }] }, PARTS);
      m = menu(c, '3');
      await c.choose('5'); await c.click();
      await c.release('ogm_eqa_connection', bad);
      check(m.val() === '3' && c.say('connection') === want && c.page.secs.connection.statusEl.hasClass('is-error') && !c.posts().includes('ogm_eqa_check'), 'menu, not saved: the menu goes back to the stored level, says why, no check started', [m.val(), c.say('connection')]);
    }

    // 2.12.1: no answer to the save — a free status check says which level is stored.
    const ST = (own) => ({ done: { success: true, data: { pending: false, notes: { connection: { own, badge: '', html: '<p>stored ' + own + '</p>', text: '', next: '' } } } } });
    c = makeEnv({ ogm_eqa_connection: [{ xhr: { status: 504 } }], ogm_eqa_check_status: [ST(5)] }, PARTS);
    m = menu(c, '3');
    await c.choose('5');
    check(m.val() === '5' && m.attr('data-saved') === '5' && c.say('connection') === 'Saved.' && c.body('connection') === '<p>stored 5</p>', '2.12.1: no answer, but it was stored: saved after all', [m.val(), c.say('connection')]);
    c = makeEnv({ ogm_eqa_connection: [{ hold: true }], ogm_eqa_check_status: [ST(3)] }, PARTS);
    m = menu(c, '3');
    await c.choose('5'); await c.click();
    await c.release('ogm_eqa_connection', { xhr: { status: 0 }, textStatus: 'timeout' });
    check(m.val() === '3' && c.say('connection') === 'Could not reach the server, so this wasn’t saved. Please choose it again.' && !c.posts().includes('ogm_eqa_check'), '2.12.1: no answer, and it wasn\'t stored: back to the stored level', [m.val(), c.say('connection')]);

    // 2.12.1: the menu follows the stored level (another tab changed it).
    const WITH = (own) => ({ done: { success: true, data: { status: 'done', count: 3, html: '<ul></ul>', connection: Object.assign({ own, next: '' }, READ) } } });
    c = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [WITH(5)] }, PARTS);
    m = menu(c);
    await c.click();
    check(m.val() === '5' && m.attr('data-saved') === '5', '2.12.1: a reply with another stored level moves the menu to it', m.val());
    // …but a reply already on its way when a level is saved here doesn't undo it.
    c = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [{ hold: true }], ogm_eqa_connection: [SAVED(2)] }, PARTS);
    m = menu(c);
    await c.click(); await c.choose('2');
    await c.release('ogm_eqa_check_notes', WITH(0));
    check(m.val() === '2' && m.attr('data-saved') === '2', '2.12.1: …a choice just saved here stays', m.val());

    // …and a choice made here but not saved yet isn't overwritten.
    c = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [{ hold: true }] }, PARTS);
    m = menu(c);
    await c.click(); m.value = '1';
    await c.release('ogm_eqa_check_notes', WITH(5));
    check(m.val() === '1' && m.attr('data-saved') === '0', '2.12.1: …nor does it replace a choice not saved yet', m.val());

    // 2.12.1: what to do next is said after "Saved."
    c = makeEnv({ ogm_eqa_connection: [SAVED(2, { own: 2, badge: '', html: '<p>x</p>', text: '', next: 'Write new notes to have it read for Restrained.' })] }, PARTS);
    menu(c);
    await c.choose('2');
    check(c.say('connection') === 'Saved.' && c.page.secs.connection.doneEl.text() === 'Write new notes to have it read for Restrained.', '2.12.1: the next step is read aloud after a save', c.page.secs.connection.doneEl.text());

    // Changed while the notes are being written: for the next check.
    c = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [{ hold: true }], ogm_eqa_connection: [SAVED(1)] }, PARTS);
    menu(c);
    await c.click(); await c.choose('1');
    check(c.say('connection') === 'Saved for the next check.', 'menu, mid-check: says it\'s for the next one', c.say('connection'));

    // Focus on Copy when the section redraws with Write new notes above it: Copy keeps it.
    c = makeEnv({ ogm_eqa_connection: [SAVED(2), SAVED(2)] }, PARTS);
    menu(c);
    const btn = (cls) => { const b = new El(cls); b.className = cls; b.focused = 0; b.focus = function () { this.focused++; DOC.activeElement = this; }; return b; };
    const old = btn('button ogm-eqa-copy'), redo = btn('button ogm-eqa-new-notes'), copy = btn('button ogm-eqa-copy');
    const cb = c.page.secs.connection.bodyEl, setHtml = cb.html.bind(cb);
    let next = [redo, copy];
    const title = btn('ogm-eqa-section-title'); c.page.secs.connection.map['.ogm-eqa-section-title'] = new Coll([title]);
    cb.map['summary, button, a[href]'] = new Coll([old]);
    cb.html = function (v) { if (v !== undefined) this.map['summary, button, a[href]'] = new Coll(next); return setHtml(v); };
    DOC.activeElement = old;
    await c.choose('2');
    check(copy.focused === 1 && redo.focused === 0, 'redraw: focus goes back to the same kind of control, not the one now in its place', [copy.focused, redo.focused]);
    cb.map['summary, button, a[href]'] = new Coll([old]); DOC.activeElement = old; next = [redo];
    await c.choose('0');
    check(redo.focused === 0, 'redraw: with Copy gone, focus never lands on Write new notes');
    check(title.focused === 1 && title.attrs.tabindex === '-1', '2.12.1: redraw: …it goes to the section\'s title, not the page', title.focused);

    // Copy on a sample line reports in its own section.
    c = makeEnv({}, PARTS, undefined, { navigator: { clipboard: { writeText: () => Promise.resolve() } } });
    const w = makeWording(c.page, 'Ray may drive over anyway.');
    w.note.parent = c.page.secs.connection; w.btn.attrs['data-copy'] = 'Ray may drive over anyway.';
    await c.copy(w);
    check(c.say('connection') === 'Copied. Edit it and check every fact before you publish.' && c.say('notes') === '', 'copy: a sample line says so in Reader connection', [c.say('connection'), c.say('notes')]);
  }

  /* ====================================================== refusals === */
  e = makeEnv({ ogm_eqa_check: [{ done: { success: false, data: { message: 'Copydesk doesn’t check password-protected posts.' } } }] });
  await e.click();
  check(e.page.status.text() === 'Copydesk doesn’t check password-protected posts.' && e.page.status.hasClass('is-error') && e.posts().length === 1 && e.page.btn.prop('disabled') === false, 'start refused: message, button back');
  e = makeEnv({ ogm_eqa_check: [{ xhr: { status: 403, responseText: '-1' } }] });
  await e.click();
  check(e.page.status.text().indexOf('session expired') !== -1 && e.page.btn.prop('disabled') === false, 'start: expired nonce → reload message');
  e = makeEnv({ ogm_eqa_check: [{ xhr: { status: 0 }, textStatus: 'error' }] });
  await e.click();
  check(e.page.status.text() === 'Could not reach the server. Please try again.', 'start: network failure');
  // A refusal clears the previous check's messages.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' }), { done: { success: false, data: { message: 'Save the post first.' } } }], ogm_eqa_check_typos: [{ done: { success: false, data: { message: 'Typos failed.' } } }], ogm_eqa_check_notes: [NOTES] });
  await e.click();
  check(e.say('typos') === 'Typos failed.' && e.page.secs.typos.statusEl.hasClass('is-error'), 'part refused (200): its message, as an error');
  await e.click();
  check(e.say('typos') === '' && !e.page.secs.typos.statusEl.hasClass('is-error'), 'the next click clears the old part messages');

  /* ========================================================= limit === */
  const LIM = { limited: true, used: 3, max: 3, retry_in: 120, message: 'This post was checked 3 times in the last 20 minutes. You can check it again at 3:40 pm.' };
  e = makeEnv({ ogm_eqa_check: [{ xhr: { status: 429, responseJSON: { success: false, data: LIM } } }] });
  await e.click();
  check(e.page.limit.prop('hidden') === false && e.page.limit.text() === LIM.message && e.page.btn.prop('disabled') === true && e.page.status.text() === '' && !e.page.status.hasClass('is-error'), '429: the limit line (not an error), button off', e.page.status.text());
  await e.click();
  check(e.posts().length === 1, 'limit: a click while limited sends nothing');
  await e.run(119000);
  check(e.page.btn.prop('disabled') === true, 'limit: still off 1 s before the retry time');
  await e.run(1000);
  check(e.page.btn.prop('disabled') === false && e.page.limit.prop('hidden') === true && e.posts().length === 1, 'limit: button back by itself at the retry time; nothing sent');

  // The click that uses up the limit: the line appears once the check is done.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' }, { state: { limit: Object.assign({}, LIM, { retry_in: 1200 }) } })], ogm_eqa_check_typos: [TYPOS], ogm_eqa_check_notes: [{ hold: true }] });
  await e.click();
  check(e.page.btn.prop('disabled') === true, 'last allowed check: running');
  await e.run(5000);
  await e.release('ogm_eqa_check_notes', NOTES);
  check(e.page.btn.prop('disabled') === true && e.page.limit.prop('hidden') === false, 'last allowed check: done, button stays off with the limit line');
  await e.run(1200000 - 5000 - 1000);
  check(e.page.btn.prop('disabled') === true, '…counted from when the start answered');
  await e.run(1000);
  check(e.page.btn.prop('disabled') === false, '…and on again at the retry time');

  // Rendered limited: the button turns itself back on.
  e = makeEnv({}, { retryIn: 90 });
  check(e.page.btn.prop('disabled') === true && e.page.limit.prop('hidden') === false, 'load limited: button off, line shown');
  await e.run(89000);
  check(e.page.btn.prop('disabled') === true, 'load limited: still off before the retry time');
  await e.run(1000);
  check(e.page.btn.prop('disabled') === false && e.page.limit.prop('hidden') === true && e.page.limit.text() === '', 'load limited: back on after data-retry-in seconds');

  // Under the limit: the line stays hidden.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [TYPOS], ogm_eqa_check_notes: [NOTES] });
  await e.click();
  check(e.page.limit.prop('hidden') === true && e.page.btn.prop('disabled') === false, 'under the limit: no line, button on');

  /* ============================================= host kill (502) === */
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_check_notes: [{ hold: true }], ogm_eqa_release_lock: [{ done: { success: true } }] });
  await e.click();
  await e.run(41000);
  await e.release('ogm_eqa_check_typos', { xhr: { status: 502, responseText: '<!DOCTYPE html><title>offline</title>' } });
  const rel = e.calls.find((c) => c.action === 'ogm_eqa_release_lock') || {};
  check(rel.kind === 'typos' && rel.check_id === ID && rel.nonce === 'cn' && rel.post_id === 42, 'typos 502: frees the typos lock with the check id', rel);
  check(e.say('typos') === 'Your server stopped this request after 41 seconds, before the AI finished. Many hosts cap how long a request may run — a faster model in Copydesk → Settings finishes sooner.' && e.page.secs.typos.statusEl.hasClass('is-error'), 'typos 502: plain message (no Effort advice — it doesn\'t apply to typos)', e.say('typos'));
  check(e.say('notes') === WORKING_N && e.page.btn.prop('disabled') === true, 'typos 502: notes keep running');
  await e.release('ogm_eqa_check_notes', NOTES);
  check(e.body('notes').indexOf('ogm-eqa-notes') !== -1 && e.page.btn.prop('disabled') === false && !e.posts().includes('ogm_eqa_check_status'), 'notes still arrive; no status polling after a kill', e.posts());

  e = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [{ xhr: { status: 502 } }], ogm_eqa_release_lock: [{ done: { success: true } }] });
  await e.click();
  const nrel = e.calls.find((c) => c.action === 'ogm_eqa_release_lock') || {};
  check(nrel.kind === 'notes' && nrel.check_id === ID && e.say('notes').indexOf('a lower Effort or a faster model') !== -1 && e.say('notes').indexOf('after 1 second,') !== -1, 'notes 502: frees the notes lock; suggests a lower Effort', e.say('notes'));

  /* ================================ proxy gave up / background jobs === */
  for (const [x, ts] of [[{ status: 524, responseText: '<html>524</html>' }, 'error'], [{ status: 504 }, 'error'], [{ status: 503 }, 'error'], [{ status: 0 }, 'error'], [{ status: 0 }, 'timeout']]) {
    e = makeEnv({
      ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ xhr: x, textStatus: ts }], ogm_eqa_check_notes: [NOTES],
      ogm_eqa_check_status: [{ done: { success: true, data: { typos: { pending: true }, notes: { pending: false, html: 'x' }, limit: null } } }, { done: { success: true, data: { typos: TYPOS.done.data, notes: NOTES.done.data, limit: null } } }],
    });
    await e.click();
    const lbl = 'typos ' + x.status + '/' + ts;
    check(e.say('typos') === 'Still working on the server — this updates when it finishes.' && !e.page.secs.typos.statusEl.hasClass('is-error') && e.page.btn.prop('disabled') === true, lbl + ': "still working", not an error');
    check(!e.posts().includes('ogm_eqa_check_status'), lbl + ': waits before the first status check');
    await e.run(3000);
    check(e.posts().filter((a) => a === 'ogm_eqa_check_status').length === 1 && e.say('typos') === 'Still working on the server — this updates when it finishes.', lbl + ': status says still pending → keeps waiting');
    await e.run(3000);
    check(e.body('typos').indexOf('2 to fix') !== -1 && e.say('typos') === '' && e.page.btn.prop('disabled') === false, lbl + ': result shown when it lands', e.posts());
    check(!e.posts().includes('ogm_eqa_release_lock') && e.posts().filter((a) => a === 'ogm_eqa_check_typos').length === 1, lbl + ': never re-sends the part or frees its lock');
  }

  // Status never "finishes" a part whose own request is still open.
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ xhr: { status: 524 } }], ogm_eqa_check_notes: [{ hold: true }],
    ogm_eqa_check_status: [{ done: { success: true, data: { typos: TYPOS.done.data, notes: { status: 'done', pending: false, html: '<old notes>' }, limit: null } } }],
  });
  await e.click();
  await e.run(3000);
  check(e.body('typos').indexOf('2 to fix') !== -1 && e.say('notes') === WORKING_N && e.body('notes').indexOf('<old notes>') === -1 && e.page.btn.prop('disabled') === true, 'status: fills typos, leaves notes (own request open) alone');
  await e.release('ogm_eqa_check_notes', NOTES);
  check(e.body('notes').indexOf('ogm-eqa-notes') !== -1 && e.page.btn.prop('disabled') === false, '…notes come from their own reply');

  // OpenAI background job: the part answers "pending".
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ done: { success: true, data: { pending: true } } }], ogm_eqa_check_notes: [{ done: { success: true, data: { pending: true } } }],
    ogm_eqa_check_status: [
      { done: { success: true, data: { typos: { pending: true }, notes: { pending: true }, limit: null } } },
      { done: { success: true, data: { typos: TYPOS.done.data, notes: { pending: true }, limit: null } } },
      { done: { success: true, data: { typos: TYPOS.done.data, notes: NOTES.done.data, limit: null } } },
    ],
  });
  await e.click();
  check(e.say('typos') === 'The AI is still checking — the result appears here when it’s ready.' && e.say('notes') === 'The AI is still writing — the notes appear here when they’re ready.', 'background jobs: each part says it\'s still working');
  await e.run(3000); await e.run(3000);
  check(e.body('typos').indexOf('2 to fix') !== -1 && e.say('notes').indexOf('still writing') !== -1 && e.page.btn.prop('disabled') === true, 'background: typos done first, notes still watched');
  await e.run(3000);
  check(e.body('notes').indexOf('ogm-eqa-notes') !== -1 && e.page.btn.prop('disabled') === false && e.posts().filter((a) => a === 'ogm_eqa_check_status').length === 3, 'background: both done after 3 status checks; one status request covers both parts', e.posts());
  check(e.calls.filter((c) => c.action === 'ogm_eqa_check_status').every((c) => c._timeout === 60000), 'background (2.6.3): each status check may take a minute (it may send a request OpenAI never started again)', e.calls.map((c) => c._timeout));
  await e.run(60000);
  check(e.posts().filter((a) => a === 'ogm_eqa_check_status').length === 3, 'background: polling stops once nothing is waiting');

  // A failed job (stored error) ends the wait with its message.
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'reuse' })], ogm_eqa_check_typos: [{ done: { success: true, data: { pending: true } } }],
    ogm_eqa_check_status: [{ done: { success: true, data: { typos: { status: 'error', pending: false, html: '<span>Error</span><p class="ogm-eqa-errline">OpenAI couldn’t finish this request: server_error.</p>' }, limit: null } } }],
  });
  await e.click();
  await e.run(3000);
  check(e.body('typos').indexOf('server_error') !== -1 && e.page.btn.prop('disabled') === false, 'background job failed: the error is shown, wait over');

  // Status checks that fail: repeated, unless the server says why.
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'reuse' })], ogm_eqa_check_typos: [{ done: { success: true, data: { pending: true } } }],
    ogm_eqa_check_status: [{ xhr: { status: 503 } }, { xhr: { status: 0 }, textStatus: 'timeout' }, { xhr: { status: 502, responseText: '<html>502 Bad Gateway</html>' } }, { done: { success: true, data: { typos: TYPOS.done.data, limit: null } } }],
  });
  await e.click();
  await e.run(12000);
  check(e.body('typos').indexOf('2 to fix') !== -1 && e.posts().filter((a) => a === 'ogm_eqa_check_status').length === 4 && !e.posts().includes('ogm_eqa_release_lock'), 'a failed status check is simply repeated — a 502 too (2.6.3: the host cut off one that sent a request again), releasing no lock', e.posts());
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'reuse' })], ogm_eqa_check_typos: [{ done: { success: true, data: { pending: true } } }],
    ogm_eqa_check_status: [{ xhr: { status: 403, responseText: '-1' } }],
  });
  await e.click();
  await e.run(30000);
  check(e.say('typos').indexOf('session expired') !== -1 && e.page.secs.typos.statusEl.hasClass('is-error') && e.page.btn.prop('disabled') === false && e.posts().filter((a) => a === 'ogm_eqa_check_status').length === 1, 'status: expired session stops the wait with the reason');
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'reuse' })], ogm_eqa_check_typos: [{ done: { success: true, data: { pending: true } } }],
    ogm_eqa_check_status: [{ done: { success: false, data: { message: 'You can’t check this post.' } } }],
  });
  await e.click();
  await e.run(3000);
  check(e.say('typos') === 'You can’t check this post.' && e.page.btn.prop('disabled') === false, 'status refused (200): reason shown, wait over');

  // Never resolves: stops after 200 status checks (10 minutes).
  const forever = [];
  for (let i = 0; i < 250; i++) forever.push({ done: { success: true, data: { typos: { pending: true }, limit: null } } });
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'reuse' })], ogm_eqa_check_typos: [{ xhr: { status: 524 } }], ogm_eqa_check_status: forever });
  await e.click();
  await e.run(3000 * 260);
  check(e.posts().filter((a) => a === 'ogm_eqa_check_status').length === 200 && e.say('typos') === 'Still working — reload the page in a minute to see the result.' && e.page.btn.prop('disabled') === false, 'no result: gives up after 200 checks (10 min) and says to reload', e.posts().length);

  // The status answer carries the limit: applied when the check is done.
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'reuse' })], ogm_eqa_check_typos: [{ xhr: { status: 524 } }],
    ogm_eqa_check_status: [{ done: { success: true, data: { typos: TYPOS.done.data, limit: Object.assign({}, LIM, { retry_in: 600 }) } } }],
  });
  await e.click();
  await e.run(3000);
  check(e.page.btn.prop('disabled') === true && e.page.limit.text() === LIM.message, 'status: a limit reached meanwhile (another tab) is shown');

  /* ============================================== part errors (4xx/5xx) === */
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ xhr: { status: 409, responseJSON: { success: false, data: { message: 'This check has expired — click Check this post again.' } } } }], ogm_eqa_check_notes: [NOTES] });
  await e.click();
  check(e.say('typos') === 'This check has expired — click Check this post again.' && e.page.secs.typos.statusEl.hasClass('is-error') && e.body('notes').indexOf('ogm-eqa-notes') !== -1 && e.page.btn.prop('disabled') === false && !e.posts().includes('ogm_eqa_release_lock'), '409: the reason in that section; the other part unaffected');
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'reuse' })], ogm_eqa_check_typos: [{ xhr: { status: 500, responseText: '<html>fatal</html>' } }] });
  await e.click();
  check(e.say('typos') === 'Could not reach the server. Please try again.' && e.posts().length === 2, '500: plain error, no polling, no release');
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'reuse' })], ogm_eqa_check_typos: [{ xhr: { status: 403, responseText: '-1' } }] });
  await e.click();
  check(e.say('typos').indexOf('session expired') !== -1, 'part: expired nonce → reload message');

  /* =============================================================== attach === */
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'attach', notes: 'run' })], ogm_eqa_check_notes: [NOTES],
    ogm_eqa_check_status: [{ done: { success: true, data: { typos: TYPOS.done.data, limit: null } } }],
  });
  await e.click();
  check(!e.posts().includes('ogm_eqa_check_typos') && e.say('typos') === WORKING_T, 'attach: no typos request; shown as running');
  await e.run(3000);
  check(e.body('typos').indexOf('2 to fix') !== -1 && e.page.btn.prop('disabled') === false, 'attach: the running request\'s result is picked up by status');

  /* ======================================================= page load === */
  e = makeEnv({ ogm_eqa_check_status: [{ done: { success: true, data: { typos: { pending: true }, notes: NOTES.done.data, limit: null } } }, { done: { success: true, data: { typos: TYPOS.done.data, notes: NOTES.done.data, limit: null } } }] }, { pending: ['typos', 'notes'] });
  await e.run(0);
  check(e.posts()[0] === 'ogm_eqa_check_status' && e.page.btn.prop('disabled') === true && e.body('notes').indexOf('ogm-eqa-notes') !== -1 && e.say('typos') === WORKING_T, 'load mid-check: a status check at once; finished part shown, button off', e.posts());
  await e.run(3000);
  check(e.body('typos').indexOf('2 to fix') !== -1 && e.page.btn.prop('disabled') === false && !e.posts().includes('ogm_eqa_check') && !e.posts().includes('ogm_eqa_check_typos'), 'load mid-check: picked up, nothing re-sent', e.posts());
  e = makeEnv({}, {});
  await e.run(60000);
  check(e.posts().length === 0, 'load: nothing running → no requests at all');

  /* ======================================= unsaved edits (2.8.0: held) === */
  const UNSAVED = 'This post has edits that aren’t saved. Save it, then check — Copydesk checks the saved version.';
  const FULL = () => ({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [TYPOS], ogm_eqa_check_notes: [NOTES] });
  const blockWin = { wp: { data: { select: (s) => (s === 'core/editor' ? { isEditedPostDirty: () => true } : null) } } };
  e = makeEnv(FULL(), null, blockWin);
  await e.click();
  check(e.posts().length === 0 && e.page.status.text() === UNSAVED && !e.page.status.hasClass('is-error'), 'block editor with unsaved edits: the click is held — nothing sent, and why', [e.posts(), e.page.status.text()]);
  check(e.page.anywayRow.prop('hidden') === false && e.page.btn.prop('disabled') === false && !e.page.spin.hasClass('is-active'), 'held: "Check the saved version anyway" shown; the button stays on, no bar');
  await e.anyway();
  check(JSON.stringify(e.posts()) === JSON.stringify(['ogm_eqa_check', 'ogm_eqa_check_typos', 'ogm_eqa_check_notes']) && e.calls[0].notes === undefined, 'anyway: the check runs on the saved version', e.posts());
  check(e.page.anywayRow.prop('hidden') === true && e.page.status.text() === '', 'anyway: the row and the message go');
  // Write new notes, held, then anyway: the same kind of check.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [NOTES] }, null, blockWin);
  await e.newNotes();
  check(e.posts().length === 0 && e.page.status.text() === UNSAVED, 'Write new notes with unsaved edits: held too');
  await e.anyway();
  check(e.calls[0] && e.calls[0].notes === 'new' && JSON.stringify(e.posts()) === JSON.stringify(['ogm_eqa_check', 'ogm_eqa_check_notes']), 'held Write new notes, then anyway: asks for new notes', e.calls);
  const cleanWin = { wp: { data: { select: () => ({ isEditedPostDirty: () => false }) } } };
  e = makeEnv(FULL(), null, cleanWin);
  await e.click();
  check(e.page.status.text() === '' && e.posts().length === 3 && e.page.anywayRow.prop('hidden') === true, 'saved: the check runs, nothing held');
  const throwWin = { wp: { data: { select: () => { throw new Error('no store'); } } } };
  e = makeEnv(FULL(), null, throwWin);
  await e.click();
  check(e.page.status.text() === '' && e.posts().length === 3, 'an editor API that throws doesn\'t stop the check');

  // Classic editor, Code tab (no TinyMCE): its own copy of the title and text as loaded.
  let cl = { title: 'Council approves fee', content: 'The council voted.' };
  e = makeEnv(FULL(), null, {}, { classic: cl });
  cl.content = 'The council voted 5-2.';
  await e.click();
  check(e.posts().length === 0 && e.page.status.text() === UNSAVED, 'classic: an edit to the text since load → held');
  cl.content = 'The council voted.'; cl.title = 'Council approves parking fee';
  await e.click();
  check(e.posts().length === 0, 'classic: an edit to the headline → held');
  cl.title = 'Council approves fee';
  await e.click();
  check(e.posts().length === 3, 'classic: back as saved → the check runs', e.posts());

  // Classic, Visual tab: TinyMCE's own dirty flag is never asked (WordPress's
  // autosave clears it); the text is copied over with set_dirty false.
  cl = { title: 'T', content: '<p>raw</p>' };
  let saves = [], inEditor = 'Norm.';
  const ed = { id: 'content', isHidden: () => false, isDirty: () => false, save(a) { saves.push(a); cl.content = inEditor; } };
  e = makeEnv(FULL(), null, { tinymce: { get: (id) => (id === 'content' ? ed : null) } }, { classic: cl });
  e.fire('tinymce-editor-init', ed);
  await e.run(1000); // core's own wait after TinyMCE starts
  check(saves.length >= 2 && saves.every((a) => a && a.set_dirty === false), 'classic Visual: the copy is taken through save({set_dirty: false}) — the leave-page warning is untouched', saves);
  inEditor = 'Norm, edited.';
  await e.click();
  check(e.posts().length === 0 && e.page.status.text() === UNSAVED, 'classic Visual: an edit (TinyMCE says not dirty) → held');
  inEditor = 'Norm.';
  await e.click();
  check(e.posts().length === 3, 'classic Visual: as saved → runs', e.posts());
  // 2.8.0 browser test: a click in the second after TinyMCE starts (before
  // the copy core-style a second later) compared TinyMCE's own form of the
  // text with the raw textarea and held a post with no edits.
  // (TinyMCE's save() does nothing until the editor has started, so the copy
  // taken as the page loads is the raw textarea.)
  const late = { id: 'content', initialized: false, isHidden: () => false, isDirty: () => false, save(a) { if (!this.initialized) return; saves.push(a); cl.content = inEditor; } };
  cl = { title: 'T', content: '<p>raw</p>' }; saves = []; inEditor = 'Norm.';
  e = makeEnv(FULL(), null, { tinymce: { get: (id) => (id === 'content' ? late : null) } }, { classic: cl });
  late.initialized = true; e.fire('tinymce-editor-init', late);
  await e.run(200);
  await e.click();
  check(e.posts().length === 3 && e.page.status.text() !== UNSAVED, 'classic Visual: a click right after the editor starts, no edits → runs (not held)', [e.posts(), e.page.status.text()]);
  cl.content = '<p>raw</p>'; saves = []; inEditor = 'Norm.'; late.initialized = false;
  e = makeEnv(FULL(), null, { tinymce: { get: (id) => (id === 'content' ? late : null) } }, { classic: cl });
  late.initialized = true; e.fire('tinymce-editor-init', late);
  await e.run(200);
  inEditor = 'Norm, edited.';
  await e.click();
  check(e.posts().length === 0 && e.page.status.text() === UNSAVED, 'classic Visual: …an edit made in that second → held');
  // 2.8.1 review: a writer whose last tab was Text opens the post there;
  // TinyMCE starts only on the first switch to Visual. Edits made in the
  // Text tab before it aren't saved, and its start mustn't take them as
  // the saved copy.
  cl = { title: 'T', content: '<p>raw</p>' }; saves = []; inEditor = 'Raw, and added in the Text tab.'; late.initialized = false;
  e = makeEnv(FULL(), null, { tinymce: { get: (id) => (id === 'content' ? late : null) } }, { classic: cl });
  cl.content = '<p>raw</p>\n<p>Added in the Text tab.</p>';
  late.initialized = true; e.fire('tinymce-editor-init', late);
  await e.run(1200);
  await e.click();
  check(e.posts().length === 0 && e.page.status.text() === UNSAVED, 'classic, Text tab first: an edit made before the first switch to Visual → held', [e.posts(), e.page.status.text()]);
  cl = { title: 'T', content: '<p>raw</p>' }; saves = []; inEditor = 'Norm.'; late.initialized = false;
  e = makeEnv(FULL(), null, { tinymce: { get: (id) => (id === 'content' ? late : null) } }, { classic: cl });
  cl.title = 'T, edited';
  late.initialized = true; e.fire('tinymce-editor-init', late);
  await e.run(1200);
  await e.click();
  check(e.posts().length === 0 && e.page.status.text() === UNSAVED, 'classic, Text tab first: …the headline edited before the switch → held', e.posts());
  cl = { title: 'T', content: '<p>raw</p>' }; saves = []; inEditor = 'Norm.'; late.initialized = false;
  e = makeEnv(FULL(), null, { tinymce: { get: (id) => (id === 'content' ? late : null) } }, { classic: cl });
  await e.run(30000); // reading in the Text tab
  late.initialized = true; e.fire('tinymce-editor-init', late);
  await e.run(1200);
  await e.click();
  check(e.posts().length === 3, 'classic, Text tab first, no edits: the switch to Visual, then a click → runs', e.posts());
  cl = { title: 'T', content: '<p>raw</p>' }; saves = []; inEditor = 'Norm, two.'; late.initialized = false;
  e = makeEnv(FULL(), { autosaveSaves: true }, { tinymce: { get: (id) => (id === 'content' ? late : null) } }, { classic: cl });
  cl.content = '<p>raw</p>\n<p>Two.</p>';
  e.fire('before-autosave', { post_title: 'T', content: cl.content });
  e.fire('after-autosave', { success: true });
  late.initialized = true; e.fire('tinymce-editor-init', late);
  await e.run(1200);
  await e.click();
  check(e.posts().length === 3, 'classic, Text tab first: an autosave that wrote the draft, then the switch → runs', e.posts());

  // An autosave of the author's own draft writes the post: what it sent counts as saved.
  cl = { title: 'T', content: 'One.' };
  e = makeEnv(FULL(), { autosaveSaves: true }, {}, { classic: cl });
  cl.content = 'One. Two.';
  e.fire('before-autosave', { post_title: 'T', content: 'One. Two.' });
  e.fire('after-autosave', { success: true });
  await e.click();
  check(e.posts().length === 3, 'classic: after an autosave that wrote the draft → runs', e.posts());
  cl = { title: 'T', content: 'One.' };
  e = makeEnv(FULL(), {}, {}, { classic: cl });
  cl.content = 'One. Two.';
  e.fire('before-autosave', { post_title: 'T', content: 'One. Two.' });
  e.fire('after-autosave', { success: true });
  await e.click();
  check(e.posts().length === 0, 'classic: an autosave that only made a revision (not one\'s own draft) → still held');
  cl = { title: 'T', content: 'One.' };
  e = makeEnv(FULL(), { autosaveSaves: true }, {}, { classic: cl });
  cl.content = 'One. Two.';
  e.fire('before-autosave', { post_title: 'T', content: 'One. Two.' });
  e.fire('after-autosave', { success: false });
  await e.click();
  check(e.posts().length === 0, 'classic: a failed autosave → still held');

  // Block editor: a save clears the hold.
  {
    let lis = null, sav = false;
    const w = { wp: { data: { subscribe: (fn) => { lis = fn; }, select: (st) => (st === 'core/editor' ? { isSavingPost: () => sav, isAutosavingPost: () => false, isEditedPostDirty: () => !sav && !w.saved } : null) } } };
    e = makeEnv({ ogm_eqa_check_status: [{ done: { success: true, data: { typos: TYPOS.done.data, limit: null } } }] }, {}, w);
    await e.click();
    check(e.page.status.text() === UNSAVED && e.page.anywayRow.prop('hidden') === false, 'block editor: held');
    sav = true; lis(); sav = false; w.saved = true; lis();
    await e.run(0);
    check(e.page.status.text() === '' && e.page.anywayRow.prop('hidden') === true, 'block editor: a save clears the hold');
  }

  /* ========================= 2.8.0: notes kept on a re-check; new notes === */
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'keep' }, { messages: { notes: 'Kept from the last check — click Write new notes for a fresh set.' }, state: { limit: null, notes: { status: 'done', html: '<ul class="kept"></ul>' } } })], ogm_eqa_check_typos: [TYPOS] });
  await e.click();
  check(JSON.stringify(e.posts()) === JSON.stringify(['ogm_eqa_check', 'ogm_eqa_check_typos']), 'kept notes: only the typo part is sent', e.posts());
  check(e.body('notes') === '<ul class="kept"></ul>' && e.say('notes') === 'Kept from the last check — click Write new notes for a fresh set.' && !e.page.secs.notes.statusEl.hasClass('is-error'), 'kept notes: shown as stored, with why', [e.body('notes'), e.say('notes')]);
  check(e.body('typos').indexOf('2 to fix') !== -1 && e.page.btn.prop('disabled') === false, 'kept notes: typos done, button back');
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [NOTES] });
  await e.newNotes();
  check(e.calls[0].notes === 'new' && JSON.stringify(e.posts()) === JSON.stringify(['ogm_eqa_check', 'ogm_eqa_check_notes']), 'Write new notes: the start asks for new notes; the notes part runs', e.calls);
  check(e.body('notes').indexOf('ogm-eqa-notes') !== -1 && e.page.btn.prop('disabled') === false, 'Write new notes: the new notes shown');
  const LIM_N = 'This post was checked 3 times in the last 20 minutes. You can check it again at 3:40 pm.';
  e = makeEnv({ ogm_eqa_check: [{ xhr: { status: 429, responseJSON: { success: false, data: { limited: true, message: LIM_N, retry_in: 600 } } } }] });
  await e.newNotes();
  check(e.say('notes') === LIM_N && e.page.limit.prop('hidden') === true && e.page.btn.prop('disabled') === false, 'Write new notes refused by the limit: said under the notes; the button (a typo re-check may still run) stays on', [e.say('notes'), e.page.limit.prop('hidden'), e.page.btn.prop('disabled')]);
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_check_notes: [{ hold: true }] });
  await e.click();
  await e.newNotes();
  check(e.posts().filter((a) => a === 'ogm_eqa_check').length === 1, 'Write new notes mid-check: nothing new starts');
  // A part's reply carries the limit as it stands after the part ran: the
  // start's came first (at a limit of 1, a first check said "limited", but
  // with the notes then kept the next click is a typo re-check).
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' }, { state: { limit: Object.assign({}, LIM, { retry_in: 1200 }) } })],
    ogm_eqa_check_typos: [{ done: { success: true, data: Object.assign({}, TYPOS.done.data, { limit: { limited: false, used: 1, max: 1 } }) } }],
    ogm_eqa_check_notes: [{ hold: true }] });
  await e.click();
  await e.run(1000);
  await e.release('ogm_eqa_check_notes', { done: { success: true, data: Object.assign({}, NOTES.done.data, { limit: { limited: false, used: 1, max: 1 } }) } });
  check(e.page.btn.prop('disabled') === false && e.page.limit.prop('hidden') === true, 'a part reply’s limit replaces the start’s: not limited, the button back on', [e.page.btn.prop('disabled'), e.page.limit.prop('hidden')]);
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ done: { success: true, data: Object.assign({}, TYPOS.done.data, { limit: Object.assign({}, LIM, { retry_in: 600 }) }) } }] }, { parts: ['typos'] });
  await e.click();
  check(e.page.btn.prop('disabled') === true && e.page.limit.prop('hidden') === false && e.page.limit.text() === LIM.message, 'a part reply’s limit: limited after the part, the line shown', e.page.limit.text());

  /* =========================================== copy suggested wording === */
  const WORD = 'The council voted [TK: vote count] to remove the mayor under [TK: rule].';
  const REMIND = 'Copied. Fill in the [TK: …] blanks before you publish.';
  let clip = [];
  const okClip = { clipboard: { writeText: (t) => { clip.push(t); return Promise.resolve(); } } };
  e = makeEnv({}, {}, null, { navigator: okClip });
  let wd = makeWording(e.page, WORD);
  await e.copy(wd);
  check(clip.length === 1 && clip[0] === WORD, 'copy: the exact text, blanks included, via navigator.clipboard', clip);
  check(wd.btn.text() === 'Copied' && wd.btn.attr('aria-label') === 'Copied' && (wd.btn.triggered || []).includes('focus'), 'copy: the button says Copied (and keeps focus)');
  check(e.say('notes') === REMIND, 'copy: with blanks, the reminder to fill them in', e.say('notes'));
  await e.run(1999);
  check(wd.btn.text() === 'Copied', 'copy: still Copied just before 2 s');
  await e.run(1);
  check(wd.btn.text() === 'Copy' && wd.btn.attr('aria-label') === 'Copy suggested wording', 'copy: back to Copy after 2 s');
  e.page.secs.notes.statusEl.texts.length = 0;
  wd = makeWording(e.page, 'The council voted on Tuesday to remove the mayor.');
  await e.copy(wd);
  check(e.say('notes') === 'Copied.', 'copy: no blanks → just "Copied."');
  await e.copy(wd);
  await e.run(1500);
  await e.copy(wd);
  await e.run(1500);
  check(wd.btn.text() === 'Copied', 'copy: a second copy restarts the 2 s');

  // Clipboard API refuses (or plain HTTP): a textarea + execCommand('copy').
  const made = [];
  const fakeDoc = (execResult) => ({
    createElement: (tag) => { const ta = { tag, style: {}, attrs: {}, setAttribute(k, v) { this.attrs[k] = v; }, select() { this.selected = true; }, parentNode: null }; made.push(ta); return ta; },
    body: { appendChild(n) { n.parentNode = { removeChild(c) { c.parentNode = null; c.removed = true; } }; } },
    execCommand: (cmd) => { fakeDoc.last = { cmd, value: made[made.length - 1].value, selected: made[made.length - 1].selected }; return execResult; },
  });
  e = makeEnv({}, {}, null, { navigator: { clipboard: { writeText: () => Promise.reject(new Error('denied')) } }, doc: fakeDoc(true) });
  wd = makeWording(e.page, WORD);
  await e.copy(wd);
  check(fakeDoc.last && fakeDoc.last.cmd === 'copy' && fakeDoc.last.value === WORD && fakeDoc.last.selected, 'copy fallback: clipboard refused → textarea + execCommand', fakeDoc.last);
  check(made[made.length - 1].removed === true && made[made.length - 1].attrs.readonly === '' && wd.btn.text() === 'Copied' && e.say('notes') === REMIND, 'copy fallback: textarea removed; Copied + reminder');
  e = makeEnv({}, {}, null, { doc: fakeDoc(true) });
  wd = makeWording(e.page, WORD);
  await e.copy(wd);
  check(wd.btn.text() === 'Copied', 'copy fallback: no Clipboard API at all → textarea');

  // Both fail: select the text and say how to copy it.
  let sel = null;
  const win = { getSelection: () => ({ removeAllRanges() { sel = 'cleared'; }, addRange(r) { sel = r; } }) };
  const doc2 = Object.assign(fakeDoc(false), { createRange: () => ({ selectNodeContents(n) { this.node = n; } }) });
  e = makeEnv({}, {}, win, { doc: doc2 });
  wd = makeWording(e.page, WORD);
  await e.copy(wd);
  check(sel && sel.node === wd.textEl && wd.btn.text() === 'Copy' && e.say('notes') === 'Press Ctrl+C (⌘C on a Mac) to copy.', 'copy: both fail → text selected, hint shown', e.say('notes'));
  sel = null;
  e = makeEnv({}, {}, win, { doc: doc2 });
  wd = makeWording(e.page, WORD, true);
  await e.copy(wd);
  check(sel && sel.node === wd.textEl && e.say('notes') === 'Press Ctrl+C (⌘C on a Mac) to copy.', 'copy (2.6.0): Copy in the card\'s top line → the draft below it is selected', sel && sel.node && sel.node.cls && [...sel.node.cls]);

  // A new check is writing notes: the copy doesn't overwrite that status.
  clip = [];
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'run' })], ogm_eqa_check_notes: [{ hold: true }] }, {}, null, { navigator: okClip });
  await e.click();
  wd = makeWording(e.page, WORD);
  await e.copy(wd);
  check(clip[0] === WORD && wd.btn.text() === 'Copied' && e.say('notes') === WORKING_N, 'copy while notes run: copied; the "Writing notes" status stays');

  /* ================================================== the blanks line === */
  const BL1 = 'This post still has a blank to fill in: [TK: vote count].';
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'reuse' }, { state: { limit: { limited: false }, blanks: { count: 1, message: BL1 } } })] });
  await e.click();
  check(e.page.blanks.prop('hidden') === false && e.page.blanks.text() === BL1, 'blanks: shown from the start reply');
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'attach', notes: 'reuse' }, { state: { limit: null, blanks: { count: 1, message: BL1 } } })],
    ogm_eqa_check_status: [{ done: { success: true, data: { typos: TYPOS.done.data, limit: null, blanks: { count: 0, message: '' } } } }],
  });
  await e.click();
  await e.run(3000);
  check(e.page.blanks.prop('hidden') === true && e.page.blanks.text() === '', 'blanks: hidden again from a status reply at 0');
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'reuse', notes: 'reuse' })] });
  e.page.blanks.props.hidden = false; e.page.blanks.texts.push(BL1);
  await e.click();
  check(e.page.blanks.prop('hidden') === false && e.page.blanks.text() === BL1, 'blanks: a reply without blanks leaves the line alone');

  // Block editor: a save (not an autosave) refreshes the line with a free status request.
  let listener = null, saving = false, auto = false;
  const edWin = { wp: { data: {
    subscribe: (fn) => { listener = fn; },
    select: (st) => (st === 'core/editor' ? { isSavingPost: () => saving, isAutosavingPost: () => auto, isEditedPostDirty: () => false } : null),
  } } };
  e = makeEnv({ ogm_eqa_check_status: [{ done: { success: true, data: { typos: TYPOS.done.data, limit: null, blanks: { count: 1, message: BL1 } } } }] }, {}, edWin);
  check(typeof listener === 'function', 'save watch: subscribed in the block editor');
  saving = true; listener(); saving = false; listener();
  await e.run(0);
  check(JSON.stringify(e.posts()) === JSON.stringify(['ogm_eqa_check_status']) && e.page.blanks.text() === BL1 && e.page.blanks.prop('hidden') === false, 'save watch: after a save, one status request; the line updates', e.posts());
  saving = true; auto = true; listener(); saving = false; auto = false; listener();
  listener(); listener();
  await e.run(0);
  check(e.posts().length === 1, 'save watch: autosaves and idle changes send nothing', e.posts());
  listener = null;
  e = makeEnv({}, {}, { wp: { data: { select: () => null } } });
  check(listener === null, 'save watch: no wp.data.subscribe → nothing subscribed');

  // 2.6.1 (review): the re-render after a save keeps an open "More
  // suggestions" open, and puts focus back on the same control.
  const NOTES_ST = { done: { success: true, data: { typos: TYPOS.done.data, notes: { pending: false, status: 'done', count: 3, badge: '', html: '<ul></ul><details class="ogm-eqa-more"></details>' }, limit: null } } };
  e = makeEnv({ ogm_eqa_check_status: [NOTES_ST, NOTES_ST, NOTES_ST] }, {}, edWin);
  let nb = liveBody(e.page.secs.notes), old = nb.kids;
  old.det.props.open = true; DOC.activeElement = old.sum;
  saving = true; listener(); saving = false; listener();
  await e.run(0);
  check(nb.kids !== old && nb.kids.det.prop('open') === true, 'save re-render: an open "More suggestions" stays open', nb.kids.det.props);
  check(nb.kids.sum.focused === 1 && DOC.activeElement === nb.kids.sum, 'save re-render: focus on the fold\'s summary comes back to the new one');
  old = nb.kids; old.det.props.open = false; DOC.activeElement = old.copy; // the writer closed it, then went to Copy
  saving = true; listener(); saving = false; listener();
  await e.run(0);
  check(nb.kids.det.prop('open') === undefined && nb.kids.copy.focused === 1 && nb.kids.sum.focused === 0, 'save re-render: a closed fold stays closed; focus on a Copy button comes back to it', [nb.kids.det.props, nb.kids.copy.focused]);
  old = nb.kids; DOC.activeElement = { tag: 'textarea' };
  saving = true; listener(); saving = false; listener();
  await e.run(0);
  check(nb.kids.copy.focused === 0 && nb.kids.sum.focused === 0 && DOC.activeElement.tag === 'textarea', 'save re-render: focus outside the box is left alone');

  /* ============================================= 2.1.1: from the review === */
  // Screen readers hear what each part found (the section body isn't live).
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [TYPOS], ogm_eqa_check_notes: [NOTES] });
  await e.click();
  check(e.page.secs.typos.doneEl.text() === 'Typos & grammar: 2 to fix.' && e.page.secs.notes.doneEl.text() === 'Editor’s Notes: 3 notes.', 'announce: each part\'s result, when it finishes', [e.page.secs.typos.doneEl.text(), e.page.secs.notes.doneEl.text()]);
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'run' })],
    ogm_eqa_check_typos: [{ done: { success: true, data: { status: 'clean', issues: 0, html: '<span>Clean</span>' } } }],
    ogm_eqa_check_notes: [{ done: { success: true, data: { status: 'done', count: 1, html: '<ul></ul>' } } }],
  });
  await e.click();
  check(e.page.secs.typos.doneEl.text() === 'Typos & grammar: clean.' && e.page.secs.notes.doneEl.text() === 'Editor’s Notes: 1 note.', 'announce: clean; one note');
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'attach' })],
    ogm_eqa_check_typos: [{ xhr: { status: 504 } }],
    ogm_eqa_check_status: [{ done: { success: true, data: { typos: { pending: false, status: 'error', html: '<p>stopped</p>' }, notes: { pending: false, status: 'done', count: 0, html: '' }, limit: null } } }],
  });
  await e.click();
  await e.run(3000);
  check(e.page.secs.typos.doneEl.text() === 'Typos & grammar: the check didn’t finish.' && e.page.secs.notes.doneEl.text() === 'Editor’s Notes: no suggestions.' && e.body('typos') === '<p>stopped</p>', 'announce: from a status reply too (an error; no notes)');
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' }), START({ typos: 'run', notes: 'run' })], ogm_eqa_check_typos: [TYPOS, { hold: true }], ogm_eqa_check_notes: [NOTES, { hold: true }] });
  await e.click();
  await e.click();
  check(e.page.secs.typos.doneEl.text() === '' && e.page.secs.notes.doneEl.text() === '', 'announce: cleared when the next check starts');

  // Focus: a keyboard user's button press keeps their place.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ hold: true }] }, { parts: ['typos'] });
  DOC.body = { tag: 'body' };
  DOC.activeElement = e.page.btn;
  await e.click();
  DOC.activeElement = DOC.body; // the browser does this when the focused button is disabled
  check(!(e.page.btn.triggered || []).includes('focus'), 'focus: not touched while the check runs');
  await e.release('ogm_eqa_check_typos', TYPOS);
  check((e.page.btn.triggered || []).includes('focus'), 'focus: back on the button when the check ends');
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' }, { state: { limit: { limited: true, used: 3, max: 3, retry_in: 600, message: 'This post was checked 3 times in the last 20 minutes. You can check it again at 3:40 pm.' } } })], ogm_eqa_check_typos: [{ hold: true }] }, { parts: ['typos'] });
  DOC.activeElement = e.page.btn;
  await e.click();
  DOC.activeElement = DOC.body;
  await e.release('ogm_eqa_check_typos', TYPOS);
  check(!(e.page.btn.triggered || []).includes('focus') && (e.page.limit.triggered || []).includes('focus') && e.page.btn.prop('disabled') === true, 'focus: the limit keeps the button off — focus goes to the limit line');
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ hold: true }] }, { parts: ['typos'] });
  DOC.activeElement = e.page.btn;
  await e.click();
  DOC.activeElement = { tag: 'textarea' }; // the writer moved on
  await e.release('ogm_eqa_check_typos', TYPOS);
  check(!(e.page.btn.triggered || []).includes('focus'), 'focus: left alone if the writer moved elsewhere');
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [TYPOS] }, { parts: ['typos'] });
  DOC.activeElement = DOC.body; // a mouse click in Safari doesn't focus the button
  await e.click();
  check(!(e.page.btn.triggered || []).includes('focus'), 'focus: not moved when the button never had it');
  delete DOC.activeElement; delete DOC.body;

  // The limit line is a live region: setting the same message again isn't a change.
  e = makeEnv({ ogm_eqa_check: [{ xhr: { status: 429, responseJSON: { success: false, data: { limited: true, retry_in: 600, message: 'M1' } } } }] });
  await e.click();
  const nLimit = e.page.limit.texts.length;
  e.page.box.data('eqa').applyLimit();
  check(e.page.limit.text() === 'M1' && e.page.limit.texts.length === nLimit, 'limit line: written only when the message changes');

  // Copy fallback: the textarea's focus goes back to where it was.
  let refocused = 0;
  const prevEl = { tag: 'button', focus() { refocused++; } };
  const doc3 = Object.assign(fakeDoc(true), { activeElement: prevEl });
  e = makeEnv({}, {}, null, { doc: doc3 });
  wd = makeWording(e.page, WORD);
  await e.copy(wd);
  check(refocused === 1 && wd.btn.text() === 'Copied', 'copy fallback: focus restored after the textarea');

  // After a block-editor save: the sections refresh too (stale line), unless a check runs.
  listener = null; saving = false; auto = false;
  const STALE = { pending: false, status: 'issues', issues: 2, html: '<span>2 to fix</span><p class="ogm-eqa-stale">The post has changed since this check.</p>' };
  e = makeEnv({ ogm_eqa_check_status: [{ done: { success: true, data: { pending: false, typos: STALE, notes: { pending: false, status: 'done', count: 2, html: '<p class="ogm-eqa-stale">x</p>' }, limit: null, blanks: { count: 0, message: '' } } } }] }, {}, edWin);
  e.page.secs.typos.statusEl.texts.push('Unchanged since the last check — no new request needed.');
  saving = true; listener(); saving = false; listener();
  await e.run(0);
  check(e.body('typos').indexOf('ogm-eqa-stale') !== -1 && e.body('notes').indexOf('ogm-eqa-stale') !== -1 && e.say('typos') === '', 'after save: sections re-rendered (the stale line shows), old status cleared');
  listener = null;
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_check_status: [{ done: { success: true, data: { pending: false, typos: STALE, limit: null, blanks: { count: 0, message: '' } } } }] }, { parts: ['typos'] }, edWin);
  await e.click();
  saving = true; listener(); saving = false; listener();
  await e.run(0);
  check(e.body('typos').indexOf('ogm-eqa-stale') === -1 && e.say('typos') === WORKING_T, 'after save: a running check\'s section is left alone');

  /* ================================ 2.2.0: paragraphs to add (drafts) === */
  const notesReply = (count, adds) => ({ done: { success: true, data: { status: 'done', count, adds, html: '<ul></ul>' } } });
  for (const [count, adds, want] of [
    [4, 2, 'Editor’s Notes: 2 paragraphs to add, 2 more suggestions.'], // 2.5.0: folded under "More suggestions"
    [2, 1, 'Editor’s Notes: 1 paragraph to add, 1 more suggestion.'],
    [1, 1, 'Editor’s Notes: 1 paragraph to add.'],
    [3, 0, 'Editor’s Notes: 3 notes.'],
  ]) {
    e = makeEnv({ ogm_eqa_check: [START({ typos: 'off', notes: 'run' })], ogm_eqa_check_notes: [notesReply(count, adds)] }, { parts: ['notes'] });
    await e.click();
    check(e.page.secs.notes.doneEl.text() === want, 'announce (2.2.0): ' + want, e.page.secs.notes.doneEl.text());
  }

  // A draft copies its data-copy text (the paragraph break kept), not the shown text.
  const DRAFT = 'Parking was free for years.\n\nThe plan changes that across the district.';
  clip = [];
  e = makeEnv({}, {}, null, { navigator: okClip });
  wd = makeWording(e.page, 'Parking was free for years.The plan changes that across the district.');
  wd.btn.attrs['data-copy'] = DRAFT;
  wd.btn.attrs['aria-label'] = 'Copy suggested paragraphs';
  await e.copy(wd);
  check(clip[0] === DRAFT, 'draft copy: data-copy, the blank line between paragraphs kept', clip);
  check(e.say('notes') === 'Copied. Edit it and check every fact before you publish.', 'draft copy: the edit-and-check reminder', e.say('notes'));
  await e.run(2000);
  check(wd.btn.text() === 'Copy' && wd.btn.attr('aria-label') === 'Copy suggested paragraphs', 'draft copy: its own label comes back after 2 s');
  wd = makeWording(e.page, 'x');
  wd.btn.attrs['data-copy'] = 'Parking was free until [TK: year].\n\nNow it is not.';
  await e.copy(wd);
  check(e.say('notes') === REMIND, 'draft copy with blanks: the fill-in reminder wins');

  /* ==================================== 2.7.1: the progress bar === */
  const USUAL = { typos: { typical: 3, expect: 4 }, notes: { typical: 26, expect: 37 } };
  const LONG_KNOWN = 'Taking longer than usual — the results appear below when they’re ready.';
  const LONG_GUESS = 'Still working — the results appear below when they’re ready.';
  const bar = (x) => ({
    hidden: x.page.spin.prop('hidden'), active: x.page.spin.hasClass('is-active'), long: x.page.spin.hasClass('is-long'), done: x.page.spin.hasClass('is-done'),
    width: x.page.fill.css('width'), now: x.page.track.attr('aria-valuenow'), vt: x.page.track.attr('aria-valuetext'), note: x.page.note.text(),
  });
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' }, { state: { limit: null, usual: USUAL } })], ogm_eqa_check_typos: [{ hold: true }], ogm_eqa_check_notes: [{ hold: true }] });
  check(bar(e).hidden === true, 'bar: hidden until a check starts');
  await e.click();
  let bs = bar(e);
  check(bs.hidden === false && bs.active && bs.width === '0%' && !bs.done && !bs.long, 'bar: shown at once on the click, empty', bs);
  check(e.say('notes') === 'Writing notes…' && e.say('typos') === WORKING_T, 'bar: with a usual time on its line, the notes section drops its "up to a minute"', e.say('notes'));
  await e.run(250);
  bs = bar(e);
  check(bs.note === 'Usually takes about 25 seconds.' && bs.width === '1%', 'bar: its line says how long the slower part (notes) usually takes', bs);
  await e.run(18250);
  bs = bar(e);
  check(bs.width === '45%' && String(bs.now) === '45' && !bs.long, 'bar: half the usual time → 45% (notes, the part least far along — not typos, past its own usual time)', bs);
  await e.release('ogm_eqa_check_typos', TYPOS);
  await e.run(18500);
  bs = bar(e);
  check(bs.width === '90%' && bs.active, 'bar: at the usual time (37 s) → 90%; the typos finishing didn\'t end it', bs);
  await e.run(23000);
  bs = bar(e);
  check(bs.width === '94%' && !bs.long && bs.note === 'Usually takes about 25 seconds.', 'bar: past the usual time it creeps on (60 s → 94%)', bs);
  await e.run(14250);
  bs = bar(e);
  check(bs.long && bs.now === undefined && bs.vt === LONG_KNOWN && bs.note === LONG_KNOWN, 'bar: past twice the usual time — no measure (indeterminate), and the line says so', bs);
  await e.release('ogm_eqa_check_notes', NOTES);
  bs = bar(e);
  check(bs.done && !bs.active && !bs.long && bs.width === '100%' && String(bs.now) === '100' && bs.vt === undefined && bs.note === '' && bs.hidden === false, 'bar: the check ends → full for a moment', bs);
  await e.run(699);
  check(bar(e).hidden === false, 'bar: …still shown just before 0.7 s');
  await e.run(1);
  bs = bar(e);
  check(bs.hidden === true && !bs.done && bs.width === '0%' && e.clock.timers.length === 0, 'bar: then hidden and emptied; no timer left running', [bs, e.clock.timers.length]);

  // No usual time yet: a guess (typos 15 s), and no line until it runs long.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ hold: true }] }, { parts: ['typos'] });
  await e.click();
  await e.run(7500);
  bs = bar(e);
  check(bs.width === '45%' && bs.note === '', 'bar, no usual time: fills toward a guess, claims no usual time', bs);
  await e.run(23000);
  bs = bar(e);
  check(bs.long && bs.note === LONG_GUESS && bs.vt === LONG_GUESS, 'bar, no usual time: past twice the guess it says it\'s still working (not "longer than usual")', bs);
  await e.release('ogm_eqa_check_typos', TYPOS);
  check(bar(e).done, 'bar, no usual time: full when done');

  // The box's data-usual, when the reply carries none; a broken one is ignored.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ hold: true }] }, { parts: ['typos'], usual: { typos: { typical: 14.6, expect: 20 }, notes: null } });
  await e.click();
  await e.run(10000);
  bs = bar(e);
  check(bs.width === '45%' && bs.note === 'Usually takes about 15 seconds.', 'bar: the usual time from the box\'s data-usual', bs);
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ hold: true }] }, { parts: ['typos'], usual: '{not json' });
  await e.click();
  await e.run(7500);
  bs = bar(e);
  check(bs.width === '45%' && bs.note === '', 'bar: unreadable data-usual → the guess', bs);
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ hold: true }] }, { parts: ['typos'], usual: { typos: { typical: 0, expect: 0 }, notes: null } });
  await e.click();
  await e.run(7500);
  bs = bar(e);
  check(bs.width === '45%' && bs.note === '', 'bar: a usual time of 0 s → the guess, no line', bs);
  for (const [typical, want] of [[3, 'a few seconds'], [12, 'about 12 seconds'], [26, 'about 25 seconds'], [70, 'about a minute'], [200, 'about 3 minutes']]) {
    e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' }, { state: { limit: null, usual: { typos: { typical, expect: typical + 1 } } } })], ogm_eqa_check_typos: [{ hold: true }] }, { parts: ['typos'] });
    await e.click();
    await e.run(250);
    check(bar(e).note === 'Usually takes ' + want + '.', 'bar line: ' + typical + ' s → "' + want + '"', bar(e).note);
  }

  // Failures and checks that send nothing: no full bar, just gone.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'run' }, { state: { limit: null, usual: USUAL } })], ogm_eqa_check_typos: [{ xhr: { status: 409, responseJSON: { success: false, data: { message: 'This check has expired — click Check this post again.' } } } }], ogm_eqa_check_notes: [NOTES] });
  await e.click();
  bs = bar(e);
  check(bs.hidden === true && !bs.done && !bs.active, 'bar: a part that failed → hidden at once, never shown full', bs);
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' }), START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ xhr: { status: 500 } }, TYPOS] }, { parts: ['typos'] });
  await e.click();
  check(bar(e).hidden === true, 'bar: a failed check…');
  await e.click();
  check(bar(e).done && bar(e).width === '100%', 'bar: …then a good one → full again (the failure doesn\'t carry over)', bar(e));
  e = makeEnv({
    ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [{ done: { success: true, data: { pending: true } } }],
    ogm_eqa_check_status: [{ done: { success: true, data: { typos: { status: 'error', pending: false, html: '<p class="ogm-eqa-errline">server_error</p>' }, limit: null } } }],
  }, { parts: ['typos'] });
  await e.click();
  await e.run(3000);
  check(bar(e).hidden === true && !bar(e).done, 'bar: a background job that failed → hidden, not full', bar(e));
  e = makeEnv({ ogm_eqa_check: [{ done: { success: true, data: { check_id: '', parts: { typos: 'reuse', notes: 'off' }, messages: {}, state: { typos: { html: '<span>Clean</span>' }, notes: null } } } }] }, { parts: ['typos'] });
  await e.click();
  check(bar(e).hidden === true && !bar(e).done && e.clock.timers.length === 0, 'bar: nothing sent (reused) → hidden at once, no timer', bar(e));
  e = makeEnv({ ogm_eqa_check: [{ done: { success: false, data: { message: 'Save the post first.' } } }] });
  await e.click();
  check(bar(e).hidden === true && !bar(e).done, 'bar: start refused → hidden');

  // Opened mid-check, or joining a part already running: the bar starts where it is.
  const pend = [];
  for (let i = 0; i < 5; i++) pend.push({ done: { success: true, data: { notes: { pending: true }, limit: null } } });
  e = makeEnv({ ogm_eqa_check_status: pend }, { parts: ['notes'], pending: ['notes'], since: { notes: 20 }, usual: { notes: { typical: 30, expect: 40 } } });
  await e.run(250);
  bs = bar(e);
  check(bs.hidden === false && bs.active && bs.width === '46%', 'bar: a page opened 20 s into a 40 s part → 46%', bs);
  const pendT = [];
  for (let i = 0; i < 5; i++) pendT.push({ done: { success: true, data: { typos: { pending: true }, limit: null } } });
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'attach', notes: 'reuse' }, { state: { limit: null, typos: { pending: true, since: 10 }, usual: { typos: { typical: 15, expect: 20 } } } })], ogm_eqa_check_status: pendT });
  await e.click();
  await e.run(250);
  check(bar(e).width === '46%', 'bar: joining a typo check running for 10 s (of 20) → 46%', bar(e));

  // A new check during the moment the bar shows full: it stays up for the new one.
  e = makeEnv({ ogm_eqa_check: [START({ typos: 'run', notes: 'off' }), START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [TYPOS, { hold: true }] }, { parts: ['typos'] });
  await e.click();
  check(bar(e).done, 'bar: first check done (full)');
  await e.run(300);
  await e.click();
  await e.run(700);
  bs = bar(e);
  check(bs.hidden === false && bs.active && !bs.done, 'bar: a second check right after → the first one\'s hide doesn\'t take the bar away', bs);

  /* ---- 2.13.0: Find videos ---- */
  const V = ['typos', 'videos', 'notes'];
  const vstate = (o) => ({ done: { success: true, data: Object.assign({ pending: false, status: 'done', count: 2, badge: '', html: '<ul>two</ul>', text: 'Videos: 2 suggestions.', limit: { limited: false } }, o || {}) } });
  const vpoll = (o) => ({ done: { success: true, data: { videos: vstate(o).done.data } } });
  const VSTART = { done: { success: true, data: { check_id: 'v1' } } };
  const press = async (env, el) => { env.handlers['click .ogm-eqa-find-videos, .ogm-eqa-videos-anyway'].call(el, { preventDefault() {} }); await new Promise((r) => setImmediate(r)); };
  const VE = (replies, opts, win, extra) => { const env = makeEnv(replies, Object.assign({ parts: V }, opts), win, extra); env.v = env.page.secs.videos; return env; };

  e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [vstate({ pending: true })], ogm_eqa_check_status: [vpoll({ pending: true }), { xhr: { status: 503 } }, vpoll()] });
  check(e.calls.length === 0 && !e.v.btn.props.disabled, 'videos: nothing is sent until the click');
  await press(e, e.v.btn);
  check(e.posts().join() === 'ogm_eqa_find_videos,ogm_eqa_check_videos' && e.calls[1].check_id === 'v1', 'videos: the start, then the search with its id', e.posts());
  check(e.v.btn.props.disabled && e.v.spin.cls.has('is-active') && /You can keep writing/.test(e.v.statusEl.text()), 'videos: working');
  check(!e.page.btn.props.disabled && e.page.spin.props.hidden === true, 'videos: Check this post stays on, no bar');
  await press(e, e.v.btn);
  check(e.calls.length === 2, 'videos: a second click does nothing');
  await e.run(9100);
  check(e.calls.slice(2).length === 3 && e.calls.slice(2).every((c) => c.action === 'ogm_eqa_check_status' && c.part === 'videos'), 'videos: free status checks, one that failed repeated', e.posts());
  check(e.v.bodyEl.htmlVal === '<ul>two</ul>' && e.v.doneEl.text() === 'Videos: 2 suggestions.' && e.v.statusEl.text() === '' && !e.v.btn.props.disabled && !e.v.spin.cls.has('is-active'), 'videos: shown, announced, ready again');
  await e.run(20000);
  check(e.calls.length === 5, 'videos: no more status checks once it’s done');

  // At the same time as a check: neither touches the other's words or button.
  e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [{ hold: true }], ogm_eqa_check: [START({ typos: 'run', notes: 'off' })], ogm_eqa_check_typos: [TYPOS] });
  await press(e, e.v.btn);
  await e.click();
  check(/You can keep writing/.test(e.v.statusEl.text()) && e.v.btn.props.disabled, 'videos: a check meanwhile leaves the search’s line alone', e.v.statusEl.texts);
  await e.release('ogm_eqa_check_videos', { xhr: { status: 500 } });
  check(e.v.statusEl.cls.has('is-error') && /Could not reach the server/.test(e.v.statusEl.text()) && !e.page.btn.props.disabled, 'videos: a failure is said in its own section');

  // The limit, now or from the page's start.
  e = VE({ ogm_eqa_find_videos: [{ xhr: { status: 429, responseJSON: { success: false, data: { limited: true, message: 'You can search again at 2:32 pm.', retry_in: 60 } } } }] });
  await press(e, e.v.btn);
  check(e.v.btn.props.disabled && e.v.lim.text() === 'You can search again at 2:32 pm.' && e.v.lim.props.hidden === false && e.v.statusEl.text() === '' && !e.page.btn.props.disabled && e.page.limit.props.hidden === true, 'videos: at the limit — only this button, and why');
  await e.run(61000);
  check(!e.v.btn.props.disabled && e.v.lim.props.hidden === true, 'videos: back on at the retry time');
  e = VE({}, { videosRetry: 30 });
  await e.run(29000);
  check(e.v.btn.props.disabled === true, 'videos: a page opened at the limit…');
  await e.run(1500);
  check(e.v.btn.props.disabled === false, 'videos: …gets the button back too');

  // A host kill, someone else's search, a reload mid-search.
  e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [{ xhr: { status: 502 } }], ogm_eqa_release_lock: [{ done: { success: true } }] });
  await press(e, e.v.btn);
  check(e.calls[2].action === 'ogm_eqa_release_lock' && e.calls[2].kind === 'videos' && e.calls[2].check_id === 'v1' && /server stopped this request/.test(e.v.statusEl.text()), 'videos: a host kill frees the lock', e.posts());
  e = VE({ ogm_eqa_find_videos: [{ done: { success: true, data: { check_id: '', videos: { pending: true } } } }], ogm_eqa_check_status: [vpoll()] });
  await press(e, e.v.btn);
  await e.run(3100);
  check(e.posts().join() === 'ogm_eqa_find_videos,ogm_eqa_check_status' && e.v.bodyEl.htmlVal === '<ul>two</ul>', 'videos: joins a search already running', e.posts());
  e = VE({ ogm_eqa_check_status: [vpoll({ pending: true }), vpoll()] }, { pending: ['videos'] });
  await e.run(3100);
  check(e.v.bodyEl.htmlVal === '<ul>two</ul>' && !e.page.btn.props.disabled && e.page.spin.props.hidden === true, 'videos: a reload mid-search picks it up, without the check’s bar');

  // Unsaved edits: held, then either way out.
  const vcl = { title: 'T', content: 'Saved' };
  e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [vstate()] }, {}, undefined, { classic: vcl });
  vcl.content = 'Edited';
  await press(e, e.v.btn);
  check(e.calls.length === 0 && e.v.heldRow.props.hidden === false && /aren’t saved/.test(e.v.statusEl.text()) && e.page.anywayRow.props.hidden === true, 'videos: held for unsaved edits');
  await press(e, e.v.held);
  check(e.calls.length === 2 && e.v.heldRow.props.hidden === true && e.v.bodyEl.htmlVal === '<ul>two</ul>', 'videos: or searched with the saved version');

  // Copy link.
  const copied = [];
  e = VE({}, {}, undefined, { navigator: { clipboard: { writeText: (t) => { copied.push(t); return { then(ok) { ok(); } }; } } } });
  const lk = new El('ogm-eqa-copy-link', { 'data-link': 'https://twitter.com/a/status/1', 'data-after': '4' });
  lk.parent = e.v;
  e.handlers['click .ogm-eqa-copy-link'].call(lk, { preventDefault() {} });
  check(copied[0] === 'https://twitter.com/a/status/1' && /on a line of its own after paragraph 4/.test(e.v.statusEl.text()), 'videos: Copy link, and where it goes', e.v.statusEl.text());

  // 2.13.1, the review: Copy link, two clicks at once, focus.
  {
  const clip = (ok) => ({ navigator: { clipboard: { writeText: () => ({ then(y, n) { (ok ? y : n)(); } }) } } });
  const link = (env) => { const b = new El('ogm-eqa-copy-link', { 'data-link': 'https://youtu.be/x', 'data-after': '4' }); b.label = new El('ogm-eqa-copy-label'); b.map['.ogm-eqa-copy-label'] = b.label; b.parent = env.v; return b; };
  const copy = (env, b) => env.handlers['click .ogm-eqa-copy-link'].call(b, { preventDefault() {} });
  const LIM = { limited: true, message: 'You can search again at 4:31 pm.', retry_in: 60 };
  e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [vstate({ limit: LIM })] }, {}, undefined, clip(true));
  await press(e, e.v.btn);
  let cb = link(e);
  copy(e, cb);
  check(e.v.btn.props.disabled && e.v.lim.text() === LIM.message && e.v.lim.props.hidden === false && /^Link copied/.test(e.v.statusEl.text()), 'videos: Copy link leaves the limit’s own line alone', [e.v.lim.text(), e.v.statusEl.text()]);
  check(cb.label.text() === 'Copied', 'videos: the button itself says Copied');
  await e.run(61000);
  check(cb.label.text() === 'Copy link' && !e.v.btn.props.disabled && e.v.lim.props.hidden === true && /^Link copied/.test(e.v.statusEl.text()), 'videos: then back to Copy link; the limit’s end takes only its own line');
  for (const ok of [true, false]) {
    e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [{ hold: true }] }, {}, undefined, Object.assign(clip(ok), { doc: { createElement() { throw new Error('no'); } } }));
    await press(e, e.v.btn);
    cb = link(e);
    copy(e, cb);
    check((ok ? /^Link copied/ : /^Couldn’t copy it\. The link is https:\/\/youtu\.be\/x/).test(e.v.statusEl.text()) && /Still searching…$/.test(e.v.statusEl.text()), 'videos: Copy link during a search says what happened, copied or not', e.v.statusEl.text());
  }
  const EXPIRED = { xhr: { status: 409, responseJSON: { success: false, data: { message: 'This search has expired — click Find videos again.' } } } };
  e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [EXPIRED], ogm_eqa_check_status: [vpoll({ html: 'old' }), vpoll({ pending: true }), vpoll()] });
  await press(e, e.v.btn);
  await e.run(9100);
  check(e.v.bodyEl.htmlVal === '<ul>two</ul>' && e.v.statusEl.text() === '' && !e.v.statusEl.cls.has('is-error') && !e.v.btn.props.disabled, 'videos: two people click at once — the first waits for the other’s search', [e.v.bodyEl.htmlVal, e.v.statusEl.texts]);
  e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [EXPIRED], ogm_eqa_check_status: [vpoll(), vpoll()] });
  await press(e, e.v.btn);
  await e.run(30000);
  check(e.calls.length === 4 && !e.v.btn.props.disabled, 'videos: …and stops asking if there is none', e.posts());

  const BODY = { body: {} };
  e = VE({ ogm_eqa_find_videos: [{ xhr: { status: 429, responseJSON: { success: false, data: LIM } } }] }, {}, undefined, { doc: { body: BODY.body } });
  DOC.activeElement = e.v.btn;
  await press(e, e.v.btn);
  check(DOC.activeElement === e.v.lim, 'videos: refused by the limit — focus goes to the line that says why', DOC.activeElement === DOC.body ? 'body' : 'other');
  DOC.activeElement = e.v.lim;
  await e.run(61000);
  check(DOC.activeElement === e.v.btn, 'videos: and back to the button when it’s on again');
  const vc2 = { title: 'T', content: 'Saved' };
  e = VE({ ogm_eqa_find_videos: [VSTART], ogm_eqa_check_videos: [vstate()] }, {}, undefined, { classic: vc2, doc: { body: {} } });
  vc2.content = 'Edited';
  await press(e, e.v.btn);
  DOC.activeElement = e.v.held;
  await press(e, e.v.held);
  check(DOC.activeElement === e.v.btn, 'videos: Search with the saved version anyway — focus comes back to Find videos', DOC.activeElement === DOC.body ? 'body' : 'other');
  }

  console.log('admin_js_test: ' + pass + ' passed, ' + fail + ' failed');
  process.exit(fail ? 1 : 0);
})();
