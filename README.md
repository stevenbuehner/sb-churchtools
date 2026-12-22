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

## Schnellstart mit Login-Token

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

Für die nächste Seite übergibst du `fieldPage: 2`. Weitere Fachpakete verwenden dasselbe `Configuration`-Objekt. Installiere `churchtools-auth` für die generierten Login- oder `whoami`-Endpunkte. Für Passwort-Login und Cookies oder einen wiederverwendbaren Guzzle-Client mit Login-Token findest du die Beispiele im [Runtime-Paket](packages/churchtools-runtime-client/README.md).

## Versionen und Entwicklung

Stabile SDK-Versionen folgen der ChurchTools-Version aus `/api/info`. Der Abruf speichert sie zusammen mit dem zugehörigen OpenAPI-Snapshot. Die CI prüft Paketinstallation und öffentliche PHP-Signaturen vor der Bereitstellung.

Der [Generator-Workflow](material/README.md) beschreibt den Abruf, die lokale Generierung, das Namensregister und den Release-Ablauf.
