<?php

declare(strict_types=1);

function sdkApiDeclaration(array $tokens): string
{
    // Keep literal default values intact while ignoring source formatting.
    return implode(' ', array_map(static fn (PhpToken $token): string => $token->text, $tokens));
}

function sdkApiContentTypes(array $tokens): array
{
    $entries = [];
    for ($index = 0; $index + 2 < count($tokens); $index++) {
        if (!$tokens[$index]->is(T_CONSTANT_ENCAPSED_STRING) || !$tokens[$index + 1]->is(T_DOUBLE_ARROW)) {
            continue;
        }
        $key = 'content-type:' . trim($tokens[$index]->text, "'\"");
        $values = [];
        for ($index += 3; isset($tokens[$index]) && !$tokens[$index]->is(']'); $index++) {
            $values[] = $tokens[$index];
        }
        if (!isset($tokens[$index])) {
            throw new RuntimeException("Cannot read generated {$key}");
        }
        $entries[$key] = sdkApiDeclaration($values);
    }
    return $entries;
}

function sdkApiMember(array $tokens, string $doc): array
{
    foreach ($tokens as $index => $token) {
        if ($token->is([T_PRIVATE, T_PROTECTED])) {
            return [];
        }
        if ($token->is([T_FUNCTION, T_CONST, T_CASE])) {
            $name = $tokens[$index + 1]->text;
            if ($name === '&') {
                $name = $tokens[$index + 2]->text;
            }
            $kind = match ($token->id) {
                T_FUNCTION => 'method',
                T_CONST => 'constant',
                T_CASE => 'case',
            };
            $signature = sdkApiDeclaration($tokens);
            // Compare existing rows, while allowing new endpoints to extend the table.
            if ($kind === 'constant' && $name === 'contentTypes') {
                return ['constant:contentTypes' => sdkApiDeclaration(array_slice($tokens, 0, $index + 2))]
                    + sdkApiContentTypes($tokens);
            }
            $types = [];
            if ($kind === 'method') {
                if (preg_match('/@return\s+(\S+)/', $doc, $return)) {
                    $types[] = 'return ' . $return[1];
                }
                preg_match_all('/@param[ \t]+([^\n]+?)[ \t]+(\$[A-Za-z_][A-Za-z0-9_]*)/', $doc, $params, PREG_SET_ORDER);
                foreach ($params as $param) {
                    $types[] = $param[2] . ' ' . trim($param[1]);
                }
            }
            return ["{$kind}:{$name}" => implode(' | ', [$signature, ...$types])];
        }
        if ($token->is(T_VARIABLE)) {
            return ['property:' . $token->text => sdkApiDeclaration($tokens)];
        }
    }
    return [];
}

function sdkApiClass(string $source): array
{
    $header = [];
    $member = [];
    $members = [];
    $doc = '';
    $depth = 0;
    $head = true;
    $kind = null;
    $name = null;
    $namespace = null;
    $imports = [];
    $beforeType = [];
    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is(T_DOC_COMMENT)) {
            if ($depth === 1) {
                $doc = $token->text;
            }
            continue;
        }
        if ($token->is([T_OPEN_TAG, T_WHITESPACE, T_COMMENT])) {
            continue;
        }
        if ($head) {
            if ($token->is('{')) {
                $declaration = sdkApiDeclaration($header);
                $head = false;
                $depth = 1;
                continue;
            }
            if ($token->is(';')) {
                $first = $beforeType[0] ?? null;
                if ($first?->is(T_NAMESPACE)) {
                    $namespace = $beforeType[1]->text;
                } elseif ($first?->is(T_USE)) {
                    $imports[] = sdkApiDeclaration($beforeType);
                }
                $beforeType = [];
                continue;
            }
            $beforeType[] = $token;
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $kind = strtolower($token->text);
                $header = $beforeType;
            } elseif ($kind !== null) {
                $name ??= $token->text;
                $header[] = $token;
            }
            continue;
        }
        if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
        } elseif ($token->is('}')) {
            if (--$depth === 0) {
                break;
            }
            continue;
        } elseif ($depth === 1 && !$token->is(';')) {
            $member[] = $token;
        }
        if (($depth === 2 && $token->is('{')) || ($depth === 1 && $token->is(';'))) {
            $members += sdkApiMember($member, $doc);
            $member = [];
            $doc = '';
        }
    }
    if ($namespace === null || $name === null || $kind === null || !isset($declaration)) {
        throw new RuntimeException('Cannot read public PHP declaration.');
    }
    sort($imports, SORT_STRING);
    ksort($members, SORT_STRING);
    return [$namespace . '\\' . $name, [
        'kind' => $kind,
        'declaration' => $declaration,
        'imports' => $imports,
        'members' => (object) $members,
    ]];
}

function sdkApiInventory(array $sources, array $composerNames, array $operations, stdClass $names): array
{
    $classes = [];
    foreach ($sources as $package => $files) {
        foreach ($files as $source) {
            [$name, $interface] = sdkApiClass($source);
            $classes[$name] = ['package' => $composerNames[$package], ...$interface];
        }
    }
    ksort($classes, SORT_STRING);
    foreach ($operations as $route => $owner) {
        $operations[$route] = ['package' => $composerNames[$owner], 'method' => $names->operations->{$route}];
    }
    return ['format' => 1, 'operations' => $operations, 'classes' => $classes];
}
