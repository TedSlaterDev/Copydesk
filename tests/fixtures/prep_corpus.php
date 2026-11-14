<?php
/**
 * Inputs for the text-prep regression test: every case is [title, content].
 * prep_baseline.json holds what prepare_text_for_scan() produced for these in
 * 1.15.1 — the typo scanner's input must never drift by accident.
 */
return [
    'plain' => ['A simple title', "First paragraph here.\n\nSecond paragraph with a typo teh."],
    'gutenberg' => ['Blocks &amp; comments', "<!-- wp:paragraph -->\n<p>Alpha paragraph.</p>\n<!-- /wp:paragraph -->\n<!-- wp:heading -->\n<h2>WATCH:</h2>\n<!-- /wp:heading -->\n<!-- wp:paragraph -->\n<p>Later that day it happened.</p>\n<!-- /wp:paragraph -->"],
    'nested_blockquote' => ['Quotes', "<p>Intro line.</p><blockquote class=\"twitter-tweet\"><p>Outer quote <blockquote><p>inner quote</p></blockquote> tail</p>&mdash; Someone (@someone)</blockquote><p>After the quote.</p>"],
    'caption' => ['Caption', "[caption id=\"attachment_5\" align=\"alignright\" width=\"300\"]<img src=\"https://x.test/a.jpg\" alt=\"A\" /> The capton text[/caption]\nBody text after."],
    'script_embed' => ['Embed', "<p>Watch this:</p><script src=\"https://embed.test/p.js\">var a = 'do not scan';</script><style>.x{color:red}</style><p>Done.</p>"],
    'br_and_tables' => ['Tables', "Line one<br>Line two<br />Line three<table><tr><td>Cell A</td><td>Cell B</td></tr></table>"],
    'entities' => ['Rock &#8217;n&#8217; Roll &amp; more', "<p>Caf&eacute; &ldquo;quoted&rdquo; &nbsp;text&hellip;</p>"],
    'invisible' => ["Ti\u{00AD}tle", "Soft\u{00AD}hyphen and zero\u{200B}width and \u{2060}joiner \u{FEFF}bom."],
    'nbsp' => ['NBSP', "Words\u{00A0}\u{00A0}with\u{202F}narrow   spaces\t\ttabs."],
    'attrs' => ['Attrs', "<p data-track=\"abc\" class=\"lede\">Set src = 42 in prose.</p><a href=\"https://x.test/?a=1\" title=\"T\">link text</a> <img srcset=\"a.jpg 1x\" alt=\"pic\">"],
    'shortcodes' => ['Shortcodes', "Before [gallery ids=\"1,2\"] middle [my_sc]inner[/my_sc] after."],
    'many_newlines' => ['Gaps', "One\n\n\n\n\nTwo\n\n\n\nThree"],
    'long' => ['Long', str_repeat("Lorem ipsum dolor sit amet, consectetur adipiscing elit. ", 400) . 'TAILWORD'],
    'empty' => ['', ''],
];
