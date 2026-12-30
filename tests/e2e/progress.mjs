/**
 * Copydesk E2E, 2.7.1: the progress bar. Runs on a fresh site from setup.sh
 * (no FROM_ZIP):
 *
 *   bash tests/e2e/setup.sh <dir> <port>
 *   PHP_CLI_SERVER_WORKERS=4 php -S localhost:<port> -t <dir>/wp tests/e2e/router.php
 *   PLAYWRIGHT_CORE=…/playwright-core/index.mjs node tests/e2e/progress.mjs <dir> http://localhost:<port>
 *
 * Claude, direct requests, the fake provider's delays (typos 1 s, notes a
 * few seconds):
 * - No spinner: a bar across the box while a check runs. With no usual time
 *   yet it fills toward a guess and claims none; both parts' times are kept.
 * - With three kept, data-usual carries them: the line says the usual time,
 *   and the bar is near 90% at it.
 * - Past twice the usual time: "longer than usual", no measure.
 * - Full when the check ends, then gone.
 * - A page reloaded mid-check: the bar starts where the part is.
 * - Reduced motion: no transition, no moving piece; forced colours: system
 *   colours. The classic editor: the same bar.
 * - Review fixes: in a right-to-left admin the sweeping piece stays on the
 *   track; with the user's colour scheme set to Sunrise or Midnight the fill
 *   is the scheme's darker shade (Default and Ocean unchanged), and forced
 *   colours still win.
 */
import fs from 'fs';
import { execFileSync } from 'child_process';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node tests/e2e/progress.mjs <scratch-dir> <base-url>'); process.exit(2); }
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
// 2.9.0: the kept times are the wait_secs of the request rows in the cost table.
const clearTimes = () => wpEval(`global $wpdb; $wpdb->query("UPDATE {$wpdb->prefix}ogm_eqa_costs SET wait_secs = NULL");`);
const getTimes = () => JSON.parse(wpEval(`global $wpdb; $o = ['typos' => [], 'notes' => []]; foreach ($wpdb->get_results("SELECT kind, model, effort, wait_secs FROM {$wpdb->prefix}ogm_eqa_costs WHERE wait_secs IS NOT NULL ORDER BY id DESC", ARRAY_A) as $r) $o[$r['kind'] === 'notes' ? 'notes' : 'typos'][] = ['m' => $r['model'], 'e' => $r['effort'], 's' => (float)$r['wait_secs']]; echo wp_json_encode($o);`));
const setTimes = (o) => { clearTimes(); wpEval(`global $wpdb; foreach (json_decode(${JSON.stringify(JSON.stringify(o))}, true) as $part => $list) foreach (array_reverse($list) as $x) $wpdb->insert($wpdb->prefix . 'ogm_eqa_costs', ['created_gmt' => gmdate('Y-m-d H:i:s'), 'provider' => 'anthropic', 'model' => $x['m'], 'kind' => $part === 'notes' ? 'notes' : 'scan', 'effort' => $x['e'], 'outcome' => 'direct', 'wait_secs' => $x['s']]);`); };
const patchSettings = (o) => wpEval(`$s = get_option('ogm_eqa_settings'); update_option('ogm_eqa_settings', array_merge($s, json_decode(${JSON.stringify(JSON.stringify(o))}, true)));`);
let bodyN = 0;
// A new version of the post each time, so each check sends its parts (an unchanged one is reused).
const newBody = () => wpEval(`wp_update_post(['ID' => ${POST}, 'post_content' => json_decode(${JSON.stringify(JSON.stringify(
  `<!-- wp:paragraph --><p>The council voted 5-2 on Tuesday to approve the parking fee, version ${++bodyN}.</p><!-- /wp:paragraph -->` +
  '<!-- wp:paragraph --><p>Downtown shop owners said teh fee would drive customers away, and the mayor said the money would pay for repairs.</p><!-- /wp:paragraph -->' +
  '<!-- wp:paragraph --><p>The fee takes effect next month after a public hearing at city hall.</p><!-- /wp:paragraph -->'))})]);`);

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

const box = '#ogm-eqa-metabox .ogm-eqa-box';
async function openEditor(id) {
  await page.goto(`${BASE}/wp-admin/post.php?post=${id}&action=edit`, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector(box, { state: 'attached', timeout: 60000 });
  await page.evaluate(() => { const p = document.getElementById('ogm-eqa-metabox'); if (p && p.classList.contains('closed')) p.querySelector('.handlediv, .handle-order-higher')?.click?.(); });
  await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
}
// The bar's state now.
const barNow = () => page.evaluate((b) => {
  const bx = document.querySelector(b), bar = bx.querySelector('.ogm-eqa-progress'), tr = bar.querySelector('.ogm-eqa-progress-track'), fi = bar.querySelector('.ogm-eqa-progress-fill');
  return {
    hidden: bar.hidden, active: bar.classList.contains('is-active'), long: bar.classList.contains('is-long'), done: bar.classList.contains('is-done'),
    pct: parseFloat(fi.style.width || '0'), now: tr.getAttribute('aria-valuenow'), vt: tr.getAttribute('aria-valuetext'), note: bar.querySelector('.ogm-eqa-progress-note').textContent,
    w: bar.getBoundingClientRect().width, boxW: bx.getBoundingClientRect().width, shown: bar.offsetParent !== null,
  };
}, box);
// Click Check this post and watch the bar every 100 ms until it's gone (or ms pass).
async function clickAndWatch(ms = 60000, onSample = null) {
  await page.click(`${box} .ogm-eqa-check`);
  const t0 = Date.now(), samples = [];
  while (Date.now() - t0 < ms) {
    const s = await barNow();
    s.t = Date.now() - t0;
    samples.push(s);
    if (onSample) await onSample(s);
    if (s.hidden && s.t > 300) break;
    await page.waitForTimeout(100);
  }
  return samples;
}
const nondecreasing = (a) => a.every((v, i) => i === 0 || v >= a[i - 1]);

/* ============================================ no usual time yet === */
// notes_recheck 'new': each check writes notes (2.8.0's default keeps them on a re-check).
patchSettings({ provider: 'anthropic', anthropic_api_key: 'test-key-e2e', anthropic_model: 'claude-haiku-5-5', check_limit: 0, notes_enabled: 1, notes_recheck: 'new' });
clearTimes();
setOpt('cd_e2e_delay_scan', 1); setOpt('cd_e2e_delay_notes', 4);
setOpt('cd_e2e_issues', [{ location: 'BODY', type: 'spelling', bad: 'teh fee', good: 'the fee' }]);
newBody();
await openEditor(POST);
const load = await page.evaluate((b) => { const bx = document.querySelector(b); return { spinner: [...bx.querySelectorAll('.spinner')].some((s) => !s.closest('.ogm-eqa-section-videos')), usual: bx.getAttribute('data-usual'), hidden: bx.querySelector('.ogm-eqa-progress').hidden }; }, box);
check(!load.spinner && load.hidden && load.usual === '{"typos":null,"notes":null}', 'load: no spinner; the bar hidden; no usual times yet', load);
let s = await clickAndWatch();
let run = s.filter((x) => x.active);
check(run.length > 10 && run.every((x) => !x.hidden && x.shown), 'first check: the bar shows the whole time the check runs', s.length);
check(run.length > 0 && Math.abs(run[2].w - run[2].boxW) <= 1, 'first check: the bar is the box\'s full width', run[2] && [run[2].w, run[2].boxW]);
check(nondecreasing(run.map((x) => x.pct)) && run[run.length - 1].pct > run[0].pct && run.every((x) => x.pct < 20 && x.note === '' && !x.long), 'first check, no usual time: it fills slowly toward a guess, and claims no usual time', run.map((x) => [x.t, x.pct, x.note]));
const ended = s.find((x) => x.done);
check(!!ended && ended.pct === 100 && ended.now === '100' && !ended.active, 'first check: full when it ends', ended);
check(s[s.length - 1].hidden && s[s.length - 1].t - (ended ? ended.t : 0) < 1500, 'first check: then gone', s.slice(-3));
let tm = getTimes();
check(tm && tm.typos.length === 1 && tm.notes.length === 1 && tm.typos[0].s >= 1 && tm.typos[0].s < 4 && tm.notes[0].s >= 4 && tm.notes[0].s < 8 && tm.typos[0].m === 'claude-haiku-5-5',
  `first check: both parts' times kept (typos ${tm && tm.typos[0] && tm.typos[0].s} s, notes ${tm && tm.notes[0] && tm.notes[0].s} s)`, tm);

/* ============================================ a usual time known === */
// Two more checks' worth, as if they had run: notes usually 12 s.
const nrow = tm.notes[0], trow = tm.typos[0];
setTimes({ typos: [trow, trow, trow], notes: [{ ...nrow, s: 12 }, { ...nrow, s: 12 }, { ...nrow, s: 12 }] });
setOpt('cd_e2e_delay_notes', 7);
newBody();
await openEditor(POST);
const usual = JSON.parse(await page.$eval(box, (b) => b.getAttribute('data-usual')));
check(usual.notes && usual.notes.typical === 12 && usual.notes.expect === 12 && usual.typos && usual.typos.expect > 0, 'three kept: data-usual carries the usual times', usual);
let shot = false;
s = await clickAndWatch(60000, async (x) => { if (!shot && x.t > 2500 && x.active) { shot = true; await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/progress-mid.png` }); } });
run = s.filter((x) => x.active);
const at3 = run.find((x) => x.t >= 3000), at6 = run.find((x) => x.t >= 6000);
check(run.length > 0 && run.slice(3).every((x) => x.note === 'Usually takes about 12 seconds.'), 'usual known: the line says it', run.map((x) => x.note).slice(0, 6));
check(!!at3 && at3.pct >= 17 && at3.pct <= 30 && !!at6 && at6.pct >= 40 && at6.pct <= 55, `usual known: ~3 s → ${at3 && at3.pct}%, ~6 s → ${at6 && at6.pct}% (90% at 12 s)`, [at3, at6]);
check(s.some((x) => x.done && x.pct === 100) && s[s.length - 1].hidden, 'usual known: full at the end, then gone');

/* ============================================ longer than usual === */
setTimes({ typos: [trow, trow, trow], notes: [{ ...nrow, s: 2 }, { ...nrow, s: 2 }, { ...nrow, s: 2 }] });
setOpt('cd_e2e_delay_notes', 7);
newBody();
await openEditor(POST);
shot = false;
s = await clickAndWatch(60000, async (x) => { if (!shot && x.long) { shot = true; await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/progress-long.png` }); } });
const lng = s.filter((x) => x.active && x.long);
const LONG = 'Taking longer than usual — the results appear below when they’re ready.';
check(lng.length > 5 && lng[0].t >= 3800 && lng.every((x) => x.note === LONG && x.vt === LONG && x.now === null), `past twice the usual time (from ${lng[0] && lng[0].t} ms): "longer than usual", no measure`, lng.slice(0, 2));
const anim = await page.evaluate((b) => { const fi = document.querySelector(b + ' .ogm-eqa-progress-fill'), bar = fi.closest('.ogm-eqa-progress'); bar.classList.add('is-long'); const r = [getComputedStyle(fi).animationName, getComputedStyle(fi).transitionDuration]; bar.classList.remove('is-long'); return r.concat(getComputedStyle(fi).transitionDuration); }, box);
check(anim[0] === 'ogm-eqa-sweep' && anim[2] === '0.25s', 'motion: the fill glides; past the usual time a piece moves back and forth', anim);
check(s[s.length - 1].hidden && !s[s.length - 1].long, 'longer than usual: gone at the end');

/* ============================================ reloaded mid-check === */
setTimes({ typos: [trow, trow, trow], notes: [{ ...nrow, s: 12 }, { ...nrow, s: 12 }, { ...nrow, s: 12 }] });
setOpt('cd_e2e_delay_notes', 10);
newBody();
await openEditor(POST);
await page.click(`${box} .ogm-eqa-check`);
await page.waitForTimeout(3500);
await openEditor(POST);
const mid = await page.evaluate((b) => { const sec = document.querySelector(b + ' .ogm-eqa-section-notes'); return { pending: sec.getAttribute('data-pending'), since: +sec.getAttribute('data-since') }; }, box);
await page.waitForTimeout(400);
const midBar = await barNow();
check(mid.pending === '1' && mid.since >= 3 && mid.since <= 7 && midBar.active && !midBar.hidden && midBar.pct >= 20 && midBar.pct <= 55, `reloaded ${mid.since} s into the notes: the bar starts there (${midBar.pct}%)`, [mid, midBar]);
await page.waitForFunction((b) => document.querySelector(b + ' .ogm-eqa-progress').hidden, box, { timeout: 30000, polling: 200 }).catch(() => {});
check((await barNow()).hidden, 'reloaded mid-check: gone once the notes arrive');

/* ============================== reduced motion, forced colours === */
await page.emulateMedia({ reducedMotion: 'reduce' });
const rm = await page.evaluate((b) => {
  const fi = document.querySelector(b + ' .ogm-eqa-progress-fill'), bar = fi.closest('.ogm-eqa-progress');
  const r = [getComputedStyle(fi).transitionDuration];
  bar.hidden = false; bar.classList.add('is-long'); // as it is past the usual time
  r.push(getComputedStyle(fi).animationName, Math.abs(fi.getBoundingClientRect().width - fi.parentNode.clientWidth) < 1 && fi.parentNode.clientWidth > 100, getComputedStyle(fi).opacity);
  bar.classList.remove('is-long'); bar.hidden = true;
  return r;
}, box);
await page.emulateMedia({ reducedMotion: 'no-preference' });
check(rm[0] === '0s' && rm[1] === 'none' && rm[2] === true && Number(rm[3]) < 1, 'reduced motion: no glide; past the usual time the bar sits full and faint, still', rm);
await page.emulateMedia({ forcedColors: 'active' });
const fcol = await page.evaluate((b) => {
  const bar = document.querySelector(b + ' .ogm-eqa-progress'), fi = bar.querySelector('.ogm-eqa-progress-fill'), tr = bar.querySelector('.ogm-eqa-progress-track');
  const probe = document.createElement('div'); probe.style.cssText = 'background: Highlight; forced-color-adjust: none'; document.body.appendChild(probe);
  const hl = getComputedStyle(probe).backgroundColor; probe.remove();
  return { fill: getComputedStyle(fi).backgroundColor, hl, border: getComputedStyle(tr).borderTopWidth };
}, box);
await page.emulateMedia({ forcedColors: 'none' });
check(fcol.fill === fcol.hl && fcol.border === '1px', 'forced colours: the fill in the system highlight, the track outlined', fcol);

/* =========== review fixes: right to left, the colour schemes === */
// A right-to-left admin: past the usual time the piece stays on the track
// the whole way (it used to slide off past the right end).
const rtl = await page.evaluate((b) => {
  const bar = document.querySelector(b + ' .ogm-eqa-progress'), fi = bar.querySelector('.ogm-eqa-progress-fill'), tr = bar.querySelector('.ogm-eqa-progress-track');
  const html = document.documentElement, d0 = html.getAttribute('dir');
  const run = () => {
    bar.hidden = false; bar.classList.add('is-long');
    const a = fi.getAnimations()[0], t = tr.getBoundingClientRect(), vis = [];
    if (a) { a.pause(); for (const ms of [0, 400, 800, 1200, 1600]) { a.currentTime = ms; const r = fi.getBoundingClientRect(); vis.push(Math.round(Math.max(0, Math.min(r.right, t.right) - Math.max(r.left, t.left)))); } }
    const w = Math.round(fi.getBoundingClientRect().width);
    bar.classList.remove('is-long'); bar.hidden = true;
    return { vis, w };
  };
  const ltr = run();
  html.setAttribute('dir', 'rtl'); document.body.classList.add('rtl');
  const r = run();
  if (d0 === null) html.removeAttribute('dir'); else html.setAttribute('dir', d0);
  document.body.classList.remove('rtl');
  return { ltr, rtl: r };
}, box);
const onTrack = (x) => x.vis.length === 5 && x.w > 20 && x.vis.every((v) => v >= x.w - 1);
check(onTrack(rtl.ltr) && onTrack(rtl.rtl), 'right to left (review fix): past the usual time the piece stays on the track the whole way, as left to right', rtl);
// Sunrise and Midnight: the fill takes the scheme's darker shade (their own
// colour is under 3:1 on the track before WordPress 7.1); others as before.
// The user's real scheme, page by page: the editor sets the colours on its
// own elements, so a class swapped on <body> wouldn't reach the box.
const fillNow = () => page.evaluate((b) => {
  const fi = document.querySelector(b + ' .ogm-eqa-progress-fill'), cs = getComputedStyle(fi);
  const rgb = (c) => { if (!c) return ''; const p = document.createElement('i'); p.style.color = c; document.body.appendChild(p); const v = getComputedStyle(p).color; p.remove(); return v; };
  const probe = document.createElement('div'); probe.style.cssText = 'background: Highlight; forced-color-adjust: none'; document.body.appendChild(probe);
  const hl = getComputedStyle(probe).backgroundColor; probe.remove();
  return { fill: cs.backgroundColor, d20: rgb(cs.getPropertyValue('--wp-admin-theme-color-darker-20').trim()), base: rgb(cs.getPropertyValue('--wp-admin-theme-color').trim()), hl, scheme: [...document.body.classList].find((c) => c.startsWith('admin-color-')) || '' };
}, box);
const sch = {};
for (const s of ['sunrise', 'midnight', 'fresh', 'ocean']) {
  wp('user', 'meta', 'update', 'admin', 'admin_color', s);
  await openEditor(POST);
  sch[s] = await fillNow();
  if (s !== 'ocean') { await page.emulateMedia({ forcedColors: 'active' }); const f = await fillNow(); sch[s].forced = [f.fill, f.hl]; await page.emulateMedia({ forcedColors: 'none' }); }
}
wp('user', 'meta', 'update', 'admin', 'admin_color', 'fresh');
check(['sunrise', 'midnight'].every((k) => sch[k].scheme === 'admin-color-' + k && sch[k].d20 && sch[k].fill === sch[k].d20 && sch[k].fill !== sch[k].base) && ['fresh', 'ocean'].every((k) => sch[k].base && sch[k].fill === sch[k].base) && sch.sunrise.base !== sch.fresh.base,
  'colour schemes (review fix): Sunrise and Midnight fill in their darker shade; Default and Ocean in the scheme colour', sch);
check(['sunrise', 'midnight', 'fresh'].every((k) => sch[k].forced[0] === sch[k].forced[1]),'colour schemes in forced colours: still the system highlight', sch);

/* ============================================ the classic editor === */
setOpt('cd_e2e_classic', 1);
setOpt('cd_e2e_delay_notes', 3);
newBody();
await openEditor(POST);
s = await clickAndWatch();
run = s.filter((x) => x.active);
check(await page.evaluate(() => !document.querySelector('.block-editor-page')) && run.length > 5 && run.every((x) => !x.hidden && x.shown) && Math.abs(run[2].w - run[2].boxW) <= 1 && s.some((x) => x.done) && s[s.length - 1].hidden,
  'classic editor: the same full-width bar, full at the end, then gone', run.slice(0, 2));
setOpt('cd_e2e_classic', 0);
setOpt('cd_e2e_delay_scan', 0); setOpt('cd_e2e_delay_notes', 0);
wpEval("$s = get_option('ogm_eqa_settings'); unset($s['notes_recheck']); update_option('ogm_eqa_settings', $s);"); // as before this suite (recheck.mjs expects it unsaved)

/* ================================================================ logs === */
const log = fs.existsSync(`${E}/debug.log`) ? fs.readFileSync(`${E}/debug.log`, 'utf8') : '';
const ours = log.split('\n').filter((l) => /copydesk/i.test(l) && /(Warning|Notice|Fatal|Deprecated|Error)/.test(l));
check(ours.length === 0, 'debug.log: no PHP warnings/notices/errors from Copydesk', ours.slice(0, 5));
check(errors.length === 0, 'no script errors on the page', errors.slice(0, 5));

await browser.close();
console.log(`progress e2e: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
