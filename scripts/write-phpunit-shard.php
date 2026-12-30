<?php

declare(strict_types=1);

/**
 * tests/Feature のファイルを名前順に 1 つずつ振り分け、指定した分だけを流す PHPUnit の設定を書き出す（CI 用）。
 * 並列実行（artisan test --parallel）はパスを 1 つしか受け取れないので、testsuite にして渡す。
 *
 * 使い方: php scripts/write-phpunit-shard.php <番号（1 から）> <分割数>
 * 流し方: php artisan test --parallel --configuration=phpunit.shard.xml
 */
$root = dirname(__DIR__);
$shard = (int) ($argv[1] ?? 0);
$total = (int) ($argv[2] ?? 0);
if ($shard < 1 || $shard > $total) {
    fwrite(STDERR, "番号は 1 から分割数までの整数で指定する\n");
    exit(1);
}

$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/tests/Feature', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file instanceof SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
        $files[] = './'.str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    }
}
sort($files, SORT_STRING);
$files = array_values(array_filter($files, fn (int $index): bool => $index % $total === $shard - 1, ARRAY_FILTER_USE_KEY));
if ($files === []) {
    fwrite(STDERR, "対象のテストが無い\n");
    exit(1);
}

$document = new DOMDocument;
$document->load($root.'/phpunit.xml');
$suites = $document->getElementsByTagName('testsuites')->item(0);
if (! $suites instanceof DOMElement) {
    fwrite(STDERR, "phpunit.xml に testsuites が無い\n");
    exit(1);
}
$suites->textContent = '';
$suite = $document->createElement('testsuite');
$suite->setAttribute('name', 'FeatureShard');
foreach ($files as $file) {
    $suite->appendChild($document->createElement('file', $file));
}
$suites->appendChild($suite);
$document->save($root.'/phpunit.shard.xml');

echo count($files)." ファイルを phpunit.shard.xml に書き出した\n";
