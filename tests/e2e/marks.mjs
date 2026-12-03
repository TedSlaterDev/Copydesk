/**
 * Copydesk E2E, 2.7.0: the typos marked in the post, and the Posts list's
 * Typos & grammar column. Runs on a fresh site from setup.sh (no FROM_ZIP):
 *
 *   bash tests/e2e/setup.sh <dir> <port>
 *   PHP_CLI_SERVER_WORKERS=4 php -S localhost:<port> -t <dir>/wp tests/e2e/router.php
 *   PLAYWRIGHT_CORE=…/playwright-core/index.mjs node tests/e2e/marks.mjs <dir> http://localhost:<port>
 *
 * - Block editor: each fix's words are marked with the Highlight API in the
 *   editor canvas — every place they occur, whole words, case as written,
 *   none inside a blockquote; a mismatch's two versions marked the other
 *   way; the title's fix in the title. Show (n) selects each place in turn;
 *   typing over a selected typo removes its mark and its Show button. The
 *   saved post has no trace of a mark.
 * - Classic editor: the same in the Visual tab (TinyMCE's frame), Show on
 *   the title field selecting its words; the Text tab's see-through layer
 *   (lying exactly over the textarea, marks in the source text, entities
 *   and tags skipped), Show selecting in the textarea, and the saved post
 *   clean.
 * - The setting off: no marks script, no Show buttons, no marks.
 * - Review fixes: nothing read before a check; look-alike fix markup in
 *   the page is not a fix; a click elsewhere right after Show wins; a
 *   replaced canvas is let go; Show template (the Title and Content blocks);
 *   the pinned Code-tab toolbar above the marks; forced colours.
 * - 2.7.1: the Code-tab layer holds no text (CSS draws each piece from its
 *   data-t), so the browser's Find never lands in it; it lays out exactly
 *   as the 2.7.0 text layer did; and with the full-height editor off, a
 *   scroll of the layer alone snaps back to the textarea's.
 * - 2.11.0: the classic editor's headline is marked too — a see-through
 *   layer over the title field, checked against the field's own pixels
 *   (at rest, and scrolled to the end of a long headline), passing clicks
 *   through, invisible in forced colours, gone when the fix is typed.
 * - Posts list: the column just before Date — Check (2.10.0) for a post never
 *   checked, Clean, "n to fix", Error, and "Edited since the check".
 */
import fs from 'fs';
import { execFileSync } from 'child_process';

const [E, BASE] = process.argv.slice(2);
if (!E || !BASE) { console.error('usage: node tests/e2e/marks.mjs <scratch-dir> <base-url>'); process.exit(2); }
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
const patchSettings = (o) => wpEval(`$s = get_option('ogm_eqa_settings'); update_option('ogm_eqa_settings', array_merge($s, json_decode(${JSON.stringify(JSON.stringify(o))}, true)));`);
const setPost = (id, title, content) => wpEval(`wp_update_post(['ID' => ${id}, 'post_title' => json_decode(${JSON.stringify(JSON.stringify(title))}), 'post_content' => json_decode(${JSON.stringify(JSON.stringify(content))})]);`);
const content = (id) => wpEval(`echo get_post_field('post_content', ${id}, 'raw');`);
const forget = (id) => wpEval(`foreach (['_ogm_eqa_checks', '_ogm_eqa_report', '_ogm_eqa_typos_sig', '_ogm_eqa_scanned_hash', '_ogm_eqa_error', '_ogm_eqa_issue_count'] as $k) delete_post_meta(${id}, $k);`);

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

fs.mkdirSync(`${E}/shots`, { recursive: true });
const browser = await chromium.launch({ executablePath: process.env.CD_E2E_CHROME || headlessShell(), headless: true });
// CD_E2E_DPR=2 runs it as on a Retina screen (the title layer's pixel checks).
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: Number(process.env.CD_E2E_DPR || 1) });
const ck = JSON.parse(fs.readFileSync(`${E}/cookies.json`, 'utf8'));
await ctx.addCookies(Object.values(ck).map(([name, value]) => ({ name, value, domain: new URL(BASE).hostname, path: '/' })));
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => { errors.push(e.message); console.log('PAGE ERROR: ' + e.message); });

const box = '#ogm-eqa-metabox .ogm-eqa-box';
const sec = (p) => `${box} .ogm-eqa-section-${p}`;
async function openEditor(id) {
  await page.goto(`${BASE}/wp-admin/post.php?post=${id}&action=edit`, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector(box, { state: 'attached', timeout: 60000 });
  await page.evaluate(() => { const p = document.getElementById('ogm-eqa-metabox'); if (p && p.classList.contains('closed')) p.querySelector('.handlediv, .handle-order-higher')?.click?.(); });
  await page.waitForSelector(`${box} .ogm-eqa-check`, { state: 'visible', timeout: 30000 });
}
async function runCheck() {
  await page.click(`${box} .ogm-eqa-check`);
  const t0 = Date.now();
  await page.waitForTimeout(500);
  while (Date.now() - t0 < 60000) {
    const spinning = await page.$eval(`${box} .ogm-eqa-progress`, (s) => s.classList.contains('is-active')).catch(() => false); // 2.7.1: the bar
    if (!spinning) return;
    await page.waitForTimeout(150);
  }
}
// The fixes as the box lists them: [the words, the Show button's text or null].
const fixRows = () => page.$$eval(`${sec('typos')} li.ogm-eqa-fix`, (ls) => ls.map((l) => {
  const w = [...l.querySelectorAll('.ogm-eqa-fix-bad, .ogm-eqa-fix-both')].map((x) => x.textContent).join(' | ');
  const b = l.querySelector('.ogm-eqa-show');
  return [w, b ? b.textContent : null];
}));
const showFor = async (words) => {
  const i = (await fixRows()).findIndex((r) => r[0] === words);
  return i === -1 ? null : page.locator(`${sec('typos')} li.ogm-eqa-fix`).nth(i).locator('.ogm-eqa-show');
};
// The marks the Highlight API holds in a frame (or the page), as text.
// A no-break space reads as a space (WordPress turns &nbsp; into one when
// the tabs are switched).
const nb = (t) => t.replace(/\u00a0|&nbsp;/g, ' ');
const marksIn = (frame) => frame.evaluate(() => {
  const get = (n) => { const h = CSS.highlights.get(n); return h ? [...h].map((r) => r.toString().replace(/\u00a0/g, ' ')) : []; };
  return { typo: get('ogm-eqa-typo').sort(), both: get('ogm-eqa-both').sort(),
    inQuote: [...(CSS.highlights.get('ogm-eqa-typo') || [])].filter((r) => r.startContainer.parentElement.closest('blockquote')).length };
});
const canvas = () => page.frame({ name: 'editor-canvas' });

const PHRASE = 'admitted to the investigators to using';
const ISSUES = [
  { location: 'BODY', type: 'grammar', bad: PHRASE, good: 'admitted to the investigators that he used' },
  { location: 'BODY', type: 'spelling', bad: 'teh', good: 'the' },
  { location: 'TITLE', type: 'spelling', bad: 'Concil', good: 'Council' },
  { location: 'BODY', type: 'conflict', bad: 'voted 5-2', good: 'voted 5-3' },
];
const TITLE = 'Concil approves parking fee';
const BLOCKS = [
  `<!-- wp:paragraph -->\n<p>He ${PHRASE} different blunt objects, and the council voted 5-2 on it.</p>\n<!-- /wp:paragraph -->`,
  `<!-- wp:quote -->\n<blockquote class="wp-block-quote"><!-- wp:paragraph -->\n<p>“I ${PHRASE} it,” he said.</p>\n<!-- /wp:paragraph --></blockquote>\n<!-- /wp:quote -->`,
  `<!-- wp:paragraph -->\n<p>Later he ${PHRASE} a bat, and teh rest followed.</p>\n<!-- /wp:paragraph -->`,
  `<!-- wp:paragraph -->\n<p>Tehran is not a typo, nor is Teh or tehran; the board voted 5-3 days later.</p>\n<!-- /wp:paragraph -->`,
].join('\n\n');
const CLASSIC = `He ${PHRASE} different blunt objects, and the council voted 5-2 on it.\n\n<blockquote>“I ${PHRASE} it,” he said.</blockquote>\n\nLater he <em>admitted</em> ${PHRASE.slice(9)} a bat &amp; a pipe, and teh rest followed.\n\nTehran is not a typo, nor is Teh or tehran; the board voted&nbsp;5-3 days later.`;

patchSettings({ notes_enabled: 0, check_limit: 0, highlight: 1 });
setOpt('cd_e2e_bg_delay', 0);
setOpt('cd_e2e_issues', ISSUES);

/* ====================================================== block editor === */
setOpt('cd_e2e_classic', 0);
forget(POST);
setPost(POST, TITLE, BLOCKS);
const before = content(POST);
await openEditor(POST);
check(await page.evaluate(() => !!window.OGM_EQA_MARKS), 'block editor: the marks script is loaded');
const idle = await page.evaluate(() => [OGM_EQA_MARKS.refresh(), OGM_EQA_MARKS.watching()]);
check(JSON.stringify(idle) === '[[],2]', 'block editor, before a check: nothing to find (the post isn\'t read); its body and title watched', idle);
await runCheck();
await page.waitForTimeout(400);
let rows = await fixRows();
check(JSON.stringify(rows) === JSON.stringify([[PHRASE, 'Show (2)'], ['teh', 'Show'], ['Concil', 'Show'], ['voted 5-2 | voted 5-3', 'Show (2)']]),
  'block editor: each fix gets Show, with the count when its words are in more than one place', rows);
let m = await marksIn(canvas());
check(JSON.stringify(m.typo) === JSON.stringify(['Concil', PHRASE, PHRASE, 'teh']) && m.inQuote === 0,
  'block editor: the words marked in both paragraphs and the title — not in the blockquote, not "Teh", "Tehran" or "tehran"', m);
check(JSON.stringify(m.both) === JSON.stringify(['voted 5-2', 'voted 5-3']), 'block editor: a mismatch\'s two versions marked (the other style)', m.both);
check(await page.$('.ogm-eqa-mirror-title') === null, 'block editor (2.11.0): no title layer — the Highlight API marks the title itself');
await page.screenshot({ path: `${E}/shots/marks-block.png` });

const sel = () => canvas().evaluate(() => { const s = getSelection(); return { text: s.toString(), para: s.anchorNode ? s.anchorNode.parentElement.closest('p, h1').textContent.slice(0, 12) : '' }; });
await (await showFor(PHRASE)).click();
await page.waitForTimeout(250);
const s1 = await sel();
await (await showFor(PHRASE)).click();
await page.waitForTimeout(250);
const s2 = await sel();
await (await showFor(PHRASE)).click();
await page.waitForTimeout(250);
const s3 = await sel();
check(s1.text === PHRASE && s1.para.startsWith('He admitted') && s2.text === PHRASE && s2.para.startsWith('Later he') && s3.para.startsWith('He admitted'),
  'block editor: Show selects the first place, then the next, then the first again', [s1, s2, s3]);
await (await showFor('Concil')).click();
await page.waitForTimeout(250);
const st = await sel();
check(st.text === 'Concil' && st.para.startsWith('Concil'), 'block editor: Show on the headline fix selects it in the title', st);

await (await showFor('teh')).click();
await page.waitForTimeout(250);
check((await sel()).text === 'teh', 'block editor: Show selects the typo');
await page.keyboard.type('the');
await page.waitForTimeout(900);
m = await marksIn(canvas());
rows = await fixRows();
check(!m.typo.includes('teh') && m.typo.length === 3 && rows.find((r) => r[0] === 'teh')[1] === null,
  'block editor: typing the fix over it removes its mark and its Show button', [m.typo, rows]);
check(content(POST) === before, 'block editor: marking and selecting changed nothing stored');
await page.evaluate(() => wp.data.dispatch('core/editor').savePost());
await page.waitForFunction(() => !wp.data.select('core/editor').isSavingPost(), null, { timeout: 30000 });
await page.waitForTimeout(1500);
const savedB = content(POST);
check(savedB.includes('and the rest followed') && savedB.includes(PHRASE) && !/ogm-eqa|<mark|::highlight/.test(savedB),
  'block editor: the saved post has the writer\'s fix and no trace of a mark', savedB.slice(0, 400));
rows = await fixRows();
check(rows.find((r) => r[0] === PHRASE)?.[1] === 'Show (2)', 'block editor: after the save redraws the box, Show is back on its fixes', rows);

// Fix markup outside the box — post text sharing the page, as before
// WordPress 7.0 — is never read as a fix, and nothing is written into it.
const fake = await page.evaluate(() => {
  const host = document.createElement('div');
  host.className = 'editor-styles-wrapper';
  host.innerHTML = '<div contenteditable="true"><div id="ogm-eqa-metabox"><div class="ogm-eqa-section-typos"><ul><li class="ogm-eqa-fix" data-where="body"><span class="ogm-eqa-fix-bad">different</span></li></ul></div></div></div>';
  document.body.appendChild(host);
  const n = OGM_EQA_MARKS.refresh().length, written = !!host.querySelector('.ogm-eqa-show');
  host.remove();
  OGM_EQA_MARKS.refresh();
  return [n, written];
});
check(fake[0] === 4 && !fake[1], 'block editor: look-alike fix markup in the page is not a fix — no Show written into it', fake);

// A click elsewhere just after Show wins: the typing lands where the
// writer clicked, not over the shown words.
await (await showFor(PHRASE)).click();
await page.waitForTimeout(60);
const lastP = canvas().locator('p', { hasText: 'Tehran is not a typo' });
const lb = await lastP.boundingBox();
await lastP.click({ position: { x: lb.width - 3, y: lb.height - 6 } });
await page.waitForTimeout(450);
await page.keyboard.type(' ZZ');
await page.waitForTimeout(300);
const paras = await canvas().$$eval('p', (ps) => ps.map((p) => p.textContent));
check(paras.some((t) => t.startsWith('He ' + PHRASE)) && paras.some((t) => t.startsWith('Tehran') && t.endsWith(' ZZ')),
  'block editor: a click elsewhere right after Show wins — the typing lands there, the shown words untouched', paras);
await page.keyboard.press('Backspace'); await page.keyboard.press('Backspace'); await page.keyboard.press('Backspace');
// (Clicking into a paragraph opened the Block tab, as it does for anyone;
// back to the Post tab, where the box is.)
await page.evaluate(() => wp.data.dispatch('core/interface').enableComplementaryArea('core', 'edit-post/document'));
await page.waitForTimeout(300);

// The canvas replaced (the code editor and back, three times): only the
// post's own two parts stay watched, and the marks come back.
const modeTo = (mode) => page.evaluate((md) => (wp.data.dispatch('core/editor').switchEditorMode || wp.data.dispatch('core/edit-post').switchEditorMode)(md), mode);
for (let i = 0; i < 3; i++) {
  await modeTo('text');
  await page.waitForTimeout(1500);
  await modeTo('visual');
  await page.waitForSelector('iframe[name="editor-canvas"]', { timeout: 30000 });
  await page.waitForTimeout(2500);
}
const watched = await page.evaluate(() => OGM_EQA_MARKS.watching());
m = await marksIn(canvas());
check(watched === 2 && JSON.stringify(m.typo) === JSON.stringify(['Concil', PHRASE, PHRASE]), 'block editor: after the canvas is replaced three times, just its body and title watched; the marks back', [watched, m.typo]);

// Show template on (the post inside its template): the headline fix is
// found in the Title block, body fixes only in the Content block.
await page.evaluate(() => wp.data.dispatch('core/editor').setRenderingMode('template-locked'));
await page.waitForTimeout(3000);
await page.evaluate(() => OGM_EQA_MARKS.refresh());
rows = await fixRows();
const tl = await canvas().evaluate(() => [...(CSS.highlights.get('ogm-eqa-typo') || [])].map((r) => {
  const p = r.startContainer.parentElement;
  return [r.toString(), p.closest('.wp-block-post-content') ? 'content' : p.closest('.wp-block-post-title') ? 'title' : 'template'];
}).sort());
check(rows.find((r) => r[0] === 'Concil')?.[1] === 'Show' && JSON.stringify(tl) === JSON.stringify([['Concil', 'title'], [PHRASE, 'content'], [PHRASE, 'content']]),
  'block editor, Show template: the headline fix in the Title block, the body\'s only in the Content block', [rows, tl]);
// (Turning Show template on selects a block too: back to the Post tab.)
await page.evaluate(() => wp.data.dispatch('core/interface').enableComplementaryArea('core', 'edit-post/document'));
await page.waitForTimeout(300);
await (await showFor('Concil')).click();
await page.waitForTimeout(400);
const tsel1 = await canvas().evaluate(() => { const s = getSelection(); return [s.toString(), !!(s.anchorNode && s.anchorNode.parentElement.closest('.wp-block-post-title'))]; });
check(tsel1[0] === 'Concil' && tsel1[1], 'block editor, Show template: Show selects the headline fix in the Title block', tsel1);
await page.evaluate(() => wp.data.dispatch('core/editor').setRenderingMode('post-only'));
await page.waitForTimeout(1500);
await page.evaluate(() => wp.data.dispatch('core/editor').savePost());
await page.waitForFunction(() => !wp.data.select('core/editor').isSavingPost(), null, { timeout: 30000 });
await page.waitForTimeout(1000);

/* ============================================ the setting off === */
patchSettings({ highlight: 0 });
await openEditor(POST);
await page.waitForTimeout(1500);
const off = await page.evaluate(() => ({ script: !!document.querySelector('script[src*="ogm-eqa-marks.js"]'), api: !!window.OGM_EQA_MARKS, show: document.querySelectorAll('.ogm-eqa-show').length }));
const offMarks = await marksIn(canvas());
check(!off.script && !off.api && off.show === 0 && !offMarks.typo.length && (await fixRows()).length === 4,
  'setting off: no marks script, no Show buttons, nothing marked — the fixes still listed', [off, offMarks]);
patchSettings({ highlight: 1 });

/* ==================================================== classic editor === */
setOpt('cd_e2e_classic', 1);
// Open in the Visual tab: WordPress keeps the last tab in the user's
// settings and in a wp-settings cookie, which wins.
wpEval("update_user_option(1, 'user-settings', 'editor=tinymce'); update_user_option(1, 'user-settings-time', time());");
{ const keep = (await ctx.cookies()).filter((c) => !c.name.startsWith('wp-settings')); await ctx.clearCookies(); await ctx.addCookies(keep); }
forget(POST);
setPost(POST, TITLE, CLASSIC);
const beforeC = content(POST);
await openEditor(POST);
await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized, null, { timeout: 30000 });
check(await page.evaluate(() => !document.querySelector('.block-editor-page') && !tinymce.get('content').isHidden()), 'classic: opens in the Visual tab');
await runCheck();
await page.waitForTimeout(400);
rows = await fixRows();
check(JSON.stringify(rows) === JSON.stringify([[PHRASE, 'Show (2)'], ['teh', 'Show'], ['Concil', 'Show'], ['voted 5-2 | voted 5-3', 'Show (2)']]), 'classic Visual: each fix gets Show', rows);
const mce = page.frame({ name: 'content_ifr' });
m = await marksIn(mce);
check(JSON.stringify(m.typo) === JSON.stringify([PHRASE, PHRASE, 'teh']) && m.inQuote === 0 && JSON.stringify(m.both) === JSON.stringify(['voted 5-2', 'voted 5-3']),
  'classic Visual: marked in TinyMCE\'s frame — across the <em>, past the no-break space, not in the blockquote', m);
await page.screenshot({ path: `${E}/shots/marks-visual.png` });
await (await showFor(PHRASE)).click();
await page.waitForTimeout(250);
const vs = await page.evaluate(() => tinymce.get('content').selection.getContent({ format: 'text' }));
check(vs === PHRASE, 'classic Visual: Show selects the words in the editor', vs);
await (await showFor('Concil')).click();
await page.waitForTimeout(150);
const ts = await page.evaluate(() => { const t = document.getElementById('title'); return [document.activeElement === t, t.value.slice(t.selectionStart, t.selectionEnd)]; });
check(ts[0] && ts[1] === 'Concil', 'classic: Show on the headline fix selects it in the title field', ts);

// 2.11.0: the headline's typos are marked in the classic editor too — a
// see-through layer over the title field, like the Text tab's (an input's
// text can't be painted by the Highlight API).
const titleLayer = () => page.evaluate(() => {
  const ti = document.getElementById('title'), el = document.querySelector('.ogm-eqa-mirror-title');
  if (!el) return null;
  const a = ti.getBoundingClientRect(), b = el.getBoundingClientRect(), cs = getComputedStyle(ti), ls = getComputedStyle(el);
  return { marks: [...el.querySelectorAll('mark')].map((x) => [x.dataset.t, x.className]),
    d: [a.top - b.top, a.left - b.left, a.width - b.width, a.height - b.height].map((v) => Math.abs(v)),
    font: ls.fontFamily === cs.fontFamily && ls.fontSize === cs.fontSize && ls.fontWeight === cs.fontWeight, ws: ls.whiteSpace, pe: ls.pointerEvents, color: ls.color,
    inside: el.parentNode === ti.parentNode, text: el.textContent };
});
// Where the field draws its own text: the dark pixels inside it, with the
// layer hidden and the caret clear, beside the first mark's box.
async function titleInk() {
  const g = await page.evaluate(() => {
    const ti = document.getElementById('title'), el = document.querySelector('.ogm-eqa-mirror-title');
    ti.style.caretColor = 'transparent';
    if (el) el.style.visibility = 'hidden';
    const r = ti.getBoundingClientRect(), cs = getComputedStyle(ti);
    return { x: r.left + parseFloat(cs.borderLeftWidth), y: r.top + parseFloat(cs.borderTopWidth), w: ti.clientWidth, h: ti.clientHeight };
  });
  const png = await page.screenshot({ clip: { x: g.x, y: g.y, width: g.w, height: g.h } });
  return page.evaluate(async ([src, g]) => {
    const img = new Image();
    img.src = src;
    await img.decode();
    const c = document.createElement('canvas');
    c.width = img.width; c.height = img.height;
    const x = c.getContext('2d');
    x.drawImage(img, 0, 0);
    const d = x.getImageData(0, 0, c.width, c.height).data, sx = img.width / g.w, sy = img.height / g.h;
    let l = Infinity, r = -1, t = Infinity, b = -1;
    for (let j = 0; j < c.height; j++) {
      for (let i = 0; i < c.width; i++) {
        const k = (j * c.width + i) * 4;
        if (0.299 * d[k] + 0.587 * d[k + 1] + 0.114 * d[k + 2] < 140) { l = Math.min(l, i); r = Math.max(r, i); t = Math.min(t, j); b = Math.max(b, j); }
      }
    }
    const ti = document.getElementById('title'), el = document.querySelector('.ogm-eqa-mirror-title');
    ti.style.caretColor = '';
    if (el) el.style.visibility = '';
    const mk = el && el.querySelector('mark'), m = mk ? mk.getBoundingClientRect() : null;
    const rd = (v) => Math.round(v * 10) / 10;
    return { ink: r < 0 ? null : { left: rd(g.x + l / sx), right: rd(g.x + (r + 1) / sx), top: rd(g.y + t / sy), bottom: rd(g.y + (b + 1) / sy) },
      mark: m && { left: rd(m.left), right: rd(m.right), top: rd(m.top), bottom: rd(m.bottom) }, scroll: [ti.scrollLeft, el ? el.scrollLeft : null] };
  }, ['data:image/png;base64,' + png.toString('base64'), g]);
}
const onLetters = (I, both) => !!(I && I.ink && I.mark && Math.abs(I.ink.left - I.mark.left) <= 2 && (!both || Math.abs(I.ink.right - I.mark.right) <= 2)
  && I.ink.top >= I.mark.top - 1 && I.ink.bottom <= I.mark.bottom + 1);
const setTitle = async (v) => {
  await page.evaluate((v) => { const t = document.getElementById('title'); t.value = v; t.dispatchEvent(new Event('input', { bubbles: true })); }, v);
  await page.waitForTimeout(700);
};
await page.waitForTimeout(300);
let T = await titleLayer();
check(!!T && JSON.stringify(T.marks) === JSON.stringify([['Concil', 'ogm-eqa-m ogm-eqa-m-typo']]), 'classic (2.11.0): the headline typo is marked — a layer over the title field', T);
check(!!T && Math.max(...T.d) < 1 && T.font && T.ws === 'pre' && T.pe === 'none' && T.color === 'rgba(0, 0, 0, 0)' && T.inside && T.text === '',
  'classic (2.11.0): the title layer lies exactly over the field, in its font, on one line, see-through, no text of its own, never in a click\'s way', T);
await page.evaluate(() => { document.getElementById('title').blur(); window.scrollTo(0, 0); });
await page.waitForTimeout(200);
let I = await titleInk();
check(onLetters(I, false), 'classic (2.11.0): the mark starts on the headline\'s own first letter, the letters inside it top to bottom', I);
await page.locator('#titlediv').screenshot({ path: `${E}/shots/marks-title.png` });
await setTitle('Concil');
I = await titleInk();
check(onLetters(I, true), 'classic (2.11.0): the mark covers the word\'s letters edge to edge', I);
// A headline longer than the field, the caret at its end: the field
// scrolls, and the layer with it.
await setTitle(' '.repeat(260) + 'Concil');
await page.evaluate(() => { const t = document.getElementById('title'); t.focus(); t.setSelectionRange(t.value.length, t.value.length); });
await page.waitForTimeout(300);
I = await titleInk();
check(I.scroll[0] > 100 && I.scroll[0] === I.scroll[1] && onLetters(I, true), 'classic (2.11.0): a long headline scrolled to its end — the layer scrolls with the field, the mark still on the word', I);
await page.evaluate(() => document.getElementById('title').blur());
await page.waitForTimeout(300);
const sb = await page.evaluate(() => [document.getElementById('title').scrollLeft, document.querySelector('.ogm-eqa-mirror-title')?.scrollLeft]);
check(sb[0] === sb[1], 'classic (2.11.0): leaving the field, the layer keeps to the field\'s scroll', sb);
await setTitle(TITLE);
const hitT = await page.evaluate(() => { const mk = document.querySelector('.ogm-eqa-mirror-title mark'); if (!mk) return null; const r = mk.getBoundingClientRect(); const el = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return el && el.id; });
check(hitT === 'title', 'classic (2.11.0): a click on the marked word lands in the title field', hitT);
await page.emulateMedia({ forcedColors: 'active' });
await page.waitForTimeout(300);
const fcT = await page.evaluate(() => { const mi = document.querySelector('.ogm-eqa-mirror-title'), mk = mi && mi.querySelector('mark'), sp = mi && mi.querySelector('span[data-t]'); return mi ? [getComputedStyle(mi).color, getComputedStyle(mk).color, getComputedStyle(mk).textDecorationLine, getComputedStyle(mk, '::before').color, getComputedStyle(sp, '::before').color] : null; });
await page.emulateMedia({ forcedColors: 'none' });
check(!!fcT && fcT.slice(0, 2).concat(fcT.slice(3)).every((c) => c === 'rgba(0, 0, 0, 0)') && fcT[2].includes('underline'), 'classic (2.11.0), forced colours: the title layer\'s text stays invisible; the mark keeps its underline', fcT);
await (await showFor('Concil')).click();
await page.waitForTimeout(250);
await page.keyboard.type('Council');
await page.waitForTimeout(900);
T = await titleLayer();
rows = await fixRows();
check((!T || T.marks.length === 0) && rows.find((r) => r[0] === 'Concil')[1] === null, 'classic (2.11.0): typing the headline fix removes its mark and its Show button', [T, rows]);
await setTitle(TITLE);
T = await titleLayer();
check(!!T && T.marks.length === 1 && (await fixRows()).find((r) => r[0] === 'Concil')[1] === 'Show', 'classic (2.11.0): the typo typed back, its mark and Show are back', T);

// The Text tab.
await page.click('#content-html');
await page.waitForTimeout(1800);
const layer = await page.evaluate(() => {
  const ta = document.getElementById('content'), el = document.querySelector('.ogm-eqa-mirror');
  if (!el) return null;
  const a = ta.getBoundingClientRect(), b = el.getBoundingClientRect(), cs = getComputedStyle(ta);
  const sb = ta.offsetWidth - ta.clientWidth - parseFloat(cs.borderLeftWidth) - parseFloat(cs.borderRightWidth);
  return { marks: [...el.querySelectorAll('mark')].map((x) => [(x.dataset.t ?? x.textContent).replace(/\u00a0|&nbsp;/g, ' '), x.className]), dTop: Math.abs(a.top - b.top), dLeft: Math.abs(a.left - b.left),
    dW: Math.abs(a.width - sb - b.width), dH: Math.abs(a.height - b.height), font: getComputedStyle(el).fontFamily === cs.fontFamily, value: ta.value,
    inside: [...el.querySelectorAll('mark')].every((x) => { const r = x.getBoundingClientRect(); return r.top >= a.top - 1 && r.bottom <= a.bottom + 1; }) };
});
const EM = 'admitted</em> ' + PHRASE.slice(9);
check(!!layer && JSON.stringify(layer.marks) === JSON.stringify([[PHRASE, 'ogm-eqa-m ogm-eqa-m-typo'], ['voted 5-2', 'ogm-eqa-m ogm-eqa-m-both'], [EM, 'ogm-eqa-m ogm-eqa-m-typo'], ['teh', 'ogm-eqa-m ogm-eqa-m-typo'], ['voted 5-3', 'ogm-eqa-m ogm-eqa-m-both']]),
  'classic Text: the layer marks the source — across the </em> tag, past the no-break space, not in the blockquote', layer && layer.marks);
check(!!layer && layer.dTop < 1 && layer.dLeft < 1 && layer.dW < 1 && layer.dH < 1 && layer.font && layer.inside, 'classic Text: the layer lies exactly over the textarea, in its font', layer && [layer.dTop, layer.dLeft, layer.dW, layer.dH, layer.font, layer.inside]);
const tText = await titleLayer();
check(!!tText && JSON.stringify(tText.marks) === JSON.stringify([['Concil', 'ogm-eqa-m ogm-eqa-m-typo']]) && Math.max(...tText.d) < 1, 'classic Text (2.11.0): the headline stays marked beside the Text tab\'s layer', tText);
check(!!layer && !/ogm-eqa|<mark/.test(layer.value), 'classic Text: the textarea itself holds no mark');
// 2.7.1: the layer holds no text of its own — CSS draws it from data-t —
// so the browser's Find counts, and scrolls to, the textarea's words only.
const finds = await page.evaluate(() => {
  const el = document.querySelector('.ogm-eqa-mirror'), z = String.fromCharCode(0x200b);
  const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
  let text = 0;
  for (let n = w.nextNode(); n; n = w.nextNode()) if (n.data.split(z).join('').trim() !== '') text++;
  const sel = getSelection();
  sel.removeAllRanges();
  let hits = 0, inLayer = 0;
  for (let i = 0; i < 20 && window.find('voted', false, false, false, false, false, false); i++) {
    hits++;
    const n = sel.anchorNode;
    if (n && el.contains(n.nodeType === 1 ? n : n.parentNode)) inLayer++;
  }
  sel.removeAllRanges();
  const mk = el.querySelector('mark');
  return { text, hits, inLayer, drawn: mk ? getComputedStyle(mk, '::before').content : null, width: mk ? mk.getBoundingClientRect().width : 0 };
});
check(finds.text === 0 && finds.inLayer === 0 && typeof finds.drawn === 'string' && finds.drawn.startsWith('"') && finds.drawn.length > 10 && finds.width > 20, 'classic Text (2.7.1): no text in the layer for Find to find — each piece drawn from data-t, the marks still their words\' width', finds);
await page.locator('#content').screenshot({ path: `${E}/shots/marks-text.png` });
await (await showFor('teh')).click();
await page.waitForTimeout(250);
const tsel = await page.evaluate(() => { const t = document.getElementById('content'); return [document.activeElement === t, t.value.slice(t.selectionStart, t.selectionEnd)]; });
check(tsel[0] && tsel[1] === 'teh', 'classic Text: Show selects the typo in the textarea', tsel);
await page.keyboard.type('the');
await page.waitForTimeout(900);
const layer2 = (await page.$$eval('.ogm-eqa-mirror mark', (ms) => ms.map((x) => x.dataset.t ?? x.textContent))).map(nb);
rows = await fixRows();
check(!layer2.includes('teh') && layer2.length === 4 && rows.find((r) => r[0] === 'teh')[1] === null, 'classic Text: typing the fix removes its mark and its Show button', [layer2, rows]);
check(content(POST) === beforeC, 'classic: marking and selecting changed nothing stored');
await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.click('#save-post')]);
await page.waitForSelector(box, { state: 'attached', timeout: 60000 });
const savedC = content(POST);
check(savedC.includes('and the rest followed') && savedC.includes(PHRASE) && !/ogm-eqa|<mark|::highlight/.test(savedC), 'classic: the saved post has the writer\'s fix and no trace of a mark', savedC.slice(0, 400));
await page.waitForTimeout(1800);
const reopened = await page.evaluate(() => ({ html: document.getElementById('wp-content-wrap').classList.contains('html-active'), marks: [...document.querySelectorAll('.ogm-eqa-mirror mark')].map((x) => x.dataset.t ?? x.textContent) }));
check(reopened.html && JSON.stringify(reopened.marks.map(nb)) === JSON.stringify([PHRASE, 'voted 5-2', EM, 'voted 5-3']), 'classic Text: after the save reloads the page, the marks are back (the fixed typo isn\'t)', reopened);
await page.click('#content-tmce');
await page.waitForTimeout(1800);
const backV = await page.evaluate(() => { const el = document.querySelector('.ogm-eqa-mirror'); return !el || el.style.display === 'none' || el.offsetParent === null; });
m = await marksIn(page.frame({ name: 'content_ifr' }));
check(backV && JSON.stringify(m.typo) === JSON.stringify([PHRASE, PHRASE]), 'classic: back in the Visual tab, the layer is gone and TinyMCE\'s marks are back', [backV, m.typo]);
const savedC2 = content(POST);
check(!/ogm-eqa|<mark/.test(savedC2), 'classic: switching tabs put nothing in the post');
// 2.11.0: the box's fixes gone (as when a re-check comes back clean): the
// title layer goes too, rather than leaving the headline's old mark up.
const goneT = await page.evaluate(() => {
  const had = !!document.querySelector('.ogm-eqa-mirror-title mark');
  document.querySelectorAll('#ogm-eqa-metabox li.ogm-eqa-fix').forEach((li) => li.remove());
  OGM_EQA_MARKS.refresh();
  return [had, document.querySelector('.ogm-eqa-mirror-title') === null];
});
check(goneT[0] && goneT[1], 'classic (2.11.0): with no fixes left in the box, the title layer is removed — no stale headline mark', goneT);

// A long post in the Text tab: the toolbar, pinned at the top of the window
// as the page scrolls, stays above the layer's marks; and in forced colours
// (Windows High Contrast) the layer's own copy of the text stays invisible.
const LONGP = Array.from({ length: 60 }, (_, i) => `Paragraph ${i} where we read teh mail and some more words to wrap the line a bit further along.`).join('\n\n');
const idLong = Number(wp('post', 'create', '--post_type=post', '--post_status=draft', '--post_title=A long one', `--post_content=${LONGP}`, '--porcelain'));
await openEditor(idLong);
await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized, null, { timeout: 30000 }).catch(() => {});
if (!(await page.evaluate(() => document.getElementById('wp-content-wrap').classList.contains('html-active')))) { await page.click('#content-html'); }
await runCheck();
await page.waitForTimeout(1800);
await page.evaluate(() => window.scrollTo(0, 900));
await page.waitForTimeout(600);
const stack = await page.evaluate(() => {
  const tb = document.getElementById('ed_toolbar'), mi = document.querySelector('.ogm-eqa-mirror');
  if (!mi) return null;
  const r = tb.getBoundingClientRect();
  const under = [...mi.querySelectorAll('mark')].map((x) => x.getBoundingClientRect()).find((b) => b.top < r.bottom - 2 && b.bottom > r.top + 2 && b.left < r.right && b.right > r.left);
  if (!under) return { pinned: getComputedStyle(tb).position, under: false };
  mi.style.pointerEvents = 'auto';
  const x = Math.max(under.left, r.left) + 2, y = Math.max(under.top, r.top) + Math.min(under.height, r.height) / 2;
  const el = document.elementFromPoint(x, y);
  mi.style.pointerEvents = '';
  return { pinned: getComputedStyle(tb).position, under: true, top: el && el.closest('#ed_toolbar') ? 'toolbar' : el && el.closest('.ogm-eqa-mirror') ? 'layer' : el && el.tagName };
});
check(!!stack && stack.pinned === 'fixed' && stack.under && stack.top === 'toolbar', 'classic Text: scrolled down, the pinned toolbar is drawn above the marks under it', stack);
await page.evaluate(() => window.scrollTo(0, 0));
// 2.7.1: drawing the text from data-t lays it out exactly as real text: the
// same layer written the 2.7.0 way (text nodes), beside it, puts every mark
// in the same place, and both are as tall as the textarea's text.
const same = await page.evaluate(() => {
  const ta = document.getElementById('content'), mi = document.querySelector('.ogm-eqa-mirror');
  const old = mi.cloneNode(false);
  for (const n of mi.childNodes) {
    if (n.nodeName === 'MARK') { const m = document.createElement('mark'); m.className = n.className; m.textContent = n.dataset.t; old.appendChild(m); }
    else old.appendChild(document.createTextNode(n.dataset ? n.dataset.t : n.data));
  }
  mi.parentNode.insertBefore(old, mi.nextSibling);
  old.scrollTop = mi.scrollTop;
  const a = [...mi.querySelectorAll('mark')], b = [...old.querySelectorAll('mark')];
  const off = a.map((m, i) => Math.max(Math.abs(m.offsetTop - b[i].offsetTop), Math.abs(m.offsetLeft - b[i].offsetLeft), Math.abs(m.offsetWidth - b[i].offsetWidth)));
  const r = { n: a.length, worst: Math.max(...off), h: [mi.scrollHeight, old.scrollHeight, ta.scrollHeight] };
  old.remove();
  return r;
});
check(same.n === 60 && same.worst === 0 && same.h[0] === same.h[1] && Math.abs(same.h[0] - same.h[2]) <= 1, 'classic Text (2.7.1): the drawn text wraps exactly as real text — all 60 marks where the 2.7.0 layer put them, as tall as the textarea\'s', same);
const snapTest = () => page.evaluate(async () => {
  const ta = document.getElementById('content'), mi = document.querySelector('.ogm-eqa-mirror');
  const frame = () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
  ta.scrollTop = 300;
  await frame();
  const before = [ta.scrollTop, mi.scrollTop];
  const ms = mi.querySelectorAll('mark');
  ms[ms.length - 1].scrollIntoView({ block: 'center' });
  const moved = mi.scrollTop;
  await new Promise((r) => setTimeout(r, 150));
  const after = [ta.scrollTop, mi.scrollTop];
  ta.scrollTop = 0; window.scrollTo(0, 0);
  return { before, moved, after, scrolls: ta.scrollHeight > ta.clientHeight + 1 };
});
await page.emulateMedia({ forcedColors: 'active' });
await page.waitForTimeout(300);
const fc = await page.evaluate(() => { const mi = document.querySelector('.ogm-eqa-mirror'), mk = mi && mi.querySelector('mark'), sp = mi && mi.querySelector('span[data-t]'); return mi ? [getComputedStyle(mi).color, getComputedStyle(mk).color, getComputedStyle(mk).textDecorationLine, getComputedStyle(mk, '::before').color, getComputedStyle(sp, '::before').color] : null; });
await page.emulateMedia({ forcedColors: 'none' });
check(!!fc && fc[0] === 'rgba(0, 0, 0, 0)' && fc[1] === 'rgba(0, 0, 0, 0)' && fc[2].includes('underline') && fc[3] === 'rgba(0, 0, 0, 0)' && fc[4] === 'rgba(0, 0, 0, 0)', 'classic Text, forced colours: the layer\'s text stays invisible (only the textarea\'s shows); marks keep their underline', fc);
// 2.7.1: the full-height editor off (Screen Options), so the textarea
// scrolls inside itself, as on a live site. Should something scroll the
// layer itself (a mark scrolled into view), it goes straight back to where
// the textarea is.
wpEval("update_user_option(1, 'user-settings', 'editor=html&editor_expand=off'); update_user_option(1, 'user-settings-time', time());");
{ const keep = (await ctx.cookies()).filter((c) => !c.name.startsWith('wp-settings')); await ctx.clearCookies(); await ctx.addCookies(keep); }
await openEditor(idLong);
await page.waitForTimeout(1800);
const snap = await snapTest();
check(snap.scrolls && snap.before[0] === 300 && snap.before[1] === 300 && snap.moved !== 300 && snap.after[0] === 300 && snap.after[1] === 300, 'classic Text, full-height editor off (2.7.1): a scroll of the layer itself snaps back to the textarea\'s place', snap);
await page.locator('#content').screenshot({ path: `${E}/shots/marks-text-scrolling.png` });
wpEval("update_user_option(1, 'user-settings', 'editor=tinymce'); update_user_option(1, 'user-settings-time', time());");
{ const keep = (await ctx.cookies()).filter((c) => !c.name.startsWith('wp-settings')); await ctx.clearCookies(); await ctx.addCookies(keep); }
await page.click('#content-tmce'); // leave the classic editor in the Visual tab
await page.waitForTimeout(800);
setOpt('cd_e2e_classic', 0);

/* ============================================== Posts list column === */
const idNever = Number(wp('post', 'create', '--post_type=post', '--post_status=draft', '--post_title=Never checked', '--post_content=<p>Plain text.</p>', '--porcelain'));
const idClean = Number(wp('post', 'create', '--post_type=post', '--post_status=draft', '--post_title=Clean story', '--post_content=<p>All good here.</p>', '--porcelain'));
const idErr = Number(wp('post', 'create', '--post_type=post', '--post_status=draft', '--post_title=Failed check', '--post_content=<p>Something.</p>', '--porcelain'));
wpEval(`$m = new ReflectionMethod('OGM_Editorial_QA', 'typos_material'); $m->setAccessible(true); $h = $m->invoke(null, get_post(${idClean}), OGM_Editorial_QA::settings())['hash'];
update_post_meta(${idClean}, '_ogm_eqa_report', OGM_Editorial_QA::NO_TYPOS); update_post_meta(${idClean}, '_ogm_eqa_issue_count', 0); update_post_meta(${idClean}, '_ogm_eqa_scanned_hash', $h);
update_post_meta(${idErr}, '_ogm_eqa_error', 'The provider timed out.');`);
await page.goto(`${BASE}/wp-admin/edit.php`, { waitUntil: 'domcontentloaded' });
const heads = await page.$$eval('#posts-filter thead th, #posts-filter thead td', (ths) => ths.map((t) => t.id || t.className));
const label = await page.$eval('#posts-filter thead th#ogm_eqa_typos', (t) => t.textContent.trim()).catch(() => null);
check(label === 'Typos & grammar' && heads.indexOf('ogm_eqa_typos') === heads.indexOf('date') - 1, 'Posts list: a Typos & grammar column just before Date', [label, heads]);
const cell = (id) => page.$eval(`#post-${id} td.column-ogm_eqa_typos`, (td) => ({ text: td.textContent.trim(), pill: td.querySelector('.ogm-eqa-badge')?.className || '', btn: !!td.querySelector('.ogm-eqa-col-check') })).catch(() => null);
const cNever = await cell(idNever), cClean = await cell(idClean), cErr = await cell(idErr), cStory = await cell(POST);
// 2.10.0: with an API key set (setup.sh's), Check, not the dash (tests/e2e/list.mjs).
check(cNever && cNever.text === 'Not checked. Check typos and grammar: Never checked' && cNever.btn && cNever.pill === '', 'Posts list: Check (and "Not checked" for screen readers) for a post never checked', cNever);
check(cClean && cClean.text === 'Clean' && cClean.pill.includes('good'), 'Posts list: Clean', cClean);
check(cErr && cErr.text === 'Error' && cErr.pill.includes('bad'), 'Posts list: Error when the last check failed', cErr);
check(cStory && cStory.text === '4 to fix' + 'Edited since the check' && cStory.pill.includes('bad'), 'Posts list: "4 to fix", and edited since (the writer fixed one)', cStory);
const width = await page.$eval('th#ogm_eqa_typos', (t) => t.getBoundingClientRect().width);
check(width > 80 && width < 140, `Posts list: the column is narrow (${Math.round(width)} px)`);
await page.screenshot({ path: `${E}/shots/posts-list.png` });
// Hidden under Screen Options, like any column.
const hidden = await page.$('#ogm_eqa_typos-hide');
check(!!hidden, 'Posts list: Screen Options can hide the column');

/* ================================================================ logs === */
const log = fs.existsSync(`${E}/debug.log`) ? fs.readFileSync(`${E}/debug.log`, 'utf8') : '';
const ours = log.split('\n').filter((l) => /copydesk/i.test(l) && /(Warning|Notice|Fatal|Deprecated|Error)/.test(l));
check(ours.length === 0, 'debug.log: no PHP warnings/notices/errors from Copydesk', ours.slice(0, 5));
check(errors.length === 0, 'no script errors on the page', errors.slice(0, 5));

await browser.close();
console.log(`marks e2e: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
