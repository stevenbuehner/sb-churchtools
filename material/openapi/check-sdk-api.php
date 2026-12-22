#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/sdk-layout.php';

if ($argc !== 7) {
    fwrite(STDERR, "Usage: check-sdk-api.php RELEASE-API SDK-API RELEASE-NAMES SDK-NAMES RELEASE-TAG SDK-VERSION\n");
    exit(2);
}

[, $releaseApiPath, $currentApiPath, $releaseNamesPath, $currentNamesPath, $tag, $version] = $argv;
$release = sdkReadJson($releaseApiPath);
$current = sdkReadJson($currentApiPath);
if (($release->format ?? null) !== 1 || ($current->format ?? null) !== 1
    || !isset($release->classes, $current->classes, $release->operations, $current->operations)
) {
    throw new RuntimeException('Unsupported PHP API inventory format.');
}

$releaseNames = sdkReadJson($releaseNamesPath);
$currentNames = sdkReadJson($currentNamesPath);
$registryChanges = [];
foreach (['apiTags', 'operations', 'fields', 'models'] as $group) {
    if (!isset($releaseNames->{$group}, $currentNames->{$group})) {
        throw new RuntimeException("Name registry missing {$group}");
    }
    foreach ($releaseNames->{$group} as $key => $name) {
        if (($currentNames->{$group}->{$key} ?? null) !== $name) {
            $registryChanges[] = "{$group} {$key}: reserved name {$name} changed or removed";
        }
    }
}
foreach ($releaseNames->pathOrder ?? [] as $path => $position) {
    if (($currentNames->pathOrder->{$path} ?? null) !== $position) {
        $registryChanges[] = "pathOrder {$path}: the locked code generation order changed";
    }
}

$breaks = [];
foreach ($release->operations as $route => $operation) {
    if (!isset($current->operations->{$route}) || $current->operations->{$route} != $operation) {
        $breaks[] = "HTTP operation changed or removed: {$route}";
    }
}
foreach ($release->classes as $class => $before) {
    $after = $current->classes->{$class} ?? null;
    if ($after === null) {
        $breaks[] = "Public PHP type removed: {$class}";
        continue;
    }
    if ($after->package !== $before->package || $after->declaration !== $before->declaration
        || array_diff($before->imports, $after->imports) !== []
    ) {
        $breaks[] = "Public PHP type changed: {$class}";
    }
    foreach ($before->members as $member => $signature) {
        if (($after->members->{$member} ?? null) !== $signature) {
            $breaks[] = "Public PHP member changed or removed: {$class} {$member}";
        }
    }
    foreach ($after->members as $member => $signature) {
        if (str_starts_with($member, 'method:') && !isset($before->members->{$member})
            && ($before->kind === 'interface' || str_contains($signature, 'abstract '))
        ) {
            $breaks[] = "New required PHP method: {$class} {$member}";
        }
    }
}

if ($registryChanges !== []) {
    fwrite(STDERR, "Published PHP names must stay reserved:\n" . implode("\n", $registryChanges) . "\n");
}
if ($breaks !== []) {
    fwrite(STDERR, "PHP API changes against {$tag}:\n" . implode("\n", $breaks) . "\n");
}
if ($registryChanges !== []) {
    exit(1);
}
if ($breaks === []) {
    echo "PHP API compatible with {$tag}.\n";
    exit(0);
}

if (preg_match('/^v?([0-9]+)\.[0-9]+\.[0-9]+$/D', $tag, $previous)
    && preg_match('/^([0-9]+)\.[0-9]+\.[0-9]+(?:-(?:alpha|beta|RC)\.?[0-9]+)?$/D', $version, $target)
    && (int) $target[1] > (int) $previous[1]
) {
    echo "The SDK major version increases from {$previous[1]} to {$target[1]}.\n";
    exit(0);
}
exit(1);
