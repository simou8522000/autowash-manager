<?php

declare(strict_types=1);

/**
 * Recursive PHP syntax check.
 *
 * `php -l` accepts one file at a time and shell globbing differs across the
 * platforms this project is developed on (Windows) and built on (Linux). This
 * script removes that inconsistency.
 *
 * Usage:  php bin/lint.php
 * Exit:   0 = clean, 1 = syntax errors found
 *
 * @package AutoWash\Manager
 */

$root = dirname(__DIR__);

$targets = [
    $root . '/src',
    $root . '/tests',
    $root . '/bin',
];

$singleFiles = [
    $root . '/autowash-manager.php',
    $root . '/uninstall.php',
];

$files = $singleFiles;

foreach ($targets as $dir) {
    if (!is_dir($dir)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}

$failed  = 0;
$checked = 0;

foreach ($files as $file) {
    if (!is_file($file)) {
        continue;
    }

    ++$checked;

    $output   = [];
    $exitCode = 0;

    exec(
        sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)),
        $output,
        $exitCode
    );

    if ($exitCode !== 0) {
        ++$failed;
        fwrite(STDERR, implode(PHP_EOL, $output) . PHP_EOL);
    }
}

if ($failed > 0) {
    fwrite(STDERR, sprintf('%d file(s) with syntax errors.%s', $failed, PHP_EOL));
    exit(1);
}

fwrite(STDOUT, sprintf('Lint passed — %d files.%s', $checked, PHP_EOL));
exit(0);
