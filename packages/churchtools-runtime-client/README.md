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

Installiere zusätzlich das benötigte API-Paket aus demselben Checkout oder Workflow-Lauf, etwa `stevenbuehner/churchtools-people`. Die gezeigte Runtime-Version gilt für Entwicklungsbuilds. In einem stabilen SDK-Release erhält die Runtime dieselbe ChurchTools-Version wie die übrigen Pakete.

## Konfigurations-Adapter

Die Runtime arbeitet gegen `ClientConfigInterface`:

```php
<?php

use StevenBuehner\ChurchtoolsRuntimeClient\ClientConfigInterface;

final class RuntimeConfigAdapter implements ClientConfigInterface
{
    public function __construct(private \StevenBuehner\ChurchTools\Configuration $config) {}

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
use StevenBuehner\ChurchTools\Api\PeopleApi;
use StevenBuehner\ChurchTools\Configuration;
use StevenBuehner\ChurchtoolsRuntimeClient\ChurchToolsUserAuthenticatedClient;

$config = Configuration::getDefaultConfiguration();
$config->setHost('https://slug.church.tools/api');
$config->setUsername('username');
$config->setPassword('password');

$runtimeConfig = new RuntimeConfigAdapter($config);
$cookieJar = new CookieJar();
$client = new ChurchToolsUserAuthenticatedClient($runtimeConfig, $cookieJar);
$client->login();

$personApi = new PeopleApi($client, $config);
$response = $personApi->callGetPersons();
```

## Beispiel: Access-Token

```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

use StevenBuehner\ChurchTools\Api\GroupsApi;
use StevenBuehner\ChurchTools\Configuration;

$config = Configuration::getDefaultConfiguration();
$config->setHost('https://slug.church.tools/api');
$config->setApiKey('Authorization', 'token');
$config->setApiKeyPrefix('Authorization', 'Login');

$groupApi = new GroupsApi(config: $config);
$response = $groupApi->callGetGroups();
```

## Hinweise

- Die Runtime-Klassen sind absichtlich schlank und transportieren nur Auth-/Cookie-/Client-Basics.
- Fachliche Endpunkte liegen weiterhin in den generierten Paket-Bibliotheken.
