# ChurchTools PHP SDK

Greife aus PHP auf die REST-API deiner ChurchTools-Instanz zu. Installiere dafür die Fachpakete, deren Endpunkte du brauchst, etwa `churchtools-people`, `churchtools-events` oder `churchtools-sync`.

> [!IMPORTANT]
> **Umstieg von `stevenbuehner/sb-churchtools-api`**
>
> - Ersetze das bisherige Einzelpaket durch die benötigten Fachpakete. `churchtools-common` liefert die gemeinsamen Modelle und wird von Composer als Abhängigkeit installiert.
> - Passe Aufrufe und Imports an. Aus `PersonApi::getAllPersons()` wird `PeopleApi::callGetPersons()`, und die Antwortdaten stehen in `getFieldData()`. Die optionalen Authentifizierungshelfer liegen jetzt im Paket `churchtools-runtime-client` unter `StevenBuehner\ChurchtoolsRuntimeClient`.
> - Setze den Login-Token am generierten Client über den Header `Authorization` mit dem Präfix `Login`. Der Schnellstart zeigt die beiden Konfigurationsaufrufe.
> - Die Mindestversion ist PHP 8.2. Für Guzzle PSR-7 benötigt das SDK die 2er-Reihe.

## Installation

Du brauchst Composer und die PHP-Erweiterungen `curl`, `json` und `mbstring`.

Lade aus einem [GitHub-Actions-Lauf](https://github.com/stevenbuehner/sb-churchtools/actions/workflows/generate-packages.yml) die Artefakte `package-churchtools-people` und `package-churchtools-common` herunter. Entpacke jedes ZIP in einen eigenen Unterordner von `churchtools-packages/` in deiner Anwendung, sodass in jedem Paketordner direkt eine `composer.json` liegt.

Führe in deiner Anwendung Folgendes aus. Setze `SDK_VERSION` auf die Version aus den Paket-Manifesten.

```bash
SDK_VERSION=dev-build-12345-1
composer config repositories.churchtools path 'churchtools-packages/*'
composer require "stevenbuehner/churchtools-people:$SDK_VERSION" \
  "stevenbuehner/churchtools-common:$SDK_VERSION"
```

Bei einem stabilen Release genügt die Anforderung des Fachpakets, sobald Composer beide Pakete aus derselben SDK-Version beziehen kann. Für Entwicklungsbuilds gibt die Anwendung auch die konkrete Dev-Version von Common an. [Lokale Generierung und Vorbereitung für Packagist](material/README.md)

## Client mit Login-Token

```php
<?php

use StevenBuehner\ChurchTools\Api\PeopleApi;
use StevenBuehner\ChurchTools\Configuration;

require __DIR__ . '/vendor/autoload.php';

$token = getenv('CHURCHTOOLS_TOKEN');
if ($token === false || $token === '') {
    throw new RuntimeException('CHURCHTOOLS_TOKEN fehlt.');
}

$config = new Configuration();
$config->setHost('https://deine-gemeinde.church.tools/api');
$config->setApiKey('Authorization', $token);
$config->setApiKeyPrefix('Authorization', 'Login');

$people = new PeopleApi(config: $config);
$page = $people->callGetPersons(fieldLimit: 5);
echo count($page->getFieldData() ?? []), PHP_EOL;
```

Dasselbe `Configuration`-Objekt kannst du an weitere Fachpakete übergeben. Die Runtime bietet außerdem einen [Guzzle-Client mit Login-Token](packages/churchtools-runtime-client/README.md#guzzle-client-mit-login-token), den du mit konfigurierbaren Timeouts und Retries verwenden kannst.

## Client mit Benutzername und Passwort

Entpacke zusätzlich das Artefakt `package-churchtools-runtime-client` in das Composer-Paketverzeichnis aus dem Installationsbeispiel. Installiere `stevenbuehner/churchtools-runtime-client` in der Version aus seinem Manifest und setze `CHURCHTOOLS_USERNAME` und `CHURCHTOOLS_PASSWORD` in der Umgebung deiner Anwendung.

```php
<?php

use GuzzleHttp\Cookie\CookieJar;
use StevenBuehner\ChurchTools\Api\PeopleApi;
use StevenBuehner\ChurchTools\Configuration;
use StevenBuehner\ChurchtoolsRuntimeClient\ChurchToolsUserAuthenticatedClient;
use StevenBuehner\ChurchtoolsRuntimeClient\ClientConfigInterface;

require __DIR__ . '/vendor/autoload.php';

$username = getenv('CHURCHTOOLS_USERNAME');
$password = getenv('CHURCHTOOLS_PASSWORD');
if ($username === false || $username === '' || $password === false || $password === '') {
    throw new RuntimeException('ChurchTools-Zugangsdaten fehlen.');
}

$config = new Configuration();
$config->setHost('https://deine-gemeinde.church.tools/api');
$config->setUsername($username);
$config->setPassword($password);

$runtimeConfig = new class ($config) implements ClientConfigInterface {
    public function __construct(private Configuration $config) {}

    public function getHost(): string { return $this->config->getHost(); }
    public function getUsername(): string { return (string) $this->config->getUsername(); }
    public function getPassword(): string { return (string) $this->config->getPassword(); }
    public function getAccessToken(): string { return ''; }
};

$client = new ChurchToolsUserAuthenticatedClient($runtimeConfig, new CookieJar());
if (!$client->login()) {
    throw new RuntimeException('Die Anmeldung wurde abgelehnt oder erfordert einen zweiten Faktor.');
}

$people = new PeopleApi($client, $config);
$page = $people->callGetPersons(fieldLimit: 5);
echo count($page->getFieldData() ?? []), PHP_EOL;
```

Übergib denselben `$client` an weitere API-Klassen, damit sie dieselbe Cookie-Session verwenden. Mit `$client->logout()` beendest du die Sitzung nach dem letzten Aufruf. Die generierten Endpunkte für eine Zwei-Faktor-Anmeldung liegen in `churchtools-auth`. [Runtime-Optionen und Cookie-Speicherung](packages/churchtools-runtime-client/README.md)

## Personen seitenweise durchlaufen

Verwende `$people` aus einem der beiden Login-Beispiele. Die Antwort enthält in `meta.pagination.lastPage` die Nummer der letzten Seite.

```php
for ($pageNumber = 1; ; $pageNumber++) {
    $response = $people->callGetPersons(fieldPage: $pageNumber, fieldLimit: 100);

    foreach ($response->getFieldData() ?? [] as $person) {
        printf("%d: %s %s\n", $person->getFieldId(), $person->getFieldFirstName(), $person->getFieldLastName());
    }

    if ($pageNumber >= $response->getFieldMeta()->getFieldPagination()->getFieldLastPage()) {
        break;
    }
}
```

## Gruppe anhand ihrer ID abrufen

Installiere zusätzlich `stevenbuehner/churchtools-groups` in derselben SDK-Version. Verwende `$config` aus einem der Login-Beispiele und beim Passwort-Login auch den dort erstellten `$client`. Ersetze `42` durch die ID einer Gruppe, auf die dein Konto Zugriff hat.

```php
$groups = new \StevenBuehner\ChurchTools\Api\GroupsApi($client ?? null, $config);
$group = $groups->callGetGroupsGroupId(fieldGroupId: 42)->getFieldData();

printf("%d: %s\n", $group->getFieldId(), $group->getFieldName());
```

## Versionen und Entwicklung

Stabile SDK-Versionen folgen der ChurchTools-Version aus `/api/info`. Der Abruf speichert sie zusammen mit dem zugehörigen OpenAPI-Snapshot. Die CI prüft Paketinstallation und öffentliche PHP-Signaturen vor der Bereitstellung.

Der [Generator-Workflow](material/README.md) beschreibt den Abruf, die lokale Generierung, das Namensregister und den Release-Ablauf.
