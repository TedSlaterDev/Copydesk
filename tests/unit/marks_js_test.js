/**
 * ogm-eqa-marks.js (2.7.0): how the editor finds each typo fix's words.
 * The pure matching runs under Node; a tiny fake DOM stands in for the
 * Visual tab and the block editor. (The browser side — marks, the Text
 * tab's layer, Show — is driven for real by tests/e2e/marks.mjs.)
 * - Folding: curly quotes and dashes as plain ones, any run of spaces as
 *   one, soft hyphens and zero-width characters skipped.
 * - Whole words, case as written (never relaxed), no overlaps, never
 *   across a paragraph.
 * - The Text tab's HTML: tags, comments, scripts skipped; entities decoded;
 *   blockquotes left out; each place maps back to its exact source span.
 * - The editor's elements: only editable text in the block editor; never a
 *   blockquote, a non-editable embed, a button, or TinyMCE's own bits.
 * - The layer's HTML: escaped, overlapping spans merged.
 * - Review fixes: a long post's text built in linear time; a composed quote
 *   finds decomposed accents, in document order.
 * Run: node tests/unit/marks_js_test.js   (or bash tests/run.sh)
 */
'use strict';
const path = require('path');
const M = require(process.env.MARKS_SRC || path.join(__dirname, '..', '..', 'ogm-eqa-marks.js'));
let pass = 0, fail = 0;
function check(ok, label, detail) {
  if (ok) { pass++; return; }
  fail++; console.log('FAIL: ' + label + (detail !== undefined ? ' — ' + JSON.stringify(detail) : ''));
}
const S = M.SEP;
const plain = (t) => M.fromPlain(t);
// Each place found, as the source text it covers.
const spans = (src, words) => { const t = M.fromSource(src); return M.locate(t, words).map(([a, b]) => src.slice(t.refs[a][0], t.refs[b - 1][1])); };

/* ------------------------------------------------------------ folding */
check(M.fold('\u2019') === "'" && M.fold('\u201C') === '"' && M.fold('\u2014') === '-' && M.fold('\u2013') === '-', 'fold: curly quotes and dashes made plain');
check(M.fold('\u00A0') === ' ' && M.fold('\t') === ' ' && M.fold('\u202F') === ' ', 'fold: no-break and other spaces are spaces');
check(M.fold('\u00AD') === '' && M.fold('\u200B') === '' && M.fold('\uFEFF') === '' && M.fold('\u2060') === '', 'fold: soft hyphen, zero-width characters skipped');
check(M.fold('\u00E9') === '\u00E9' && M.fold('A') === 'A', 'fold: everything else as it is (case kept)');
check(M.foldNeedle('  it\u2019s   the\u00A0 end ') === "it's the end", 'needle: folded, spaces collapsed, trimmed');
check(plain(' a  \u00A0b ').s === 'a b ', 'text: a leading space dropped, a run kept as one');

/* ------------------------------------------------------------ finding */
check(JSON.stringify(M.findAll('teh cat teh', 'teh')) === '[[0,3],[8,11]]', 'find: every place');
check(M.findAll('tehran teh', 'teh').length === 1 && M.findAll('ateh', 'teh').length === 0, 'find: whole words only');
check(M.findAll('Teh teh', 'teh').length === 1 && M.findAll('Teh', 'teh').length === 0, 'find: case as written');
check(M.findAll('Teh teh', 'teh', true).length === 2, 'find: ignoring case only when asked');
check(M.locate(plain('Tehran is fine, nor is Teh.'), 'teh').length === 0, 'locate: never relaxes case (a writer\'s fix leaves no false mark on "Teh")');
check(M.findAll('the the the', 'the the').length === 1, 'find: no overlapping places');
check(M.findAll('5-2 and 15-2 and 5-23', '5-2').length === 1, 'find: numbers are words too');
check(M.findAll('a, b', ', b').length === 1 && M.findAll('x, b', ', b').length === 1, 'find: words that start with punctuation match after any letter');
check(M.findAll('caf\u00E9 cr\u00E8me', 'caf').length === 0 && M.findAll('caf\u00E9', 'caf\u00E9').length === 1, 'find: accented letters are letters');
check(M.findAll('x', '').length === 0, 'find: no words, no places');
check(M.findAll(`admitted${S}to`, 'admitted to').length === 0, 'find: never across a paragraph');
check(M.locate(plain('He said \u201Cit\u2019s  over\u201D today'), '"it\'s over"').length === 1, 'locate: straight quotes find curly ones; double spaces fold');
check(M.locate(plain('the 2020\u20132021 season'), '2020-2021').length === 1, 'locate: a hyphen finds an en dash');
check(M.locate(plain('gov\u00ADern\u00ADment'), 'government').length === 1, 'locate: soft hyphens don\'t break a word');

/* ---------------------------------------------- the Text tab's source */
const SRC = 'He <em>admitted</em> to the  investigators to using &amp; a bat.\n\n<blockquote>He admitted to the investigators to using it.</blockquote>\nLater he admitted to the investigators to using<br>a pipe.';
check(JSON.stringify(spans(SRC, 'admitted to the investigators to using')) === JSON.stringify(['admitted</em> to the  investigators to using', 'admitted to the investigators to using']),
  'source: across a tag; past a double space; not in the blockquote', spans(SRC, 'admitted to the investigators to using'));
check(JSON.stringify(spans(SRC, 'using & a bat')) === JSON.stringify(['using &amp; a bat']), 'source: an entity decoded, its whole span marked');
check(spans(SRC, 'using a pipe').length === 0 && spans(SRC, 'bat. Later').length === 0, 'source: never across a <br> or a line break');
check(JSON.stringify(spans('voted&nbsp;5-3 and &#8220;quoted&#8221; and &#x2019;', 'voted 5-3')) === '["voted&nbsp;5-3"]', 'source: &nbsp; is a space');
check(JSON.stringify(spans('say &#8220;no&#8221; now', '"no"')) === '["&#8220;no&#8221;"]', 'source: numeric entities decoded (curly quotes)');
check(spans('a &bogus; b', '&bogus;').length === 1, 'source: an unknown entity stays as written');
check(JSON.stringify(spans('Wrap it in a &amp;lt;p&amp;gt; tagg.', '&lt;p&gt; tagg')) === '["&amp;lt;p&amp;gt; tagg"]' && M.locate(plain('Wrap it in a &lt;p&gt; tagg.'), '&lt;p&gt; tagg').length === 1,
  'source: an entity written out in the post (a post about HTML) is found as the reader sees it');
check(spans('the cat\nsat', 'cat sat').length === 0 && spans('the cat\r\nsat', 'sat').length === 1, 'source: a bare line break (a paragraph in the Text tab) ends a line');
check(spans('<p>one</p><p>two</p>', 'one two').length === 0 && spans('<p>one</p><p>two</p>', 'two').length === 1, 'source: block tags end a paragraph');
check(spans('x <!-- teh --> y teh', 'teh').length === 1 && spans('<script>var teh;</script><style>.teh{}</style>teh', 'teh').length === 1, 'source: comments, scripts and styles skipped');
check(spans('<blockquote>a<blockquote>teh</blockquote>teh</blockquote>teh', 'teh').length === 1, 'source: a nested blockquote left out to its end');
check(spans('</blockquote>teh', 'teh').length === 1, 'source: a stray closing blockquote doesn\'t hide what follows');
check(spans('if a < b then teh', 'teh').length === 1 && M.fromSource('a < b').s === 'a < b', 'source: a < that isn\'t a tag is text');
check(spans('[caption id="1"]<img src="x"> Teh cat[/caption]', 'Teh cat').length === 1, 'source: caption text found');
check(M.fromSource('').s === '' && M.fromSource(null).s === '' && M.fromSource('<!-- open').s === '', 'source: empty and broken input');
check(M.fromSource('<script>never closed').s === '', 'source: an unclosed script swallows the rest, not the page');

/* --------------------------------------------------- the editor (DOM) */
class Node {
  constructor(name, attrs, kids) { this.nodeType = 1; this.nodeName = name; this.attrs = attrs || {}; this.childNodes = []; for (const k of kids || []) this.append(k); }
  append(k) { if (typeof k === 'string') k = new TextNode(k); k.parentNode = this; const last = this.childNodes[this.childNodes.length - 1]; if (last) last.nextSibling = k; this.childNodes.push(k); return this; }
  get firstChild() { return this.childNodes[0] || null; }
  getAttribute(n) { return n in this.attrs ? this.attrs[n] : null; }
}
class TextNode { constructor(d) { this.nodeType = 3; this.data = d; this.nextSibling = null; } }
const el = (name, attrs, ...kids) => new Node(name, attrs, kids);
// Each place found, as [text, node data, offset] of its first and last character.
const domHits = (root, words, opts) => { const t = M.fromDom(root, opts); return M.locate(t, words).map(([a, b]) => { const s = t.refs[a], e = t.refs[b - 1]; return [s[0].data.slice(s[1]) + '\u2026' + e[0].data.slice(0, e[1] + 1)]; }); };

const mce = el('BODY', { contenteditable: 'true' },
  el('P', {}, 'He ', el('EM', {}, 'admitted'), ' to the investigators to using a bat.'),
  el('BLOCKQUOTE', {}, el('P', {}, 'admitted to the investigators to using')),
  el('DIV', { class: 'wpview', contenteditable: 'false' }, 'admitted to the investigators to using'),
  el('P', {}, 'Later admitted to the', el('BR'), 'investigators to using.'),
  el('P', {}, 'Teh ', el('SPAN', { 'data-mce-bogus': 'all' }, 'teh'), ' end teh'));
check(JSON.stringify(domHits(mce, 'admitted to the investigators to using')) === JSON.stringify([['admitted\u2026' + ' to the investigators to using']]),
  'Visual tab: across the <em>; not in a blockquote, a non-editable embed, or across a <br>', domHits(mce, 'admitted to the investigators to using'));
check(domHits(mce, 'teh').length === 1, 'Visual tab: TinyMCE\'s own bits skipped; "Teh" isn\'t "teh"');

const canvas = el('DIV', { class: 'is-root-container' },
  el('H1', { contenteditable: 'true', class: 'editor-post-title' }, 'Concil meets'),
  el('P', { contenteditable: 'true' }, 'The Concil voted.'),
  el('DIV', { class: 'components-placeholder' }, 'Concil embed hint', el('BUTTON', {}, 'Concil')),
  el('FIGURE', {}, el('FIGCAPTION', { contenteditable: 'true' }, 'Concil caption')));
const notTitle = (n) => (n.attrs.class || '').includes('editor-post-title');
check(domHits(canvas, 'Concil', { editable: true, skip: notTitle }).length === 2, 'block editor: only editable text (a paragraph, a caption) — not hints, buttons or the title', domHits(canvas, 'Concil', { editable: true, skip: notTitle }));
check(domHits(canvas.childNodes[0], 'Concil', { editable: true }).length === 1, 'block editor: the title searched on its own');
check(domHits(canvas, 'Concil').length === 4, 'without editable: every text but the button\'s');
check(domHits(el('BODY', { contenteditable: 'true' }, el('P', {}, 'pay the ', el('SPAN', { contenteditable: 'false' }, 'X'), ' fee')), 'the fee').length === 0, 'DOM: words never join across a non-editable island');
const t2 = M.fromDom(el('BODY', {}, el('P', {}, 'a'), el('P', {}, 'b')));
check(t2.s === `a${S}b${S}`, 'DOM: paragraphs separated', t2.s);

/* -------------------------------- speed, accents (2.7.0 review) */
// A long post's text builds in linear time: reading the last character back
// from the growing string made it quadratic (1.7 s at 40,000 words).
const LONG = 'The quick brown fox jumps over teh lazy dog. '.repeat(5000); // 45,000 words
let t0 = process.hrtime.bigint();
const longText = M.fromPlain(LONG);
const longSrc = M.fromSource('<p>' + LONG.replace(/\. /g, '.</p>\n<p>') + '</p>');
const ms = Number(process.hrtime.bigint() - t0) / 1e6;
check(ms < 400 && M.locate(longText, 'teh').length === 5000 && M.locate(longSrc, 'teh').length === 5000, 'speed: a 45,000-word post read twice in well under a second', Math.round(ms) + ' ms');
const t3 = new M.Text(); t3.add('a', 0); t3.sep(); t3.sep(); t3.add(' ', 1); t3.add('b', 2); t3.add(' ', 3); t3.add(' ', 4); t3.add('c', 5);
check(t3.s === `a${S}b c` && t3.refs.length === 5 && t3.last === 'c', 'text: one boundary, no space after it, a run of spaces as one', t3.s);

// The report quotes accents composed (the check reads the post that way); a
// post can hold them as a letter plus a combining mark.
const ACUTE = String.fromCharCode(0x301), E_ACUTE = String.fromCharCode(0xE9), I_ACUTE = String.fromCharCode(0xED);
const NFD = 'Jose' + ACUTE + ' Mari' + ACUTE + 'a', NFC = 'Jos' + E_ACUTE + ' Mar' + I_ACUTE + 'a';
check(M.locate(plain(NFD + ' said teh word'), NFC).length === 1, 'accents: a composed quote finds decomposed accents in the post');
check(JSON.stringify(spans('<p>' + NFD + ' said</p>', NFC)) === JSON.stringify([NFD]), 'accents: … in the Text tab too, its whole span marked');
check(JSON.stringify(M.locate(plain(NFC + ' and ' + NFD), NFC)) === JSON.stringify([[0, 10], [15, 27]]), 'accents: both forms in one post, each found once, in order', M.locate(plain(NFC + ' and ' + NFD), NFC));
check(JSON.stringify(M.locate(plain(NFD + ' and ' + NFC), NFC)) === JSON.stringify([[0, 12], [17, 27]]), 'accents: in document order when the decomposed form comes first', M.locate(plain(NFD + ' and ' + NFC), NFC));
check(M.locate(plain('Jose' + ACUTE + 'phine'), 'Jos' + E_ACUTE).length === 0, 'accents: whole words in the decomposed form too');

/* ------------------------------------------------------- the layer */
check(JSON.stringify(M.merge([[5, 9, 'typo'], [0, 3, 'both'], [2, 4, 'typo'], [9, 10, 'typo']])) === JSON.stringify([[0, 4, 'both'], [5, 9, 'typo'], [9, 10, 'typo']]), 'merge: sorted, overlaps joined, touching kept apart');
// 2.7.1: the layer's text sits in data-t (CSS draws it), so Find skips it.
check(M.overlayHtml('a <b>teh</b> & c', [[5, 8, 'typo']]) === '<span data-t="a &lt;b&gt;"></span><mark class="ogm-eqa-m ogm-eqa-m-typo" data-t="teh"></mark><span data-t="&lt;/b&gt; &amp; c\u200B"></span>', 'layer: the text escaped, in data-t, the place marked, a last character for a trailing line', M.overlayHtml('a <b>teh</b> & c', [[5, 8, 'typo']]));
check(M.overlayHtml('x <y', [[2, 4, 'both']]) === '<span data-t="x "></span><mark class="ogm-eqa-m ogm-eqa-m-both" data-t="&lt;y"></mark><span data-t="\u200B"></span>', 'layer: a mismatch\'s mark, its words escaped');
check(M.overlayHtml('<img onerror=alert(1)>', []) === '<span data-t="&lt;img onerror=alert(1)&gt;\u200B"></span>', 'layer: markup in the post is only ever text');
check(M.overlayHtml('a "b" teh', [[6, 9, 'typo']]) === '<span data-t="a &quot;b&quot; "></span><mark class="ogm-eqa-m ogm-eqa-m-typo" data-t="teh"></mark><span data-t="\u200B"></span>', 'layer (2.7.1): a quote in the post can\'t end its data-t early', M.overlayHtml('a "b" teh', [[6, 9, 'typo']]));
check(M.overlayHtml('"><img src=x onerror=alert(1)> teh', [[31, 34, 'typo']]).indexOf('<img') === -1, 'layer (2.7.1): markup after a quote is only ever text');
{
  const NUL0 = String.fromCharCode(0), ZW0 = String.fromCharCode(0x200B);
  const h = M.overlayHtml('a' + NUL0 + 'b teh' + NUL0, [[4, 7, 'typo']]);
  check(h === '<span data-t="ab "></span><mark class="ogm-eqa-m ogm-eqa-m-typo" data-t="teh"></mark><span data-t="' + ZW0 + '"></span>', 'layer (2.7.1 review): a NUL (no width in the textarea) is left out of data-t, where it would draw a full-width U+FFFD; the mark still on its words', JSON.stringify(h));
}
check(M.overlayHtml('teh', [[0, 3, 'typo']]) === '<mark class="ogm-eqa-m ogm-eqa-m-typo" data-t="teh"></mark><span data-t="\u200B"></span>', 'layer (2.7.1): no empty piece before a mark at the start');
check(M.overlayHtml('a\n\nteh\n', [[3, 6, 'typo']]) === '<span data-t="a\n\n"></span><mark class="ogm-eqa-m ogm-eqa-m-typo" data-t="teh"></mark><span data-t="\n\u200B"></span>', 'layer (2.7.1): line breaks kept as they are in data-t');

console.log(`marks_js_test: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
