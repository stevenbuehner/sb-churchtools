# churchtools-runtime-client

Runtime-Client-Helfer fuer die generierten ChurchTools-OpenAPI-Pakete.

Dieses Paket enthaelt die Client-Vorlagen, die zuvor unter `src/ChurchToolsApi` lagen:

- `ChurchToolsUserAuthenticatedClient`
- `ChurchToolsTokenAuthenticatedClient`
- `FileCookieJar`
- `ChurchToolsClientInterface`

## Zweck

Die generierten Paket-Bibliotheken enthalten Endpunkte/Modelle, aber keine komfortable Login- bzw. Session-Logik.
`churchtools-runtime-client` kapselt genau diese wiederverwendbare Laufzeitlogik.

## Installation

Registriere zuerst den lokalen Paketordner oder die entpackten CI-Artefakte im Composer-Projekt deiner Anwendung. [Installationsanleitung](../../README.md#installation-mit-composer)

```bash
composer require 'stevenbuehner/churchtools-runtime-client:^0.1.0'
```

Installiere zusätzlich das benötigte API-Paket aus demselben Checkout oder Workflow-Lauf, etwa `stevenbuehner/churchtools-people`. Die Runtime-Version ist von der Version des API-Pakets unabhängig.

## Konfigurations-Adapter

Die Runtime arbeitet gegen `ClientConfigInterface`:

```php
<?php

use StevenBuehner\ChurchtoolsRuntimeClient\ClientConfigInterface;

final class RuntimeConfigAdapter implements ClientConfigInterface
{
    public function __construct(private \StevenBuehner\ChurchtoolsPeople\Configuration $config) {}

    public function getHost(): string { return $this->config->getHost(); }
    public function getUsername(): string { return (string) $this->config->getUsername(); }
    public function getPassword(): string { return (string) $this->config->getPassword(); }
    public function getAccessToken(): string { return (string) $this->config->getAccessToken(); }
}
```

## Beispiel: Username/Password

```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

use GuzzleHttp\Cookie\CookieJar;
use StevenBuehner\ChurchtoolsPeople\Api\PersonApi;
use StevenBuehner\ChurchtoolsPeople\Configuration;
use StevenBuehner\ChurchtoolsRuntimeClient\ChurchToolsUserAuthenticatedClient;

$config = Configuration::getDefaultConfiguration();
$config->setHost('https://slug.church.tools/api');
$config->setUsername('username');
$config->setPassword('password');

$runtimeConfig = new RuntimeConfigAdapter($config);
$cookieJar = new CookieJar();
$client = new ChurchToolsUserAuthenticatedClient($runtimeConfig, $cookieJar);
$client->login();

$personApi = new PersonApi($client, $config);
$response = $personApi->getAllPersons();
```

## Beispiel: Access-Token

```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

use GuzzleHttp\Cookie\CookieJar;
use StevenBuehner\ChurchtoolsGroups\Api\GroupApi;
use StevenBuehner\ChurchtoolsGroups\Configuration;
use StevenBuehner\ChurchtoolsRuntimeClient\ChurchToolsTokenAuthenticatedClient;

$config = Configuration::getDefaultConfiguration();
$config->setHost('https://slug.church.tools/api');
$config->setAccessToken('token');

$runtimeConfig = new RuntimeConfigAdapter($config);
$cookieJar = new CookieJar();
$client = new ChurchToolsTokenAuthenticatedClient($runtimeConfig, $cookieJar);

$groupApi = new GroupApi($client, $config);
$response = $groupApi->getGroups();
```

## Hinweise

- Die Runtime-Klassen sind absichtlich schlank und transportieren nur Auth-/Cookie-/Client-Basics.
- Fachliche Endpunkte liegen weiterhin in den generierten Paket-Bibliotheken.
