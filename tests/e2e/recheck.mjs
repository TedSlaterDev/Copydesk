/**
 * Copydesk E2E, 2.8.0: unsaved edits hold the click, notes kept on a
 * re-check, Write new notes, a failed check not using up the limit, a long
 * post said to be partly checked, and the price under each model. Runs on a
 * fresh site from setup.sh (no FROM_ZIP):
 *
 *   bash tests/e2e/setup.sh <dir> <port>
 *   PHP_CLI_SERVER_WORKERS=4 php -S localhost:<port> -t <dir>/wp tests/e2e/router.php
 *   PLAYWRIGHT_CORE=…/playwright-core/index.mjs node tests/e2e/recheck.mjs <dir> http://localhost:<port>
 *
 * Claude, direct requests (the fake provider answers at once).
 * - Block editor: an edit holds the click (nothing sent), "Check the saved
 *   version anyway" runs it; a save clears the hold.
 * - Kept notes: an edited post's re-check sends typos only and isn't held to
 *   the limit; Write new notes is a full check (refused at the limit, said
 *   under the notes), and runs notes only once allowed.
 * - Classic editor: a page just opened isn't "unsaved" (TinyMCE's tidying
 *   isn't an edit), even clicked the moment TinyMCE starts; typing in the Visual tab holds the click and leaves
 *   TinyMCE's own dirty flag (the leave-page warning) set; an autosave of
 *   one's own draft counts as saved; the Text tab, then Save Draft.
 * - A check whose parts all fail doesn't use up a limit of 1.
 * - A long post: "Only the first N words were checked" and "Partly checked".
 * - Settings: the price line and fields follow the model picked; a price
 *   entered for an unlisted model ends the warning.
 */
import fs from 'fs';
import { execFileSync } from 'child_process';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node tests/e2e/recheck.mjs <scratch-dir> <base-url>'); process.exit(2); }
const { chromium } = await import(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const LSV = '/Applications/Local.app/Contents/Resources/extraResources/lightning-services';
const PHP = `${LSV}/php-8.2.29+0/bin/darwin-arm64/bin/php`;
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const POST = Number(fs.readFileSync(`${E}/post_id`, 'utf8').trim());

function wp(...args) {
  return execFileSync(PHP, ['-d', 'memory_limit=512M', WPCLI, `--path=${E}/wp`, ...args], { encoding: 'utf8', env: { ...process.env, OBJC_DISABLE_INITIALIZE_FORK_SAFETY: 'YES' } }).trim();
}
const wpEval = (code) => wp('eval', code);
const setOpt = (k, v) => wpEval(`update_option(${JSON.stringify(k)}, json_decode(${JSON.stringify(JSON.stringify(v))}, true), false);`);
const getOpt = (k) => JSON.parse(wpEval(`echo wp_json_encode(get_option(${JSON.stringify(k)}, null));`) || 'null');
const patchSettings = (o) => wpEval(`$s = get_option('ogm_eqa_settings'); update_option('ogm_eqa_settings', array_merge($s, json_decode(${JSON.stringify(JSON.stringify(o))}, true)));`);
const meta = (k) => wpEval(`echo wp_json_encode(get_post_meta(${POST}, ${JSON.stringify(k)}, true));`);
let bodyN = 0;
const PARAS = (n) => `<!-- wp:paragraph --><p>The council voted 5-2 on Tuesday to approve the parking fee, version ${n}.</p><!-- /wp:paragraph -->` +
  '<!-- wp:paragraph --><p>Downtown shop owners said teh fee would drive customers away, and the mayor said the money would pay for street repairs across the city.</p><!-- /wp:paragraph -->' +
  '<!-- wp:paragraph --><p>The fee takes effect next month after a public hearing at city hall, where residents can speak for three minutes each.</p><!-- /wp:paragraph -->';
const setBody = (html) => wpEval(`wp_update_post(['ID' => ${POST}, 'post_content' => json_decode(${JSON.stringify(JSON.stringify(html))})]);`);
const newBody = () => setBody(PARAS(++bodyN));
const fresh = () => wpEval(`foreach (['_ogm_eqa_checks', '_ogm_eqa_notes', '_ogm_eqa_notes_error', '_ogm_eqa_report', '_ogm_eqa_error', '_ogm_eqa_typos_sig', '_ogm_eqa_scanned_hash', '_ogm_eqa_cut', '_ogm_eqa_typos_run', '_ogm_eqa_notes_run', '_ogm_eqa_typos_failed', '_ogm_eqa_notes_failed'] as $k) delete_post_meta(${POST}, $k);`);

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
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const ck = JSON.parse(fs.readFileSync(`${E}/cookies.json`, 'utf8'));
await ctx.addCookies(Object.values(ck).map(([name, value]) => ({ name, value, domain: new URL(BASE).hostname, path: '/' })));
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => { errors.push(e.message); console.log('PAGE ERROR: ' + e.message); });
page.on('dialog', (d) => { d.accept().catch(() => {}); }); // a leave-page prompt on navigation
const ajax = [];
page.on('request', (r) => {
  const p = r.url().includes('admin-ajax.php') ? new URLSearchParams(r.postData() || '') : null;
  const action = p ? p.get('action') : null;
  if (action && action.startsWith('ogm_eqa')) ajax.push({ action, notes: p.get('notes') });
});
const acts = () => ajax.map((a) => a.action);

const box = '#ogm-eqa-metabox .ogm-eqa-box';
const sec = (p) => `${box} .ogm-eqa-section-${p}`;
const text = (sel) => page.$eval(sel, (el) => el.textContent.trim()).catch(() => null);
const hidden = (sel) => page.$eval(sel, (el) => el.hidden || el.offsetParent === null).catch(() => null);
async function openEditor() {
  await page.goto(`${BASE}/wp-admin/post.php?post=${POST}&action=edit`, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector(box, { state: 'attached', timeout: 60000 });
  await page.evaluate(() => { const p = document.getElementById('ogm-eqa-metabox'); if (p && p.classList.contains('closed')) p.querySelector('.handlediv, .handle-order-higher')?.click?.(); });
  await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
}
// Until the bar is off and no section runs (or ms pass).
async function waitDone(ms = 30000) {
  const t0 = Date.now();
  await page.waitForTimeout(300);
  while (Date.now() - t0 < ms) {
    const busy = await page.evaluate((b) => {
      const bx = document.querySelector(b);
      return bx.querySelector('.ogm-eqa-progress').classList.contains('is-active') || !!bx.querySelector('.ogm-eqa-section.is-running') || bx.querySelector('.ogm-eqa-check').disabled && !bx.querySelector('.ogm-eqa-check').hasAttribute('data-retry-in');
    }, box);
    if (!busy) return true;
    await page.waitForTimeout(100);
  }
  return false;
}
async function clickCheck() { ajax.length = 0; await page.click(`${box} .ogm-eqa-check`); await page.waitForTimeout(600); }
const HELD = 'This post has edits that aren’t saved. Save it, then check — Copydesk checks the saved version.';

patchSettings({ provider: 'anthropic', anthropic_api_key: 'test-key-e2e', anthropic_model: 'claude-haiku-5-5', check_limit: 1, check_window: 20, notes_enabled: 1 });
setOpt('cd_e2e_classic', 0); setOpt('cd_e2e_mode', 'ok');
setOpt('cd_e2e_issues', [{ location: 'BODY', type: 'spelling', bad: 'teh fee', good: 'the fee' }]);
wpEval(`wp_update_post(['ID' => ${POST}, 'post_author' => 1, 'post_title' => 'Council approves parking fee']);`);
check(getOpt('ogm_eqa_settings').notes_recheck === undefined, 'upgrade: notes_recheck not saved yet (the default applies)');

/* ===================================================== block editor === */
fresh(); newBody();
await openEditor();
await page.waitForFunction(() => window.wp && wp.data && wp.data.select('core/editor') && wp.data.select('core/editor').getCurrentPostId(), null, { timeout: 30000 });
await page.evaluate((t) => wp.data.dispatch('core/editor').editPost({ title: t }), `Council approves parking fee, edit ${Date.now()}`);
await clickCheck();
check(ajax.length === 0 && (await text(`${box} .ogm-eqa-status`)) === HELD, 'block editor: an unsaved edit holds the click — nothing sent', [acts(), await text(`${box} .ogm-eqa-status`)]);
check((await hidden(`${box} .ogm-eqa-anyway-row`)) === false && (await page.$eval(`${box} .ogm-eqa-check`, (b) => b.disabled)) === false, 'held: the anyway link shows; the button stays on');
await page.screenshot({ path: `${E}/shots/recheck-held-block.png`, clip: await page.$eval(box, (b) => { const r = b.getBoundingClientRect(); return { x: r.x, y: r.y, width: r.width, height: Math.min(r.height, 500) }; }) }).catch(() => {});
ajax.length = 0;
await page.click(`${box} .ogm-eqa-anyway`);
await waitDone();
check(acts()[0] === 'ogm_eqa_check' && acts().includes('ogm_eqa_check_typos') && acts().includes('ogm_eqa_check_notes') && (await hidden(`${box} .ogm-eqa-anyway-row`)) === true, 'anyway: the saved version is checked (both parts), the row goes', acts());
check((await page.$$(`${sec('notes')} .ogm-eqa-new-notes`)).length === 1, 'kept notes: Write new notes in the notes section');
// A save clears the hold.
await clickCheck();
check(ajax.length === 0 && (await text(`${box} .ogm-eqa-status`)) === HELD, 'still unsaved: held again');
await page.evaluate(() => wp.data.dispatch('core/editor').savePost());
await page.waitForFunction(() => !wp.data.select('core/editor').isSavingPost() && !wp.data.select('core/editor').isEditedPostDirty(), null, { timeout: 30000 });
await page.waitForTimeout(1200);
check((await text(`${box} .ogm-eqa-status`)) === '' && (await hidden(`${box} .ogm-eqa-anyway-row`)) === true, 'a save clears the hold', await text(`${box} .ogm-eqa-status`));
// Edited and saved: typos only, notes kept — allowed though the limit (1) is used.
await clickCheck();
await waitDone();
check(JSON.stringify(acts().filter((a) => a !== 'ogm_eqa_check_status')) === '["ogm_eqa_check","ogm_eqa_check_typos"]', 'edited post, limit 1 used: a re-check sends typos only — allowed', acts());
check((await text(`${sec('notes')} .ogm-eqa-section-status`)) === 'Kept from the last check — click Write new notes for a fresh set.', 'the notes say they were kept', await text(`${sec('notes')} .ogm-eqa-section-status`));
check((await text(`${sec('notes')} .ogm-eqa-stale`)) === 'The post has changed since these notes were written.', 'the kept notes say the post changed');
const checks1 = JSON.parse(meta('_ogm_eqa_checks'));
check(checks1.length === 2 && !checks1[0].quick && checks1[1].quick === 1, 'stored: one full check, one quick', checks1);
// Write new notes: a full check — refused at the limit, said under the notes.
ajax.length = 0;
await page.click(`${sec('notes')} .ogm-eqa-new-notes`);
await page.waitForTimeout(800);
const nsay = await text(`${sec('notes')} .ogm-eqa-section-status`);
check(ajax.length === 1 && ajax[0].notes === 'new' && /^This post was checked once in the last 20 minutes\. You can check it again at /.test(nsay || ''), 'Write new notes at the limit: refused, said under the notes', [ajax, nsay]);
check((await hidden(`${box} .ogm-eqa-limit`)) === true && (await page.$eval(`${box} .ogm-eqa-check`, (b) => b.disabled)) === false, 'the limit line stays hidden and Check this post stays on (a typo re-check is still allowed)');
patchSettings({ check_limit: 0 });
ajax.length = 0;
await page.click(`${sec('notes')} .ogm-eqa-new-notes`);
await waitDone();
check(ajax[0] && ajax[0].notes === 'new' && JSON.stringify(acts().filter((a) => a !== 'ogm_eqa_check_status')) === '["ogm_eqa_check","ogm_eqa_check_notes"]', 'Write new notes, no limit: notes only', acts());
check((await page.$$(`${sec('notes')} .ogm-eqa-stale`)).length === 0, 'the new notes match the post');
await page.screenshot({ path: `${E}/shots/recheck-kept-block.png`, clip: await page.$eval(box, (b) => { const r = b.getBoundingClientRect(); return { x: r.x, y: r.y, width: r.width, height: Math.min(r.height, 900) }; }) }).catch(() => {});

/* ================================================ a failed check === */
patchSettings({ check_limit: 1 });
fresh(); newBody();
setOpt('cd_e2e_mode', 'error');
await openEditor();
await clickCheck(); await waitDone();
const errTypos = await text(`${sec('typos')} .ogm-eqa-errline`);
check(!!errTypos && (await page.$$(`${sec('notes')} .ogm-eqa-errline`)).length === 1, 'error mode: both parts fail', errTypos);
setOpt('cd_e2e_mode', 'ok');
await clickCheck(); await waitDone();
check(acts().includes('ogm_eqa_check_typos') && acts().includes('ogm_eqa_check_notes') && (await page.$$(`${sec('notes')} .ogm-eqa-new-notes`)).length === 1, 'limit 1: after a check that failed, a full check is still allowed', acts());

/* ================================================== classic editor === */
patchSettings({ check_limit: 0 });
setOpt('cd_e2e_classic', 1);
// A click the moment TinyMCE has started (before the copy core-style a
// second later): 2.8.0 as first built held it, comparing TinyMCE's form of
// the text with the raw textarea.
fresh(); newBody();
await openEditor();
await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized, null, { timeout: 30000 });
await clickCheck(); await waitDone();
check(acts()[0] === 'ogm_eqa_check' && (await text(`${box} .ogm-eqa-status`)) !== HELD, 'classic: a click the moment the editor has started isn’t held', [acts(), await text(`${box} .ogm-eqa-status`)]);
fresh(); newBody();
await openEditor();
await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized, null, { timeout: 30000 });
await page.waitForTimeout(1500);
check((await page.$eval(box, (b) => b.getAttribute('data-autosave-saves'))) === '1', 'classic: one’s own draft — data-autosave-saves');
await clickCheck(); await waitDone();
check(acts()[0] === 'ogm_eqa_check' && (await text(`${box} .ogm-eqa-status`)) !== HELD, 'classic: a page just opened isn’t held (TinyMCE’s tidying isn’t an edit)', [acts(), await text(`${box} .ogm-eqa-status`)]);
// Type in the Visual tab.
const frame = page.frameLocator('#content_ifr');
await frame.locator('body p').last().click();
await page.keyboard.press('End');
await page.keyboard.type(' Residents may also write in.');
await page.waitForTimeout(300);
await clickCheck();
check(ajax.length === 0 && (await text(`${box} .ogm-eqa-status`)) === HELD, 'classic Visual: typing holds the click', [acts(), await text(`${box} .ogm-eqa-status`)]);
check(await page.evaluate(() => tinymce.get('content').isDirty()), 'classic Visual: TinyMCE is still dirty (the leave-page warning stands)');
await page.screenshot({ path: `${E}/shots/recheck-held-classic.png`, clip: await page.$eval(box, (b) => { const r = b.getBoundingClientRect(); return { x: r.x, y: r.y, width: r.width, height: Math.min(r.height, 500) }; }) }).catch(() => {});
// An autosave of one's own draft writes the post: counted as saved.
const autosaved = await page.evaluate(() => new Promise((res) => {
  const t = setTimeout(() => res('timeout'), 20000);
  jQuery(document).one('after-autosave', (e, data) => { clearTimeout(t); res(data && data.success ? 'ok' : 'failed'); });
  wp.autosave.server.triggerSave();
}));
await page.waitForTimeout(300);
check(autosaved === 'ok' && wpEval(`echo get_post(${POST})->post_content;`).includes('Residents may also write in.'), 'classic: the autosave wrote the draft', autosaved);
await clickCheck(); await waitDone();
check(acts().includes('ogm_eqa_check_typos') && (await text(`${box} .ogm-eqa-status`)) !== HELD, 'classic: after that autosave the click runs (typos for the new text)', acts());
// The Text tab, then Save Draft (the page reloads).
await page.click('#content-html');
await page.waitForTimeout(300);
await page.focus('#content');
await page.keyboard.press('End');
await page.keyboard.type('\n\nOne more line.');
await clickCheck();
check(ajax.length === 0 && (await text(`${box} .ogm-eqa-status`)) === HELD, 'classic Text: typing holds the click');
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 60000 }), page.click('#save-post')]);
await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
await page.waitForTimeout(1500);
await clickCheck(); await waitDone();
check(acts().includes('ogm_eqa_check_typos') && (await text(`${box} .ogm-eqa-status`)) !== HELD, 'classic: after Save Draft the click runs', acts());
// 2.8.1 review: the page reopened in the Text tab (the writer's last), so
// TinyMCE hasn't started. An edit there, then the first switch to Visual
// (TinyMCE starts only now), then a click: held.
const mceUp = () => page.evaluate(() => !!(window.tinymce && tinymce.get('content') && tinymce.get('content').initialized));
check(!(await mceUp()), 'classic, Text tab first: the page opened in the Text tab, TinyMCE not started');
await page.focus('#content');
await page.keyboard.press('End');
await page.keyboard.type('\n\nA line typed before Visual.');
await page.click('#content-tmce');
await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized, null, { timeout: 30000 });
await page.waitForTimeout(1500);
await clickCheck();
check(ajax.length === 0 && (await text(`${box} .ogm-eqa-status`)) === HELD, 'classic, Text tab first: an edit made before the first switch to Visual holds the click', [acts(), await text(`${box} .ogm-eqa-status`)]);
// Saved; reopened in the Text tab, and switched to Visual with no edits: runs.
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 60000 }), page.click('#save-post')]);
await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
await page.waitForTimeout(1500);
await page.click('#content-html');
await page.waitForTimeout(500);
await page.reload({ waitUntil: 'domcontentloaded' });
await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
await page.waitForTimeout(3000);
check(!(await mceUp()), 'classic, Text tab first: reopened in the Text tab');
await page.click('#content-tmce');
await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized, null, { timeout: 30000 });
await page.waitForTimeout(1500);
await clickCheck(); await waitDone();
check(acts()[0] === 'ogm_eqa_check' && (await text(`${box} .ogm-eqa-status`)) !== HELD, 'classic, Text tab first, no edits: the switch to Visual, then a click runs', [acts(), await text(`${box} .ogm-eqa-status`)]);
await page.click('#content-tmce').catch(() => {});
setOpt('cd_e2e_classic', 0);

/* ======================================================= long post === */
fresh();
let longHtml = '';
for (let i = 1; i <= 600; i++) longHtml += `<!-- wp:paragraph --><p>Paragraph ${i} says the council met on Tuesday and talked about the parking plan downtown.</p><!-- /wp:paragraph -->`;
setBody(longHtml);
await openEditor();
await clickCheck(); await waitDone(60000);
const cut = Number(JSON.parse(meta('_ogm_eqa_cut')) || 0);
const cutLine = await text(`${sec('typos')} .ogm-eqa-cut`);
check(cut > 6000 && cutLine === `Only the first ${cut.toLocaleString('en-US')} words were checked — the rest of this post wasn’t read.`, 'long post: the box says it was only partly checked', [cut, cutLine]);
check((await text(`${sec('notes')} .ogm-eqa-cut`) || '').startsWith('These notes cover only the first '), 'long post: the notes say so too');
await page.goto(`${BASE}/wp-admin/edit.php`, { waitUntil: 'domcontentloaded' });
const cell = await text(`#post-${POST} .column-ogm_eqa_typos`);
check((cell || '').includes('Partly checked'), 'long post: the Posts list says Partly checked', cell);

/* ======================================================== settings === */
patchSettings({ anthropic_model: 'claude-acme-9' });
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa-settings`, { waitUntil: 'domcontentloaded' });
const pr = '.ogm-eqa-provider-row[data-provider="anthropic"] .ogm-eqa-price';
const priceNow = () => page.$eval(pr, (p) => ({ line: p.querySelector('.ogm-eqa-price-line').textContent, warn: p.querySelector('.ogm-eqa-price-line').classList.contains('is-warning'), vin: p.querySelectorAll('input')[0].value, pin: p.querySelectorAll('input')[0].placeholder, pout: p.querySelectorAll('input')[1].placeholder, shown: p.offsetParent !== null }));
let pv = await priceNow();
check(pv.shown && pv.warn && pv.line.startsWith('Copydesk has no price for claude-acme-9') && pv.pin === '5.00' && pv.pout === '25.00', 'settings: an unlisted model — the warning, fallback placeholders', pv);
await page.selectOption('.ogm-eqa-provider-row[data-provider="anthropic"] .ogm-eqa-model-select', 'claude-haiku-5-5');
pv = await priceNow();
check(!pv.warn && pv.line.startsWith('Cost estimates for claude-haiku-5-5 use Copydesk’s list price:') && pv.vin === '' && pv.pin !== '5.00', 'settings: another model picked — its list price, no warning', pv);
await page.selectOption('.ogm-eqa-provider-row[data-provider="anthropic"] .ogm-eqa-model-select', 'claude-acme-9');
pv = await priceNow();
check(pv.warn, 'settings: back to the unlisted model — the warning again');
await page.fill('#ogm-eqa-anthropic-price-in', '1');
await page.fill('#ogm-eqa-anthropic-price-out', '3');
await page.screenshot({ path: `${E}/shots/recheck-price.png`, clip: await page.$eval(pr, (p) => { const r = p.closest('td').getBoundingClientRect(); return { x: r.x, y: r.y, width: r.width, height: r.height }; }) }).catch(() => {});
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 60000 }), page.click('#submit, input[type="submit"].button-primary')]);
pv = await priceNow();
const saved = getOpt('ogm_eqa_settings');
check(!pv.warn && pv.line === 'Cost estimates for claude-acme-9 use your price: $1.00 input / $3.00 output per million tokens.' && pv.vin === '1.00', 'settings: a price saved — the line says so', pv);
check(saved.prices && saved.prices['claude-acme-9'] && saved.prices['claude-acme-9'].in === 1 && saved.prices['claude-acme-9'].out === 3 && saved.notes_recheck === 'keep' && saved.max_input_chars === 40000, 'settings: stored, with the new defaults saved', [saved.prices, saved.notes_recheck, saved.max_input_chars]);
const recheckSel = await page.$eval('input[name="ogm_eqa_settings[notes_recheck]"]:checked', (i) => i.value).catch(() => null);
check(recheckSel === 'keep' && (await page.$eval('#ogm-eqa-max-input', (i) => i.value)) === '40000', 'settings: Keep its notes selected; Longest text checked 40000');
patchSettings({ anthropic_model: 'claude-haiku-5-5' });

check(errors.length === 0, 'no page errors', errors);
const dbg = `${E}/debug.log`; // 2.10.0: where setup.sh writes it (WP_DEBUG_LOG); wp-content/debug.log never existed
const log = fs.existsSync(dbg) ? fs.readFileSync(dbg, 'utf8').split('\n').filter((l) => /copydesk|ogm_eqa|ogm-eqa/i.test(l) && /(Fatal|Warning|Notice|Deprecated)/.test(l)) : [];
check(log.length === 0, 'debug.log: no PHP notices from Copydesk', log.slice(0, 5));

await browser.close();
console.log(`\nrecheck e2e: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
