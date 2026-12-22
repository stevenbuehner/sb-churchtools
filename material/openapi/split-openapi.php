#!/usr/bin/env php
<?php

declare(strict_types=1);

const METHODS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'trace'];

function usage(): void
{
    fwrite(STDERR, "Usage: php material/openapi/split-openapi.php [--input=...] [--config=...] [--out=...] [--strict]\n");
}

function parseArgs(array $argv): array
{
    $opts = [
        'input' => __DIR__ . '/openapi.json',
        'config' => __DIR__ . '/split-packages.json',
        'out' => dirname(__DIR__, 2) . '/build-splits',
        'strict' => false,
    ];

    foreach ($argv as $arg) {
        if ($arg === '--strict') {
            $opts['strict'] = true;
            continue;
        }
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $parts = explode('=', $arg, 2);
        if (count($parts) !== 2) {
            usage();
            exit(2);
        }
        $key = ltrim($parts[0], '-');
        if (array_key_exists($key, $opts)) {
            $opts[$key] = $parts[1];
        }
    }

    return $opts;
}

function extractFirstJsonObject(string $content): string
{
    $len = strlen($content);
    $start = strpos($content, '{');
    if ($start === false) {
        throw new RuntimeException('Kein JSON-Objekt gefunden.');
    }

    $depth = 0;
    $inString = false;
    $escaped = false;

    for ($i = $start; $i < $len; $i++) {
        $ch = $content[$i];

        if ($inString) {
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($ch === '\\') {
                $escaped = true;
                continue;
            }
            if ($ch === '"') {
                $inString = false;
            }
            continue;
        }

        if ($ch === '"') {
            $inString = true;
            continue;
        }
        if ($ch === '{') {
            $depth++;
            continue;
        }
        if ($ch === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($content, $start, $i - $start + 1);
            }
        }
    }

    throw new RuntimeException('JSON-Objekt konnte nicht vollständig extrahiert werden.');
}

function jsonDecode(string $json, string $context): array
{
    $data = json_decode($json, true);
    if (!is_array($data)) {
        throw new RuntimeException($context . ': ' . json_last_error_msg());
    }
    return $data;
}

function pathPrefixScore(string $path, array $prefixes): int
{
    $score = 0;
    foreach ($prefixes as $prefix) {
        if ($prefix !== '' && str_starts_with($path, $prefix)) {
            $score = max($score, strlen($prefix));
        }
    }
    return $score;
}

function assignPackage(string $path, array $tags, array $packages, string $defaultPackage): array
{
    $bestPrefixPackage = null;
    $bestPrefixScore = 0;

    foreach ($packages as $package) {
        $prefixScore = pathPrefixScore($path, $package['pathPrefixes'] ?? []);
        if ($prefixScore > $bestPrefixScore) {
            $bestPrefixScore = $prefixScore;
            $bestPrefixPackage = $package['name'] ?? null;
        }
    }

    if (is_string($bestPrefixPackage) && $bestPrefixScore > 0) {
        return [$bestPrefixPackage, 'pathPrefix'];
    }

    foreach ($packages as $package) {
        $tagMatch = count(array_intersect($tags, $package['tags'] ?? [])) > 0;
        if ($tagMatch) {
            return [$package['name'] ?? $defaultPackage, 'tag'];
        }
    }

    return [$defaultPackage, 'default'];
}

function writeJson(string $path, array $data): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("Konnte Verzeichnis nicht erstellen: {$dir}");
    }
    $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        throw new RuntimeException("JSON Encoding fehlgeschlagen für {$path}");
    }
    file_put_contents($path, $encoded . PHP_EOL);
}

function collectRefs(mixed $node, stdClass $schemas, array &$refs): void
{
    if ($node instanceof stdClass) {
        foreach (['$ref', '$dynamicRef'] as $keyword) {
            $ref = $node->{$keyword} ?? null;
            if (is_string($ref) && str_starts_with($ref, '#')) {
                $refs[$ref] = true;
            }
        }
        foreach (($node->discriminator->mapping ?? []) as $target) {
            if (!is_string($target)) {
                continue;
            }
            if (property_exists($schemas, $target)) {
                $target = '#/components/schemas/' . rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $target));
            }
            if (str_starts_with($target, '#')) {
                $refs[$target] = true;
            }
        }
    }
    if (is_array($node) || $node instanceof stdClass) {
        foreach ($node as $child) {
            collectRefs($child, $schemas, $refs);
        }
    }
}

function localPointer(string $ref): ?array
{
    $fragment = rawurldecode(substr($ref, 1));
    if (!str_starts_with($fragment, '/')) {
        return null;
    }
    return array_map(
        static fn (string $token): string => str_replace(['~1', '~0'], ['/', '~'], $token),
        explode('/', substr($fragment, 1)),
    );
}

function resolvePointer(mixed $node, array $tokens, string $ref, string $package): mixed
{
    foreach ($tokens as $token) {
        if ($node instanceof stdClass && property_exists($node, $token)) {
            $node = $node->{$token};
        } elseif (is_array($node) && preg_match('/^(0|[1-9][0-9]*)$/D', $token) && array_key_exists($token, $node)) {
            $node = $node[$token];
        } else {
            throw new RuntimeException("Split {$package}: Referenzziel fehlt: {$ref}");
        }
    }
    return $node;
}

function collectSecuritySchemes(array $specSecurity, stdClass $paths): array
{
    $names = [];
    foreach ($specSecurity as $secReq) {
        if (!$secReq instanceof stdClass) {
            continue;
        }
        foreach ($secReq as $scheme => $_scopes) {
            if (is_string($scheme) && $scheme !== '') {
                $names[$scheme] = true;
            }
        }
    }
    foreach ($paths as $pathItem) {
        foreach ($pathItem as $method => $operation) {
            if (!in_array(strtolower((string) $method), METHODS, true) || !$operation instanceof stdClass) {
                continue;
            }
            foreach (($operation->security ?? []) as $secReq) {
                if (!$secReq instanceof stdClass) {
                    continue;
                }
                foreach ($secReq as $scheme => $_scopes) {
                    if (is_string($scheme) && $scheme !== '') {
                        $names[$scheme] = true;
                    }
                }
            }
        }
    }
    return array_keys($names);
}

function buildPrunedComponents(stdClass $fullComponents, stdClass $split, string $package): stdClass
{
    $schemas = $fullComponents->schemas ?? new stdClass();
    $refs = [];
    collectRefs($split, $schemas, $refs);
    foreach (collectSecuritySchemes($split->security ?? [], $split->paths) as $scheme) {
        $ref = '#/components/securitySchemes/' . rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $scheme));
        $refs[$ref] = true;
    }

    $result = new stdClass();
    $queue = array_keys($refs);
    for ($index = 0; $index < count($queue); $index++) {
        $ref = $queue[$index];
        $tokens = localPointer($ref);
        if ($tokens === null) {
            continue;
        }
        if ($tokens[0] !== 'components') {
            resolvePointer($split, $tokens, $ref, $package);
            continue;
        }
        if (count($tokens) < 3) {
            throw new RuntimeException("Split {$package}: Referenz ohne Komponentenname: {$ref}");
        }
        [, $section, $name] = $tokens;
        $component = resolvePointer($fullComponents, [$section, $name], $ref, $package);
        resolvePointer($component, array_slice($tokens, 3), $ref, $package);
        $result->{$section} ??= new stdClass();
        if (property_exists($result->{$section}, $name)) {
            continue;
        }
        $result->{$section}->{$name} = $component;
        $innerRefs = [];
        collectRefs($component, $schemas, $innerRefs);
        foreach (array_diff_key($innerRefs, $refs) as $innerRef => $_) {
            $refs[$innerRef] = true;
            $queue[] = $innerRef;
        }
    }

    return $result;
}

$opts = parseArgs(array_slice($argv, 1));

$inputRaw = file_get_contents($opts['input']);
if ($inputRaw === false) {
    throw new RuntimeException("Konnte Input nicht lesen: {$opts['input']}");
}

$configRaw = file_get_contents($opts['config']);
if ($configRaw === false) {
    throw new RuntimeException("Konnte Config nicht lesen: {$opts['config']}");
}

$config = jsonDecode($configRaw, 'Config ungültig');
$defaultPackage = $config['defaultPackage'] ?? 'churchtools-core';
$packages = $config['packages'] ?? [];

// Preserve the distinction between empty JSON objects and arrays in the split output.
try {
    $spec = json_decode($inputRaw, flags: JSON_THROW_ON_ERROR);
} catch (JsonException) {
    $spec = json_decode(extractFirstJsonObject($inputRaw), flags: JSON_THROW_ON_ERROR);
}
unset($inputRaw);

if (!$spec instanceof stdClass
    || !is_string($spec->openapi ?? null)
    || !($spec->info ?? null) instanceof stdClass
    || !($spec->paths ?? null) instanceof stdClass
    || (property_exists($spec, 'components') && !$spec->components instanceof stdClass)
) {
    throw new RuntimeException('OpenAPI Spec muss openapi, info und paths sowie optional components enthalten.');
}
$fullComponents = $spec->components ?? new stdClass();
unset($spec->components);

$packageSpecs = [];
$summary = [
    'generatedAt' => date(DATE_ATOM),
    'input' => realpath($opts['input']) ?: $opts['input'],
    'config' => realpath($opts['config']) ?: $opts['config'],
    'pathCount' => count((array) $spec->paths),
    'operationCount' => 0,
    'packages' => [],
    'unmappedPaths' => [],
];

foreach ($spec->paths as $path => $pathItem) {
    if (!$pathItem instanceof stdClass) {
        throw new RuntimeException("OpenAPI Path Item muss ein Objekt sein: {$path}");
    }
    $opTags = [];
    foreach ($pathItem as $method => $operation) {
        if (!in_array(strtolower((string) $method), METHODS, true) || !$operation instanceof stdClass) {
            continue;
        }
        $summary['operationCount']++;
        foreach (($operation->tags ?? []) as $tag) {
            if (is_string($tag) && $tag !== '') {
                $opTags[$tag] = true;
            }
        }
    }

    $tags = array_keys($opTags);
    [$pkgName, $reason] = assignPackage($path, $tags, $packages, $defaultPackage);
    if (!isset($packageSpecs[$pkgName])) {
        $packageSpecs[$pkgName] = clone $spec;
        $packageSpecs[$pkgName]->paths = new stdClass();
    }
    $packageSpecs[$pkgName]->paths->{$path} = $pathItem;

    if ($reason === 'default') {
        $summary['unmappedPaths'][] = $path;
    }
}

foreach ($packageSpecs as $pkgName => $pkgSpec) {
    $pkgSpec->components = buildPrunedComponents($fullComponents, $pkgSpec, $pkgName);
}

foreach ($packageSpecs as $pkgName => $pkgSpec) {
    $outputPath = rtrim($opts['out'], '/') . "/{$pkgName}/openapi.json";
    writeJson($outputPath, (array) $pkgSpec);
    $summary['packages'][$pkgName] = [
        'pathCount' => count((array) $pkgSpec->paths),
    ];
}

ksort($summary['packages']);
sort($summary['unmappedPaths']);

$reportPath = rtrim($opts['out'], '/') . '/split-report.json';
$previousReport = null;
if (file_exists($reportPath)) {
    $previousRaw = file_get_contents($reportPath);
    if (is_string($previousRaw) && $previousRaw !== '') {
        $decoded = json_decode($previousRaw, true);
        if (is_array($decoded)) {
            $previousReport = $decoded;
        }
    }
}

$summary['changes'] = [
    'newUnmappedCount' => count($summary['unmappedPaths']),
    'hadPreviousReport' => $previousReport !== null,
];

if (is_array($previousReport)) {
    $prevUnmapped = $previousReport['unmappedPaths'] ?? [];
    $summary['changes']['unmappedAdded'] = array_values(array_diff($summary['unmappedPaths'], $prevUnmapped));
    $summary['changes']['unmappedRemoved'] = array_values(array_diff($prevUnmapped, $summary['unmappedPaths']));
}

writeJson($reportPath, $summary);

echo "Split abgeschlossen: {$summary['operationCount']} Operationen, " . count($summary['packages']) . " Pakete.\n";
echo "Report: {$reportPath}\n";
echo "Unmapped Paths: " . count($summary['unmappedPaths']) . "\n";

if ($opts['strict'] && count($summary['unmappedPaths']) > 0) {
    fwrite(STDERR, "Strict mode: Unmapped Paths gefunden.\n");
    exit(1);
}
