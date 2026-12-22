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

### Cookies zwischen Aufrufen speichern

Übergib bei Bedarf einen `StevenBuehner\ChurchtoolsRuntimeClient\FileCookieJar` anstelle des In-Memory-Jars. Lege für die Datei ein privates Verzeichnis an. Unter Unix sollten das Verzeichnis den Modus `0700` und vorhandene Cookie-Dateien den Modus `0600` haben. Auf anderen Plattformen muss die Anwendung den Verzeichniszugriff über die Dateisystemberechtigungen absichern. Verwende dieselbe Cookie-Datei nur für dasselbe Konto und dieselbe Instanz. Koordiniere den Zugriff, wenn mehrere Prozesse dieselbe Datei verwenden.

Mit `$cookieJar->save()` speicherst du Änderungen atomar und erhältst Schreibfehler als Exception. `logout()` speichert den geleerten Datei-Jar sofort. Beim Aufräumen versucht der Jar ausstehende Änderungen automatisch zu speichern. Mit `storeSessionCookies: false` beschränkst du die Speicherung auf Cookies mit Ablaufzeit.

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

## Timeouts und Wiederholungen

Beide Runtime-Clients verwenden standardmäßig 5 Sekunden für den Verbindungsaufbau und 30 Sekunden pro HTTP-Versuch. Die Werte lassen sich mit Guzzle-Optionen am Client und pro Anfrage überschreiben. Der separate Verbindungs-Timeout setzt den cURL-Handler voraus.

```php
$client = new ChurchToolsTokenAuthenticatedClient(
    $runtimeConfig,
    new CookieJar(),
    ['connect_timeout' => 3.0, 'timeout' => 15.0],
    maxRetries: 1,
);
```

Standardmäßig wiederholt die Runtime Anfragen bis zu zweimal bei HTTP 429 oder 503. Das gilt für GET, HEAD und OPTIONS mit leerem Request-Body und ohne Download-Stream, eigenes Ausgabeziel oder `on_headers`-Callback. `Retry-After` kann eine Sekundenangabe oder ein HTTP-Datum sein. Bei mehr als 30 Sekunden Wartezeit gibt die Runtime die Antwort direkt an den Aufrufer weiter. Ohne verwertbaren Header wartet sie kurz mit exponentiellem Backoff und Zufallsanteil. Mit `maxRetries: 0` deaktivierst du Retries am Client. Bei direkten Guzzle-Aufrufen kannst du sie auch pro Anfrage mit `['churchtools_retry' => false]` ausschalten.

## PSR-3-Logging

Übergib den `Psr\Log\LoggerInterface` deiner Anwendung über den optionalen Parameter `logger`. Das funktioniert mit beiden Runtime-Clients.

```php
$client = new ChurchToolsTokenAuthenticatedClient($runtimeConfig, new CookieJar(), logger: $logger);
```

Der Logger erhält die lokale Anfrage-ID, HTTP-Methode, Laufzeit inklusive etwaiger Retries und den abschließenden HTTP-Status, sofern eine Antwort vorliegt. URLs, Header, Nutzdaten und Exception-Texte bleiben aus den Einträgen ausgeschlossen.
