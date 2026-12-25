/**
 * Copydesk E2E, 2.12.0: Reader connection. Runs on a fresh site from
 * setup.sh (no FROM_ZIP):
 *
 *   bash tests/e2e/setup.sh <dir> <port>
 *   PHP_CLI_SERVER_WORKERS=4 php -S localhost:<port> -t <dir>/wp tests/e2e/router.php
 *   PLAYWRIGHT_CORE=…/playwright-core/index.mjs node tests/e2e/connection.mjs <dir> http://localhost:<port>
 *
 * - An upgraded site: on at Heartfelt with nothing saved, and notes from an
 *   earlier version say the post hasn't been read yet.
 * - Block editor: a check fills the section in from the notes' one request;
 *   the menu saves at once (no post save), survives a reload, and marks the
 *   reading as being for the old level; Write new notes reads for the new
 *   one; an edit marks it out of date; a save that fails puts the menu back;
 *   a check clicked while the menu saves waits for it.
 * - Classic editor: the same, and the menu never counts as an unsaved edit.
 * - Settings: the slider by keyboard and mouse, its words, saving, off.
 * - Widths: the box in the sidebar, Settings at 1440, 782, 600 and 320 px.
 * - Uninstall removes a post's own level.
 */
import fs from 'fs';
import { execFileSync } from 'child_process';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node tests/e2e/connection.mjs <scratch-dir> <base-url>'); process.exit(2); }
const { chromium } = await import(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const LSV = '/Applications/Local.app/Contents/Resources/extraResources/lightning-services';
const PHP = `${LSV}/php-8.2.29+0/bin/darwin-arm64/bin/php`;
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const POST = Number(fs.readFileSync(`${E}/post_id`, 'utf8').trim());
const CALLS = `${E}/wp/wp-content/cd-e2e-calls.jsonl`;

function wp(...args) {
  return execFileSync(PHP, ['-d', 'memory_limit=512M', WPCLI, `--path=${E}/wp`, ...args], { encoding: 'utf8', env: { ...process.env, OBJC_DISABLE_INITIALIZE_FORK_SAFETY: 'YES' } }).trim();
}
const wpEval = (code) => wp('eval', code);
const j = (v) => JSON.stringify(JSON.stringify(v));
const setOpts = (o) => wpEval(`foreach (json_decode(${j(o)}, true) as $k => $v) update_option($k, $v, false);`);
const getOpt = (k) => JSON.parse(wpEval(`echo wp_json_encode(get_option(${JSON.stringify(k)}, null));`) || 'null');
const patchSettings = (o) => wpEval(`$s = get_option('ogm_eqa_settings'); update_option('ogm_eqa_settings', array_merge($s, json_decode(${j(o)}, true)));`);
const meta = (k) => JSON.parse(wpEval(`echo wp_json_encode(get_post_meta(${POST}, ${JSON.stringify(k)}, true));`));
const calls = () => (fs.existsSync(CALLS) ? fs.readFileSync(CALLS, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const fresh = () => wpEval(`foreach (array_keys(get_post_meta(${POST})) as $k) if (strpos($k, '_ogm_eqa') === 0) delete_post_meta(${POST}, $k);`);

let pass = 0, fail = 0;
function check(ok, label, detail) {
  if (ok) { pass++; console.log('PASS: ' + label); return; }
  fail++; console.log('FAIL: ' + label + (detail !== undefined ? ' — ' + JSON.stringify(detail).slice(0, 900) : ''));
}
function headlessShell() {
  const root = `${process.env.HOME}/Library/Caches/ms-playwright`;
  for (const d of (fs.existsSync(root) ? fs.readdirSync(root) : []).filter((n) => n.startsWith('chromium_headless_shell-')).sort().reverse()) {
    const stack = [`${root}/${d}`];
    while (stack.length) {
      const p = stack.pop();
      for (const n of fs.readdirSync(p, { withFileTypes: true })) {
        if (n.isDirectory()) stack.push(`${p}/${n.name}`);
        else if (n.name === 'chrome-headless-shell') return `${p}/${n.name}`;
      }
    }
  }
  return '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
}

fs.mkdirSync(`${E}/shots`, { recursive: true });
const browser = await chromium.launch({ executablePath: process.env.CD_E2E_CHROME || headlessShell(), headless: true });
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: Number(process.env.CD_E2E_DPR || 1) });
const ck = JSON.parse(fs.readFileSync(`${E}/cookies.json`, 'utf8'));
await ctx.addCookies(Object.values(ck).map(([name, value]) => ({ name, value, domain: new URL(BASE).hostname, path: '/' })));
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => { errors.push(e.message); console.log('PAGE ERROR: ' + e.message); });
let dialogs = 0;
page.on('dialog', (d) => { dialogs++; d.accept().catch(() => {}); });
const ajax = [];
page.on('request', (r) => {
  const p = r.url().includes('admin-ajax.php') ? new URLSearchParams(r.postData() || '') : null;
  const action = p ? p.get('action') : null;
  if (action && action.startsWith('ogm_eqa')) ajax.push(action + (p.get('level') !== null ? ':' + p.get('level') : ''));
});

const box = '#ogm-eqa-metabox .ogm-eqa-box';
const sec = (p) => `${box} .ogm-eqa-section-${p}`;
const con = sec('connection');
const text = (sel) => page.$eval(sel, (el) => el.textContent.trim()).catch(() => null);
const value = (sel) => page.$eval(sel, (el) => el.value).catch(() => null);
async function openEditor() {
  await page.goto(`${BASE}/wp-admin/post.php?post=${POST}&action=edit`, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector(box, { state: 'attached', timeout: 60000 });
  await page.evaluate(() => { const p = document.getElementById('ogm-eqa-metabox'); if (p && p.classList.contains('closed')) p.querySelector('.handlediv, .handle-order-higher')?.click?.(); });
  await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
}
async function until(fn, ms = 20000) {
  const t0 = Date.now();
  while (Date.now() - t0 < ms) { if (await fn()) return true; await page.waitForTimeout(80); }
  return false;
}
const idle = () => page.evaluate((b) => {
  const bx = document.querySelector(b);
  return !bx.querySelector('.ogm-eqa-progress').classList.contains('is-active') && !bx.querySelector('.is-running') && !bx.querySelector('.ogm-eqa-check').disabled;
}, box);
async function waitDone() { await page.waitForTimeout(250); return until(idle, 30000); }
async function choose(v) { await page.selectOption(`${con} .ogm-eqa-connection-level`, v); }
const saved = () => until(async () => ['Saved.', 'Saved for the next check.'].includes(await text(`${con} .ogm-eqa-section-status`)));
/** Boxes that stick out of the section (px), and text cut off. */
const spill = (sel) => page.evaluate((s) => {
  const root = document.querySelector(s); if (!root) return ['missing'];
  const r = root.getBoundingClientRect(), out = [];
  root.querySelectorAll('*').forEach((el) => {
    if (el.classList.contains('screen-reader-text') || !el.offsetParent || el.closest('option, datalist')) return;
    const q = el.getBoundingClientRect();
    if (q.right > r.right + 1 || q.left < r.left - 1) out.push(el.className + ' ' + Math.round(q.right - r.right));
  });
  return out;
}, sel);
async function shot(name, sel) {
  const el = await page.$(sel);
  if (el) await el.screenshot({ path: `${E}/shots/${name}.png` }).catch((e) => console.log('shot ' + name + ': ' + e.message));
}

/* ========================================================== an upgrade === */
fresh();
patchSettings({ provider: 'anthropic', anthropic_api_key: 'test-key-e2e', anthropic_model: 'claude-haiku-5-5', check_limit: 0, notes_enabled: 1 });
setOpts({ cd_e2e_classic: 0, cd_e2e_mode: 'ok', cd_e2e_connection: '', cd_e2e_level_delay: 0, cd_e2e_level_fail: 0,
  cd_e2e_issues: [{ location: 'BODY', type: 'spelling', bad: 'approve a new', good: 'approve the new' }] });
const s0 = getOpt('ogm_eqa_settings');
check(s0.connection_enabled === undefined && s0.connection_level === undefined, 'upgrade: nothing about it saved yet (the shipped setting applies)');
wpEval(`update_post_meta(${POST}, '_ogm_eqa_notes', ['notes' => [['type' => 'source', 'paragraph' => 1, 'excerpt' => 'x', 'note' => 'Link the minutes.', 'why' => 'y', 'wording' => '', 'flags' => []]], 'add' => [], 'layout' => 'grow', 'order' => 'rank', 'gmt' => '2026-12-01 10:00:00', 'hash' => '', 'cost' => null]);`);
await openEditor();
check((await text(`${con} .ogm-eqa-section-body`) || '').startsWith('This post hasn’t been read for this yet. Write new notes to have it read for Heartfelt.'), 'upgrade: a post with 2.11 notes says it hasn\'t been read, at Heartfelt', await text(`${con} .ogm-eqa-section-body`));

/* ======================================================== block editor === */
fresh(); fs.rmSync(CALLS, { force: true });
await openEditor();
check(await page.$eval(`${con} .ogm-eqa-connection-level`, (el) => el.selectedOptions[0].textContent) === 'Site setting (Heartfelt)', 'block editor: the menu starts on the site setting');
check((await text(`${con} .ogm-eqa-section-body`)).includes('Check this post'), 'never checked: says what it is and what to click');
await shot('connection-1-unchecked', box);
ajax.length = 0;
await page.click(`${box} .ogm-eqa-check`);
check(await waitDone(), 'check: finishes');
let log = calls();
check(log.filter((c) => c.kind === 'notes').length === 1 && log.find((c) => c.kind === 'notes').connection_level === '4 Heartfelt' && log.find((c) => c.kind === 'notes').connection_schema === true && !ajax.some((a) => a.includes('connection')), 'check: one notes request, for Heartfelt; the section sends none', [log.map((c) => [c.kind, c.connection_level]), ajax]);
check((await text(`${con} .ogm-eqa-section-badge`)) === 'Cooler than Heartfelt' && (await page.$$(`${con} li.ogm-eqa-idea`)).length === 3, 'check: the reading and three ideas show', await text(con));
check((await page.$$(`${con} .ogm-eqa-copy`)).length === 1, 'check: the line with a number the story doesn\'t have is dropped, the idea kept');
check((await text(`${sec('notes')} .ogm-eqa-section-done`)).endsWith('Reader connection: cooler than Heartfelt, 3 suggestions.'), 'check: read aloud with the notes', await text(`${sec('notes')} .ogm-eqa-section-done`));
check((await spill(con)).length === 0, 'block editor: nothing sticks out of the sidebar', await spill(con));
await shot('connection-2-read', con);
await shot('connection-3-box', box);
await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: BASE });
await page.click(`${con} .ogm-eqa-copy`);
check(await until(async () => (await text(`${con} .ogm-eqa-section-status`)) === 'Copied. Edit it and check every fact before you publish.') && (await page.evaluate(() => navigator.clipboard.readText())) === 'For the shops downtown, the fee lands on every customer who drives in.', 'copy: the line itself, and the section says so', await text(`${con} .ogm-eqa-section-status`));

// The menu: saved at once, without saving the post.
const n0 = calls().length;
const modified = wpEval(`echo get_post(${POST})->post_modified_gmt;`);
ajax.length = 0;
await choose('2');
check(await saved() && String(meta('_ogm_eqa_connection')) === '2' && JSON.stringify(ajax) === '["ogm_eqa_connection:2"]', 'menu: saved at once, one request', [ajax, meta('_ogm_eqa_connection')]);
check(calls().length === n0 && wpEval(`echo get_post(${POST})->post_modified_gmt;`) === modified && (await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty())) === false, 'menu: no AI request, the post untouched and not "unsaved"');
check((await text(`${con} .ogm-eqa-stale`)) === 'This was read for Heartfelt. Write new notes to have it read for Restrained.', 'menu: the reading says what it was for', await text(`${con} .ogm-eqa-stale`));
await shot('connection-4-other-level', con);
await openEditor();
check(await value(`${con} .ogm-eqa-connection-level`) === '2' && (await text(`${con} .ogm-eqa-stale`)) !== null, 'reload: the post\'s own level is kept');
await page.click(`${con} .ogm-eqa-new-notes`);
await waitDone();
log = calls();
check(log.at(-1).kind === 'notes' && log.at(-1).connection_level === '2 Restrained' && (await text(`${con} .ogm-eqa-stale`)) === null && (await text(`${con} .ogm-eqa-section-badge`)) === 'Cooler than Restrained', 'Write new notes (its own button): read again for Restrained', [log.at(-1).connection_level, await text(con)]);

// Two quick choices end on the last; a check clicked meanwhile waits, then uses it.
setOpts({ cd_e2e_level_delay: 0.8 });
ajax.length = 0;
await choose('1'); await choose('5');
await page.click(`${sec('notes')} .ogm-eqa-new-notes`);
await page.waitForTimeout(250);
check(JSON.stringify(ajax) === '["ogm_eqa_connection:1"]' && (await text(`${con} .ogm-eqa-section-status`)) === 'Saving…', 'quick choices: one save at a time, the check waits', ajax);
check(await until(() => ajax.includes('ogm_eqa_check_notes')) && await waitDone(), 'quick choices: then the check starts by itself', ajax);
check(ajax[1] === 'ogm_eqa_connection:5' && ajax[2] === 'ogm_eqa_check' && String(meta('_ogm_eqa_connection')) === '5' && calls().at(-1).connection_level === '5 Full voice', 'quick choices: the last one is stored, and the check read for it', [ajax, calls().at(-1).connection_level]);
setOpts({ cd_e2e_level_delay: 0, cd_e2e_level_fail: 1 });
await choose('3');
check(await until(async () => (await text(`${con} .ogm-eqa-section-status`)) === 'Copydesk couldn’t save this. Please try again.') && await value(`${con} .ogm-eqa-connection-level`) === '5' && String(meta('_ogm_eqa_connection')) === '5', 'a save that fails: says so, and the menu goes back to the stored level');
setOpts({ cd_e2e_level_fail: 0 });
await choose('0');
check(await saved() && meta('_ogm_eqa_connection') === '', 'menu: Site setting removes the post\'s own level');

// The post changes: out of date after the save.
await page.evaluate(() => { const b = wp.data.select('core/block-editor').getBlocks()[0]; wp.data.dispatch('core/block-editor').updateBlockAttributes(b.clientId, { content: 'The city council voted 5-2 on Tuesday to approve a new parking fee downtown, after two hours of debate.' }); return wp.data.dispatch('core/editor').savePost(); });
await choose('5'); await saved();
await page.click(`${sec('notes')} .ogm-eqa-new-notes`); await waitDone();
await page.focus(`${con} .ogm-eqa-copy`);
await page.evaluate(() => { const b = wp.data.select('core/block-editor').getBlocks()[0]; wp.data.dispatch('core/block-editor').updateBlockAttributes(b.clientId, { content: 'The city council voted 5-2 on Tuesday to approve a new parking fee downtown.' }); return wp.data.dispatch('core/editor').savePost(); });
check(await until(async () => (await text(`${con} .ogm-eqa-stale`)) === 'The post has changed since it was read. Write new notes to have it read again.'), 'after an edit is saved: the reading says it\'s out of date', await text(`${con} .ogm-eqa-stale`));
check(await page.evaluate((c) => document.activeElement === document.querySelector(c + ' .ogm-eqa-copy'), con), '…and focus stays on Copy, not on the Write new notes that appears above it', await page.evaluate(() => document.activeElement.className));

/* ============================================ 2.12.1: the review's cases === */
fresh();
patchSettings({ check_limit: 1 });
await openEditor();
check(await page.getByRole('combobox', { name: 'Reader connection for This post' }).count() === 1, 'the menu\'s name says what it is for');
wpEval(`update_post_meta(${POST}, '_ogm_eqa_connection', 5);`); // as another tab would
await page.click(`${box} .ogm-eqa-check`); await waitDone();
check(await value(`${con} .ogm-eqa-connection-level`) === '5' && (await text(`${con} .ogm-eqa-section-badge`)) === 'Cooler than Full voice', 'a level changed in another tab: the check reads for it, and the menu follows', [await value(`${con} .ogm-eqa-connection-level`), await text(`${con} .ogm-eqa-section-badge`)]);
// The save is stored, but its reply never arrives.
let lost = 0;
await page.route('**/admin-ajax.php', async (r) => {
  if (!lost && (r.request().postData() || '').includes('ogm_eqa_connection')) { lost++; await r.fetch(); await r.abort(); return; }
  await r.continue();
});
await choose('2');
check(await saved() && lost === 1 && await value(`${con} .ogm-eqa-connection-level`) === '2' && String(meta('_ogm_eqa_connection')) === '2', 'a save whose reply is lost: a status check finds it was stored', [lost, await text(`${con} .ogm-eqa-section-status`), meta('_ogm_eqa_connection')]);
check((await text(`${con} .ogm-eqa-section-done`)) === 'Write new notes to have it read for Restrained.', 'and what to do next is there for screen readers', await text(`${con} .ogm-eqa-section-done`));
await page.unroute('**/admin-ajax.php');
const n1 = calls().length;
await page.click(`${con} .ogm-eqa-new-notes`);
check(await until(async () => /^This post was checked/.test(await text(`${con} .ogm-eqa-section-status`) || '')) && (await text(`${sec('notes')} .ogm-eqa-section-status`)) === '' && calls().length === n1, 'Write new notes past the limit: refused where it was clicked, nothing sent', [await text(`${con} .ogm-eqa-section-status`), calls().length - n1]);
await shot('connection-8-limit', con);
patchSettings({ check_limit: 0 });
setOpts({ cd_e2e_connection: { fit: 'right', summary: 'The people come first and the stakes are plain.', ideas: [] } });
await page.focus(`${con} .ogm-eqa-new-notes`);
await page.keyboard.press('Enter'); await waitDone();
check(await page.evaluate((c) => document.activeElement === document.querySelector(c + ' .ogm-eqa-section-title'), con) && (await text(`${con} .ogm-eqa-section-badge`)) === 'Right for Restrained', 'Write new notes by keyboard, a reading with nothing to click: focus goes to the section\'s title', await page.evaluate(() => document.activeElement.className || document.activeElement.tagName));
setOpts({ cd_e2e_mode_notes: 'error' });
await page.click(`${sec('notes')} .ogm-eqa-new-notes`); await waitDone();
check((await text(`${con} .ogm-eqa-section-status`)) === 'Not read this time — see Editor’s Notes below.' && (await text(`${con} .ogm-eqa-section-badge`)) === 'Right for Restrained', 'notes that fail: the section says so, and keeps its reading', await text(con));
setOpts({ cd_e2e_mode_notes: '', cd_e2e_connection: '' });

/* ====================================================== classic editor === */
fresh(); setOpts({ cd_e2e_classic: 1, cd_e2e_connection: { fit: 'hotter', summary: 'Loaded words in the first two paragraphs do the reader’s feeling for them.', ideas: [{ paragraph: 1, heading: 'Cut the loaded words in the opening', why: 'The facts are strong enough alone.', line: 'This line must never show at all.' }] } });
await openEditor();
await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized, null, { timeout: 30000 }).catch(() => {});
await page.waitForTimeout(1200);
await choose('1'); await saved();
ajax.length = 0;
await page.click(`${box} .ogm-eqa-check`);
await waitDone();
check(ajax[0] === 'ogm_eqa_check' && (await text(`${con} .ogm-eqa-section-badge`)) === 'Hotter than Just the facts' && calls().at(-1).kind !== undefined && calls().filter((c) => c.kind === 'notes').at(-1).connection_level === '1 Just the facts', 'classic editor: the menu isn\'t an unsaved edit; the check reads for Just the facts', [ajax, await text(`${con} .ogm-eqa-section-badge`)]);
check(!(await text(con)).includes('must never show') && (await page.$$(`${con} .ogm-eqa-copy`)).length === 0, 'classic editor: a post that runs hot gets no line to add');
check((await spill(con)).length === 0, 'classic editor: nothing sticks out of the box', await spill(con));
await shot('connection-5-classic-hot', con);
const d0 = dialogs;
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa-settings`, { waitUntil: 'domcontentloaded' });
check(dialogs === d0, 'classic editor: no "leave this page?" warning for the menu');

/* ============================================================ settings === */
const R = '#ogm-eqa-connection';
const words = async () => [await value(R), await text('.ogm-eqa-connection-name'), await page.$eval(R, (el) => el.getAttribute('aria-valuetext')), (await text('#ogm-eqa-connection-about')).slice(0, 24)];
await page.waitForSelector(R);
check(JSON.stringify(await words()) === JSON.stringify(['4', 'Heartfelt', 'Heartfelt', 'Leans toward an emotiona']), 'Settings: Heartfelt to begin with', await words());
const row = await page.$(`${R} >> xpath=ancestor::tr`);
await row.scrollIntoViewIfNeeded();
await row.screenshot({ path: `${E}/shots/connection-6-settings.png` });
await page.focus(R);
const top0 = await page.$eval('#ogm-eqa-notes-instructions', (el) => el.getBoundingClientRect().top + scrollY);
const seen = [];
await page.keyboard.press('Home');
const tall = [];
for (let i = 0; i < 5; i++) { seen.push((await words())[1]); tall.push(await page.$eval('#ogm-eqa-connection-about', (el) => el.offsetHeight)); await page.keyboard.press('ArrowRight'); }
check(new Set(tall).size === 1, 'Settings: every description fits the space kept for it', tall);
check(JSON.stringify(seen) === JSON.stringify(['Just the facts', 'Restrained', 'Balanced', 'Heartfelt', 'Full voice']), 'Settings: the arrow keys step through the five, each named', seen);
check(Math.abs((await page.$eval('#ogm-eqa-notes-instructions', (el) => el.getBoundingClientRect().top + scrollY)) - top0) < 1, 'Settings: the page below holds still as the slider moves');
const rb = await (await page.$(R)).boundingBox();
await page.mouse.click(rb.x + rb.width * 0.25, rb.y + rb.height / 2);
check((await words())[1] === 'Restrained', 'Settings: and by mouse', await words());
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.click('#submit')]);
let st = getOpt('ogm_eqa_settings');
check(Number(st.connection_level) === 2 && Number(st.connection_enabled) === 1 && (await words())[1] === 'Restrained' && (await page.$eval('.ogm-eqa-glance', (el) => el.textContent)).includes('Reader connectionRestrained'), 'Settings: saved, and shown at a glance', [st.connection_level, st.connection_enabled]);
for (const [w, h] of [[1440, 900], [782, 900], [600, 900], [320, 700]]) {
  await page.setViewportSize({ width: w, height: h });
  const o = await page.evaluate((sel) => { const s = document.querySelector(sel).closest('td').querySelector('.ogm-eqa-connection-setting'), r = s.getBoundingClientRect(); return { right: Math.round(r.right), left: Math.round(r.left), page: document.documentElement.scrollWidth, slider: Math.round(document.querySelector(sel).getBoundingClientRect().width), win: innerWidth }; }, R);
  check(o.left >= 0 && o.right <= o.win && o.slider > 150, `Settings at ${w} px: the slider fits`, o);
  if (w === 320) { const r2 = await page.$(`${R} >> xpath=ancestor::tr`); await r2.screenshot({ path: `${E}/shots/connection-7-settings-320.png` }); }
}
await page.setViewportSize({ width: 1440, height: 1000 });
await page.uncheck('input[type="checkbox"][name="ogm_eqa_settings[connection_enabled]"]');
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.click('#submit')]);
st = getOpt('ogm_eqa_settings');
check(Number(st.connection_enabled) === 0 && Number(st.connection_level) === 2, 'Settings: turned off, the level remembered', [st.connection_enabled, st.connection_level]);
setOpts({ cd_e2e_classic: 0 });
await openEditor();
check((await page.$$(con)).length === 0, 'off: no section in the box');
await page.click(`${sec('notes')} .ogm-eqa-new-notes`); await waitDone();
log = calls().filter((c) => c.kind === 'notes').at(-1);
check(log.connection_level === null && log.connection_schema === false && (await text(`${sec('notes')} .ogm-eqa-section-body`)).includes('Copy'), 'off: a check asks nothing about it, and the notes work as before', [log.connection_level, log.connection_schema]);
check(errors.length === 0, 'no script errors on any page', errors);

/* =========================================================== uninstall === */
wpEval(`update_post_meta(${POST}, '_ogm_eqa_connection', 3); define('WP_UNINSTALL_PLUGIN', 'copydesk/copydesk.php'); include WP_PLUGIN_DIR . '/copydesk/uninstall.php';`);
check(wpEval(`global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key LIKE '\\\\_ogm\\\\_eqa%'");`) === '0', 'uninstall: no Copydesk post meta left, the level included');

await browser.close();
console.log(`connection: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
