<?php

declare(strict_types=1);

/**
 * Layer dependency checker.
 *
 * Makes ARCHITECTURE.md §7 executable rather than aspirational. An architecture
 * that is not enforced is a suggestion, and suggestions decay — usually around
 * month four, under deadline pressure.
 *
 * Parses every file under src/, extracts its namespace and its `use` imports,
 * and fails the build if any import crosses a forbidden boundary.
 *
 * Deliberately dependency-free so it runs in CI before `composer install` has
 * fetched anything, and so it can never itself be the reason a build breaks.
 *
 * Usage:  php bin/check-layers.php
 * Exit:   0 = clean, 1 = violations found
 *
 * @package AutoWashManager
 */

const ROOT_NAMESPACE = 'AutoWashManager\\';

/**
 * Layers, in the order they are matched. The first prefix that matches a file's
 * namespace determines its layer.
 *
 * @var array<string, string>
 */
const LAYERS = [
    'Domain'         => 'Domain',
    'Application'    => 'Application',
    'Infrastructure' => 'Infrastructure',
    'Database'       => 'Database',
    'Admin'          => 'Presentation',
    'Frontend'       => 'Presentation',
    'Rest'           => 'Presentation',
    'Core'           => 'Core',
];

/**
 * Namespace segments each layer is forbidden from importing.
 *
 * @var array<string, list<string>>
 */
const FORBIDDEN = [
    // The most important rule in the codebase. Domain must remain portable and
    // unit-testable with WordPress unloaded.
    'Domain' => ['Application', 'Infrastructure', 'Database', 'Admin', 'Frontend', 'Rest', 'Core'],

    // Application depends on Domain abstractions; concretes arrive via the
    // container at the composition root.
    'Application' => ['Infrastructure', 'Database', 'Admin', 'Frontend', 'Rest'],

    // Infrastructure implements Domain interfaces. It has no business knowing
    // how anything is displayed.
    'Infrastructure' => ['Admin', 'Frontend', 'Rest', 'Application'],

    // Persistence mechanics must not reach into presentation.
    'Database' => ['Admin', 'Frontend', 'Rest', 'Application'],

    // Presentation talks to Application and receives DTOs. Reaching past it into
    // Infrastructure or Database bypasses every business rule.
    'Presentation' => ['Infrastructure', 'Database'],

    // Core is the innermost shared layer and depends on nothing internal
    // (ADR-014), with one documented exception (ADR-017): the event-dispatch
    // plumbing in Core\Event may reference the Domain event contract in
    // Domain\Shared\Event, because a dispatcher of domain events must know the
    // domain event shape, and that is a correct inward (outer→inner) dependency.
    // The exception is expressed as an allow-list below, not by removing 'Domain'
    // here, so Core remains forbidden from every Domain aggregate.
    'Core' => ['Domain', 'Application', 'Infrastructure', 'Database', 'Admin', 'Frontend', 'Rest'],
];

/**
 * Narrow, per-layer allow-list that overrides FORBIDDEN.
 *
 * Each entry permits an importing layer to reference a specific namespace prefix
 * that its coarse layer rule would otherwise forbid. Kept tiny and explicit: an
 * allowance is an architectural decision and must trace to an ADR.
 *
 * @var array<string, list<string>>
 */
const ALLOWED_EXCEPTIONS = [
    // ADR-017: Core's event dispatcher depends inward on the Domain event
    // contract. Only the shared-kernel event namespace — never an aggregate.
    'Core' => [ROOT_NAMESPACE . 'Domain\\Shared\\Event\\'],
];

/**
 * WordPress and PHP symbols that Domain must never reference, checked by
 * pattern because they are global functions rather than imports.
 *
 * @var list<string>
 */
const DOMAIN_FORBIDDEN_PATTERNS = [
    '\bwpdb\b',
    '\badd_action\s*\(',
    '\badd_filter\s*\(',
    '\bdo_action\s*\(',
    '\bapply_filters\s*\(',
    '\bget_option\s*\(',
    '\bupdate_option\s*\(',
    '\bget_post\w*\s*\(',
    '\bwp_\w+\s*\(',
    '\$_(GET|POST|REQUEST|COOKIE|SERVER|FILES)\b',
];

/**
 * Files exempt from layer rules.
 *
 * Service providers and the Plugin class form the composition root: wiring an
 * interface to its implementation necessarily means naming both. This is the
 * one place that is allowed to, and confining it here is precisely what keeps
 * every other file clean.
 *
 * @var list<string>
 */
const EXEMPT_PATH_FRAGMENTS = [
    'src/Core/Provider/',
    'src/Core/Plugin.php',
];

$srcDir = dirname(__DIR__) . '/src';

if (!is_dir($srcDir)) {
    fwrite(STDERR, "No src/ directory found at {$srcDir}\n");
    exit(1);
}

$violations = [];
$checked    = 0;

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS)
);

/** @var SplFileInfo $fileInfo */
foreach ($iterator as $fileInfo) {
    if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
        continue;
    }

    $path = str_replace('\\', '/', $fileInfo->getPathname());

    if (isExempt($path)) {
        continue;
    }

    $source = file_get_contents($fileInfo->getPathname());

    if (false === $source) {
        continue;
    }

    ++$checked;

    $namespace = extractNamespace($source);

    if (null === $namespace) {
        continue;
    }

    $layer = layerFor($namespace);

    if (null === $layer) {
        continue;
    }

    $relative = relativePath($path);

    foreach (extractImports($source) as $import) {
        $violation = checkImport($layer, $import);

        if (null !== $violation) {
            $violations[] = sprintf(
                '%s' . PHP_EOL . '    [%s] imports %s' . PHP_EOL . '    %s',
                $relative,
                $layer,
                $import,
                $violation
            );
        }
    }

    if ($layer === 'Domain') {
        foreach (findFrameworkLeaks($source) as $leak) {
            $violations[] = sprintf(
                '%s' . PHP_EOL . '    [Domain] references "%s"' . PHP_EOL
                . '    Domain must contain no framework code — it has to run with WordPress unloaded.',
                $relative,
                $leak
            );
        }
    }
}

report($violations, $checked);

/**
 * Determines whether a path is exempt from checking.
 */
function isExempt(string $path): bool
{
    foreach (EXEMPT_PATH_FRAGMENTS as $fragment) {
        if (str_contains($path, $fragment)) {
            return true;
        }
    }

    return false;
}

/**
 * Extracts the declared namespace, if any.
 */
function extractNamespace(string $source): ?string
{
    if (preg_match('/^namespace\s+([^;]+);/m', $source, $matches) === 1) {
        return trim($matches[1]);
    }

    return null;
}

/**
 * Extracts imported class names belonging to this plugin.
 *
 * @return list<string>
 */
function extractImports(string $source): array
{
    if (preg_match_all('/^use\s+(?:function\s+|const\s+)?([^;\s]+)/m', $source, $matches) === 0) {
        return [];
    }

    return array_values(
        array_filter(
            array_map('trim', $matches[1]),
            static fn (string $import): bool => str_starts_with($import, ROOT_NAMESPACE)
        )
    );
}

/**
 * Maps a namespace to its architectural layer.
 */
function layerFor(string $namespace): ?string
{
    if (!str_starts_with($namespace, ROOT_NAMESPACE)) {
        return null;
    }

    $remainder = substr($namespace, strlen(ROOT_NAMESPACE));
    $segment   = explode('\\', $remainder)[0] ?? '';

    return LAYERS[$segment] ?? null;
}

/**
 * Checks one import against the rules for its importing layer.
 *
 * @return string|null Explanation when forbidden, null when allowed.
 */
function checkImport(string $layer, string $import): ?string
{
    $targetSegment = explode('\\', substr($import, strlen(ROOT_NAMESPACE)))[0] ?? '';

    if (!isset(FORBIDDEN[$layer])) {
        return null;
    }

    if (!in_array($targetSegment, FORBIDDEN[$layer], true)) {
        return null;
    }

    // A documented, ADR-backed exception can permit an otherwise-forbidden import.
    foreach (ALLOWED_EXCEPTIONS[$layer] ?? [] as $allowedPrefix) {
        if (str_starts_with($import, $allowedPrefix)) {
            return null;
        }
    }

    return match ($layer) {
        'Domain' => 'Domain must depend on nothing. Move the abstraction into Domain and inject the implementation.',
        'Application' => 'Application depends on interfaces only; the container supplies the concrete type.',
        'Infrastructure' => 'Infrastructure implements Domain contracts and must not reach into presentation.',
        'Database' => 'Persistence mechanics must not depend on presentation or use cases.',
        'Presentation' => 'Presentation must call an Application service, not reach past it into persistence.',
        'Core' => 'Core is the innermost layer and may depend on nothing internal. '
            . 'Declare a contract in Core and let the outer layer implement it.',
        default => 'Forbidden dependency (see ARCHITECTURE.md section 7).',
    };
}

/**
 * Finds framework references inside Domain code.
 *
 * @return list<string>
 */
function findFrameworkLeaks(string $source): array
{
    $stripped = stripCommentsAndStrings($source);
    $found    = [];

    foreach (DOMAIN_FORBIDDEN_PATTERNS as $pattern) {
        if (preg_match('/' . $pattern . '/i', $stripped, $matches) === 1) {
            $found[] = trim($matches[0]);
        }
    }

    return array_values(array_unique($found));
}

/**
 * Removes comments and string literals so documentation examples and messages
 * do not register as violations.
 */
function stripCommentsAndStrings(string $source): string
{
    $result = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING], true)) {
                continue;
            }

            $result .= $token[1];

            continue;
        }

        $result .= $token;
    }

    return $result;
}

function relativePath(string $path): string
{
    $root = str_replace('\\', '/', dirname(__DIR__)) . '/';

    return str_replace($root, '', $path);
}

/**
 * @param list<string> $violations
 */
function report(array $violations, int $checked): void
{
    if ($violations === []) {
        fwrite(STDOUT, sprintf(
            "Architecture check passed — %d files, no forbidden dependencies.%s",
            $checked,
            PHP_EOL
        ));

        exit(0);
    }

    fwrite(STDERR, PHP_EOL . 'ARCHITECTURE VIOLATIONS' . PHP_EOL);
    fwrite(STDERR, str_repeat('=', 72) . PHP_EOL . PHP_EOL);

    foreach ($violations as $violation) {
        fwrite(STDERR, $violation . PHP_EOL . PHP_EOL);
    }

    fwrite(STDERR, sprintf(
        '%d violation(s) across %d files. See ARCHITECTURE.md section 7.%s',
        count($violations),
        $checked,
        PHP_EOL
    ));

    exit(1);
}
