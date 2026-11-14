<?php
/**
 * Regenerate tests/fixtures/prep_baseline.json from the CURRENT code.
 * Only run this when a change to the typo scanner's text prep is intended;
 * tests/unit/prep_test.php fails on any unintended drift.
 */
require __DIR__ . '/bootstrap.php';
$out = [];
foreach (require __DIR__ . '/fixtures/prep_corpus.php' as $name => [$title, $content]) {
    $out[$name . '|strip'] = cd_call('prepare_text_for_scan', $title, $content, true);
    $out[$name . '|keep']  = cd_call('prepare_text_for_scan', $title, $content, false);
}
file_put_contents(__DIR__ . '/fixtures/prep_baseline.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ' . count($out) . " baseline outputs\n";
