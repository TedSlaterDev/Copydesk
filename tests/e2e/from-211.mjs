/**
 * Copydesk 2.11.0 → 2.12.0 upgrade E2E. A site on 2.11.0 (OpenAI, notes on)
 * checks a post, saves its settings, and starts a second notes job in the
 * background; the plugin is swapped to this repo with the editor still open:
 *
 * - the job 2.11.0 started finishes under 2.12.0, with no reading;
 * - the editor left open keeps working with its old script;
 * - after a reload, the notes are as they were, the typo result is reused
 *   (a click on the unchanged post sends nothing), and Reader connection is
 *   on at Heartfelt with nothing saved, asking for new notes;
 * - Write new notes brings the reading back from a background job.
 *
 *   FROM_ZIP=<2.11.0 zip> bash tests/e2e/setup.sh <E> 8846
 *   PHP_CLI_SERVER_WORKERS=4 php -d realpath_cache_size=0 -S localhost:8846 -t <E>/wp tests/e2e/router.php
 *   node tests/e2e/from-211.mjs <E> http://localhost:8846
 *
 * realpath_cache_size=0 for the same reason as from-20.mjs: the swap is a
 * symlink changed while the server runs.
 */
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import { execFileSync } from 'child_process';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node tests/e2e/from-211.mjs <scratch-dir> <base-url>'); process.exit(2); }
const { chromium } = await import(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const LSV = '/Applications/Local.app/Contents/Resources/extraResources/lightning-services';
const PHP = `${LSV}/php-8.2.29+0/bin/darwin-arm64/bin/php`;
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const POST = Number(fs.readFileSync(`${E}/post_id`, 'utf8').trim());
const REPO = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const PLUGIN = `${E}/wp/wp-content/plugins/copydesk`;
const CALLS = `${E}/wp/wp-content/cd-e2e-calls.jsonl`;
const VERSION = fs.readFileSync(`${REPO}/copydesk.php`, 'utf8').match(/\* Version:\s+(\S+)/)[1];
const pluginVersion = () => fs.readFileSync(`${PLUGIN}/copydesk.php`, 'utf8').match(/\* Version:\s+(\S+)/)[1];

function wp(...args) {
  return execFileSync(PHP, ['-d', 'memory_limit=512M', WPCLI, `--path=${E}/wp`, ...args], { encoding: 'utf8', env: { ...process.env, OBJC_DISABLE_INITIALIZE_FORK_SAFETY: 'YES' } }).trim();
}
const wpEval = (code) => wp('eval', code);
const j = (v) => JSON.stringify(JSON.stringify(v));
const setOpts = (o) => wpEval(`foreach (json_decode(${j(o)}, true) as $k => $v) update_option($k, $v, false);`);
const getOpt = (k) => JSON.parse(wpEval(`echo wp_json_encode(get_option(${JSON.stringify(k)}, null));`) || 'null');
const meta = (k) => JSON.parse(wpEval(`echo wp_json_encode(get_post_meta(${POST}, ${JSON.stringify(k)}, true));`));
// Requests that cost something: the log also has the free status checks of background jobs.
const calls = () => (fs.existsSync(CALLS) ? fs.readFileSync(CALLS, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []).filter((c) => c.kind !== 'poll' && c.kind !== 'cancel');

let pass = 0, fail = 0;
function check(ok, label, detail) {
  if (ok) { pass++; console.log('PASS: ' + label); return; }
  fail++; console.log('FAIL: ' + label + (detail !== undefined ? ' — ' + JSON.stringify(detail).slice(0, 700) : ''));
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

const browser = await chromium.launch({ executablePath: process.env.CD_E2E_CHROME || headlessShell(), headless: true });
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const ck = JSON.parse(fs.readFileSync(`${E}/cookies.json`, 'utf8'));
await ctx.addCookies(Object.values(ck).map(([name, value]) => ({ name, value, domain: new URL(BASE).hostname, path: '/' })));
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => { errors.push(e.message); console.log('PAGE ERROR: ' + e.message); });

const box = '#ogm-eqa-metabox .ogm-eqa-box';
const sec = (p) => `${box} .ogm-eqa-section-${p}`;
const text = (sel) => page.$eval(sel, (el) => el.textContent.trim()).catch(() => null);
async function openEditor() {
  await page.goto(`${BASE}/wp-admin/post.php?post=${POST}&action=edit`, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 60000 });
}
async function until(fn, ms = 30000) {
  const t0 = Date.now();
  while (Date.now() - t0 < ms) { if (await fn()) return true; await page.waitForTimeout(100); }
  return false;
}
const idle = () => page.evaluate((b) => { const x = document.querySelector(b); return !x.querySelector('.ogm-eqa-progress').classList.contains('is-active') && !x.querySelector('.is-running') && !x.querySelector('.ogm-eqa-check').disabled; }, box);
const done = async () => { await page.waitForTimeout(250); return until(idle); };
const adds = () => page.$$eval(`${sec('notes')} li.ogm-eqa-add`, (ls) => ls.length);
const running = () => wpEval(`echo get_post_meta(${POST}, '_ogm_eqa_notes_job', true) ? 'yes' : 'no';`) === 'yes';

/* ====================================================== on 2.11.0 === */
check(pluginVersion() === '2.11.0', 'before: the site runs 2.11.0', pluginVersion());
fs.rmSync(CALLS, { force: true });
wpEval(`$s = (array) get_option('ogm_eqa_settings'); update_option('ogm_eqa_settings', array_merge($s, ['provider' => 'openai', 'openai_api_key' => 'test-key-e2e', 'openai_model' => 'gpt-6-luna', 'notes_enabled' => 1, 'check_limit' => 0]));`);
setOpts({ cd_e2e_classic: 0, cd_e2e_mode: 'ok', cd_e2e_bg_delay: 0, cd_e2e_connection: '' });
await openEditor();
await page.click(`${box} .ogm-eqa-check`);
check(await done() && await adds() === 2 && !(await page.$(sec('connection'))), '2.11.0: a check with two paragraphs, no Reader connection', await adds());
setOpts({ cd_e2e_bg_delay: 9999 });
await page.click(`${sec('notes')} .ogm-eqa-new-notes`);
check(await until(running), '2.11.0: a second notes job is running at OpenAI');
const sent = calls().length;

/* ============================================ swapped, editor open === */
fs.unlinkSync(PLUGIN);
fs.symlinkSync(REPO, PLUGIN);
check(pluginVersion() === VERSION, `swapped: the plugin is now ${VERSION}`, pluginVersion());
setOpts({ cd_e2e_bg_delay: 0 });
check(await done() && await adds() === 2, 'the editor left open: the job 2.11.0 started finishes, and its old script shows it', await text(sec('notes')));
let rec = meta('_ogm_eqa_notes');
check(rec && rec.connection === undefined && calls().length === sent, 'that job: stored with no reading, nothing sent again', [rec && rec.connection, calls().length - sent]);
await page.click(`${sec('notes')} .ogm-eqa-new-notes`);
check(await done() && await adds() === 2 && !(await page.$(sec('connection'))) && errors.length === 0, 'the editor left open: Write new notes still works with the old script', errors);
rec = meta('_ogm_eqa_notes');
check(rec.connection && Number(rec.connection.level) === 4, 'and its reading is stored, ready for the next time the post is opened', rec.connection);

/* ====================================================== reloaded === */
// Back to notes with no reading, as a post checked on 2.11.0 has.
wpEval(`$r = get_post_meta(${POST}, '_ogm_eqa_notes', true); unset($r['connection']); update_post_meta(${POST}, '_ogm_eqa_notes', wp_slash($r));`);
await openEditor();
const st = getOpt('ogm_eqa_settings');
check(getOpt('ogm_eqa_version') === VERSION && st.connection_level === undefined && st.connection_enabled === undefined, `upgrade: ${VERSION} recorded, no new settings written`, [getOpt('ogm_eqa_version'), st.connection_level]);
check(await adds() === 2 && (await text(`${sec('connection')} .ogm-eqa-section-body`)).startsWith('This post hasn’t been read for this yet. Write new notes to have it read for Heartfelt.') && (await text(`${sec('connection')} .ogm-eqa-section-badge`)) === '', 'reloaded: the notes as they were; Reader connection on at Heartfelt, asking for new notes', await text(sec('connection')));
const n = calls().length;
await page.click(`${box} .ogm-eqa-check`);
check(await done() && calls().length === n, 'Check this post, unchanged: the typo result and notes are kept, nothing sent', calls().length - n);
setOpts({ cd_e2e_bg_delay: 3 });
await page.click(`${sec('connection')} .ogm-eqa-new-notes`);
check(await until(async () => (await text(`${sec('connection')} .ogm-eqa-section-status`)) === 'Comes with Editor’s Notes…'), 'Write new notes: the section says it comes with the notes', await text(`${sec('connection')} .ogm-eqa-section-status`));
check(await done() && (await text(`${sec('connection')} .ogm-eqa-section-badge`)) === 'Cooler than Heartfelt' && (await page.$$(`${sec('connection')} li.ogm-eqa-idea`)).length === 3, 'and the reading comes back from the background job', await text(sec('connection')));
check(errors.length === 0, 'no script errors', errors);

await browser.close();
console.log(`from-211: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
