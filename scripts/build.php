<?php
// SPDX-License-Identifier: GPL-3.0-only
/**
 * Builds a standalone PHAR from src/server.php.
 *
 *   php -d phar.readonly=0 scripts/build.php [--output dist/reference-server.phar] [--gzip]
 *
 * PHP disables writing PHAR archives by default, hence -d phar.readonly=0.
 * The resulting PHAR can be run directly with:
 *
 *   php dist/reference-server.phar --port 25565 --world ./world
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$source = $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'server.php';
$license = $root . DIRECTORY_SEPARATOR . 'LICENSE';
$output = $root . DIRECTORY_SEPARATOR . 'dist' . DIRECTORY_SEPARATOR . 'reference-server.phar';
$gzip = false;

for ($i = 1; $i < count($argv); $i++) {
    if ($argv[$i] === '--gzip') {
        $gzip = true;
    } elseif ($argv[$i] === '--output' && isset($argv[$i + 1])) {
        $output = $argv[++$i];
    } else {
        fwrite(STDERR, "Usage: php -d phar.readonly=0 scripts/build.php [--output <path>] [--gzip]\n");
        exit(1);
    }
}

if (ini_get('phar.readonly')) {
    fwrite(STDERR, "phar.readonly is enabled; re-run with: php -d phar.readonly=0 scripts/build.php\n");
    exit(1);
}
if (!is_file($source)) {
    fwrite(STDERR, "Missing source file: $source\n");
    exit(1);
}

$outputDir = dirname($output);
if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true)) {
    fwrite(STDERR, "Could not create output directory: $outputDir\n");
    exit(1);
}
if (is_file($output) && !unlink($output)) {
    fwrite(STDERR, "Could not remove existing archive: $output\n");
    exit(1);
}

$stub = <<<'PHP'
#!/usr/bin/env php
<?php
// KopiBox PHP reference server (standalone PHAR)
Phar::mapPhar('reference-server.phar');
define('KOBOXY_REFERENCE_SERVER_PHAR', true);
require 'phar://reference-server.phar/src/server.php';
main($argv);
__HALT_COMPILER();
PHP;

try {
    $phar = new Phar($output, 0, 'reference-server.phar');
    $phar->setStub($stub);
    $phar->addFromString('src/server.php', (string) file_get_contents($source));
    if (is_file($license)) $phar->addFile($license, 'LICENSE');
    $phar->setMetadata([
        'built_at' => gmdate('c'),
        'source_sha256' => hash_file('sha256', $source),
    ]);
    $phar->setSignatureAlgorithm(Phar::SHA256);
    if ($gzip) $phar->compressFiles(Phar::GZ);
    unset($phar); // flush to disk
} catch (Throwable $e) {
    fwrite(STDERR, 'Build failed: ' . $e->getMessage() . "\n");
    exit(1);
}

// Make the PHAR executable on Unix-like systems.
if (PHP_OS_FAMILY !== 'Windows') @chmod($output, 0755);

echo 'Built ' . $output . ' (' . number_format(filesize($output)) . " bytes)\n";
echo 'Run: php ' . $output . " --port 25565 --world ./world\n";
