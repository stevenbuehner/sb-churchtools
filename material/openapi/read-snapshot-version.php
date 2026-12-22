#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/sdk-layout.php';

if ($argc !== 3) {
    fwrite(STDERR, "Usage: read-snapshot-version.php OPENAPI SNAPSHOT-VERSION\n");
    exit(2);
}

$metadata = sdkReadJson($argv[2]);
if (!is_string($metadata->version ?? null)
    || !preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\z/', $metadata->version)
    || !is_string($metadata->build ?? null) || $metadata->build === ''
    || !is_string($metadata->sha256 ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $metadata->sha256)
) {
    throw new RuntimeException('Invalid OpenAPI snapshot version metadata.');
}
if (hash_file('sha256', $argv[1]) !== $metadata->sha256) {
    throw new RuntimeException('OpenAPI snapshot differs from its version metadata. Import the specification and version together.');
}

echo $metadata->version, PHP_EOL;
