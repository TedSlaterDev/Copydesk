/**
 * Copydesk 2.0 → 2.x upgrade E2E. A site on 2.0 writes notes (story order,
 * no wording) and a typo result; the plugin is swapped to this repo; then:
 * the stored notes still show as 2.0 left them, the first check runs the
 * typo part fresh once (the typo prompt changed, so the reuse signature
 * did) and returns 2.2's paragraphs to add, with drafts, and the ranked
 * notes (2.5.0: folded, not drafted), and the next check reuses the typo
 * result again.
 *
 *   FROM_ZIP=<2.0 zip> bash tests/e2e/setup.sh <E> 8842
 *   PHP_CLI_SERVER_WORKERS=4 php -d realpath_cache_size=0 -S localhost:8842 -t <E>/wp tests/e2e/router.php
 *   node tests/e2e/from-20.mjs <E> http://localhost:8842
 *
 * Swaps <E>/wp/wp-content/plugins/copydesk to this repo itself (a symlink)
 * while the server runs — hence realpath_cache_size=0: otherwise each worker
 * keeps resolving the old symlink target for up to two minutes and goes on
 * serving 2.0. (A real upgrade replaces files in place, so it doesn't apply.)
 * Needs playwright-core (PLAYWRIGHT_CORE=<path to its index.mjs>).
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node from-20.mjs <scratch-dir> <base-url>'); process.exit(2); }
const REPO = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const { chromium } = await import(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const LSV = '/Applications/Local.app/Contents/Resources/extraResources/lightning-services';
const PHP = `${LSV}/php-8.2.29+0/bin/darwin-arm64/bin/php`;
const WPCLI = '/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar';
const POST = Number(fs.readFileSync(`${E}/post_id`, 'utf8').trim());
const PLUGIN = `${E}/wp/wp-content/plugins/copydesk`;
const VERSION = fs.readFileSync(`${REPO}/copydesk.php`, 'utf8').match(/\* Version:\s+(\S+)/)[1];
fs.mkdirSync(`${E}/shots`, { recursive: true });

const wp = (...args) => execFileSync(PHP, ['-d', 'memory_limit=512M', WPCLI, `--path=${E}/wp`, ...args], { env: { ...process.env, OBJC_DISABLE_INITIALIZE_FORK_SAFETY: 'YES' }, encoding: 'utf8' }).trim();
const wpEval = (code) => wp('eval', code);
const opt = (k) => { try { return JSON.parse(wp('option', 'get', k, '--format=json')); } catch { return null; } };
const CALLS = `${E}/wp/wp-content/cd-e2e-calls.jsonl`;
const calls = () => (fs.existsSync(CALLS) ? fs.readFileSync(CALLS, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const pluginVersion = () => fs.readFileSync(`${PLUGIN}/copydesk.php`, 'utf8').match(/\* Version:\s+(\S+)/)[1];

let pass = 0, fail = 0;
function check(ok, label, detail) {
  if (ok) { pass++; console.log('PASS: ' + label); return; }
  fail++; console.log('FAIL: ' + label + (detail !== undefined ? ' — ' + JSON.stringify(detail).slice(0, 600) : ''));
}

check(pluginVersion() === '2.0.0', 'before: the site runs 2.0.0', pluginVersion());
// Notes on, Claude (direct requests: no background-job waits), no limit.
wpEval(`$s = get_option('ogm_eqa_settings'); update_option('ogm_eqa_settings', array_merge($s, ['provider' => 'anthropic', 'anthropic_api_key' => 'test-key-e2e', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'check_limit' => 0]));`);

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
const ajax = [];
page.on('request', (r) => {
  const action = r.url().includes('admin-ajax.php') ? new URLSearchParams(r.postData() || '').get('action') : null;
  if (action && action.startsWith('ogm_eqa')) ajax.push(action);
});
page.on('pageerror', (e) => console.log('PAGE ERROR: ' + e.message));

const box = '#ogm-eqa-metabox .ogm-eqa-box';
const sec = (p) => `${box} .ogm-eqa-section-${p}`;
const noteSel = `${sec('notes')} li.ogm-eqa-note:not(.ogm-eqa-add)`; // 2.2.0: paragraphs to add are counted apart
const addSel = `${sec('notes')} li.ogm-eqa-add`;
async function openEditor() {
  await page.goto(`${BASE}/wp-admin/post.php?post=${POST}&action=edit`, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 60000 });
}
async function checkPost() {
  ajax.length = 0;
  await page.click(`${box} .ogm-eqa-check`);
  // The spinner on 2.0, the progress bar from 2.7.1.
  await page.waitForFunction((s) => !document.querySelector(s).classList.contains('is-active'), `${box} .ogm-eqa-progress, ${box} .spinner`, { timeout: 60000, polling: 200 });
}
const notesView = () => page.$$eval(noteSel, (ls) => ls.map((l) => [(l.className.match(/ogm-eqa-note-(\w+)/) || [])[1], l.querySelector('.ogm-eqa-note-where').textContent.trim().slice(0, 3)]));
const text = (sel) => page.$eval(sel, (el) => el.textContent.trim()).catch(() => null);

/* ======================================================= on 2.0.0 === */
await openEditor();
await checkPost();
const before = await notesView();
check(before.length === 6 && before[0][1] === 'Who' && !(await page.$(`${sec('notes')} .ogm-eqa-note-wording`)), '2.0: notes in story order (whole story first), no wording', before);
const pill20 = await text(`${sec('typos')} .ogm-eqa-badge`);
const foot20 = await text(`${sec('typos')} .ogm-eqa-foot`);
const sig20 = wpEval(`echo get_post_meta(${POST}, '_ogm_eqa_typos_sig', true);`);

/* ================================================ swap to this repo === */
fs.unlinkSync(PLUGIN);
fs.symlinkSync(REPO, PLUGIN);
check(pluginVersion() === VERSION, `swapped: the plugin is now ${VERSION}`, pluginVersion());
await openEditor();
check(opt('ogm_eqa_version') === VERSION, `upgrade: version ${VERSION} recorded`, opt('ogm_eqa_version'));
const after = await notesView();
check(JSON.stringify(after) === JSON.stringify(before), 'stored 2.0 notes show as before (same order)', after);
check((await text(`${sec('notes')} .ogm-eqa-notes-order`)) === 'In story order.' && !(await page.$(`${sec('notes')} h3.ogm-eqa-notes-more`)) && !(await page.$(`${sec('notes')} .ogm-eqa-note-wording`)), 'stored 2.0 notes: one list, "In story order.", no wording');
check(!!pill20 && (await text(`${sec('typos')} .ogm-eqa-section-title .ogm-eqa-badge`)) === pill20 && (await text(`${sec('typos')} .ogm-eqa-foot`)) === foot20, 'the stored typo result shows as before (2.6.0: its pill now in the title; the same Checked line)', [pill20, foot20]);
check(await page.$eval(`${box} .ogm-eqa-blanks`, (p) => p.hidden), 'no blanks line (the post has none)');

/* =================================== the first check after the upgrade === */
let n0 = calls().length;
await checkPost();
const first = calls().slice(n0);
check(first.some((c) => c.kind === 'scan') && first.some((c) => c.kind === 'notes' && c.wording_schema), 'first check after the upgrade: typos run fresh once (prompt changed); notes ask for wording', first.map((c) => [c.kind, c.wording_schema]));
const sig21 = wpEval(`echo get_post_meta(${POST}, '_ogm_eqa_typos_sig', true);`);
check(/^[0-9a-f]{64}$/.test(sig21) && sig21 !== sig20, 'a new reuse signature is stored');
const ranked = await notesView();
check((await page.$$(addSel)).length === 2 && ranked.map((r) => r[0]).join(',') === 'question,perspective,source,context,context' && !(await page.$(`${sec('notes')} .ogm-eqa-notes-order`)) && !!(await page.$(`${sec('notes')} details.ogm-eqa-more`)), 'now (2.2.0): 2 paragraphs to add, then the ranked notes (no Verify), folded under More suggestions (2.5.0)', ranked);
check((await page.$$(`${sec('notes')} .ogm-eqa-note-wording`)).length === 1 && (await page.$$(`${addSel} .ogm-eqa-note-wording`)).length === 1, 'drafts (2.5.0): the paragraph without a blank drafted; notes aren\'t');
await (await page.$('#ogm-eqa-metabox')).screenshot({ path: `${E}/shots/from-20.png` });

n0 = calls().length;
await checkPost();
const second = calls().slice(n0);
check(!second.some((c) => c.kind === 'scan') && second.some((c) => c.kind === 'notes') && (await text(`${sec('typos')} .ogm-eqa-section-status`)).startsWith('Unchanged since the last check'), 'the next check reuses the typo result again', second.map((c) => c.kind));

const log = fs.existsSync(`${E}/debug.log`) ? fs.readFileSync(`${E}/debug.log`, 'utf8') : '';
const ours = log.split('\n').filter((l) => /copydesk/i.test(l) && /(Warning|Notice|Fatal|Deprecated|Error)/.test(l));
check(ours.length === 0, 'debug.log: no PHP warnings/notices/errors from Copydesk', ours.slice(0, 5));

await browser.close();
console.log(`from-20: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
