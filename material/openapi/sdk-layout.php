<?php

declare(strict_types=1);

const SDK_HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];
const SDK_COMMON = 'churchtools-common';

function sdkIdentifier(string $value): string
{
    $words = preg_replace('/[^a-zA-Z0-9]+/', ' ', $value);
    return str_replace(' ', '', ucwords(trim($words)));
}

function sdkReadJson(string $path): stdClass
{
    $json = file_get_contents($path);
    if ($json === false) {
        throw new RuntimeException("Cannot read {$path}");
    }
    $value = json_decode($json, flags: JSON_THROW_ON_ERROR);
    if (!$value instanceof stdClass) {
        throw new RuntimeException("Expected a JSON object in {$path}");
    }
    return $value;
}

function sdkFieldNames(mixed $node, array &$names): void
{
    if ($node instanceof stdClass) {
        if (($node->properties ?? null) instanceof stdClass) {
            foreach ($node->properties as $field => $_) {
                $names[$field] = true;
            }
        }
        if (is_string($node->in ?? null) && is_string($node->name ?? null)) {
            $names[$node->name] = true;
        }
    }
    if ($node instanceof stdClass || is_array($node)) {
        foreach ($node as $child) {
            sdkFieldNames($child, $names);
        }
    }
}

function sdkReservedNames(stdClass $registry, array $suffixes = ['']): array
{
    $used = [];
    foreach ($registry as $key => $name) {
        if (!is_string($name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
            throw new RuntimeException("Invalid locked PHP name for {$key}");
        }
        foreach ($suffixes as $suffix) {
            $symbol = strtolower($name . $suffix);
            if (isset($used[$symbol])) {
                throw new RuntimeException("Colliding locked PHP name: {$symbol}");
            }
            $used[$symbol] = true;
        }
    }
    return $used;
}

function sdkAllocateName(stdClass $registry, array &$used, string $key, string $base, array $suffixes = ['']): string
{
    if (isset($registry->{$key})) {
        return $registry->{$key};
    }
    $name = $base;
    for ($index = 2; ; $index++) {
        $family = array_fill_keys(array_map(static fn ($suffix) => strtolower($name . $suffix), $suffixes), true);
        if (array_intersect_key($family, $used) === []) {
            $used += $family;
            return $registry->{$key} = $name;
        }
        $name = $base . $index;
    }
}

function sdkFieldMappings(stdClass $spec, stdClass $registry): stdClass
{
    $fields = [];
    sdkFieldNames($spec, $fields);
    ksort($fields, SORT_STRING);
    $used = sdkReservedNames($registry);
    $mappings = new stdClass();
    foreach (array_keys($fields) as $field) {
        $field = (string) $field;
        $mappings->{$field} = sdkAllocateName($registry, $used, $field, 'field' . (sdkIdentifier($field) ?: 'Value'));
    }
    return $mappings;
}

function sdkOrderPaths(stdClass $paths, stdClass $registry): stdClass
{
    $allocated = [];
    foreach ($registry as $path => $position) {
        if (!is_int($position) || $position < 1 || isset($allocated[$position])) {
            throw new RuntimeException("Invalid locked code generation order for {$path}");
        }
        $allocated[$position] = true;
    }

    $next = max([0, ...array_keys($allocated)]) + 1;
    $ordered = (array) $paths;
    foreach ($ordered as $path => $_) {
        $registry->{$path} ??= $next++;
    }
    // OpenAPI Generator keeps the first matching inline schema. Visit new paths last.
    uksort($ordered, static fn (string $a, string $b): int => $registry->{$a} <=> $registry->{$b});
    return (object) $ordered;
}

function sdkPlan(string $splits, stdClass $report, array $packages, stdClass $names): array
{
    $combined = null;
    $routes = [];
    $apiOwners = [];
    $usedTags = sdkReservedNames($names->apiTags);
    foreach ($packages as $package) {
        $owner = $package->name;
        if ($owner === SDK_COMMON) {
            throw new RuntimeException("Reserved shared package name: {$owner}");
        }
        if (!isset($report->packages->{$owner})) {
            throw new RuntimeException("Missing split for {$owner}");
        }
        $tag = sdkAllocateName($names->apiTags, $usedTags, $owner,
            sdkIdentifier(preg_replace('/^churchtools-/', '', $owner)) ?: 'Domain');
        $api = $tag . 'Api.php';
        if (isset($apiOwners[strtolower($api)])) {
            throw new RuntimeException("Package API names collide: {$owner}");
        }
        $apiOwners[strtolower($api)] = $owner;

        $split = sdkReadJson("{$splits}/{$owner}/openapi.json");
        if ($combined === null) {
            $combined = clone $split;
            $combined->paths = new stdClass();
            $combined->components = new stdClass();
            $combined->tags = [];
        }
        $combined->tags[] = (object) ['name' => $tag];
        foreach ($split->components ?? [] as $section => $entries) {
            $combined->components->{$section} ??= new stdClass();
            foreach ($entries as $key => $value) {
                $existing = $combined->components->{$section}->{$key} ?? null;
                if ($existing !== null && $existing != $value) {
                    throw new RuntimeException("Conflicting component: {$section}/{$key}");
                }
                $combined->components->{$section}->{$key} = $value;
            }
        }
        foreach ($split->paths as $path => $item) {
            if (isset($combined->paths->{$path})) {
                throw new RuntimeException("Multiple package owners for {$path}");
            }
            $combined->paths->{$path} = $item;
            foreach (SDK_HTTP_METHODS as $method) {
                $operation = $item->{$method} ?? null;
                if ($operation === null || ($operation->{'x-internal'} ?? false) === true) {
                    unset($item->{$method});
                    continue;
                }
                $operation->tags = [$tag];
                $routes[strtoupper($method) . " {$path}"] = [$operation, $owner];
            }
        }
    }

    if ($combined === null || $routes === []) {
        throw new RuntimeException('No public SDK operations selected.');
    }
    $names->pathOrder ??= new stdClass();
    $combined->paths = sdkOrderPaths($combined->paths, $names->pathOrder);
    ksort($routes, SORT_STRING);
    $suffixes = ['', 'Request', 'WithHttpInfo', 'Async', 'AsyncWithHttpInfo'];
    $used = sdkReservedNames($names->operations, $suffixes);
    $expected = [];
    foreach ($routes as $route => [$operation, $owner]) {
        [$verb, $path] = explode(' ', $route, 2);
        $base = 'call' . sdkIdentifier(strtolower($verb) . ' ' . $path);
        $operation->operationId = sdkAllocateName($names->operations, $used, $route, $base, $suffixes);
        $expected[$route] = $owner;
    }
    return [$combined, $expected, $apiOwners];
}

function sdkSources(string $directory, array $apiOwners, array $expected, stdClass $operationNames): array
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    $sources = [];
    $owners = [];
    $actual = [];
    $seenPaths = [];
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($directory) + 1);
        $pathKey = strtolower($relative);
        if (isset($seenPaths[$pathKey])) {
            throw new RuntimeException("Case-insensitive PHP file collision: {$relative}");
        }
        $seenPaths[$pathKey] = true;
        $owner = SDK_COMMON;
        $source = file_get_contents($file->getPathname());
        if (!is_string($source) || !preg_match('/^namespace ([^;]+);/m', $source, $namespace)
            || !preg_match('/^(?:(?:abstract|final) )?(?:class|interface|trait|enum) (\w+)/m', $source, $type)
        ) {
            throw new RuntimeException("Cannot identify generated PHP declaration: {$relative}");
        }
        if (str_starts_with($relative, 'Api/')) {
            $owner = $apiOwners[strtolower($file->getFilename())]
                ?? throw new RuntimeException("No owner for generated API: {$relative}");
            $methods = preg_split('/^    public function /m', $source);
            foreach ($methods as $body) {
                if (!preg_match('/^(call\w+)Request\(/i', $body, $operation)) {
                    continue;
                }
                if (!preg_match("/\\\$resourcePath = '([^']+)';/", $body, $path)
                    || !preg_match("/\\bnew Request\\(\\s*'([A-Z]+)'/", $body, $method)
                ) {
                    throw new RuntimeException("Cannot verify generated request in {$relative}");
                }
                $route = "{$method[1]} {$path[1]}";
                if (($operationNames->{$route} ?? null) !== $operation[1]) {
                    throw new RuntimeException("Generated PHP method differs from the name registry for {$route}");
                }
                if (isset($actual[$route])) {
                    throw new RuntimeException("Generated more than one request for {$route}");
                }
                $actual[$route] = $owner;
            }
        }
        $class = strtolower($namespace[1] . '\\' . $type[1]);
        if (isset($owners[$class])) {
            throw new RuntimeException("Duplicate generated PHP class: {$class}");
        }
        $owners[$class] = $owner;
        $sources[$owner][$relative] = $source;
    }
    ksort($actual, SORT_STRING);
    if ($actual !== $expected) {
        $difference = array_keys(array_diff_assoc($expected, $actual) + array_diff_assoc($actual, $expected));
        throw new RuntimeException('Unexpected request inventory: ' . implode(', ', array_slice($difference, 0, 10)));
    }
    return [$sources, $owners];
}

function sdkDependencies(array $sources, array $owners, string $namespace): array
{
    $dependencies = [];
    $prefix = preg_quote($namespace . '\\', '~');
    foreach ($sources as $package => $files) {
        $dependencies[$package] = [];
        foreach ($files as $relative => $code) {
            // Exclude the declaration and comments. Serialization tables use class names in strings.
            $code = preg_replace('/^namespace [^;]+;/m', '', $code);
            foreach (token_get_all($code) as $token) {
                if (!is_array($token) || !in_array($token[0], [
                    T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_CONSTANT_ENCAPSED_STRING,
                ], true)) {
                    continue;
                }
                preg_match_all('~' . $prefix . '(?:[A-Za-z_][A-Za-z0-9_]*\\\\)*[A-Za-z_][A-Za-z0-9_]*(?![\\\\A-Za-z0-9_])~i',
                    str_replace('\\\\', '\\', $token[1]), $matches);
                foreach ($matches[0] as $class) {
                    $owner = $owners[strtolower($class)]
                        ?? throw new RuntimeException("Unknown SDK class {$class} in {$relative}");
                    if ($owner !== $package) {
                        $dependencies[$package][$owner] = true;
                    }
                }
            }
        }
        // Public SDK packages are leaves. Models and support code must not import an API class.
        if (array_diff(array_keys($dependencies[$package]), [SDK_COMMON]) !== []
            || ($package === SDK_COMMON && $dependencies[$package] !== [])
        ) {
            throw new RuntimeException("Unexpected outgoing SDK dependency from {$package}");
        }
    }
    return $dependencies;
}
