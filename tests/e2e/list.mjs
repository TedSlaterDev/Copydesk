/**
 * Copydesk E2E, 2.10.0: Check on the Posts list, for a post never checked.
 * Runs on a fresh site from setup.sh (no FROM_ZIP):
 *
 *   bash tests/e2e/setup.sh <dir> <port>
 *   PHP_CLI_SERVER_WORKERS=4 php -S localhost:<port> -t <dir>/wp tests/e2e/router.php
 *   PLAYWRIGHT_CORE=…/playwright-core/index.mjs node tests/e2e/list.mjs <dir> http://localhost:<port>
 *
 * - The cells: Check (named for its post) on posts never checked; the dash
 *   on a password-protected post; a checked post's pill; the box script
 *   loaded, the marks script not.
 * - Enter on Check: typos only (no notes request), the new pill in place,
 *   focus on the new cell, the result announced (wp.a11y).
 * - Two clicks: the second waits ("Waiting…") and starts after the first.
 * - The editor afterwards: the typo result reused, the notes written.
 * - A host kill (502): said in the cell, the lock freed, Check again works.
 * - An OpenAI background job past the part's 10 s wait: "Still checking…",
 *   then the status checks bring the pill.
 * - Quick Edit redraws a row: its new Check works. No API key: no Check,
 *   no script. A phone-width list: Check in the row's details.
 * - 2.10.1 (review): a Quick Edit save while the row's check runs — the
 *   result lands on the redrawn row, one check in all; a post trashed after
 *   the list loaded — its Check is refused, nothing sent.
 */
import fs from 'fs';
import { execFileSync } from 'child_process';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node tests/e2e/list.mjs <scratch-dir> <base-url>'); process.exit(2); }
const { chromium } = await import(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const LSV = '/Applications/Local.app/Contents/Resources/extraResources/lightning-services';
const PHP = `${LSV}/php-8.2.29+0/bin/darwin-arm64/bin/php`;
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const CALLS = `${E}/wp/wp-content/cd-e2e-calls.jsonl`;

function wp(...args) {
  return execFileSync(PHP, ['-d', 'memory_limit=512M', WPCLI, `--path=${E}/wp`, ...args], { encoding: 'utf8', env: { ...process.env, OBJC_DISABLE_INITIALIZE_FORK_SAFETY: 'YES' } }).trim();
}
const wpEval = (code) => wp('eval', code);
const setOpt = (k, v) => wpEval(`update_option(${JSON.stringify(k)}, json_decode(${JSON.stringify(JSON.stringify(v))}, true), false);`);
const patchSettings = (o) => wpEval(`$s = get_option('ogm_eqa_settings'); update_option('ogm_eqa_settings', array_merge($s, json_decode(${JSON.stringify(JSON.stringify(o))}, true)));`);
const meta = (id, k) => JSON.parse(wpEval(`echo wp_json_encode(get_post_meta(${id}, ${JSON.stringify(k)}, true));`) || 'null');
const calls = () => (fs.existsSync(CALLS) ? fs.readFileSync(CALLS, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const BODY = (n) => `<!-- wp:paragraph --><p>The council voted 5-2 on Tuesday to approve teh fee for story ${n}, and the mayor said the money would pay for street repairs across the city.</p><!-- /wp:paragraph -->` +
  '<!-- wp:paragraph --><p>Downtown shop owners said the fee would drive customers away from the area, and several of them spoke at the hearing.</p><!-- /wp:paragraph -->' +
  '<!-- wp:paragraph --><p>The fee takes effect next month after a public hearing at city hall, where residents can speak for three minutes each.</p><!-- /wp:paragraph -->';
let minute = 0;
function newPost(title, extra = {}) {
  // Each a minute newer, so the list (newest first) shows the last one made at the top.
  const date = new Date(Date.now() + 3600000 + (++minute) * 60000).toISOString().slice(0, 19).replace('T', ' ');
  const args = ['post', 'create', '--post_type=post', '--post_status=draft', `--post_title=${title}`, `--post_content=${extra.content || BODY(minute)}`, `--post_date=${date}`, '--porcelain'];
  if (extra.password) args.push(`--post_password=${extra.password}`);
  return Number(wp(...args));
}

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

// Claude, direct requests, notes on (so a check that sent notes would show it).
patchSettings({ provider: 'anthropic', anthropic_api_key: 'test-key-e2e', anthropic_model: 'claude-haiku-5-5', check_limit: 3, check_window: 20, notes_enabled: 1 });
setOpt('cd_e2e_classic', 0); setOpt('cd_e2e_mode', 'ok'); setOpt('cd_e2e_mode_scan', ''); setOpt('cd_e2e_delay_scan', 0);
setOpt('cd_e2e_issues', [{ location: 'BODY', type: 'spelling', bad: 'teh fee', good: 'the fee' }]);
// One page, however many posts earlier runs on this site left.
wpEval(`update_user_meta(1, 'edit_post_per_page', 200);`);

const P = {};
P.done = newPost('List: already checked');
wpEval(`update_post_meta(${P.done}, '_ogm_eqa_report', OGM_Editorial_QA::NO_TYPOS); update_post_meta(${P.done}, '_ogm_eqa_issue_count', 0);`);
P.locked = newPost('List: password protected', { password: 'pw' });
P.quick = newPost('List: quick edit me');
P.bg = newPost('List: background job');
P.kill = newPost('List: host kill');
P.two = newPost('List: second in line', { content: '<!-- wp:paragraph --><p>The council voted on Tuesday to approve the fee, and the mayor said the money would pay for street repairs across the city.</p><!-- /wp:paragraph -->' });
P.one = newPost('List: first in line');
P.key = newPost('List: keyboard check');

fs.mkdirSync(`${E}/shots`, { recursive: true });
const browser = await chromium.launch({ executablePath: process.env.CD_E2E_CHROME || headlessShell(), headless: true });
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const ck = JSON.parse(fs.readFileSync(`${E}/cookies.json`, 'utf8'));
await ctx.addCookies(Object.values(ck).map(([name, value]) => ({ name, value, domain: new URL(BASE).hostname, path: '/' })));
const page = await ctx.newPage();
// CD_E2E_JS=<file>: serve that copy of ogm-eqa-admin.js instead (to see a test fail on an older script).
if (process.env.CD_E2E_JS) await page.route('**/ogm-eqa-admin.js*', (r) => r.fulfill({ path: process.env.CD_E2E_JS, contentType: 'application/javascript' }));
const errors = [];
page.on('pageerror', (e) => { errors.push(e.message); console.log('PAGE ERROR: ' + e.message); });
const ajax = [];
page.on('request', (r) => {
  const p = r.url().includes('admin-ajax.php') ? new URLSearchParams(r.postData() || '') : null;
  const action = p ? p.get('action') : null;
  if (action && action.startsWith('ogm_eqa')) ajax.push({ action, post: p.get('post_id'), only: p.get('only'), cell: p.get('cell'), t: Date.now() });
});

const cellSel = (id) => `#post-${id} .ogm-eqa-col`;
const cellText = (id) => page.$eval(cellSel(id), (el) => el.textContent.replace(/\s+/g, ' ').trim()).catch(() => null);
async function openList() {
  await page.goto(`${BASE}/wp-admin/edit.php?post_type=post&orderby=date&order=desc`, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector('#the-list', { timeout: 60000 });
}
// Until the post's cell has a pill (or ms pass).
async function waitPill(id, ms = 30000) {
  try { await page.waitForSelector(`${cellSel(id)} .ogm-eqa-badge`, { timeout: ms }); return true; } catch (e) { return false; }
}

/* ----------------------------------------------------------- the cells */
await openList();
const scripts = await page.$$eval('script[src]', (s) => s.map((x) => x.src).filter((u) => u.includes('/copydesk/')));
const VER = wpEval('echo OGM_EQA_VERSION;');
check(scripts.some((u) => u.includes(`ogm-eqa-admin.js?ver=${VER}`)) && !scripts.some((u) => u.includes('ogm-eqa-marks')), `list: the box script (${VER}) loaded, not the marks script`, scripts);
const keyBtn = page.getByRole('button', { name: 'Check typos and grammar: List: keyboard check' });
// The words seen: the button's own text, not its screen-reader words.
const seen = await keyBtn.evaluate((b) => b.firstChild && b.firstChild.nodeValue).catch(() => null);
check(await keyBtn.count() === 1 && seen === 'Check', 'list: a post never checked shows Check, named for its post', [await keyBtn.count(), seen]);
check(await page.$(`${cellSel(P.locked)} .ogm-eqa-col-check`) === null && (await cellText(P.locked)) === '—Not checked', 'list: a password-protected post: the dash', await cellText(P.locked));
check(await page.$(`${cellSel(P.done)} .ogm-eqa-col-check`) === null && (await cellText(P.done)) === 'Clean', 'list: a checked post: its pill, no Check', await cellText(P.done));
await page.screenshot({ path: `${E}/shots/list-check-before.png`, clip: { x: 0, y: 0, width: 1440, height: 700 } });

/* ------------------------------------------------- Enter on the button */
const before = calls().length;
await keyBtn.focus();
await page.keyboard.press('Enter');
await page.waitForFunction((sel) => { const s = document.querySelector(sel + ' .ogm-eqa-col-status'); return !s || /Checking/.test(s.textContent); }, cellSel(P.key), { timeout: 5000 }).catch(() => {});
check(await waitPill(P.key), 'Enter: the post\'s pill appears in place');
check((await cellText(P.key)) === '1 to fix' && await page.$(`${cellSel(P.key)} .ogm-eqa-col-check`) === null, 'Enter: "1 to fix", no Check', await cellText(P.key));
const focus = await page.evaluate(() => { const a = document.activeElement; return a ? { cls: a.className, post: a.getAttribute('data-post-id'), tab: a.getAttribute('tabindex') } : null; });
check(focus && focus.cls === 'ogm-eqa-col' && Number(focus.post) === P.key && focus.tab === '-1', 'Enter: focus on the new cell', focus);
const ring = await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle);
check(ring === 'solid', 'Enter: the focused cell is outlined (:focus-visible)', ring);
await page.waitForFunction(() => /List: keyboard check: 1 to fix/.test((document.getElementById('a11y-speak-polite') || {}).textContent || ''), null, { timeout: 5000 }).catch(() => {});
const spoken = await page.$eval('#a11y-speak-polite', (el) => el.textContent).catch(() => null);
check(/List: keyboard check: 1 to fix/.test(spoken || ''), 'Enter: the result announced for screen readers', spoken);
const sent = calls().slice(before);
check(sent.length === 1 && sent[0].kind === 'scan', 'Enter: one AI request, for typos — no notes', sent.map((c) => c.kind));
const keyAjax = ajax.filter((a) => Number(a.post) === P.key).map((a) => a.action + (a.only ? ':' + a.only : ''));
check(keyAjax.join() === 'ogm_eqa_check:typos,ogm_eqa_check_typos', 'Enter: the start asks for typos only, then the part', keyAjax);
const ck1 = meta(P.key, '_ogm_eqa_checks');
check(Array.isArray(ck1) && ck1.length === 1 && ck1[0].quick === 1 && JSON.stringify(ck1[0].parts) === '["typos"]' && meta(P.key, '_ogm_eqa_notes') === '', 'Enter: counted as a quick typos check; no notes written', ck1);

/* ------------------------------------------------------ one at a time */
setOpt('cd_e2e_delay_scan', 3);
await page.click(`${cellSel(P.one)} .ogm-eqa-col-check`);
await page.click(`${cellSel(P.two)} .ogm-eqa-col-check`);
const waiting = await page.$eval(`${cellSel(P.two)} .ogm-eqa-col-status`, (s) => s.textContent).catch(() => null);
const busy = await page.$eval(`${cellSel(P.one)} .ogm-eqa-col-status`, (s) => s.textContent).catch(() => null);
check(waiting === 'Waiting…' && busy === 'Checking…', 'two clicks: the first "Checking…", the second "Waiting…"', [busy, waiting]);
check(await page.$eval(`${cellSel(P.two)} .ogm-eqa-col-check`, (b) => b.getAttribute('aria-disabled')) === 'true', 'the waiting button is aria-disabled');
check(await waitPill(P.one) && await waitPill(P.two), 'both pills appear');
const oneTypos = ajax.find((a) => Number(a.post) === P.one && a.action === 'ogm_eqa_check_typos');
const twoStart = ajax.find((a) => Number(a.post) === P.two && a.action === 'ogm_eqa_check');
// The first's AI answer takes 3 s; run at once, the second would start within
// a few ms of it. (Playwright's finished-request times lag the page's own by a ms or so.)
check(oneTypos && twoStart && twoStart.t - oneTypos.t >= 2500, 'the second check started only after the first ended', oneTypos && twoStart ? twoStart.t - oneTypos.t : null);
check((await cellText(P.one)) === '1 to fix' && (await cellText(P.two)) === 'Clean', 'their results: "1 to fix", Clean', [await cellText(P.one), await cellText(P.two)]);
const ring2 = await page.evaluate(() => ({ post: document.activeElement.getAttribute('data-post-id'), o: getComputedStyle(document.activeElement).outlineStyle }));
check(Number(ring2.post) === P.two && ring2.o === 'none', 'clicked: focus on the new cell, no outline after a click', ring2);
setOpt('cd_e2e_delay_scan', 0);
await page.screenshot({ path: `${E}/shots/list-check-after.png`, clip: { x: 0, y: 0, width: 1440, height: 700 } });

await openList();
check((await cellText(P.key)) === '1 to fix' && (await cellText(P.two)) === 'Clean' && await page.$(`${cellSel(P.one)} .ogm-eqa-col-check`) === null, 'reloaded: the results stay; no Check on them');

/* --------------------------------------------------- the editor after */
const nBefore = calls().length;
const box = '#ogm-eqa-metabox .ogm-eqa-box';
await page.goto(`${BASE}/wp-admin/post.php?post=${P.key}&action=edit`, { waitUntil: 'domcontentloaded' });
await page.waitForSelector(box, { state: 'attached', timeout: 60000 });
await page.evaluate(() => { const p = document.getElementById('ogm-eqa-metabox'); if (p && p.classList.contains('closed')) p.querySelector('.handlediv, .handle-order-higher')?.click?.(); });
await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
await page.waitForFunction(() => window.wp && wp.data && wp.data.select('core/editor') && wp.data.select('core/editor').getCurrentPostId(), null, { timeout: 30000 });
await page.click(`${box} .ogm-eqa-check`);
await page.waitForFunction((b) => { const bx = document.querySelector(b); return bx && !bx.querySelector('.ogm-eqa-section.is-running') && bx.querySelectorAll('.ogm-eqa-section-notes .ogm-eqa-note').length > 0; }, box, { timeout: 30000 }).catch(() => {});
const eSent = calls().slice(nBefore).map((c) => c.kind);
const typosSay = await page.$eval(`${box} .ogm-eqa-section-typos`, (s) => s.textContent.replace(/\s+/g, ' ')).catch(() => '');
check(eSent.join() === 'notes' && /Unchanged since the last check/.test(typosSay), 'the editor after: the typo result reused, only the notes sent', [eSent, typosSay.slice(0, 160)]);
check(String(meta(P.key, '_ogm_eqa_notes') || '').length > 0, 'the editor after: the notes written');

/* --------------------------------------------------------- a host kill */
await openList();
setOpt('cd_e2e_mode_scan', 'kill');
await page.click(`${cellSel(P.kill)} .ogm-eqa-col-check`);
await page.waitForFunction((sel) => /Your server stopped this request/.test(document.querySelector(sel + ' .ogm-eqa-col-status')?.textContent || ''), cellSel(P.kill), { timeout: 30000 }).catch(() => {});
const killSay = await page.$eval(`${cellSel(P.kill)} .ogm-eqa-col-status`, (s) => ({ t: s.textContent, err: s.classList.contains('is-error') })).catch(() => null);
check(killSay && /^Your server stopped this request after \d+ seconds?/.test(killSay.t) && killSay.err, '502: said in the cell', killSay);
check(ajax.some((a) => Number(a.post) === P.kill && a.action === 'ogm_eqa_release_lock'), '502: the lock freed');
check(await page.$eval(`${cellSel(P.kill)} .ogm-eqa-col-check`, (b) => b.getAttribute('aria-disabled')) === null, '502: Check works again');
setOpt('cd_e2e_mode_scan', '');
await page.click(`${cellSel(P.kill)} .ogm-eqa-col-check`);
check(await waitPill(P.kill) && (await cellText(P.kill)) === '1 to fix', '502, then Check again: the result', await cellText(P.kill));

/* ------------------------------------------- an OpenAI background job */
patchSettings({ provider: 'openai', openai_api_key: 'test-key-e2e', openai_model: 'gpt-4o-mini' });
setOpt('cd_e2e_bg_delay', 13);
await openList();
const t0 = Date.now();
await page.click(`${cellSel(P.bg)} .ogm-eqa-col-check`);
await page.waitForFunction((sel) => /Still checking/.test(document.querySelector(sel + ' .ogm-eqa-col-status')?.textContent || ''), cellSel(P.bg), { timeout: 20000 }).catch(() => {});
const still = await page.$eval(`${cellSel(P.bg)} .ogm-eqa-col-status`, (s) => s.textContent).catch(() => null);
check(still === 'Still checking…', 'background: past the part\'s wait, "Still checking…"', still);
check(await waitPill(P.bg, 40000) && (await cellText(P.bg)) === '1 to fix', 'background: the status checks bring the pill', await cellText(P.bg));
const bgAjax = ajax.filter((a) => Number(a.post) === P.bg).map((a) => a.action);
check(bgAjax.includes('ogm_eqa_check_status') && ajax.filter((a) => Number(a.post) === P.bg && a.action === 'ogm_eqa_check_status').every((a) => a.cell === '1'), 'background: status checks, each asking for the cell', bgAjax);
check(calls().filter((c) => c.kind === 'scan' && c.background).length >= 1 && Date.now() - t0 < 40000, 'background: one background job, done well under a minute');
setOpt('cd_e2e_bg_delay', 15);
patchSettings({ provider: 'anthropic' });

/* ---------------------------------------------------------- Quick Edit */
await openList();
await page.hover(`#post-${P.quick}`);
await page.click(`#post-${P.quick} button.editinline`);
await page.fill('#the-list .inline-edit-row input[name="post_title"]', 'List: quick edited');
await page.click('#the-list .inline-edit-row button.save');
await page.waitForSelector(`#post-${P.quick} .ogm-eqa-col-check`, { timeout: 30000 }).catch(() => {});
const qBtn = page.getByRole('button', { name: 'Check typos and grammar: List: quick edited' });
check(await qBtn.count() === 1, 'Quick Edit: the redrawn row has Check, with the new title', await qBtn.count());
await qBtn.click();
check(await waitPill(P.quick) && (await cellText(P.quick)) === '1 to fix', 'Quick Edit: its Check works', await cellText(P.quick));

/* ------------------------- Quick Edit while its check runs (2.10.1 review) */
// Real core: inline-save replaces the <tr> while the check's 5 s AI answer is
// out. The result must land on the redrawn row, and its Check join the check.
const PQ = newPost('List: edited mid-check');
await openList();
setOpt('cd_e2e_delay_scan', 5);
const nScan = calls().filter((c) => c.kind === 'scan').length;
await page.click(`${cellSel(PQ)} .ogm-eqa-col-check`);
await page.hover(`#post-${PQ}`);
await page.click(`#post-${PQ} button.editinline`);
await page.fill('#the-list .inline-edit-row input[name="post_title"]', 'List: edited mid-check, renamed');
await page.click('#the-list .inline-edit-row button.save');
await page.waitForSelector(`#post-${PQ} .row-title`, { timeout: 30000 }).catch(() => {});
await page.waitForFunction((id) => /renamed/.test(document.querySelector(`#post-${id} .row-title`)?.textContent || ''), PQ, { timeout: 30000 }).catch(() => {});
const redrawn = await page.$eval(`${cellSel(PQ)} .ogm-eqa-col-check`, (b) => b.getAttribute('aria-disabled')).catch(() => 'no button');
if (redrawn === null) await page.click(`${cellSel(PQ)} .ogm-eqa-col-check`); // its Check, pressed while the check still runs
check(await waitPill(PQ, 30000) && (await cellText(PQ)) === '1 to fix', 'Quick Edit mid-check: the result lands on the redrawn row', [redrawn, await cellText(PQ)]);
check(calls().filter((c) => c.kind === 'scan').length === nScan + 1 && ajax.filter((a) => Number(a.post) === PQ && a.action === 'ogm_eqa_check').length === 1, 'Quick Edit mid-check: one check, one AI request', ajax.filter((a) => Number(a.post) === PQ).map((a) => a.action));
setOpt('cd_e2e_delay_scan', 0);

/* ------------------------------ trashed after the list loaded (2.10.1 review) */
const PT = newPost('List: trashed meanwhile');
await openList();
wp('post', 'delete', String(PT)); // to the trash (no --force)
const nScanT = calls().filter((c) => c.kind === 'scan').length;
await page.click(`${cellSel(PT)} .ogm-eqa-col-check`);
await page.waitForFunction((sel) => /trash/.test(document.querySelector(sel + ' .ogm-eqa-col-status')?.textContent || ''), cellSel(PT), { timeout: 15000 }).catch(() => {});
const trashSay = await page.$eval(`${cellSel(PT)} .ogm-eqa-col-status`, (s) => s.textContent).catch(() => null);
check(trashSay === 'Copydesk doesn’t check posts in the trash.' && calls().filter((c) => c.kind === 'scan').length === nScanT && !meta(PT, '_ogm_eqa_checks'), 'trashed meanwhile: refused, nothing sent or counted', trashSay);

/* --------------------------------------------------------- phone width */
const P2 = newPost('List: phone width');
await page.setViewportSize({ width: 375, height: 800 });
await openList();
await page.click(`#post-${P2} .toggle-row`);
const ph = await page.$eval(`${cellSel(P2)} .ogm-eqa-col-check`, (b) => { const r = b.getBoundingClientRect(); return { w: r.width, h: r.height, right: r.right, vw: window.innerWidth, overflow: document.documentElement.scrollWidth > window.innerWidth }; }).catch(() => null);
check(ph && ph.w >= 24 && ph.h >= 24 && ph.right <= ph.vw && !ph.overflow, 'phone width: Check shows in the row\'s details, at least 24 px, no sideways scroll', ph);
await page.click(`${cellSel(P2)} .ogm-eqa-col-check`);
check(await waitPill(P2) && (await cellText(P2)) === '1 to fix', 'phone width: it works');
await page.setViewportSize({ width: 1440, height: 1000 });

/* ---------------------------------------------------------- no API key */
patchSettings({ anthropic_api_key: '' });
const P3 = newPost('List: no key');
await openList();
const noKey = await page.$$eval('script[src]', (s) => s.some((x) => x.src.includes('ogm-eqa-admin.js')));
check(await page.$(`${cellSel(P3)} .ogm-eqa-col-check`) === null && (await cellText(P3)) === '—Not checked' && !noKey, 'no API key: the dash, and no script', [await cellText(P3), noKey]);
patchSettings({ anthropic_api_key: 'test-key-e2e' });

check(errors.length === 0, 'no page errors', errors);
const log = fs.existsSync(`${E}/debug.log`) ? fs.readFileSync(`${E}/debug.log`, 'utf8') : '';
const ours = log.split('\n').filter((l) => /copydesk|ogm_eqa|ogm-eqa/i.test(l) && /(Fatal|Warning|Notice|Deprecated)/.test(l));
check(ours.length === 0, 'debug.log: no PHP warnings/notices/errors from Copydesk', ours.slice(0, 5));

await browser.close();
console.log(`\nlist e2e: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
