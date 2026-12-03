/**
 * Copydesk 2.7.0: marks the words each typo fix points to in the post being
 * edited — the block editor, and the classic editor's Visual and Text tabs —
 * and gives each fix in the box a Show button that selects them.
 *
 * Display only: nothing is ever added to the post. The block editor and the
 * Visual tab use the CSS Custom Highlight API, which paints ranges without
 * touching the page's elements; the Text tab gets a see-through layer laid
 * over its textarea — a separate element, outside the form field — and,
 * since 2.11.0, the classic title field gets one too. Saving or publishing
 * never sees a mark.
 *
 * Matching folds text the way the report's own check does
 * (build_report_from_issues()): curly quotes and dashes count as plain ones,
 * runs of spaces as one; soft hyphens and zero-width characters are skipped.
 * Case counts, whole words only, never across paragraphs, and never inside
 * a blockquote (the typo check doesn't read those). A fix's words that
 * aren't found — fixed already, say — get no mark and no Show button: case
 * is never relaxed to find them, which would mark other words ("Teh" once
 * the writer has fixed "teh").
 */
(function (root, factory) {
  var api = factory(root);
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  } else {
    root.OGM_EQA_MARKS = api;
    api.start();
  }
})(typeof window !== 'undefined' ? window : this, function (root) {
  'use strict';

  var SEP = '\u0000';          // a paragraph boundary: no match spans one
  var NAMES = { typo: 'ogm-eqa-typo', both: 'ogm-eqa-both' };
  var STYLE_ID = 'ogm-eqa-marks-style';
  var STYLE_CSS =
    '::highlight(ogm-eqa-typo){background-color:rgba(214,54,56,.2);text-decoration:underline wavy #d63638;text-decoration-thickness:1px;text-underline-offset:2px;}' +
    '::highlight(ogm-eqa-both){background-color:rgba(240,184,73,.4);text-decoration:underline dotted #996800;text-underline-offset:2px;}';

  /* ---------------- Matching (pure; tested under Node) ---------------- */

  var DROP = '\u00AD\u200B\u200C\u200D\u200E\u200F\u2060\uFEFF';
  var SQ = '\u2018\u2019\u201A\u201B\u02BC', DQ = '\u201C\u201D\u201E\u201F';

  // One character as matching sees it: '' (skipped), ' ' (any space) or
  // the character, with curly quotes and dashes made plain.
  function fold(c) {
    if (DROP.indexOf(c) !== -1) { return ''; }
    if (/\s/.test(c)) { return ' '; }
    if (SQ.indexOf(c) !== -1) { return "'"; }
    if (DQ.indexOf(c) !== -1) { return '"'; }
    if (c === '\u2013' || c === '\u2014') { return '-'; }
    return c;
  }

  // Text being built for matching: s, and for each of its characters the
  // place it came from (refs[i]; null for a boundary). The last character
  // is kept on its own: reading it back from s as s grows would make the
  // engine copy the whole string each time, and a long post's text would
  // take seconds to build.
  function Text() { this.s = ''; this.refs = []; this.last = ''; }
  Text.prototype.add = function (c, ref) {
    var f = fold(c);
    if (f === '') { return; }
    if (f === ' ' && (this.last === '' || this.last === ' ' || this.last === SEP)) { return; }
    this.s += f;
    this.last = f;
    this.refs.push(ref);
  };
  Text.prototype.sep = function () {
    if (this.last !== '' && this.last !== SEP) {
      this.s += SEP;
      this.last = SEP;
      this.refs.push(null);
    }
  };

  // The words to look for, folded the same way, trimmed.
  function foldNeedle(t) {
    var x = new Text();
    t = String(t || '');
    for (var i = 0; i < t.length; i++) { x.add(t.charAt(i), i); }
    return x.s.replace(/ +$/, '');
  }

  var WORD = (function () {
    try { return new RegExp('[\\p{L}\\p{N}\\p{M}_]', 'u'); } catch (err) { return /[A-Za-z0-9_\u00C0-\uFFFF]/; }
  })();
  function isWord(c) { return c !== '' && WORD.test(c); }

  // Lower-case one code unit at a time, so indexes stay put.
  function lower(s) {
    var out = '';
    for (var i = 0; i < s.length; i++) {
      var c = s.charAt(i), l = c.toLowerCase();
      out += l.length === 1 ? l : c;
    }
    return out;
  }

  // Every [start, end) where needle n occurs in s as whole words; no overlaps.
  function findAll(s, n, ci) {
    var out = [];
    if (!n) { return out; }
    var hay = ci ? lower(s) : s, nd = ci ? lower(n) : n;
    var w0 = isWord(nd.charAt(0)), w1 = isWord(nd.charAt(nd.length - 1));
    var i = hay.indexOf(nd);
    while (i !== -1) {
      var j = i + nd.length;
      var ok = !(w0 && i > 0 && isWord(hay.charAt(i - 1))) && !(w1 && j < hay.length && isWord(hay.charAt(j)));
      if (ok) { out.push([i, j]); }
      i = hay.indexOf(nd, ok ? j : i + 1);
    }
    return out;
  }

  // Where a fix's words are, as written. The report quotes words in their
  // composed form (the check reads the post that way); a post holding an
  // accent as a letter plus a combining mark is searched for that form too.
  function locate(text, words) {
    var n1 = foldNeedle(words), hits = findAll(text.s, n1, false), n2 = n1;
    try { n2 = foldNeedle(String(words || '').normalize('NFD')); } catch (err) {}
    if (n2 === n1) { return hits; }
    var all = hits.concat(findAll(text.s, n2, false)).sort(function (a, b) { return a[0] - b[0]; });
    var out = [], end = -1;
    for (var i = 0; i < all.length; i++) {
      if (all[i][0] >= end) { out.push(all[i]); end = all[i][1]; }
    }
    return out;
  }

  // A few named entities without a browser to decode them (the rest are
  // decoded by the browser, or left as written).
  var ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00A0', ndash: '\u2013', mdash: '\u2014',
    hellip: '\u2026', lsquo: '\u2018', rsquo: '\u2019', ldquo: '\u201C', rdquo: '\u201D', shy: '\u00AD', thinsp: '\u2009',
    ensp: '\u2002', emsp: '\u2003', zwj: '\u200D', zwnj: '\u200C', copy: '\u00A9', reg: '\u00AE', trade: '\u2122', deg: '\u00B0' };
  var decoder = null;
  function decodeEntity(e) {
    var m = /^&#(?:x([0-9a-f]+)|([0-9]+));$/i.exec(e);
    if (m) {
      var cp = m[1] ? parseInt(m[1], 16) : parseInt(m[2], 10);
      if (!(cp > 0 && cp <= 0x10FFFF)) { return null; }
      try { return String.fromCodePoint(cp); } catch (err) { return null; }
    }
    var name = e.slice(1, -1);
    if (Object.prototype.hasOwnProperty.call(ENT, name)) { return ENT[name]; }
    try {
      if (!decoder && root.document) { decoder = root.document.createElement('textarea'); }
      if (decoder) {
        decoder.innerHTML = e;
        var v = decoder.value;
        return v !== e ? v : null;
      }
    } catch (err) {}
    return null;
  }

  // Tags that end a line of text (the typo check breaks lines at these too).
  var BLOCK = /^(?:p|div|h[1-6]|li|ul|ol|dl|dt|dd|table|thead|tbody|tfoot|tr|td|th|caption|section|article|aside|header|footer|nav|main|figure|figcaption|blockquote|pre|hr|br|address|details|summary)$/;
  var TAG = /<(\/?)([a-zA-Z][a-zA-Z0-9-]*)(?:\s[^>]*)?\/?>/y;
  var ENTITY = /&(?:#[0-9]+|#[xX][0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);/y;

  // The Text tab's HTML as the words a reader sees: tags and comments
  // skipped, entities decoded, a boundary at each line break and block tag,
  // blockquotes and scripts left out. refs[i] = [start, end) in the source.
  function fromSource(src) {
    src = String(src || '');
    var t = new Text(), i = 0, n = src.length, quote = 0;
    while (i < n) {
      var c = src.charAt(i);
      if (c === '<') {
        if (src.substr(i, 4) === '<!--') {
          var ce = src.indexOf('-->', i + 4);
          i = ce === -1 ? n : ce + 3;
          t.sep();
          continue;
        }
        TAG.lastIndex = i;
        var m = TAG.exec(src);
        if (m) {
          var name = m[2].toLowerCase(), close = m[1] === '/';
          i += m[0].length;
          if (!close && (name === 'script' || name === 'style')) {
            var se = src.toLowerCase().indexOf('</' + name, i);
            if (se === -1) { i = n; } else { var gt = src.indexOf('>', se); i = gt === -1 ? n : gt + 1; }
            t.sep();
            continue;
          }
          if (name === 'blockquote') { quote = Math.max(0, quote + (close ? -1 : 1)); }
          if (BLOCK.test(name)) { t.sep(); }
          continue;
        }
      }
      if (c === '\n' || c === '\r') { t.sep(); i++; continue; }
      if (c === '&') {
        ENTITY.lastIndex = i;
        var em = ENTITY.exec(src);
        var d = em ? decodeEntity(em[0]) : null;
        if (d !== null) {
          if (!quote) { for (var k = 0; k < d.length; k++) { t.add(d.charAt(k), [i, i + em[0].length]); } }
          i += em[0].length;
          continue;
        }
      }
      if (!quote) { t.add(c, [i, i + 1]); }
      i++;
    }
    return t;
  }

  // A plain string (the classic title field). refs[i] = [start, end).
  function fromPlain(str) {
    var t = new Text();
    str = String(str || '');
    for (var i = 0; i < str.length; i++) { t.add(str.charAt(i), [i, i + 1]); }
    return t;
  }

  var DOM_BLOCK = /^(?:P|DIV|H[1-6]|LI|UL|OL|DL|DT|DD|TABLE|THEAD|TBODY|TFOOT|TR|TD|TH|CAPTION|SECTION|ARTICLE|ASIDE|HEADER|FOOTER|NAV|MAIN|FIGURE|FIGCAPTION|BLOCKQUOTE|PRE|HR|BR|ADDRESS|DETAILS|SUMMARY|BODY)$/;
  var DOM_SKIP = /^(?:BLOCKQUOTE|SCRIPT|STYLE|TEXTAREA|INPUT|SELECT|OPTION|BUTTON|SVG|IFRAME|OBJECT|VIDEO|AUDIO|CANVAS|NOSCRIPT|TEMPLATE)$/;

  function attr(el, name) {
    try { return el.getAttribute ? el.getAttribute(name) : null; } catch (err) { return null; }
  }

  // An editor's text, from its elements. refs[i] = [text node, offset].
  // opts.editable: only text inside contenteditable="true" counts (the
  // block editor's canvas holds buttons and hints as well). opts.skip(el):
  // more to leave out.
  function fromDom(rootEl, opts) {
    opts = opts || {};
    var t = new Text();
    function editableOf(el, inherited) {
      var ce = attr(el, 'contenteditable');
      if (ce === 'false') { return false; }
      if (ce === 'true' || ce === '') { return true; }
      return inherited;
    }
    function walk(node, editable) {
      for (var k = node.firstChild; k; k = k.nextSibling) {
        if (k.nodeType === 3) {
          if (!editable) { continue; }
          var d = k.data;
          for (var i = 0; i < d.length; i++) { t.add(d.charAt(i), [k, i]); }
        } else if (k.nodeType === 1) {
          var name = String(k.nodeName).toUpperCase();
          if (DOM_SKIP.test(name) || attr(k, 'data-mce-bogus') === 'all' || (opts.skip && opts.skip(k))) { t.sep(); continue; }
          var ed = editableOf(k, editable);
          if (attr(k, 'contenteditable') === 'false') { t.sep(); continue; }
          var block = DOM_BLOCK.test(name);
          if (block) { t.sep(); }
          walk(k, ed);
          if (block) { t.sep(); }
        }
      }
    }
    walk(rootEl, opts.editable ? editableOf(rootEl, false) : true);
    return t;
  }

  // Sorted, non-overlapping [start, end, kind] spans.
  function merge(spans) {
    var s = spans.slice().sort(function (a, b) { return a[0] - b[0] || b[1] - a[1]; });
    var out = [];
    for (var i = 0; i < s.length; i++) {
      var last = out[out.length - 1];
      if (last && s[i][0] < last[1]) { last[1] = Math.max(last[1], s[i][1]); continue; }
      out.push(s[i].slice());
    }
    return out;
  }

  // Escaped for a quoted attribute (the layer's data-t). 2.7.1 review: a NUL
  // is left out — the textarea draws it at no width, but in an attribute the
  // parser makes it U+FFFD, a whole character wide, and the marks after it
  // would sit a character off.
  var NUL = String.fromCharCode(0);
  function esc(s) { return s.split(NUL).join('').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

  // The see-through layer's HTML: the textarea's text (invisible) with each
  // span as a mark. A last character keeps a trailing line break's height.
  // 2.7.1: the layer holds no text of its own — CSS draws each piece from
  // its data-t (::before) — so the browser's Find doesn't count the post
  // twice, or scroll the layer to a copy of the words it found.
  var ZWSP = String.fromCharCode(0x200B);
  function piece(s) { return s === '' ? '' : '<span data-t="' + esc(s) + '"></span>'; }
  function overlayHtml(value, spans) {
    var out = '', at = 0, m = merge(spans);
    for (var i = 0; i < m.length; i++) {
      out += piece(value.slice(at, m[i][0]));
      out += '<mark class="ogm-eqa-m ogm-eqa-m-' + (m[i][2] === 'both' ? 'both' : 'typo') + '" data-t="' + esc(value.slice(m[i][0], m[i][1])) + '"></mark>';
      at = m[i][1];
    }
    return out + piece(value.slice(at) + ZWSP);
  }

  /* ---------------- The editor (browser only) ---------------- */

  var state = { fixes: [], timer: null, tick: null, observed: [], overlay: null, titleLayer: null, painted: [], sig: '', reselect: null };

  // A number for each editor element seen, so a swapped one shows as new.
  // Held weakly: a replaced canvas can go.
  var ids = typeof WeakMap === 'function' ? new WeakMap() : null, lastId = 0;
  function idOf(o) {
    if (!ids) { return 0; }
    var i = ids.get(o);
    if (i === undefined) { i = ++lastId; ids.set(o, i); }
    return i;
  }

  function doc() { return root.document; }

  // The typo fixes the box shows: where, and the words to find (a
  // mismatch's two versions). Only the real box's: on a page where the
  // post's own text shares the document (the block editor before WordPress
  // 7.0, with meta boxes), a post holding look-alike markup is not a fix.
  function readFixes() {
    var out = [];
    var lis = doc().querySelectorAll('#ogm-eqa-metabox .ogm-eqa-section-typos li.ogm-eqa-fix[data-where]');
    for (var i = 0; i < lis.length; i++) {
      var li = lis[i], where = li.getAttribute('data-where');
      if (where !== 'title' && where !== 'body') { continue; }
      if (li.closest && li.closest('[contenteditable], .is-root-container, .editor-styles-wrapper, .mce-content-body')) { continue; }
      var both = li.querySelectorAll('.ogm-eqa-fix-both');
      if (both.length === 2) {
        out.push({ li: li, where: where, kind: 'both', words: [both[0].textContent, both[1].textContent] });
        continue;
      }
      var bad = li.querySelector('.ogm-eqa-fix-bad');
      if (bad) { out.push({ li: li, where: where, kind: 'typo', words: [bad.textContent] }); }
    }
    return out;
  }

  function canvasDoc() {
    var d = doc(), f = d.querySelector('iframe[name="editor-canvas"]');
    if (f) {
      try { if (f.contentDocument && f.contentDocument.body) { return { doc: f.contentDocument, win: f.contentWindow }; } } catch (err) {}
    }
    return { doc: d, win: root };
  }

  // The block editor's rendering mode: 'template-locked' when the post is
  // shown inside its template (Show template), else 'post-only'.
  function renderingMode() {
    try { return root.wp.data.select('core/editor').getRenderingMode() || null; } catch (err) { return null; }
  }

  // Where the post's words are on this screen right now.
  function surfaces() {
    var d = doc(), out = [];
    var c = canvasDoc(), list = c.doc.querySelector('.is-root-container');
    if (list) {
      var title = c.doc.querySelector('.editor-post-title__input, h1.editor-post-title');
      // Inside its template, the post is the Content block (the header,
      // footer and other template text aren't the post), and its title is
      // the editable Title block.
      var post = renderingMode() === 'template-locked' ? list.querySelector('.wp-block-post-content') : null;
      if (post) {
        list = post;
        if (!title) { title = c.doc.querySelector('.wp-block-post-title[contenteditable="true"]'); }
      }
      var notTitle = function (el) { return !!(el.classList && (el.classList.contains('editor-post-title') || el.classList.contains('wp-block-post-title'))); };
      out.push({ kind: 'dom', where: 'body', win: c.win, doc: c.doc, root: list, editable: true, skip: notTitle });
      if (title) { out.push({ kind: 'dom', where: 'title', win: c.win, doc: c.doc, root: title, editable: true }); }
      return out;
    }
    var ed = null;
    try { ed = root.tinymce && root.tinymce.get ? root.tinymce.get('content') : null; } catch (err) {}
    var body = null;
    try { body = ed && !ed.isHidden() ? ed.getBody() : null; } catch (err) {}
    if (body) {
      out.push({ kind: 'dom', where: 'body', win: ed.getWin(), doc: ed.getDoc(), root: body, editable: false, mce: ed });
    } else {
      var ta = d.getElementById('content');
      if (ta && ta.tagName === 'TEXTAREA' && ta.offsetParent !== null) { out.push({ kind: 'textarea', where: 'body', el: ta }); }
    }
    var ti = d.getElementById('title');
    if (ti && ti.tagName === 'INPUT') { out.push({ kind: 'input', where: 'title', el: ti }); }
    return out;
  }

  function textOf(sf) {
    if (sf.kind === 'dom') { return fromDom(sf.root, { editable: sf.editable, skip: sf.skip }); }
    if (sf.kind === 'textarea') { return fromSource(sf.el.value); }
    return fromPlain(sf.el.value);
  }

  function ensureStyle(d) {
    try {
      if (!d || d.getElementById(STYLE_ID)) { return; }
      var st = d.createElement('style');
      st.id = STYLE_ID;
      st.textContent = STYLE_CSS;
      (d.head || d.documentElement).appendChild(st);
    } catch (err) {}
  }

  function canHighlight(win) {
    try { return !!(win && win.CSS && win.CSS.highlights && typeof win.Highlight === 'function'); } catch (err) { return false; }
  }

  function domRange(sf, text, hit) {
    var a = text.refs[hit[0]], b = text.refs[hit[1] - 1];
    if (!a || !b) { return null; }
    try {
      var r = sf.doc.createRange();
      r.setStart(a[0], a[1]);
      r.setEnd(b[0], b[1] + 1);
      return r;
    } catch (err) { return null; }
  }

  function clearPaint() {
    for (var i = 0; i < state.painted.length; i++) {
      try { state.painted[i].CSS.highlights.delete(NAMES.typo); state.painted[i].CSS.highlights.delete(NAMES.both); } catch (err) {}
    }
    state.painted = [];
  }

  /* The see-through layer over the Text tab's textarea — and, 2.11.0, over
   * the classic title field (line: one line that scrolls sideways). */
  var COPY = ['boxSizing', 'fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'fontVariant', 'fontStretch', 'letterSpacing',
    'lineHeight', 'textTransform', 'textIndent', 'textAlign', 'wordSpacing', 'tabSize', 'direction', 'whiteSpace', 'overflowWrap',
    'wordBreak', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft',
    'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth'];
  // Things that can move a field's text sideways without a scroll event
  // reaching us first: leaving the field (the browser takes it back to the
  // start), entering it, selecting, typing, dragging.
  var LINE_EVENTS = ['blur', 'focus', 'select', 'keyup', 'mouseup'];

  function Overlay(ta, line) {
    var d = ta.ownerDocument, self = this;
    this.ta = ta;
    this.line = !!line;
    this.el = d.createElement('div');
    this.el.className = this.line ? 'ogm-eqa-mirror-title' : 'ogm-eqa-mirror';
    this.el.setAttribute('aria-hidden', 'true');
    ta.parentNode.insertBefore(this.el, ta.nextSibling);
    this.html = null;
    this.onScroll = function () { self.scroll(); };
    ta.addEventListener('scroll', this.onScroll, { passive: true });
    // 2.7.1: should anything scroll the layer itself (a mark scrolled into
    // view, say), it goes straight back to where the textarea is.
    this.onOwnScroll = function () {
      if (self.el.scrollTop !== self.ta.scrollTop || self.el.scrollLeft !== self.ta.scrollLeft) { self.scroll(); }
    };
    this.el.addEventListener('scroll', this.onOwnScroll, { passive: true });
    if (this.line) {
      this.onLine = function () { self.scroll(); setTimeout(function () { self.scroll(); }, 0); };
      LINE_EVENTS.forEach(function (ev) { ta.addEventListener(ev, self.onLine); });
    }
    if (typeof root.ResizeObserver === 'function') {
      this.ro = new root.ResizeObserver(function () { self.place(); });
      this.ro.observe(ta);
    }
  }
  Overlay.prototype.place = function () {
    var ta = this.ta, el = this.el, d = ta.ownerDocument, w = d.defaultView || root;
    if (ta.offsetParent === null || !el.parentNode) { el.style.display = 'none'; return; }
    el.style.display = 'block';
    var cs = w.getComputedStyle(ta);
    for (var i = 0; i < COPY.length; i++) { el.style[COPY[i]] = cs[COPY[i]]; }
    var bl = parseFloat(cs.borderLeftWidth) || 0, br = parseFloat(cs.borderRightWidth) || 0;
    var bt = parseFloat(cs.borderTopWidth) || 0, bb = parseFloat(cs.borderBottomWidth) || 0;
    var sbV = Math.max(0, ta.offsetWidth - ta.clientWidth - bl - br);
    var sbH = Math.max(0, ta.offsetHeight - ta.clientHeight - bt - bb);
    el.style.boxSizing = 'border-box';
    el.style.width = (ta.offsetWidth - sbV) + 'px';
    el.style.height = (ta.offsetHeight - sbH) + 'px';
    if (this.line) {
      // A text field draws its one line unwrapped, centred top to bottom in
      // the space inside its padding: a line box that tall centres the
      // layer's text the same way.
      el.style.whiteSpace = 'pre';
      el.style.overflowWrap = 'normal';
      el.style.wordBreak = 'normal';
      el.style.lineHeight = Math.max(0, ta.clientHeight - (parseFloat(cs.paddingTop) || 0) - (parseFloat(cs.paddingBottom) || 0)) + 'px';
    }
    // Where the textarea is, measured from the layer's own positioning box.
    var cb = el.offsetParent, tr = ta.getBoundingClientRect(), top, left;
    if (!cb || cb === d.body || cb === d.documentElement) {
      top = tr.top + (w.pageYOffset || 0);
      left = tr.left + (w.pageXOffset || 0);
    } else {
      var cr = cb.getBoundingClientRect();
      top = tr.top - cr.top - cb.clientTop + cb.scrollTop;
      left = tr.left - cr.left - cb.clientLeft + cb.scrollLeft;
    }
    el.style.top = top + 'px';
    el.style.left = left + 'px';
    this.scroll();
  };
  Overlay.prototype.scroll = function () {
    this.el.scrollTop = this.ta.scrollTop;
    this.el.scrollLeft = this.ta.scrollLeft;
  };
  Overlay.prototype.paint = function (spans) {
    var html = spans.length ? overlayHtml(this.ta.value, spans) : '';
    if (html !== this.html) { this.el.innerHTML = html; this.html = html; }
    this.place();
  };
  Overlay.prototype.marks = function () { return this.el.querySelectorAll('mark'); };
  Overlay.prototype.remove = function () {
    try { this.ta.removeEventListener('scroll', this.onScroll); } catch (err) {}
    try { this.el.removeEventListener('scroll', this.onOwnScroll); } catch (err) {}
    if (this.onLine) {
      var ta = this.ta, f = this.onLine;
      LINE_EVENTS.forEach(function (ev) { try { ta.removeEventListener(ev, f); } catch (err) {} });
    }
    try { if (this.ro) { this.ro.disconnect(); } } catch (err) {}
    if (this.el.parentNode) { this.el.parentNode.removeChild(this.el); }
  };

  // Show buttons: one per fix whose words are in the post.
  function decorate(fix, n) {
    var btn = fix.li.querySelector('.ogm-eqa-show');
    if (!n) {
      if (btn) { btn.parentNode.removeChild(btn); }
      return;
    }
    if (!btn) {
      btn = doc().createElement('button');
      btn.type = 'button';
      btn.className = 'button-link ogm-eqa-show';
      fix.li.appendChild(doc().createTextNode(' '));
      fix.li.appendChild(btn);
    }
    var label = n > 1 ? 'Show (' + n + ')' : 'Show';
    if (btn.textContent !== label) { btn.textContent = label; }
    btn.setAttribute('aria-label', n > 1 ? 'Show in the post, ' + n + ' places' : 'Show in the post');
  }

  // Find every fix's words and mark them. Synchronous: the box calls it
  // right after it redraws its fixes.
  function refresh() {
    if (state.timer) { clearTimeout(state.timer); state.timer = null; }
    var fixes = readFixes(), sfs = surfaces();
    if (!fixes.length) {
      // Nothing to find (a post never checked, or a clean one): clear
      // what's drawn, without reading the post.
      state.fixes = [];
      clearPaint();
      if (state.overlay) { state.overlay.remove(); state.overlay = null; }
      if (state.titleLayer) { state.titleLayer.remove(); state.titleLayer = null; }
      state.sig = signature(sfs);
      watch(sfs);
      return [];
    }
    var texts = sfs.map(textOf);
    var perWin = [], spansTa = [], taSf = null, spansTi = [];
    function winEntry(sf) {
      for (var i = 0; i < perWin.length; i++) { if (perWin[i].win === sf.win) { return perWin[i]; } }
      var e = { win: sf.win, doc: sf.doc, typo: [], both: [] };
      perWin.push(e);
      return e;
    }
    for (var f = 0; f < fixes.length; f++) {
      var fix = fixes[f];
      fix.hits = [];
      for (var s = 0; s < sfs.length; s++) {
        var sf = sfs[s];
        if (sf.where !== fix.where) { continue; }
        for (var w = 0; w < fix.words.length; w++) {
          var hits = locate(texts[s], fix.words[w]);
          for (var h = 0; h < hits.length; h++) {
            var hit = hits[h], text = texts[s];
            if (sf.kind === 'dom') {
              var r = domRange(sf, text, hit);
              if (!r) { continue; }
              winEntry(sf)[fix.kind].push(r);
              fix.hits.push({ sf: sf, range: r });
            } else {
              var span = [text.refs[hit[0]][0], text.refs[hit[1] - 1][1]];
              if (sf.kind === 'textarea') { spansTa.push([span[0], span[1], fix.kind]); taSf = sf; }
              if (sf.kind === 'input') { spansTi.push([span[0], span[1], fix.kind]); }
              fix.hits.push({ sf: sf, span: span });
            }
          }
        }
      }
      fix.hits.sort(order);
      decorate(fix, fix.hits.length);
    }
    state.fixes = fixes;

    // Paint: the Highlight API in each editor window …
    clearPaint();
    for (var p = 0; p < perWin.length; p++) {
      var e = perWin[p];
      if (!canHighlight(e.win) || (!e.typo.length && !e.both.length)) { continue; }
      ensureStyle(e.doc);
      try {
        var ht = new e.win.Highlight(), hb = new e.win.Highlight();
        e.typo.forEach(function (x) { ht.add(x); });
        e.both.forEach(function (x) { hb.add(x); });
        e.win.CSS.highlights.set(NAMES.typo, ht);
        e.win.CSS.highlights.set(NAMES.both, hb);
        state.painted.push(e.win);
      } catch (err) {}
    }
    // … and the layer over the Text tab.
    var ta = null;
    for (var q = 0; q < sfs.length; q++) { if (sfs[q].kind === 'textarea') { ta = sfs[q].el; } }
    if (state.overlay && (!ta || state.overlay.ta !== ta || !state.overlay.el.parentNode)) { state.overlay.remove(); state.overlay = null; }
    if (ta && spansTa.length && !state.overlay) { state.overlay = new Overlay(ta); }
    if (state.overlay) { state.overlay.paint(taSf ? spansTa : []); }
    // … and, 2.11.0, the layer over the classic title field.
    var ti = null;
    for (var u = 0; u < sfs.length; u++) { if (sfs[u].kind === 'input') { ti = sfs[u].el; } }
    if (state.titleLayer && (!ti || state.titleLayer.ta !== ti || !state.titleLayer.el.parentNode)) { state.titleLayer.remove(); state.titleLayer = null; }
    if (ti && spansTi.length && !state.titleLayer) { state.titleLayer = new Overlay(ti, true); }
    if (state.titleLayer) { state.titleLayer.paint(spansTi); }
    // A mark's index among the layer's marks, for Show.
    if (state.overlay) {
      var merged = merge(spansTa);
      fixes.forEach(function (fx) {
        fx.hits.forEach(function (hh) {
          if (hh.sf.kind !== 'textarea') { return; }
          for (var m = 0; m < merged.length; m++) { if (hh.span[0] >= merged[m][0] && hh.span[0] < merged[m][1]) { hh.mark = m; break; } }
        });
      });
    }
    state.sig = signature(sfs);
    watch(sfs);
    return fixes.map(function (fx) { return fx.hits.length; });
  }

  // Document order: title first, then the body, top to bottom.
  function order(a, b) {
    if (a.sf.where !== b.sf.where) { return a.sf.where === 'title' ? -1 : 1; }
    if (a.range && b.range) {
      try { return a.range.compareBoundaryPoints(0, b.range); } catch (err) { return 0; } // 0 = START_TO_START
    }
    return (a.span ? a.span[0] : 0) - (b.span ? b.span[0] : 0);
  }

  function schedule() {
    if (state.timer) { clearTimeout(state.timer); }
    state.timer = setTimeout(refresh, 250);
  }

  function signature(sfs) {
    return sfs.map(function (sf) {
      if (sf.kind === 'dom') { return 'd:' + sf.where + ':' + idOf(sf.root); }
      return sf.kind + ':' + sf.el.value.length + ':' + sf.el.value.slice(0, 64) + ':' + sf.el.offsetWidth + 'x' + sf.el.offsetHeight;
    }).join('|');
  }

  // Watch the editor for edits: a mutation watcher on each editor's text
  // (the Highlight API changes nothing, so marking can't set it off again;
  // the box sits outside it), input on the fields, and a light check every
  // second for a switched tab, a swapped canvas or a toolbar button's edit.
  var FIELD_EVENTS = ['input', 'change', 'keyup', 'cut', 'paste'];
  function watch(sfs) {
    // Let go of editors no longer on the page (a replaced canvas, say).
    state.observed = state.observed.filter(function (o) {
      var live = false;
      try { live = !!o.target.isConnected; } catch (err) {}
      if (!live) {
        try {
          if (o.mo) { o.mo.disconnect(); } else { FIELD_EVENTS.forEach(function (ev) { o.target.removeEventListener(ev, schedule); }); }
        } catch (err) {}
      }
      return live;
    });
    sfs.forEach(function (sf) {
      var target = sf.kind === 'dom' ? sf.root : sf.el;
      if (!target) { return; }
      for (var i = 0; i < state.observed.length; i++) { if (state.observed[i].target === target) { return; } }
      var entry = { target: target, mo: null };
      if (sf.kind === 'dom') {
        try {
          var MO = (sf.win && sf.win.MutationObserver) || root.MutationObserver;
          entry.mo = new MO(schedule);
          entry.mo.observe(target, { childList: true, subtree: true, characterData: true });
        } catch (err) {}
      } else {
        FIELD_EVENTS.forEach(function (ev) { target.addEventListener(ev, schedule); });
      }
      state.observed.push(entry);
    });
  }

  function onShow(ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('.ogm-eqa-show') : null;
    if (!btn) { return; }
    ev.preventDefault();
    refresh(); // the post may have changed since the marks were drawn
    var fix = null;
    for (var i = 0; i < state.fixes.length; i++) { if (state.fixes[i].li.contains(btn) || state.fixes[i].li === btn.parentNode) { fix = state.fixes[i]; } }
    if (!fix || !fix.hits.length) { return; }
    var at = (parseInt(btn.getAttribute('data-at'), 10) || 0) % fix.hits.length;
    btn.setAttribute('data-at', String(at + 1));
    show(fix.hits[at]);
  }

  // The block editor's sidebar tab. Selecting words in a block switches it
  // to the Block tab, which hides the Copydesk box; Show switches it back,
  // so the next Show is still there (the selection and focus stay put).
  function sidebarTab() {
    try { return root.wp.data.select('core/interface').getActiveComplementaryArea('core') || null; } catch (err) { return null; }
  }
  function keepSidebarTab(tab) {
    if (!tab) { return; }
    try { if (sidebarTab() !== tab) { root.wp.data.dispatch('core/interface').enableComplementaryArea('core', tab); } } catch (err) {}
  }

  // Stop Show's pending re-select: the writer has clicked or typed (their
  // own place wins), or the next Show has started.
  function stopReselect() {
    var rs = state.reselect;
    if (!rs) { return; }
    state.reselect = null;
    rs.timers.forEach(clearTimeout);
    rs.docs.forEach(function (d) {
      try { d.removeEventListener('pointerdown', stopReselect, true); d.removeEventListener('keydown', stopReselect, true); } catch (err) {}
    });
  }

  // Select one place in the editor and scroll it into view. Selecting
  // changes nothing; typing over it is the writer's own edit.
  function show(hit) {
    var sf = hit.sf;
    stopReselect();
    try {
      if (sf.kind === 'dom') {
        var r = hit.range, el = r.startContainer.parentNode;
        if (sf.mce) {
          sf.mce.focus();
          sf.mce.selection.setRng(r);
        } else {
          var tab = sidebarTab();
          var host = el && el.closest ? el.closest('[contenteditable="true"]') : null;
          if (host) { host.focus({ preventScroll: true }); }
          var sel = sf.win.getSelection();
          sel.removeAllRanges();
          sel.addRange(r);
          keepSidebarTab(tab);
          // The block editor may put its own caret back as it selects the
          // block, and switch tabs a moment later: once it has, select the
          // words again and switch back — unless the writer clicks or types
          // first, which stops it.
          var rs = { timers: [], docs: sf.doc === doc() ? [doc()] : [sf.doc, doc()] };
          state.reselect = rs;
          rs.docs.forEach(function (d) {
            try { d.addEventListener('pointerdown', stopReselect, true); d.addEventListener('keydown', stopReselect, true); } catch (err) {}
          });
          [80, 300].forEach(function (ms, k) {
            rs.timers.push(setTimeout(function () {
              if (state.reselect !== rs) { return; }
              try {
                if (r.startContainer.isConnected && sel.toString() !== r.toString()) { sel.removeAllRanges(); sel.addRange(r); }
              } catch (err) {}
              keepSidebarTab(tab);
              if (k === 1) { stopReselect(); }
            }, ms));
          });
        }
        if (el && el.scrollIntoView) { el.scrollIntoView({ block: 'center' }); }
        return;
      }
      var f = sf.el;
      f.focus({ preventScroll: true });
      f.setSelectionRange(hit.span[0], hit.span[1]);
      if (sf.kind === 'input') {
        f.scrollIntoView({ block: 'center' });
        if (state.titleLayer) { state.titleLayer.scroll(); }
        return;
      }
      var mark = state.overlay && hit.mark !== undefined ? state.overlay.marks()[hit.mark] : null;
      if (mark) {
        if (f.scrollHeight > f.clientHeight + 1) {
          f.scrollTop = Math.max(0, mark.offsetTop - f.clientHeight / 2);
          state.overlay.scroll();
        }
        var mr = mark.getBoundingClientRect(), vh = root.innerHeight || 0;
        if (vh && (mr.top < 80 || mr.bottom > vh - 40)) { root.scrollBy(0, mr.top - vh / 2); }
      } else {
        f.scrollIntoView({ block: 'center' });
      }
    } catch (err) {}
  }

  function start() {
    var d = doc();
    if (!d || !d.querySelector) { return; }
    var go = function () {
      if (!d.querySelector('.ogm-eqa-box')) { return; }
      d.addEventListener('click', onShow);
      root.addEventListener('resize', function () {
        if (state.overlay) { state.overlay.place(); }
        if (state.titleLayer) { state.titleLayer.place(); }
      });
      refresh();
      state.tick = setInterval(function () {
        if (state.titleLayer) { state.titleLayer.scroll(); }
        if (signature(surfaces()) !== state.sig) { schedule(); }
      }, 1000);
    };
    if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', go); } else { go(); }
  }

  return {
    // The editor
    start: start, refresh: refresh,
    // How many editor elements are being watched (for the tests)
    watching: function () { return state.observed.length; },
    // Matching, for the tests
    fold: fold, Text: Text, foldNeedle: foldNeedle, findAll: findAll, locate: locate,
    fromSource: fromSource, fromPlain: fromPlain, fromDom: fromDom, merge: merge, overlayHtml: overlayHtml,
    decodeEntity: decodeEntity, SEP: SEP
  };
});
