<?php
/** The typo scanner's text prep must match the recorded baseline byte for byte. */
require dirname(__DIR__) . '/bootstrap.php';

$baseline = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/prep_baseline.json'), true);
check(is_array($baseline) && count($baseline) === 28, 'baseline fixture loads (28 cases)');
foreach (require dirname(__DIR__) . '/fixtures/prep_corpus.php' as $name => [$title, $content]) {
    foreach (['strip' => true, 'keep' => false] as $mode => $strip) {
        $got = cd_call('prepare_text_for_scan', $title, $content, $strip);
        check($got === $baseline["$name|$mode"], "prep unchanged: $name|$mode", json_encode($got));
    }
}
cd_done('prep_test');
