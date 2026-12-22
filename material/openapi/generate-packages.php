#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/sdk-layout.php';
require __DIR__ . '/sdk-api.php';

function parseArgs(array $argv): array
{
    $opts = [
        'input' => __DIR__ . '/openapi.json',
        'config' => __DIR__ . '/split-packages.json',
        'splits' => dirname(__DIR__, 2) . '/build-splits',
        'build' => dirname(__DIR__, 2) . '/build-packages',
        'build-tests' => dirname(__DIR__, 2) . '/build-tests',
        'build-docs' => dirname(__DIR__, 2) . '/build-docs',
        'templates' => __DIR__ . '/templates',
        'version' => 'dev-local',
        'strict' => false,
        'record-sdk' => false,
        'use-existing-splits' => false,
        'run-tests' => true,
    ];

    foreach ($argv as $arg) {
        if ($arg === '--record-sdk') {
            $opts['record-sdk'] = true;
            continue;
        }
        if ($arg === '--strict') {
            $opts['strict'] = true;
            continue;
        }
        if ($arg === '--use-existing-splits') {
            $opts['use-existing-splits'] = true;
            continue;
        }
        if ($arg === '--no-run-tests') {
            $opts['run-tests'] = false;
            continue;
        }
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $parts = explode('=', $arg, 2);
        if (count($parts) !== 2) {
            throw new InvalidArgumentException("Invalid option: {$arg}");
        }
        $key = ltrim($parts[0], '-');
        if (!is_string($opts[$key] ?? null)) {
            throw new InvalidArgumentException("Invalid option: {$key}");
        }
        $opts[$key] = $parts[1];
    }

    if (!preg_match('/\A(?:dev-[A-Za-z0-9][A-Za-z0-9.-]*|(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-(?:alpha|beta|RC)\.?[0-9]+)?)\z/', $opts['version'])) {
        throw new InvalidArgumentException('Use a Composer package version such as 1.2.3, 1.2.3-RC1 or dev-local.');
    }

    return $opts;
}

function run(string $command): void
{
    passthru($command, $code);
    if ($code !== 0) {
        throw new RuntimeException("Command failed ({$code}): {$command}");
    }
}

function writeJson(string $path, array|stdClass $data): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create directory: {$dir}");
    }
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException("Cannot encode JSON for {$path}");
    }
    if (file_put_contents($path, $json . PHP_EOL) === false) {
        throw new RuntimeException("Cannot write {$path}");
    }
}

function runPackageTestsIfPresent(string $packageDir): array
{
    $testsDir = $packageDir . '/test';
    if (!is_dir($testsDir)) {
        return ['status' => 'skipped', 'message' => null];
    }
    run('composer -d ' . escapeshellarg($packageDir) . ' install --no-interaction --no-progress');
    if (file_exists($packageDir . '/vendor/bin/phpunit')) {
        passthru('php -d memory_limit=512M '
            . escapeshellarg($packageDir . '/vendor/bin/phpunit')
            . ' -c ' . escapeshellarg($packageDir . '/phpunit.xml.dist'), $code);
        if ((int) $code !== 0) {
            return ['status' => 'warning', 'message' => basename($packageDir) . " (phpunit exit {$code})"];
        }
        return ['status' => 'passed', 'message' => null];
    }
    return ['status' => 'skipped', 'message' => null];
}

$opts = parseArgs(array_slice($argv, 1));
$memoryLimit = ini_parse_quantity(ini_get('memory_limit'));
if ($memoryLimit >= 0 && $memoryLimit < 512 * 1024 * 1024) {
    ini_set('memory_limit', '512M');
}
$jar = getenv('OPENAPI_GENERATOR_JAR');
if ($jar === false || !is_readable($jar)) {
    throw new RuntimeException('Set OPENAPI_GENERATOR_JAR to the OpenAPI Generator CLI JAR.');
}
$version = trim((string) file_get_contents(__DIR__ . '/generator-version.txt'));
exec('java -jar ' . escapeshellarg($jar) . ' version', $output, $status);
if ($status !== 0 || implode("\n", $output) !== $version) {
    throw new RuntimeException("OpenAPI Generator {$version} required.");
}

if (!$opts['use-existing-splits']) {
    run('php -d memory_limit=512M ' . escapeshellarg(__DIR__ . '/split-openapi.php')
        . ' --input=' . escapeshellarg($opts['input'])
        . ' --config=' . escapeshellarg($opts['config'])
        . ' --out=' . escapeshellarg($opts['splits'])
        . ($opts['strict'] ? ' --strict' : ''));
}
$report = sdkReadJson($opts['splits'] . '/split-report.json');
if ($opts['strict'] && $report->unmappedPaths !== []) {
    throw new RuntimeException('Strict mode: unmapped paths in split report.');
}
$packages = sdkReadJson($opts['config'])->packages;
$lockPath = __DIR__ . '/php-names.json';
$names = $opts['record-sdk'] && !is_file($lockPath)
    ? (object) ['apiTags' => new stdClass(), 'operations' => new stdClass(), 'fields' => new stdClass(), 'models' => new stdClass()]
    : sdkReadJson($lockPath);
$recordedNames = json_encode($names, JSON_THROW_ON_ERROR);
[$spec, $expected, $apiOwners] = sdkPlan($opts['splits'], $report, $packages, $names);

$workspace = sys_get_temp_dir() . '/churchtools-sdk-' . bin2hex(random_bytes(8));
if (!mkdir($workspace, 0700)) {
    throw new RuntimeException("Cannot create workspace: {$workspace}");
}
register_shutdown_function(static fn () => passthru('rm -rf ' . escapeshellarg($workspace)));

$config = sdkReadJson(__DIR__ . '/swagger.conf.json');
$config->artifactVersion = $opts['version'];
$config->nameMappings = sdkFieldMappings($spec, $names->fields);
$config->modelNameMappings = $names->models;
writeJson($workspace . '/sdk.json', $spec);
writeJson($workspace . '/config.json', $config);
unset($spec);

run('javac --release 21 -cp ' . escapeshellarg($jar) . ' -d ' . escapeshellarg($workspace)
    . ' ' . escapeshellarg(__DIR__ . '/codegen/GreenfieldPhpCodegen.java'));
$generated = $workspace . '/generated';
run('java ' . escapeshellarg('-Dchurchtools.modelNames=' . $workspace . '/models.json')
    . ' -cp ' . escapeshellarg($jar . PATH_SEPARATOR . $workspace)
    . ' org.openapitools.codegen.OpenAPIGenerator generate -g churchtools.GreenfieldPhpCodegen'
    . ' -i ' . escapeshellarg($workspace . '/sdk.json')
    . ' -o ' . escapeshellarg($generated)
    . ' -c ' . escapeshellarg($workspace . '/config.json')
    . ' -t ' . escapeshellarg($opts['templates'])
    . ' --skip-validate-spec');

$names->models = sdkReadJson($workspace . '/models.json');
foreach ($names as $key => $map) {
    $sorted = (array) $map;
    ksort($sorted, SORT_STRING);
    $names->{$key} = (object) $sorted;
}
if (!$opts['record-sdk'] && json_encode($names, JSON_THROW_ON_ERROR) !== $recordedNames) {
    throw new RuntimeException('New PHP names must be recorded. Run the SDK generator locally with --record-sdk --no-run-tests and commit the updated registry.');
}

[$sources, $owners] = sdkSources($generated . '/src', $apiOwners, $expected, $names->operations);
$dependencies = sdkDependencies($sources, $owners, $config->invokerPackage);
$baseManifest = sdkReadJson($generated . '/composer.json');
$baseManifest->name = 'stevenbuehner/' . SDK_COMMON;
$baseManifest->version = $opts['version'];
$baseManifest->description = 'Shared models and transport for the ChurchTools PHP SDK';
writeJson($generated . '/composer.json', $baseManifest);

if ($opts['run-tests']) {
    $result = runPackageTestsIfPresent($generated);
    if ($result['status'] === 'warning') {
        echo 'Test warnings (non-blocking): ', $result['message'], PHP_EOL;
    }
}

$packages[] = (object) ['name' => SDK_COMMON, 'composerName' => $baseManifest->name, 'description' => $baseManifest->description];
$composerNames = array_column($packages, 'composerName', 'name');
$staged = $workspace . '/packages';
$inventory = [];
foreach ($packages as $package) {
    $owner = $package->name;
    if (!isset($sources[$owner])) {
        continue;
    }
    $target = $staged . '/' . $owner;
    foreach ($sources[$owner] as $relative => $php) {
        $path = $target . '/src/' . $relative;
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true)) {
            throw new RuntimeException("Cannot create " . dirname($path));
        }
        if (file_put_contents($path, $php) === false) {
            throw new RuntimeException("Cannot write {$path}");
        }
    }

    $manifest = clone $baseManifest;
    $manifest->name = $package->composerName;
    $manifest->description = $package->description ?? $baseManifest->description;
    $manifest->require = clone $baseManifest->require;
    foreach (array_keys($dependencies[$owner]) as $dependency) {
        $manifest->require->{$composerNames[$dependency]} = $opts['version'];
    }
    if ($owner !== SDK_COMMON) {
        $manifest->autoload = (object) ['psr-4' => (object) [$config->invokerPackage . '\\Api\\' => 'src/Api/']];
    }
    unset($manifest->{'require-dev'}, $manifest->{'autoload-dev'});
    writeJson($target . '/composer.json', $manifest);
    $inventory[] = ['name' => $owner];
}
$publicApi = sdkApiInventory($sources, $composerNames, $expected, $names);
writeJson($staged . '/php-api.json', $publicApi);
writeJson($staged . '/package-matrix.json', ['include' => $inventory]);
writeJson($staged . '/sdk-report.json', ['operations' => $expected, 'packages' => array_map('array_keys', $dependencies)]);

foreach (['build' => $staged, 'build-tests' => $generated . '/test', 'build-docs' => $generated . '/docs'] as $option => $source) {
    $target = $opts[$option];
    run('rm -rf ' . escapeshellarg($target));
    if (is_dir($source)) {
        $destination = $option === 'build-tests' ? $target . '/test' : $target;
        run('mkdir -p ' . escapeshellarg(dirname($destination)));
        run('cp -R ' . escapeshellarg($source) . ' ' . escapeshellarg($destination));
    } else {
        run('mkdir -p ' . escapeshellarg($target));
    }
    touch($target . '/.gitkeep');
}
if (is_file($generated . '/phpunit.xml.dist')) {
    copy($generated . '/phpunit.xml.dist', $opts['build-tests'] . '/phpunit.xml.dist');
}
if ($opts['record-sdk']) {
    writeJson($lockPath, $names);
    writeJson(__DIR__ . '/php-api.json', $publicApi);
}
echo 'SDK generation complete with ', count($expected), " operations in {$opts['build']}", PHP_EOL;
