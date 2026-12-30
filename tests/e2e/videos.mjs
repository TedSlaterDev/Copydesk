/**
 * Copydesk E2E, 2.13.0: video suggestions. Runs on a fresh site from
 * setup.sh (no FROM_ZIP):
 *
 *   bash tests/e2e/setup.sh <dir> <port>
 *   PHP_CLI_SERVER_WORKERS=4 php -S localhost:<port> -t <dir>/wp tests/e2e/router.php
 *   PLAYWRIGHT_CORE=…/playwright-core/index.mjs node tests/e2e/videos.mjs <dir> http://localhost:<port>
 *
 * - Block editor: nothing is searched until Find videos is clicked; the
 *   search runs in the background and the page finishes it; three videos
 *   show with the sites' own titles; Copy link; a check at the same time;
 *   a reload mid-search; the limit, with Copy link and the keyboard; a
 *   password set mid-search; unsaved edits; an edit marks them old.
 * - The copied links really embed: the X one in the form WordPress knows.
 * - Nothing found, and a model that can't search.
 * - Classic editor, and narrow widths: nothing sticks out.
 * - Costs, and Settings: one site, or off.
 */
import fs from 'fs';
import { execFileSync } from 'child_process';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node tests/e2e/videos.mjs <scratch-dir> <base-url>'); process.exit(2); }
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
  if (action && action.startsWith('ogm_eqa')) ajax.push(action + (p.get('part') ? ':' + p.get('part') : ''));
});

const box = '#ogm-eqa-metabox .ogm-eqa-box';
const sec = (p) => `${box} .ogm-eqa-section-${p}`;
const vid = sec('videos');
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

const vtext = (s) => text(`${vid} ${s}`);
const idle = () => page.evaluate((s) => { const v = document.querySelector(s); return !!v && !v.classList.contains('is-running') && !v.querySelector('.spinner').classList.contains('is-active'); }, vid);
async function found() { await page.waitForTimeout(200); return until(idle, 30000); }
const FIND = `${vid} .ogm-eqa-find-videos`;

/* ======================================================== block editor === */
fresh(); fs.rmSync(CALLS, { force: true });
setOpts({ cd_e2e_classic: 0, cd_e2e_mode: 'ok', cd_e2e_bg_delay: 2, cd_e2e_picks: '', cd_e2e_nosearch: 0 });
wpEval(`$s = get_option('ogm_eqa_settings'); unset($s['video_sites']); update_option('ogm_eqa_settings', $s);`);
patchSettings({ provider: 'openai', openai_api_key: 'test-key-e2e', openai_model: 'gpt-6-luna', check_limit: 3, notes_enabled: 1 });
check(getOpt('ogm_eqa_settings').video_sites === undefined, 'upgrade: nothing about videos saved yet (the shipped setting applies)');
await openEditor();
check((await vtext('.ogm-eqa-videos-row')).replace(/\s+/g, ' ') === 'Find videos Searches YouTube and X.' && calls().length === 0 && ajax.length === 0, 'the section: a button, and nothing sent', await vtext('.ogm-eqa-videos-row'));
const order = await page.$$eval(`${box} .ogm-eqa-section`, (els) => els.map((e) => e.dataset.part));
check(order.join() === 'typos,connection,videos,notes', 'it sits between Reader connection and the notes', order);
await shot('videos-1-start', vid);
await page.focus(FIND);
await page.keyboard.press('Enter');
check(await until(async () => (await vtext('.ogm-eqa-section-status') || '').startsWith('Searching, then checking')) && await page.$eval(FIND, (b) => b.disabled) && await page.$eval(`${vid} .spinner`, (s) => getComputedStyle(s).display !== 'none'), 'click: working, button off, spinner');
await shot('videos-2-working', vid);
check(!(await page.$eval(`${box} .ogm-eqa-check`, (b) => b.disabled)) && await page.$eval(`${box} .ogm-eqa-progress`, (b) => b.hidden), 'Check this post stays available');
check(await found() && (await page.$$(`${vid} li.ogm-eqa-video`)).length === 3, 'three videos', await text(vid));
const titles = await page.$$eval(`${vid} .ogm-eqa-note-text`, (els) => els.map((e) => e.textContent.trim()));
check(titles[0] === 'Full council meeting: downtown parking fee vote' && titles[1] === 'Mayor Jane Doe after the vote: "This is long overdue."' && titles[2].startsWith('Shop owners <b>speak out</b> on parking & the downtown'), 'their titles, from YouTube and X, shown as text', titles);
const by = await page.$$eval(`${vid} .ogm-eqa-video-by`, (els) => els.map((e) => e.textContent.trim()));
check(by.join('|') === 'YouTube, City Channel 5|X, City News Desk (@CityNewsDesk), Dec 9, 2026|YouTube, Main Street Business Association', 'who posted them; a date only from X', by);
const log = calls().filter((c) => c.kind !== 'poll');
check(log.map((c) => c.kind).join() === 'videos,oembed,oembed,oembed,picks' && !log.some((c) => (c.url || '').includes('Invented')), 'one search, three link checks, the second look; the invented link was never asked about', log.map((c) => c.url || c.kind));
check(await page.evaluate((s) => document.activeElement === document.querySelector(s), FIND), 'focus is back on Find videos', await page.evaluate(() => document.activeElement.className));
check((await vtext('.ogm-eqa-section-done')) === 'Videos: 3 suggestions.', 'read aloud');
check((await spill(vid)).length === 0, 'nothing sticks out of the box', await spill(vid));
await shot('videos-3-found', vid); await shot('videos-4-box', box);
check(await page.$$eval(`${vid} li a`, (as) => as.length === 3 && as.every((a) => a.target === '_blank' && a.rel.includes('noopener') && /^https:\/\/(www\.youtube|x)\.com\//.test(a.href))), 'Watch opens the site itself in a new tab');

await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: BASE });
const links = [];
for (const b of await page.$$(`${vid} .ogm-eqa-copy-link`)) { await b.click(); await page.waitForTimeout(80); links.push(await page.evaluate(() => navigator.clipboard.readText())); }
check(links.join() === 'https://www.youtube.com/watch?v=e2eVideo001,https://twitter.com/CityNewsDesk/status/2130696426107662705,https://www.youtube.com/watch?v=e2eVideo002', 'Copy link', links);
check((await vtext('.ogm-eqa-section-status')) === 'Link copied. Paste it on a line of its own after paragraph 4, and WordPress shows the video there.', 'and says where it goes', await vtext('.ogm-eqa-section-status'));
const embeds = wpEval(`require_once ABSPATH . WPINC . '/class-wp-oembed.php'; $o = _wp_oembed_get_object(); foreach (json_decode(${j(links)}, true) as $u) echo $o->get_provider($u, ['discover' => false]) ? 'yes ' : 'no ';`);
check(embeds === 'yes yes yes', 'WordPress embeds every copied link', embeds);

/* A check and a search at the same time. */
setOpts({ cd_e2e_bg_delay: 4 });
await page.click(FIND);
await page.waitForTimeout(300);
await page.click(`${box} .ogm-eqa-check`);
check(await until(async () => (await page.$$(`${sec('typos')}.is-running`)).length === 1) && (await page.$$(`${vid}.is-running`)).length === 1, 'a check and a search run side by side');
const allDone = () => page.evaluate((b) => !document.querySelector(b).querySelector('.is-running') && !document.querySelector(b + ' .ogm-eqa-check').disabled, box);
check(await found() && await until(allDone, 30000) && (await page.$$(`${vid} li.ogm-eqa-video`)).length === 3 && (await text(`${sec('notes')} .ogm-eqa-section-body`)).includes('Copy'), 'both finish');
await shot('videos-5-full-box', box);

/* A reload mid-search; the third one reaches the limit. */
await page.click(FIND);
await until(() => calls().filter((c) => c.kind === 'videos').length === 3);
await page.waitForTimeout(300);
ajax.length = 0;
await openEditor();
check(await page.$eval(FIND, (b) => b.disabled) && (await vtext('.ogm-eqa-section-status')).startsWith('Searching'), 'a reload mid-search picks it up');
check(await found() && ajax.length > 0 && ajax.every((a) => a === 'ogm_eqa_check_status:videos'), 'with free status checks only', ajax);
check(await page.$eval(FIND, (b) => b.disabled) && /^Copydesk looked for videos for this post 3 times in the last 20 minutes\. You can search again at /.test(await vtext('.ogm-eqa-videos-limit')) && await page.isVisible(`${vid} .ogm-eqa-videos-limit`) && !(await page.$eval(`${box} .ogm-eqa-check`, (b) => b.disabled)), 'the third search reaches the limit; checks don’t', await vtext('.ogm-eqa-section-status'));
await shot('videos-6-limit', vid);
/* 2.13.1: Copy link leaves the limit's line alone, and answers during a search. */
const COPY = `${vid} .ogm-eqa-copy-link`;
const at = () => page.evaluate(() => document.activeElement.className);
await page.click(COPY);
await page.waitForTimeout(100);
check((await vtext('.ogm-eqa-section-status')).startsWith('Link copied.') && await page.isVisible(`${vid} .ogm-eqa-videos-limit`) && (await page.innerText(COPY)).startsWith('Copied'), 'at the limit, Copy link: both messages show, and the button says Copied', await text(vid));
check((await spill(vid)).length === 0, 'and nothing sticks out', await spill(vid));
await shot('videos-6b-limit-copied', vid);
await page.waitForTimeout(2200);
check(/^Copy link: “/.test(await text(COPY)), 'then Copy link again, with its video’s title for screen readers', await text(COPY));
await openEditor();
check(await page.$eval(FIND, (b) => b.disabled) && await page.isVisible(`${vid} .ogm-eqa-videos-limit`), 'a page opened at the limit says so');
patchSettings({ check_limit: 0 });
await openEditor();
check(await page.isHidden(`${vid} .ogm-eqa-videos-limit`), 'no limit, no line');
patchSettings({ check_limit: 3 }); // reached, and this page doesn't know
await page.focus(FIND);
await page.keyboard.press('Enter');
check(await found() && await page.isVisible(`${vid} .ogm-eqa-videos-limit`) && (await at()) === 'ogm-eqa-videos-limit', 'refused by the limit: focus goes to the line that says why', await at());
patchSettings({ check_limit: 0 });

/* 2.13.1: a password set while the search runs. */
await openEditor();
setOpts({ cd_e2e_bg_delay: 4 });
const was = calls().length;
await page.click(FIND);
await until(() => calls().slice(was).some((c) => c.kind === 'videos'));
await page.click(COPY);
await page.waitForTimeout(100);
check(/^Link copied\..* Still searching…$/.test(await vtext('.ogm-eqa-section-status')), 'Copy link answers during a search', await vtext('.ogm-eqa-section-status'));
wp('post', 'update', String(POST), '--post_password=e2e');
check(await found() && !calls().slice(was).some((c) => c.kind === 'picks' || c.kind === 'oembed') && (await vtext('.ogm-eqa-section-body')).includes('Password-protected posts are never sent to the AI provider.'), 'a password set mid-search: the story isn’t sent again, and it says why', [calls().slice(was).map((c) => c.kind), await vtext('.ogm-eqa-section-body')]);
await shot('videos-6c-password', vid);
wp('post', 'update', String(POST), '--post_password=');

/* Unsaved edits, then a saved one. */
await openEditor();
await page.evaluate((t) => { const b = wp.data.select('core/block-editor').getBlocks()[0]; wp.data.dispatch('core/block-editor').updateBlockAttributes(b.clientId, { content: 'The city council voted 5-2 on Tuesday to approve a new parking fee downtown, after a debate (' + t + ').' }); }, Date.now()); // new words each run
const n0 = calls().length;
await page.click(FIND);
check((await vtext('.ogm-eqa-section-status')).startsWith('This post has edits that aren’t saved.') && await page.isVisible(`${vid} .ogm-eqa-videos-anyway`) && calls().length === n0, 'unsaved edits: held, with a way past', await vtext('.ogm-eqa-section-status'));
await shot('videos-7-held', vid);
await page.focus(`${vid} .ogm-eqa-videos-anyway`);
await page.keyboard.press('Enter');
check(await found() && (await at()).includes('ogm-eqa-find-videos') && (await page.$$(`${vid} li.ogm-eqa-video`)).length === 3, 'Search with the saved version anyway: it searches, and focus comes back to Find videos', await at());
await page.evaluate(() => { wp.data.dispatch('core/editor').savePost(); });
check(await until(async () => (await vtext('.ogm-eqa-stale') || '').startsWith('The post has changed since these were found.')) && !(await page.isVisible(`${vid} .ogm-eqa-videos-anyway`)) && (await vtext('.ogm-eqa-section-status')) === '', 'after the save: the held line goes, and the old picks say they’re old', await text(vid));

/* ============================================== nothing, errors, off === */
setOpts({ cd_e2e_mode: 'none', cd_e2e_bg_delay: 1 });
await page.click(FIND); await found();
check((await vtext('.ogm-eqa-videos-none') || '').startsWith('Nothing worth adding turned up on YouTube or X.'), 'nothing found', await text(vid));
await shot('videos-8-none', vid);
setOpts({ cd_e2e_mode: 'ok', cd_e2e_nosearch: 1 });
await page.click(FIND); await found();
check(/needs an AI model that can search the web/.test(await vtext('.ogm-eqa-section-body')), 'a model that can’t search says so', await vtext('.ogm-eqa-section-body'));
await shot('videos-9-error', vid);
setOpts({ cd_e2e_nosearch: 0 });

/* ====================================================== classic editor === */
setOpts({ cd_e2e_classic: 1 });
await openEditor();
await page.click(FIND);
check(await found() && (await page.$$(`${vid} li.ogm-eqa-video`)).length === 3 && (await spill(vid)).length === 0, 'classic editor: the same', await text(vid));
for (const w of [782, 600, 320]) {
  await page.setViewportSize({ width: w, height: 900 });
  await page.waitForTimeout(150);
  check((await spill(vid)).length === 0, `at ${w} px nothing sticks out`, await spill(vid));
  if (w === 320) await shot('videos-10-320', vid);
}
await page.setViewportSize({ width: 1440, height: 1000 });

/* ======================================================= the dashboard === */
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa-costs`, { waitUntil: 'domcontentloaded' });
const costs = (await page.$eval('.wrap', (el) => el.textContent)).replace(/\s+/g, ' ');
check(/Video suggestions \(30d\)/i.test(costs), 'Costs: what video suggestions cost', costs.slice(0, 600));
await page.screenshot({ path: `${E}/shots/videos-11-costs.png`, fullPage: true });
await page.goto(`${BASE}/wp-admin/admin.php?page=ogm-editorial-qa-settings`, { waitUntil: 'domcontentloaded' });
const CB = 'input[type="checkbox"][name="ogm_eqa_settings[video_sites][]"]';
const boxes = await page.$$eval(CB, (els) => els.map((e) => [e.value, e.checked, !!e.closest('label')].join(' ')));
check(boxes.join() === 'youtube true true,x true true', 'Settings: both on, labelled', boxes);
const row = await page.$(`${CB} >> nth=0 >> xpath=ancestor::tr`);
await row.scrollIntoViewIfNeeded(); await row.screenshot({ path: `${E}/shots/videos-12-settings.png` });
const save = () => Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.click('#submit')]);
await page.uncheck(`${CB}[value="youtube"]`); await save();
check(JSON.stringify(getOpt('ogm_eqa_settings').video_sites) === '["x"]', 'Settings: X only', getOpt('ogm_eqa_settings').video_sites);
await page.uncheck(`${CB}[value="x"]`); await save();
check(JSON.stringify(getOpt('ogm_eqa_settings').video_sites) === '[]' && await page.$$eval(CB, (els) => els.every((e) => !e.checked)), 'Settings: off, and it stays off');
await openEditor();
check((await page.$$(vid)).length === 0, 'off: no section in the box');
check(errors.length === 0, 'no script errors on any page', errors);
const dbg = fs.existsSync(`${E}/debug.log`) ? fs.readFileSync(`${E}/debug.log`, 'utf8').split('\n').filter((l) => /copydesk/i.test(l) && !/fake-provider/.test(l)) : [];
check(dbg.length === 0, 'no PHP warnings', dbg.slice(0, 5));

await browser.close();
console.log(`videos: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
