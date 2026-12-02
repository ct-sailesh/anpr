<?php

// Smoke test: reads the sample photos and checks the plates match the Python/browser readers.
//
//   php tests/smoke.php [path/to/test_images]

declare(strict_types=1);

// The package's own vendor/, or the app's vendor/ when installed as a dependency (vendor/cartrade/anpr/tests)
require is_file(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/../vendor/autoload.php' : __DIR__ . '/../../../autoload.php';

$dir = $argv[1] ?? __DIR__ . '/images';
$expected = [
    'car_0.jpg' => 'WB04C3337',
    'car_2.jpg' => 'KL03P9794',
    'car_6.jpg' => 'MP23LA0682',
    'car_3.jpg' => 'UNREADABLE', // plate half hidden: must not guess
];

$t = hrtime(true);
Anpr\Anpr::reader();
printf("models loaded in %.0f ms\n", (hrtime(true) - $t) / 1e6);

$failed = 0;
foreach ($expected as $file => $want) {
    $res = anpr_read(file_get_contents("$dir/$file"));
    $got = $res['success'] ? $res['plate'] : $res['error'];
    $pass = $got === $want;
    $failed += $pass ? 0 : 1;
    printf("%s %-10s %-12s (expected %s, %d ms)\n", $pass ? '✔' : '✘', $file, $got, $want, $res['timeMs']);
}
echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit($failed ? 1 : 0);
