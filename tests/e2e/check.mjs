/**
 * Copydesk 2.x E2E: drives the real Copydesk box in the block editor (headless
 * Chrome) against the throwaway site from setup.sh + the fake provider —
 * from the 1.16 upgrade through 2.1.0's ranked notes, suggested wording,
 * Copy, the leftover-blanks line, and 2.2.0's paragraphs to add (drafts,
 * highlighted numbers, pasting one into the block editor) and the typo
 * check's "conflict" finding, to 2.5.0's paragraphs to paste (the count
 * setting, the notes folded under "More suggestions") and an emoji in an
 * embedded tweet on a site whose tables are utf8mb3.
 *
 *   FROM_ZIP=<1.16 zip> bash tests/e2e/setup.sh <E> 8831   (then start a 1.16
 *     background scan of the story post and a scheduled post — see SPEC.md
 *     "Testing"), swap the plugin to this repo, serve with
 *   PHP_CLI_SERVER_WORKERS=4 php -S localhost:8831 -t <E>/wp tests/e2e/router.php
 *   node tests/e2e/check.mjs <E> http://localhost:8831
 *
 * Needs playwright-core (PLAYWRIGHT_CORE=<path to its index.mjs>) and Chrome.
 * Screenshots land in <E>/shots. Steps run in order; each prints PASS/FAIL.
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node check.mjs <scratch-dir> <base-url>'); process.exit(2); }
const { chromium } = await import(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const LSV = '/Applications/Local.app/Contents/Resources/extraResources/lightning-services';
const PHP = `${LSV}/php-8.2.29+0/bin/darwin-arm64/bin/php`;
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const POST = Number(fs.readFileSync(`${E}/post_id`, 'utf8').trim());
const VERSION = fs.readFileSync(new URL('../../copydesk.php', import.meta.url), 'utf8').match(/\* Version:\s+(\S+)/)[1];
fs.mkdirSync(`${E}/shots`, { recursive: true });

function wp(...args) {
  return execFileSync(PHP, ['-d', 'memory_limit=512M', WPCLI, `--path=${E}/wp`, ...args], { env: { ...process.env, OBJC_DISABLE_INITIALIZE_FORK_SAFETY: 'YES' }, encoding: 'utf8' }).trim();
}
const wpEval = (code) => wp('eval', code);
const opt = (k) => { try { return JSON.parse(wp('option', 'get', k, '--format=json')); } catch { return null; } };
const setOpt = (k, v) => wpEval(`update_option(${JSON.stringify(k)}, json_decode(${JSON.stringify(JSON.stringify(v))}, true), false);`);
const patchSettings = (o) => wpEval(`$s = get_option('ogm_eqa_settings'); update_option('ogm_eqa_settings', array_merge($s, json_decode(${JSON.stringify(JSON.stringify(o))}, true)));`);
const CALLS = `${E}/wp/wp-content/cd-e2e-calls.jsonl`;
const calls = () => (fs.existsSync(CALLS) ? fs.readFileSync(CALLS, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const cronHooks = () => JSON.parse(wpEval(`$o = []; foreach ((array) _get_cron_array() as $ts => $hooks) foreach ($hooks as $h => $evs) foreach ($evs as $e) if (strpos($h, 'ogm_eqa') === 0) $o[] = [$h, $e['args']]; echo json_encode($o);`));
const setBody = (extra) => wpEval(`$p = get_post(${POST}); wp_update_post(['ID' => ${POST}, 'post_content' => preg_replace('#<!-- e2e -->.*#s', '', $p->post_content) . "<!-- e2e --><!-- wp:paragraph --><p>${extra}</p><!-- /wp:paragraph -->"]);`);

let pass = 0, fail = 0;
function check(ok, label, detail) {
  if (ok) { pass++; console.log('PASS: ' + label); return; }
  fail++; console.log('FAIL: ' + label + (detail !== undefined ? ' — ' + JSON.stringify(detail).slice(0, 600) : ''));
}

// System Chrome launched headless quits ~31 s in; Playwright's headless shell stays up.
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
const browser = await chromium.launch({ executablePath: process.env.CD_E2E_CHROME || headlessShell(), headless: true });
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: new URL(BASE).origin });
const ck = JSON.parse(fs.readFileSync(`${E}/cookies.json`, 'utf8'));
const host = new URL(BASE).hostname;
await ctx.addCookies(Object.values(ck).map(([name, value]) => ({ name, value, domain: host, path: '/' })));
const page = await ctx.newPage();
const ajax = [];
page.on('request', (r) => {
  const action = r.url().includes('admin-ajax.php') ? new URLSearchParams(r.postData() || '').get('action') : null;
  if (action && action.startsWith('ogm_eqa')) ajax.push({ t: Date.now(), action });
});
page.on('pageerror', (e) => console.log('PAGE ERROR: ' + e.message));
page.on('crash', () => console.log('PAGE CRASHED'));
let closing = false;
page.on('close', () => { if (!closing) console.log('PAGE CLOSED'); });
page.on('dialog', (d) => { console.log('DIALOG: ' + d.type() + ' ' + d.message()); d.dismiss().catch(() => {}); });
browser.on('disconnected', () => { if (!closing) console.log('BROWSER DISCONNECTED'); });

const box = '#ogm-eqa-metabox .ogm-eqa-box';
const sec = (p) => `${box} .ogm-eqa-section-${p}`;
async function openEditor() {
  await page.goto(`${BASE}/wp-admin/post.php?post=${POST}&action=edit`, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector(box, { state: 'attached', timeout: 60000 });
  // The block editor shows side meta boxes in the Post sidebar; open the panel if it's closed.
  await page.evaluate(() => { const p = document.getElementById('ogm-eqa-metabox'); if (p && p.classList.contains('closed')) p.querySelector('.handlediv, .handle-order-higher')?.click?.(); });
  await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
}
const isRunning = (p) => page.$eval(sec(p), (el) => el.classList.contains('is-running')).catch(() => null);
// Waits until the check is over (spinner off). at[part] = ms until that part's
// section stopped running (timed only once it was seen running: sections start
// running when the start request answers, not on the click itself).
async function waitDone(parts, ms) {
  const t0 = Date.now(), at = {}, seen = {};
  while (Date.now() - t0 < ms) {
    for (const p of parts) {
      const r = await isRunning(p);
      if (r) seen[p] = true;
      else if (seen[p] && !(p in at)) at[p] = Date.now() - t0;
    }
    const spinning = await page.$eval(`${box} .ogm-eqa-progress`, (s) => s.classList.contains('is-active')).catch(() => false); // 2.7.1: the bar
    if (!spinning) { for (const p of parts) if (!(p in at)) at[p] = Date.now() - t0; return at; }
    await page.waitForTimeout(100);
  }
  return at;
}
const text = (sel) => page.$eval(sel, (el) => el.textContent.trim()).catch(() => null);
const btnDisabled = () => page.$eval(`${box} .ogm-eqa-check`, (b) => b.disabled);
async function click() { ajax.length = 0; await page.click(`${box} .ogm-eqa-check`); }

/* ================================================================ upgrade === */
check(opt('ogm_eqa_version') === null, 'before: 1.16 left no ogm_eqa_version');
const before = cronHooks();
check(before.some(([h]) => h === 'ogm_eqa_scan_post') && before.some(([h]) => h === 'ogm_eqa_scan_poll'), 'before: 1.16 scheduled an automatic scan and a job poll', before);
await page.goto(`${BASE}/wp-admin/`, { waitUntil: 'domcontentloaded' });
const after = cronHooks();
check(opt('ogm_eqa_version') === VERSION, `upgrade: version ${VERSION} recorded on the first admin page`, opt('ogm_eqa_version'));
check(!after.some(([h]) => h === 'ogm_eqa_scan_post' || h === 'ogm_eqa_scan_poll'), 'upgrade: the automatic scan and the old poll are unscheduled', after);
check(after.some(([h, a]) => h === 'ogm_eqa_job_poll' && a[0] === POST), 'upgrade: the running 1.16 job gets the new backstop poll', after);
check(String(opt('ogm_eqa_notes_off_default')) === '1', 'upgrade: settings without notes_enabled → notes stay off');
check((opt('ogm_eqa_settings') || {}).trigger_statuses !== undefined, 'upgrade: saved settings untouched');

/* ======================================================= admin surface === */
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa`, { waitUntil: 'domcontentloaded' });
check(page.url().includes('page=ogm-editorial-qa-settings'), 'the old Reports address lands on Settings', page.url());
const menu = await page.$$eval('#toplevel_page_ogm-editorial-qa-settings .wp-submenu a', (as) => as.map((a) => a.textContent.trim()));
check(JSON.stringify(menu) === JSON.stringify(['Settings', 'Costs']), 'menu: Settings and Costs only', menu);
await page.goto(`${BASE}/wp-admin/edit.php`, { waitUntil: 'domcontentloaded' });
const cols = await page.$$eval('#posts-filter thead th', (ths) => ths.map((t) => t.id));
check(cols.filter((id) => id.includes('ogm')).join() === 'ogm_eqa_typos' && cols.indexOf('ogm_eqa_typos') === cols.indexOf('date') - 1, 'Posts list (2.7.0): one Copydesk column, Typos & grammar, before Date', cols);

/* ================================== the 1.16 job finishes in the 2.0 box === */
setOpt('cd_e2e_bg_delay', 100000); // keep the 1.16 job running while the editor opens
await openEditor();
check(!(await page.$(sec('notes'))), 'notes off: no Notes section');
const pickedUp = (await page.$(`${sec('typos')}[data-pending="1"]`)) !== null;
check(pickedUp && (await btnDisabled()) && (await isRunning('typos')), 'load: the running 1.16 job shows as pending; button off');
setOpt('cd_e2e_bg_delay', 0); // …and let it finish
let at = await waitDone(['typos'], 90000);
check('typos' in at && (await text(`${sec('typos')} .ogm-eqa-section-title .ogm-eqa-badge`)) === 'Clean', `the 1.16 job's result lands (after ${at.typos} ms of status checks)`, await text(sec('typos')));
check(ajax.every((a) => a.action === 'ogm_eqa_check_status'), 'picked up with status checks only (nothing re-sent)', ajax);
check(!wpEval(`echo get_post_meta(${POST}, '_ogm_eqa_scan_job', true) ? 'job' : '';`), 'the job is cleared');

// Notes off, unchanged post: the first 2.0 click. A 1.16 result has no signature → typos run once.
let n0 = calls().length;
await click();
at = await waitDone(['typos'], 60000);
const firstParts = ajax.map((a) => a.action);
check(!firstParts.includes('ogm_eqa_check_notes'), 'notes off: no notes request', firstParts);
const sig = wpEval(`echo get_post_meta(${POST}, '_ogm_eqa_typos_sig', true);`);
check(/^[0-9a-f]{64}$/.test(sig), 'a 2.0 typos result stores its signature', sig);
n0 = calls().length;
await click();
await waitDone(['typos'], 20000);
check(calls().length === n0 && JSON.stringify(ajax.map((a) => a.action)) === '["ogm_eqa_check"]' && (await text(`${sec('typos')} .ogm-eqa-section-status`)).startsWith('Unchanged since the last check'), 'unchanged + notes off: the stored result, no AI request', ajax);

/* ================================================== Settings: turn notes on === */
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa-settings`, { waitUntil: 'domcontentloaded' });
check((await text('body')).includes('Limit') && !!(await page.$('#ogm-eqa-check-limit')), 'Settings: the Limit row');
check(await page.$eval('input[name="ogm_eqa_settings[notes_enabled]"]', (i) => !i.checked), 'Settings: notes shown off after the upgrade');
check(await page.$eval('input[name="ogm_eqa_settings[notes_wording]"]', (i) => i.checked), 'Settings: "Write the paragraphs out, ready to paste" on by default');
check((await page.$eval('#ogm-eqa-notes-adds', (s) => s.value)) === '2' && JSON.stringify(await page.$$eval('#ogm-eqa-notes-adds option', (os) => os.map((o) => o.value))) === '["1","2","3"]', 'Settings (2.5.0): Paragraphs to add, 1–3, 2 by default');
await page.check('input[name="ogm_eqa_settings[notes_enabled]"]');
// 2.8.0: a re-check keeps the notes by default (tests/e2e/recheck.mjs); this
// suite's checks write new ones each time, as before.
await page.check('input[name="ogm_eqa_settings[notes_recheck]"][value="new"]');
await page.fill('#ogm-eqa-check-limit', '2');
await page.fill('#ogm-eqa-check-window', '1');
await page.screenshot({ path: `${E}/shots/settings.png`, fullPage: true });
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.click('#submit')]);
const saved = opt('ogm_eqa_settings');
check(saved.notes_wording === 1 && saved.notes_adds === 2, 'saved: wording stays on; 2 paragraphs to add', [saved.notes_wording, saved.notes_adds]);
check(saved.notes_enabled === 1 && saved.check_limit === 2 && saved.check_window === 1 && saved.trigger_statuses === undefined, 'saved: notes on, 2 per 1 minute; the auto-scan setting dropped', saved);

/* ============================== OpenAI background: both parts, side by side === */
setOpt('cd_e2e_bg_delay', 14);
setOpt('cd_e2e_issues', [{ location: 'BODY', type: 'spelling', bad: 'teh budget', good: 'the budget' }, { location: 'BODY', type: 'grammar', bad: 'The council have', good: 'The council has' }]);
setBody('The council have said teh budget will be published next week.');
wpEval(`delete_post_meta(${POST}, '_ogm_eqa_checks');`);
await openEditor();
n0 = calls().length;
await click();
at = await waitDone(['typos', 'notes'], 90000);
const bg = calls().slice(n0).filter((c) => c.kind === 'scan' || c.kind === 'notes');
check(bg.length === 2 && bg.every((c) => c.background), 'OpenAI: one background job per part', bg.map((c) => [c.kind, c.background, c.t]));
// "Together" is timed in the browser: a php -S worker can accept both part
// requests at once and then serve them one after the other (seen once in a
// 2.1.0 run, 8 s apart), which says nothing about Copydesk.
const sentAt = (a) => (ajax.find((x) => x.action === a) || {}).t;
check(Math.abs(sentAt('ogm_eqa_check_typos') - sentAt('ogm_eqa_check_notes')) < 1000, 'OpenAI: both parts sent from the page together', ajax.map((a) => [a.action, a.t]));
check(ajax.filter((a) => a.action === 'ogm_eqa_check_status').length >= 1, 'OpenAI: the parts outlast the 10 s wait → status checks finish them', ajax.map((a) => a.action));
// 2.6.0: fixes read wrong → right; the pill is in the section title.
const tPairs = await page.$$eval(`${sec('typos')} li.ogm-eqa-fix`, (ls) => ls.map((l) => [l.querySelector('.ogm-eqa-fix-bad')?.textContent, l.querySelector('.ogm-eqa-fix-good')?.textContent].join(' → ')));
check((await text(`${sec('typos')} .ogm-eqa-section-title .ogm-eqa-badge`)) === '2 to fix' && tPairs.includes('teh budget → the budget') && tPairs.includes('The council have → The council has'), 'typos: a spelling and a grammar fix, wrong → right, "2 to fix" in the title', tPairs);
check(!(await page.$(`${sec('typos')} .ogm-eqa-section-body .ogm-eqa-badge`)) && !(await page.$(`${sec('typos')} ol`)), 'typos (2.6.0): no pill in the body, no numbered list');
const nCount = await page.$$eval(`${sec('notes')} .ogm-eqa-section-body li`, (l) => l.length);
check(nCount >= 5, 'notes: shown in their own section', nCount);
const scanIn = JSON.stringify((bg.find((c) => c.kind === 'scan') || {}).input || '');
const notesIn = JSON.stringify((bg.find((c) => c.kind === 'notes') || {}).input || '');
check(scanIn.startsWith("\"Today's date: ") && notesIn.includes("Today's date: "), 'both requests carry today\'s date (typos: so a recent date isn\'t "fixed")', scanIn.slice(0, 120));
await page.$eval(box, (el) => el.scrollIntoView());
await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/box-openai.png` });

/* ============================================================ the limit === */
// 1 check used (2 per minute). One more is allowed (typos reused, notes run); then the limit.
setOpt('cd_e2e_bg_delay', 0);
await click();
await waitDone(['notes'], 30000);
check(JSON.stringify(ajax.map((a) => a.action)) === '["ogm_eqa_check","ogm_eqa_check_notes"]', '2nd check: typos reused, notes run', ajax.map((a) => a.action));
const limText = await text(`${box} .ogm-eqa-limit`);
check(await btnDisabled() && /^This post was checked 2 times in the last minute\. You can check it again at \d{1,2}:\d\d [ap]m\.$/.test(limText) && await page.$eval(`${box} .ogm-eqa-limit`, (p) => !p.hidden), 'limit reached: the line, button off', limText);
await page.$eval(`${box} .ogm-eqa-check`, (b) => { b.disabled = false; });
n0 = calls().length;
await click();
await page.waitForTimeout(1500);
check(calls().length === n0 && JSON.stringify(ajax.map((a) => a.action)) === '["ogm_eqa_check"]' && await btnDisabled(), 'a forced 3rd click is refused by the server (429): nothing sent', ajax);
await openEditor();
check(await btnDisabled() && (await page.$eval(`${box} .ogm-eqa-check`, (b) => +b.dataset.retryIn)) > 0, 'reload while limited: rendered off with data-retry-in');
const t0 = Date.now();
await page.waitForFunction((s) => !document.querySelector(s).disabled, `${box} .ogm-eqa-check`, { timeout: 75000 }).catch(() => {});
check(!(await btnDisabled()) && Date.now() - t0 <= 65000, `the button turns itself back on (${Math.round((Date.now() - t0) / 1000)} s)`);

/* ==================================== Claude direct: parallel, per-section === */
patchSettings({ provider: 'anthropic', anthropic_api_key: 'test-key-e2e', anthropic_model: 'claude-haiku-5-5', check_limit: 0 });
setOpt('cd_e2e_delay_scan', 1); setOpt('cd_e2e_delay_notes', 6);
setBody('The council have said teh budget will be published next week. Updated.');
await openEditor();
n0 = calls().length;
const tc = Date.now();
await click();
at = await waitDone(['typos', 'notes'], 60000);
const direct = calls().slice(n0);
check(direct.length === 2 && direct.every((c) => c.url.includes('anthropic') && !c.background), 'Claude: two direct requests', direct.map((c) => [c.kind, c.url]));
check(direct.length === 2 && Math.abs(direct[0].t - direct[1].t) < 1.5, 'Claude: sent side by side (not one after the other)', direct.map((c) => c.t));
check(at.typos < at.notes - 2500, `Claude: typos shown first (${at.typos} ms), notes when ready (${at.notes} ms)`);
check(Date.now() - tc < 1000 + 6000 + 5000, 'Claude: total ≈ the slower part, not the sum');
await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/box-claude.png` });

/* ===================================================== host kill (502) === */
setOpt('cd_e2e_delay_scan', 0); setOpt('cd_e2e_delay_notes', 0); setOpt('cd_e2e_mode_notes', 'kill');
await click();
at = await waitDone(['notes'], 30000);
const killMsg = await text(`${sec('notes')} .ogm-eqa-section-status`);
check(/^Your server stopped this request after \d+ seconds?, before the AI finished\./.test(killMsg) && killMsg.includes('a lower Effort or a faster model'), 'notes 502: the plain message', killMsg);
check(ajax.some((a) => a.action === 'ogm_eqa_release_lock'), 'notes 502: the page frees the lock', ajax.map((a) => a.action));
await page.waitForTimeout(800);
check(wpEval(`echo get_transient('ogm_eqa_notes_lock_${POST}') === false ? 'free' : 'held';`) === 'free', 'notes 502: lock is free afterwards');
setOpt('cd_e2e_mode_notes', '');
await click();
await waitDone(['notes'], 30000);
check((await page.$$eval(`${sec('notes')} .ogm-eqa-section-body li`, (l) => l.length)) >= 5 && (await text(`${sec('notes')} .ogm-eqa-section-status`)) === '', 'the next check writes notes normally');
setOpt('cd_e2e_mode_scan', 'kill');
setBody('Killed typos run.');
await click();
await waitDone(['typos', 'notes'], 30000);
const tk = await text(`${sec('typos')} .ogm-eqa-section-status`);
check(tk.startsWith('Your server stopped this request') && tk.includes('a faster model') && !tk.includes('Effort'), 'typos 502: message without Effort advice', tk);
check((await page.$$eval(`${sec('notes')} .ogm-eqa-section-body li`, (l) => l.length)) >= 5, 'typos 502: notes still arrive');
setOpt('cd_e2e_mode_scan', '');

/* ================================== 2.1: ranked notes, suggested wording === */
// Claude direct (no limit since the Claude section); wording on (the default).
const glance = async () => page.$$eval('.ogm-eqa-glance li', (ls) => { const l = ls.find((x) => x.textContent.includes('Editor’s Notes')); return l ? l.querySelector('.value').textContent.trim() : null; });
const noteSel = `${sec('notes')} li.ogm-eqa-note:not(.ogm-eqa-add)`;
const addSel = `${sec('notes')} li.ogm-eqa-add`;
// 2.2.0: the typo check also reports the story contradicting itself (both versions must be in the text).
setOpt('cd_e2e_issues', [{ location: 'BODY', type: 'spelling', bad: 'teh budget', good: 'the budget' }, { location: 'BODY', type: 'grammar', bad: 'The council have', good: 'The council has' },
  { location: 'BODY', type: 'conflict', bad: 'Doe, 52,', good: 'Doe, 54,' }, { location: 'BODY', type: 'conflict', bad: 'Doe, 52,', good: 'Doe, 99,' }]);
setBody('The council have said teh budget will be published next week. Mayor Doe, 52, agreed, and Doe, 54, is expected to sign it. Wording run.');
await openEditor();
n0 = calls().length;
await click();
await waitDone(['typos', 'notes'], 60000);
const nreq = calls().slice(n0).find((c) => c.kind === 'notes');
const sreq = calls().slice(n0).find((c) => c.kind === 'scan');
check(!!nreq && nreq.wording_schema && nreq.wording_block, 'wording on: the notes request asks for wording (schema + prompt block)', nreq);
check(!!nreq && !nreq.note_wording_schema && nreq.count_line === 2, 'wording on (2.5.0): only the paragraphs are drafted; "Return exactly 2 items in add"', nreq && [nreq.note_wording_schema, nreq.count_line]);
check(!!nreq && nreq.never_restate === true && nreq.every_sentence === true, 'wording on (2.5.1): the never-restate and every-sentence rules reach the provider', nreq && [nreq.never_restate, nreq.every_sentence]);
check(!!nreq && nreq.speaker_rule === true, 'wording on (2.5.2): the never-split-a-speaker rule reaches the provider', nreq && nreq.speaker_rule);
check(!!sreq && sreq.tk_rule, 'typo prompt: never flag a [TK: …] blank', sreq);
check(!!sreq && sreq.conflict_rule && nreq.grow_schema, '2.2.0: the typo prompt has the conflict rule; the notes schema asks for paragraphs to add', [sreq && sreq.conflict_rule, nreq.grow_schema]);
const fixes = await page.$$eval(`${sec('typos')} ul.ogm-eqa-fixes li`, (ls) => ls.map((l) => l.classList.contains('ogm-eqa-fix-conflict') ? [...l.querySelectorAll('.ogm-eqa-fix-both')].map((b) => b.textContent).join(' or ') + ' ' + l.querySelector('.ogm-eqa-fix-hint').textContent : l.textContent.trim()));
check(fixes.includes('Doe, 52, or Doe, 54, — the story says both; check which is right') && fixes.length === 3 && (await text(`${sec('typos')} .ogm-eqa-badge`)) === '3 to fix', 'conflict: shown in Typos & grammar; the one with a version not in the text dropped', fixes);
const types = await page.$$eval(noteSel, (ls) => ls.map((l) => (l.className.match(/ogm-eqa-note-(\w+)/) || [])[1]));
check(JSON.stringify(types) === JSON.stringify(['question', 'perspective', 'source', 'context', 'context']), 'notes: in the order the AI ranked them; the Verify note dropped (no corrections)', types);
const where = await page.$$eval(`${noteSel} .ogm-eqa-note-where`, (ls) => ls.map((l) => l.textContent.trim()));
check(where[0].startsWith('¶1') && where[1].startsWith('¶4') && where[3] === 'Whole story', 'notes: each keeps its ¶ label', where);
// 2.2.0: up to 2 paragraphs to add under Editor's Notes; 2.5.0: then the 5 notes, folded under More suggestions (5).
const groups = await page.$$eval(`${sec('notes')} ul.ogm-eqa-notes`, (ul) => ul.map((u) => u.querySelectorAll('li.ogm-eqa-note').length));
const heads = await page.$$eval(`${sec('notes')} h3`, (hs) => hs.map((h) => h.textContent.trim()));
check(JSON.stringify(groups) === '[2,5]' && JSON.stringify(heads) === JSON.stringify(['Editor’s Notes']), 'notes: 2 paragraphs to add under "Editor’s Notes", then 5 notes', { groups, heads });
const fold = `${sec('notes')} details.ogm-eqa-more`;
check((await text(`${fold} > summary`)) === 'More suggestions (5)' && !(await page.$eval(fold, (d) => d.open)) && (await page.$$(`${fold} li.ogm-eqa-note`)).length === 5 && !(await page.isVisible(`${noteSel} >> nth=0`)), 'fold (2.5.0): the notes folded under "More suggestions (5)", closed', await text(`${fold} > summary`));
const addHeads = await page.$$eval(`${addSel} .ogm-eqa-note-head`, (ls) => ls.map((l) => l.textContent.trim()));
check(addHeads[0].startsWith('Add after ¶2 “Supporters said the fee will fund') && addHeads[1] === 'Add at the end', 'paragraphs to add: where each goes', addHeads);
const draftPs = await page.$$eval(`${addSel}:first-child .ogm-eqa-note-wording-text p`, (ps) => ps.map((p) => p.textContent));
check(draftPs.length === 2 && draftPs[0].startsWith('Downtown meters were removed in 2009') && draftPs[1].startsWith('The money will go to repaving'), 'drafts: two paragraphs, shown as two', draftPs);
// 2.4.0: a draft or wording with a [TK: …] blank isn't shown; the item stays, and says why only in data-no-draft.
const noDraft = await page.$$eval(`${sec('notes')} li.ogm-eqa-note`, (ls) => ls.map((l) => l.getAttribute('data-no-draft') || ''));
check(JSON.stringify(noDraft) === JSON.stringify(['', 'placeholder', '', '', '', '', '']) && (await page.$$(`${addSel}:nth-child(2) .ogm-eqa-note-wording`)).length === 0, 'drafts (2.4.0): the one with a blank dropped, the item kept; data-no-draft says why (2.5.0: notes aren\'t drafted)', noDraft);
check((await page.$$eval(`${sec('notes')} mark.ogm-eqa-flag`, (m) => m.map((x) => x.textContent))).join('|') === '2009', 'highlighted: the year in the draft — a number the story doesn\'t have');
check((await page.$$(`${sec('notes')} .ogm-eqa-flag-hint`)).length === 1 && (await text(`${addSel}:first-child .ogm-eqa-add-check`)) === 'Check: City council records.', 'drafts: the highlight explained; where to check');
check((await text(`${sec('typos')} .ogm-eqa-section-done`)) !== '' && (await text(`${sec('notes')} .ogm-eqa-section-done`)) === 'Editor’s Notes: 2 paragraphs to add, 5 more suggestions.', 'screen readers: each part announces what it found', [await text(`${sec('typos')} .ogm-eqa-section-done`), await text(`${sec('notes')} .ogm-eqa-section-done`)]);
check(await page.$eval(`${sec('notes')} .ogm-eqa-section-done`, (p) => p.classList.contains('screen-reader-text') && p.getAttribute('role') === 'status' && p.getBoundingClientRect().width <= 1), 'screen readers: the announcement is a live region, visually hidden');
// 2.5.0: notes aren't drafted (the model's note wording is ignored), so they have nothing to copy.
check((await page.$$(`${noteSel} .ogm-eqa-note-wording`)).length === 0 && (await page.$$(`${noteSel} .ogm-eqa-copy`)).length === 0, 'notes (2.5.0): no wording, no Copy');
check((await page.$$(`${sec('notes')} mark.ogm-eqa-blank`)).length === 0 && !(await text(sec('notes'))).includes('[TK'), 'wording (2.4.0): no blanks anywhere in the notes');
await page.$eval(`${sec('notes')}`, (el) => el.scrollIntoView());
await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/box-wording.png` });
await page.click(`${fold} > summary`);
check(await page.$eval(fold, (d) => d.open) && await page.isVisible(`${noteSel} >> nth=0`), 'fold: a click opens More suggestions');
// The open box is taller than the sidebar's scroll area: shoot the viewport at the fold.
await page.$eval(`${fold} > summary`, (s) => s.scrollIntoView({ block: 'center' }));
await page.screenshot({ path: `${E}/shots/box-more.png` });
// 2.6.1 (review): every block-editor save re-renders the box from a status
// request; an open More suggestions stays open, and focus on its summary
// comes back to the new one. (data-old marks the element that was replaced.)
ajax.length = 0;
await page.$eval(fold, (d) => { d.dataset.old = '1'; });
await page.focus(`${fold} > summary`);
await page.evaluate(() => wp.data.dispatch('core/editor').savePost());
for (let i = 0; i < 40 && !ajax.some((a) => a.action === 'ogm_eqa_check_status'); i++) await page.waitForTimeout(250);
await page.waitForFunction((s) => !document.querySelector(s).dataset.old, fold, { timeout: 10000 }).catch(() => {});
const kept = await page.evaluate((s) => { const d = document.querySelector(s); return { replaced: !d.dataset.old, open: d.open, focus: document.activeElement === d.querySelector('summary') }; }, fold);
check(kept.replaced && kept.open && kept.focus, 'save (2.6.1): the re-render keeps More suggestions open, focus on its summary', { kept, ajax });
await page.click(`${fold} > summary`);

// 2.2.0: Copy a drafted paragraph — both paragraphs, the blank line between them kept.
const draftCopy = `${addSel}:first-child .ogm-eqa-copy`;
const DRAFT0 = 'Downtown meters were removed in 2009, when the council made parking free to draw shoppers back to Main Street. The fee approved Tuesday brings paid parking back for the first time since then.\n\nThe money will go to repaving the busiest downtown blocks, and the council plans to review the rates after a year.';
check((await page.$eval(draftCopy, (b) => b.getAttribute('aria-label'))) === 'Copy suggested paragraphs', 'draft Copy: labelled for paragraphs');
// 2.6.0: a quieter box, as the browser lays it out.
check(!!(await page.$(`${addSel}:first-child .ogm-eqa-note-head .ogm-eqa-copy`)) && (await page.$eval(`${addSel}:first-child .ogm-eqa-note-text`, (e) => e.classList.contains('ogm-eqa-add-caption') && getComputedStyle(e).fontWeight === '400')), 'card (2.6.0): Copy in the top line; what it does as a light caption');
const quiet = await page.evaluate(() => {
  const d = document.querySelector('.ogm-eqa-section-notes .ogm-eqa-disclaimer'), s = getComputedStyle(d);
  const w = document.querySelector('.ogm-eqa-section-notes .ogm-eqa-add-draft'), ws = getComputedStyle(w);
  const b = document.querySelector('.ogm-eqa-check').getBoundingClientRect(), h = document.querySelector('.ogm-eqa-hint').getBoundingClientRect();
  const lab = document.querySelector('.ogm-eqa-add-draft .ogm-eqa-note-wording-label').getBoundingClientRect();
  return { box: s.borderTopStyle === 'none' && s.backgroundColor === 'rgba(0, 0, 0, 0)' && getComputedStyle(d, '::before').content === 'none',
           draft: ws.borderTopStyle === 'none' && ws.backgroundColor === 'rgba(0, 0, 0, 0)',
           // Beside the button when the box is wide (the classic editor's main column); in the block
           // editor's sidebar the row wraps and the hint sits right under it.
           width: Math.round(document.querySelector('.ogm-eqa-box').getBoundingClientRect().width),
           row: document.querySelector('.ogm-eqa-box').getBoundingClientRect().width >= 420 ? (h.top < b.bottom && h.bottom > b.top && h.left > b.right) : (h.top >= b.bottom - 1 && h.top - b.bottom < 12),
           label: lab.width <= 1 && lab.height <= 1 };
});
check(quiet.box && quiet.draft && quiet.row && quiet.label, 'layout (2.6.0): the reminder is a plain line (no box, no icon); the draft has no inner box; its label is for screen readers only; the hint beside the button (or just under it in a narrow sidebar)', quiet);
await page.click(draftCopy);
await page.waitForTimeout(300);
const clip2 = await page.evaluate(() => navigator.clipboard.readText());
check(clip2 === DRAFT0, 'draft Copy: the exact two paragraphs are on the clipboard', clip2);
check((await text(`${sec('notes')} .ogm-eqa-section-status`)) === 'Copied. Edit it and check every fact before you publish.', 'draft Copy: the edit-and-check reminder (no blanks)');
check((await text(draftCopy)) === 'Copied' && await page.evaluate((s) => document.activeElement === document.querySelector(s), draftCopy), 'Copy: "Copied"; focus stays on the button');
await page.waitForTimeout(2200);
check((await text(draftCopy)) === 'Copy', 'Copy: back to "Copy" after 2 s');

// A writer's own [TK: …] blanks, saved: the blanks line appears without a reload.
// (From 2.4.0 drafts never have blanks, but writers still use them.)
check(await page.$eval(`${box} .ogm-eqa-blanks`, (p) => p.hidden), 'blanks line: hidden while the post has none');
ajax.length = 0;
n0 = calls().length;
await page.evaluate(async (t) => {
  wp.data.dispatch('core/block-editor').insertBlocks(wp.blocks.createBlock('core/paragraph', { content: t }));
  await wp.data.dispatch('core/editor').savePost();
}, 'The fee will cost [TK: hourly rate] an hour at downtown meters, starting [TK: start date].');
await page.waitForFunction((s) => !document.querySelector(s).hidden, `${box} .ogm-eqa-blanks`, { timeout: 20000 }).catch(() => {});
const bl = await text(`${box} .ogm-eqa-blanks`);
check(bl === 'This post still has 2 blanks to fill in: [TK: hourly rate], [TK: start date].', 'save (block editor): the blanks line appears, no reload', bl);
check(calls().length === n0 && ajax.length >= 1 && ajax.every((a) => a.action === 'ogm_eqa_check_status'), 'save: one free status request; nothing sent to the AI', ajax);
await openEditor();
check((await text(`${box} .ogm-eqa-blanks`)) === bl && !(await page.$eval(`${box} .ogm-eqa-blanks`, (p) => p.hidden)), 'reload: the line is rendered with the box');
await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/box-blanks.png` });
wpEval(`$p = get_post(${POST}); wp_update_post(['ID' => ${POST}, 'post_content' => str_replace(['[TK: hourly rate]', '[TK: start date]'], ['two dollars', 'March 1'], $p->post_content)]);`);
await click();
await waitDone(['typos', 'notes'], 60000);
check(await page.$eval(`${box} .ogm-eqa-blanks`, (p) => p.hidden), 'filled in elsewhere: the next click hides the line');

// 2.2.0: paste the draft into the block editor as a writer would — the block
// editor's own paste handling turns the two paragraphs into two blocks — then save.
// Reload first: the blanks above were filled in the database, not in this editor.
await openEditor();
ajax.length = 0;
const pasted = await page.evaluate(async (t) => {
  const blocks = wp.blocks.pasteHandler({ HTML: '', plainText: t, mode: 'BLOCKS' });
  wp.data.dispatch('core/block-editor').insertBlocks(blocks);
  await wp.data.dispatch('core/editor').savePost();
  return blocks.map((b) => [b.name, b.attributes.content && b.attributes.content.toString ? b.attributes.content.toString() : String(b.attributes.content)]);
}, clip2);
check(pasted.length === 2 && pasted.every((b) => b[0] === 'core/paragraph') && pasted[0][1].startsWith('Downtown meters were removed in 2009') && pasted[1][1].startsWith('The money will go to'), 'paste: the draft becomes two paragraph blocks', pasted);
for (let i = 0; i < 40 && !ajax.some((a) => a.action === 'ogm_eqa_check_status'); i++) await page.waitForTimeout(250);
await page.waitForTimeout(1000);
check(ajax.length >= 1 && await page.$eval(`${box} .ogm-eqa-blanks`, (p) => p.hidden), 'paste + save (2.4.0): the draft has no blanks, so the blanks line stays hidden', { ajax, line: await text(`${box} .ogm-eqa-blanks`) });
await openEditor(); // the inserted blocks are selected, so the Post sidebar (and the box) is hidden until a reload
await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/box-drafts.png` });

// Wording off.
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa-settings`, { waitUntil: 'domcontentloaded' });
check((await glance()) === '2 drafted paragraphs', 'sidebar: "2 drafted paragraphs"', await glance());
await page.uncheck('input[name="ogm_eqa_settings[notes_wording]"]');
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.click('#submit')]);
check(opt('ogm_eqa_settings').notes_wording === 0 && (await glance()) === '2 paragraphs to suggest', 'saved: wording off; sidebar "2 paragraphs to suggest"', await glance());
setBody('The council have said teh budget will be published next week. Wording off.');
await openEditor();
n0 = calls().length;
await click();
await waitDone(['typos', 'notes'], 60000);
const nreq2 = calls().slice(n0).find((c) => c.kind === 'notes');
check(!!nreq2 && !nreq2.wording_schema && !nreq2.wording_block && nreq2.count_line === 2, 'wording off: the request has no wording schema or block; still the count line', nreq2);
check((await page.$$(`${sec('notes')} .ogm-eqa-note-wording`)).length === 0 && (await page.$$(noteSel)).length === 5 && (await page.$$(addSel)).length === 2 && !!(await page.$(fold)), 'wording off: no drafts or wording; still 2 paragraphs to add + 5 notes, folded');

// 2.5.0: three paragraphs to add (the fake reply always has three: after ¶2, at the end, after ¶3).
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa-settings`, { waitUntil: 'domcontentloaded' });
await page.selectOption('#ogm-eqa-notes-adds', '3');
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.click('#submit')]);
check(opt('ogm_eqa_settings').notes_adds === 3 && (await glance()) === '3 paragraphs to suggest' && (await page.$eval('#ogm-eqa-notes-adds', (s) => s.value)) === '3', 'saved (2.5.0): 3 paragraphs; sidebar "3 paragraphs to suggest"', await glance());
setBody('The council have said teh budget will be published next week. Three to add.');
await openEditor();
n0 = calls().length;
await click();
await waitDone(['typos', 'notes'], 60000);
check(calls().slice(n0).find((c) => c.kind === 'notes')?.count_line === 3 && (await page.$$(addSel)).length === 3, 'notes_adds 3: "Return exactly 3 items in add"; all three shown');
const heads3 = await page.$$eval(`${addSel} .ogm-eqa-note-head .ogm-eqa-note-type`, (ls) => ls.map((l) => l.textContent.trim()));
check(JSON.stringify(heads3) === JSON.stringify(['Add after ¶2', 'Add after ¶3', 'Add at the end']), 'story order (2.5.1): ¶2, ¶3, then at the end — not the model\'s order (¶2, end, ¶3)', heads3);
const sent3 = calls().slice(n0).find((c) => c.kind === 'notes');
check(!!sent3 && sent3.never_restate === true && sent3.every_sentence === false, 'sent (2.5.1), drafts off: the prompt\'s never-restate rule; no drafts block', sent3 && [sent3.never_restate, sent3.every_sentence]);
check(!!sent3 && sent3.speaker_rule === true, 'sent (2.5.2), drafts off: the speaker rule is in the prompt, so it still goes', sent3 && sent3.speaker_rule);

// Keyboard: Enter on the button; when the check ends, focus is back on it.
await page.focus(`${box} .ogm-eqa-check`);
await page.keyboard.press('Enter');
await waitDone(['typos', 'notes'], 60000);
check(await page.evaluate((s) => document.activeElement === document.querySelector(s), `${box} .ogm-eqa-check`), 'keyboard: focus returns to Check this post when the check ends');

/* ======================== 2.5.0: an emoji in a tweet, utf8mb3 tables === */
// An older site's tables hold only 3-byte characters. WordPress stores the
// post's emoji as entities, Copydesk decodes them for the AI, and before
// 2.5.0 the notes job holding them was refused without an error: every
// check of the story ended "the server may have cut the request off".
wpEval(`global $wpdb; $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_ogm\\_eqa%'"); foreach ([$wpdb->posts, $wpdb->postmeta] as $t) $wpdb->query("ALTER TABLE $t CONVERT TO CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci");`);
check(wpEval(`global $wpdb; echo $wpdb->get_col_charset($wpdb->postmeta, 'meta_value') . ' ' . $wpdb->get_col_charset($wpdb->posts, 'post_content');`) .replace(/mb3/g, '') === 'utf8 utf8', 'utf8mb3: both tables converted');
patchSettings({ provider: 'openai', openai_api_key: 'test-key-e2e', openai_model: 'gpt-4o-mini', notes_adds: 2, notes_wording: 1 });
setOpt('cd_e2e_bg_delay', 3);
const TWEET = '<blockquote class="twitter-tweet"><p lang="en" dir="ltr">Reportedly dropped by 3 attorneys over unpaid fees \u{1F440}\u{1F1EA}\u{1F1FA}</p>&mdash; A Fan (@fan)</blockquote>';
wpEval(`wp_update_post(['ID' => ${POST}, 'post_content' => get_post(${POST})->post_content . ${JSON.stringify(TWEET)}]);`);
check(wpEval(`echo strpos(get_post(${POST})->post_content, '&#x1f440;') !== false ? 'entity' : 'other';`) === 'entity', 'utf8mb3: WordPress stored the emoji as an entity (as on the site that failed)');
await openEditor();
n0 = calls().length;
await click();
await waitDone(['typos', 'notes'], 90000);
const ereq = calls().slice(n0).find((c) => c.kind === 'notes');
check(!!ereq && ereq.background && ereq.input.includes('\u{1F440}'), 'emoji: the notes job went out in the background with the emoji itself', ereq && [ereq.background, ereq.input.slice(-160)]);
const eNotes = await text(sec('notes'));
check(!eNotes.includes('cut the request off') && !eNotes.includes('couldn’t save') && (await page.$$(addSel)).length === 2 && (await page.$$(noteSel)).length === 5, 'emoji (2.5.0): the notes arrive — no "cut off", no save error', eNotes.slice(0, 300));
check(wpEval(`echo get_post_meta(${POST}, '_ogm_eqa_notes', true) ? 'stored' : 'none';`) === 'stored', 'emoji: the notes record is stored');
await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/box-emoji.png` });

/* ============================== 2.6.3: jobs OpenAI never starts === */
// OpenAI accepts both requests and leaves them queued. After the wait (10 s
// here, 30 s normally) the page's status checks cancel each job and send it
// again directly — one per status check — and the box keeps waiting until
// each result is stored (a slow direct notes reply proves it: no reload).
wpEval(`foreach (['_ogm_eqa_checks', '_ogm_eqa_notes', '_ogm_eqa_report', '_ogm_eqa_typos_sig', '_ogm_eqa_scanned_hash'] as $k) delete_post_meta(${POST}, $k);`);
setOpt('cd_e2e_bg_queued', 1); setOpt('cd_e2e_queue_wait', 10); setOpt('cd_e2e_bg_delay', 0); setOpt('cd_e2e_delay_notes', 5);
setBody('The council have said teh budget will be published next week. Queued run.');
await openEditor();
n0 = calls().length;
const tq = Date.now();
await click();
at = await waitDone(['typos', 'notes'], 120000);
const qSecs = Math.round((Date.now() - tq) / 1000);
const qc = calls().slice(n0);
const qk = (k, b) => qc.filter((c) => c.kind === k && c.background === b);
check(qk('scan', true).length === 1 && qk('notes', true).length === 1 && qk('scan', false).length === 1 && qk('notes', false).length === 1, 'never started: each part went out in the background, then once directly', qc.map((c) => [c.kind, c.background]));
const qCancels = qc.filter((c) => c.kind === 'cancel');
// By the log's order, not its times: they're to 10 ms, and a cancel and the
// send right after it, in one request, can share one.
const qDirect = qc.map((c, i) => ((c.kind === 'scan' || c.kind === 'notes') && !c.background ? i : -1)).filter((i) => i >= 0);
check(qCancels.length === 2 && qDirect.length === 2 && qDirect.every((d, k) => qc.slice(0, d).filter((c) => c.kind === 'cancel').length >= k + 1), 'never started: both jobs cancelled before being sent again', qc.map((c) => [c.kind, c.t]));
check(qk('scan', false)[0]?.timeout === 45 && qk('notes', false)[0]?.timeout === 90, 'sent again with the usual timeouts (typos 45 s, notes 90 s)', [qk('scan', false)[0]?.timeout, qk('notes', false)[0]?.timeout]);
const qStatus = ajax.filter((a) => a.action === 'ogm_eqa_check_status').length;
check((await text(`${sec('typos')} .ogm-eqa-section-title .ogm-eqa-badge`)) === '2 to fix' && (await page.$$(noteSel)).length === 5 && (await text(`${sec('notes')} .ogm-eqa-section-status`)) === '' && (await text(`${sec('typos')} .ogm-eqa-section-status`)) === '', `never started: both results shown without a reload (${qSecs} s, ${qStatus} status checks)`);
check(qSecs < 60, `never started: done in ${qSecs} s, not after a 3-minute cutoff`);
await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/box-resent.png` });
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa-costs`, { waitUntil: 'domcontentloaded' });
// The newest four: this run's (2.9.0 lists every request, direct and Anthropic ones too).
const qRows = (await page.$$eval('.ogm-eqa-request-log tbody tr', (trs) => trs.map((tr) => [...tr.cells].map((c) => c.textContent.trim())))).slice(0, 4);
const qEnds = qRows.map((r) => r[9]).sort();
check(JSON.stringify(qEnds) === JSON.stringify(['Done (sent directly)', 'Done (sent directly)', 'Sent again: never started', 'Sent again: never started']), 'Costs: each part listed as sent again, then done directly', qRows);
check(qRows.filter((r) => r[9] === 'Done (sent directly)').every((r) => /^\d[\d,]* *$/.test(r[8]) || r[8] === '—'), 'Costs: a direct reply\'s output without a thinking count', qRows.map((r) => r[8]));
await page.screenshot({ path: `${E}/shots/costs-resent.png`, fullPage: true });
setOpt('cd_e2e_bg_queued', 0); setOpt('cd_e2e_queue_wait', ''); setOpt('cd_e2e_delay_notes', 0);

/* ================================================================ logs === */
const log = fs.existsSync(`${E}/debug.log`) ? fs.readFileSync(`${E}/debug.log`, 'utf8') : '';
const ours = log.split('\n').filter((l) => /copydesk/i.test(l) && /(Warning|Notice|Fatal|Deprecated|Error)/.test(l));
check(ours.length === 0, 'debug.log: no PHP warnings/notices/errors from Copydesk', ours.slice(0, 5));

closing = true;
await browser.close();
console.log(`e2e: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
