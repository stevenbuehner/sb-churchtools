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

Registriere zuerst den lokalen Paketordner oder die entpackten CI-Artefakte im Composer-Projekt deiner Anwendung. Für die Runtime lade das Artefakt `package-churchtools-runtime-client` herunter. [Installationsanleitung](../../README.md#installation)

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

## Passwort-Login mit Cookie-Session

```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

use GuzzleHttp\Cookie\CookieJar;
use StevenBuehner\ChurchTools\Api\PeopleApi;
use StevenBuehner\ChurchTools\Configuration;
use StevenBuehner\ChurchtoolsRuntimeClient\ChurchToolsUserAuthenticatedClient;

$config = Configuration::getDefaultConfiguration();
$config->setHost('https://slug.church.tools/api');
$username = getenv('CHURCHTOOLS_USERNAME');
$password = getenv('CHURCHTOOLS_PASSWORD');
if ($username === false || $username === '' || $password === false || $password === '') {
    throw new RuntimeException('ChurchTools-Zugangsdaten fehlen.');
}
$config->setUsername($username);
$config->setPassword($password);

$runtimeConfig = new RuntimeConfigAdapter($config);
$cookieJar = new CookieJar();
$client = new ChurchToolsUserAuthenticatedClient($runtimeConfig, $cookieJar);
if (!$client->login()) {
    throw new RuntimeException('ChurchTools-Login fehlgeschlagen.');
}

$personApi = new PeopleApi($client, $config);
$response = $personApi->callGetPersons();
```

Verwende pro Instanz und Konto einen eigenen Cookie-Jar. `login()` prüft zuerst per `GET /whoami`, ob die Cookie-Session noch gültig ist. Nach dem Passwort-Login prüft es die neue Session ebenfalls. Ungültige Zugangsdaten und ausstehende Zwei-Faktor-Schritte ergeben `false`. Für Zwei-Faktor-Anmeldung kannst du die Endpunkte aus `churchtools-auth` mit demselben Client und Cookie-Jar verwenden. Transportfehler und unerwartete Antworten werden als Exceptions gemeldet.

Mit `$client->isAuthenticated()` prüfst du den aktuellen Status jederzeit. `$client->logout()` sendet `POST /logout` und leert den lokalen Cookie-Jar auch dann, wenn der Serveraufruf fehlschlägt. Bei einem Fehler kannst du aus der Exception erkennen, dass die serverseitige Abmeldung unbestätigt ist.

## Guzzle-Client mit Login-Token

Dieses Beispiel benötigt `stevenbuehner/churchtools-groups` und verwendet den `RuntimeConfigAdapter` von oben. Der Client setzt für die konfigurierte Instanz den Header `Authorization: Login <token>`. Ein expliziter `Authorization`-Header oder `login_token` hat Vorrang.

```php
<?php

use GuzzleHttp\Cookie\CookieJar;
use StevenBuehner\ChurchTools\Api\GroupsApi;
use StevenBuehner\ChurchTools\Configuration;
use StevenBuehner\ChurchtoolsRuntimeClient\ChurchToolsTokenAuthenticatedClient;

require_once __DIR__ . '/vendor/autoload.php';

$token = getenv('CHURCHTOOLS_TOKEN');
if ($token === false || $token === '') {
    throw new RuntimeException('CHURCHTOOLS_TOKEN fehlt.');
}

$config = new Configuration();
$config->setHost('https://slug.church.tools/api');
$config->setAccessToken($token);

$client = new ChurchToolsTokenAuthenticatedClient(new RuntimeConfigAdapter($config), new CookieJar());
$response = (new GroupsApi($client, $config))->callGetGroups();
```

`login()` und `isAuthenticated()` prüfen auch hier die Anmeldung über `GET /whoami`. `logout()` beendet die aktuelle Session. Ein weiterhin konfigurierter Login-Token bleibt verwendbar und kann die nächste Anfrage erneut authentifizieren.

Die [SDK-Kurzanleitung](../../README.md#schnellstart-mit-login-token) zeigt auch die Token-Konfiguration direkt im generierten Client.
