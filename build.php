<?php

declare(strict_types=1);

/**
 * build.php — deterministic assembly of the src/ class tree into a single
 * scratch preview file (build/preview.php).
 *
 * THIS IS NOT YET THE REAL CUTOVER BUILD. Per docs/plans/01-architecture.md
 * §6 (Chunk 9), the shipped root index.php is only overwritten once the
 * full class set, assets, and template exist. Until then this script
 * writes a scratch file so the assembly pipeline can be exercised and kept
 * green as classes are added, without touching the legacy root index.php.
 *
 * Usage: php build.php
 *
 * Determinism contract: no wall-clock timestamps anywhere in the output.
 * Two consecutive runs against the same source tree and git HEAD must
 * produce byte-identical output:
 *   php build.php && cp build/preview.php /tmp/_a && \
 *   php build.php && diff /tmp/_a build/preview.php
 */

const EVDIR_BUILD_ROOT = __DIR__;
const EVDIR_SRC_DIR = EVDIR_BUILD_ROOT . '/src';
const EVDIR_OUT_DIR = EVDIR_BUILD_ROOT . '/build';
const EVDIR_OUT_FILE = EVDIR_OUT_DIR . '/preview.php';

/**
 * Explicit, dependency-ordered list of src/ class files to concatenate.
 *
 * Order matters: each file may only reference symbols defined earlier in
 * this list. New classes are added here as later chunks land; files not
 * yet created are skipped (with a warning), so this array can safely list
 * the whole eventual module set ahead of time — see
 * docs/plans/01-architecture.md §1.2/§2 for the intended final order.
 *
 * @var list<string>
 */
const EVDIR_CLASS_FILES = [
    'Enums.php',
    'Config.php',
    'View.php',
    'Path.php',
    'Csrf.php',
    'Auth.php',
    'IconRegistry.php',
    'Request.php',
    'Listing.php',
    'FileOps.php',
    'Upload.php',
    'Archive.php',
    'Thumbnail.php',
    'Dispatcher.php',
];

/**
 * Strip a source file's leading `<?php` opener and any
 * `declare(strict_types=1);` statement, so it can be concatenated into a
 * single shared PHP block. A single declare is hoisted to the very top of
 * the build output by the caller instead.
 */
function evdir_strip_php_artifacts(string $code): string
{
    // Remove the opening tag (only the very first one, only at the start).
    $code = preg_replace('/^<\?php\b/', '', $code, 1) ?? $code;

    // Remove any strict_types declaration wherever it appears in the file
    // (expected once, near the top).
    $code = preg_replace('/declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/', '', $code) ?? $code;

    return trim($code, "\n\r") . "\n";
}

/**
 * A short, stable build identifier: the current git short SHA if available,
 * otherwise a fixed placeholder. Deliberately NOT a wall-clock timestamp —
 * see the determinism contract in the file header.
 */
function evdir_build_stamp(): string
{
    $sha = @shell_exec('git -C ' . escapeshellarg(EVDIR_BUILD_ROOT) . ' rev-parse --short HEAD 2>/dev/null');
    $sha = is_string($sha) ? trim($sha) : '';

    return $sha !== '' ? $sha : 'no-git';
}

/**
 * Force LF line endings throughout, regardless of what the source files or
 * the platform used.
 */
function evdir_enforce_lf(string $content): string
{
    return str_replace("\r\n", "\n", str_replace("\r", "\n", $content));
}

function evdir_fail(string $message): never
{
    fwrite(STDERR, '[build.php] ERROR: ' . $message . PHP_EOL);
    exit(1);
}

function evdir_build(): void
{
    if (!is_dir(EVDIR_SRC_DIR)) {
        evdir_fail('src/ directory not found at ' . EVDIR_SRC_DIR);
    }

    $stamp = evdir_build_stamp();

    $banner = <<<PHP
        // =====================================================================
        // GENERATED FILE — DO NOT EDIT DIRECTLY.
        //
        // Produced by build.php from the src/ tree. To make changes, edit the
        // relevant file(s) under src/ and re-run `php build.php`.
        //
        // Source commit: {$stamp}
        //
        // This is a SCRATCH PREVIEW BUILD (build/preview.php), not the shipped
        // root index.php — see docs/plans/01-architecture.md §6 Chunk 9 for the
        // real cutover build.
        // =====================================================================

        PHP;

    $included = [];
    $skipped = [];
    $body = '';

    foreach (EVDIR_CLASS_FILES as $relativeFile) {
        $path = EVDIR_SRC_DIR . '/' . $relativeFile;

        if (!is_file($path)) {
            $skipped[] = $relativeFile;
            fwrite(STDERR, "[build.php] warning: skipping {$relativeFile} (not created yet)\n");
            continue;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            evdir_fail("could not read {$path}");
        }

        $included[] = $relativeFile;
        $body .= "// ----- src/{$relativeFile} -----\n";
        $body .= evdir_strip_php_artifacts($raw);
        $body .= "\n";
    }

    if ($included === []) {
        evdir_fail('no class files were found to build — expected at least Enums.php/Config.php/View.php in src/');
    }

    $output = "<?php\n\ndeclare(strict_types=1);\n\n" . $banner . "\n" . $body;
    $output = evdir_enforce_lf($output);

    if (!is_dir(EVDIR_OUT_DIR) && !mkdir(EVDIR_OUT_DIR, 0755, true) && !is_dir(EVDIR_OUT_DIR)) {
        evdir_fail('could not create output directory ' . EVDIR_OUT_DIR);
    }

    if (file_put_contents(EVDIR_OUT_FILE, $output) === false) {
        evdir_fail('could not write ' . EVDIR_OUT_FILE);
    }

    // Fail loudly on any lint error rather than shipping broken output.
    $lintOutput = [];
    $lintExit = 0;
    exec('php -l ' . escapeshellarg(EVDIR_OUT_FILE) . ' 2>&1', $lintOutput, $lintExit);

    if ($lintExit !== 0) {
        fwrite(STDERR, "[build.php] ERROR: build output failed php -l:\n" . implode("\n", $lintOutput) . "\n");
        exit(1);
    }

    fwrite(STDOUT, sprintf(
        "[build.php] OK — wrote %s (%d bytes)\n  included: %s\n  skipped:  %s\n  source commit: %s\n",
        EVDIR_OUT_FILE,
        strlen($output),
        $included === [] ? '(none)' : implode(', ', $included),
        $skipped === [] ? '(none)' : implode(', ', $skipped),
        $stamp,
    ));
}

evdir_build();
