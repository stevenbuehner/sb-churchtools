# sb-churchtools-api

## Projektstatus

Dieses Projekt wurde von einem einzelnen, großen PHP-Client auf mehrere eigenständige Composer-Pakete umgestellt.

Die bisherige Nutzung als monolithisches Paket (`stevenbuehner/sb-churchtools-api`) ist damit abgelöst.

## Neue Struktur

- Dieses Repository ist jetzt primär das **Generator-/Orchestrator-Repo**.
- Die OpenAPI-Spezifikation liegt versioniert unter:
  - `material/openapi/openapi.json`
- Ein Generatorlauf erstellt die PHP-Klassen. Der Build verteilt sie auf Fachpakete wie `churchtools-auth` und `churchtools-people` sowie das gemeinsame Paket `churchtools-common`.
- Zusätzlich gibt es ein separates Runtime-Paket mit den Client-Helfern:
  - `packages/churchtools-runtime-client`

## Workflow

1. Mit `./fetch-openapi.sh` den öffentlichen OpenAPI-Stand abrufen, validieren und vergleichen. Mit `./fetch-openapi.sh --apply` den Snapshot und die zugehörige Instanzversion aus `/api/info` übernehmen. [Abrufoptionen](material/README.md#1-openapi-spezifikation-abrufen-und-übernehmen)
2. Änderungen in diesem Repository committen.
3. Nach GitHub pushen.
4. GitHub Actions generiert das SDK einmal, prüft die Composer-Pakete und stellt sie samt Runtime als Workflow-Artefakte bereit.

## Installation mit Composer

Die generierten Clients benötigen PHP 8.2 oder neuer innerhalb der 8er-Reihe sowie die PHP-Erweiterungen `curl`, `json` und `mbstring`. Wähle eine Quelle für die Pakete.

- **Lokaler Checkout.** Erzeuge die Clients mit `./update.sh --no-tests --version 1.2.3`. Registriere im Composer-Projekt der Anwendung zwei `path`-Repositories für `/pfad/zum/checkout/build-packages/*` und `/pfad/zum/checkout/packages/churchtools-runtime-client`.
- **GitHub Actions.** Lade aus demselben Workflow-Lauf die benötigten `package-*`-Artefakte herunter, etwa `package-churchtools-people`, `package-churchtools-common`, `package-churchtools-auth` und `package-churchtools-runtime-client`. Entpacke jedes Artefakt in einen eigenen Unterordner von `churchtools-packages/` im Composer-Projekt der Anwendung. Die jeweilige Paket-`composer.json` muss direkt im Unterordner liegen.

Für die entpackten Artefakte sieht die entsprechende Konfiguration der Anwendung zum Beispiel so aus.

```json
{
  "repositories": [
    { "type": "path", "url": "churchtools-packages/*" }
  ],
  "require": {
    "stevenbuehner/churchtools-people": "1.2.3",
    "stevenbuehner/churchtools-auth": "1.2.3",
    "stevenbuehner/churchtools-runtime-client": "^0.1.0"
  }
}
```

Übernimm die Versionsnummer der generierten Clients aus ihren Manifesten. Wenn kein Lockfile der Anwendung vorliegt, löst `composer install` die Abhängigkeiten erstmals auf. Bei einer bestehenden Anwendung verwende `composer update` für die hinzugefügten oder aktualisierten ChurchTools-Pakete und committe das aktualisierte Lockfile.

Die Fachpakete deklarieren `churchtools-common` aus demselben SDK-Build als Composer-Abhängigkeit, sobald sie dessen Klassen verwenden. Stelle dieses Paket ebenfalls im Path-Repository bereit. Seine Modelle und Hilfsklassen liegen gemeinsam unter `StevenBuehner\ChurchTools`. Füge `churchtools-auth` hinzu, wenn du dessen generierte Login- und Session-Endpunkte aufrufen möchtest. Füge die Runtime hinzu, wenn du ihre Guzzle-Clients für Token oder Cookie-Sessions verwenden möchtest. Ihr Guzzle-Client kann direkt an eine generierte API-Klasse übergeben werden. [Runtime-Beispiele](packages/churchtools-runtime-client/README.md)

## Paketversionen

- Stabile Releases verwenden `version` aus `/api/info`. Der Abruf speichert Version, Build und SHA-256 des OpenAPI-Snapshots in `material/openapi/snapshot-version.json`. Ein Tag wie `v3.140.2` muss zur gespeicherten Version und zum exakten Snapshot passen. In diesem Build erhalten alle Fachpakete, Auth, Common und Runtime diese Version.
- Lokale SDK-Builds ohne Versionsangabe verwenden `dev-local`, CI-Entwicklungsbuilds `dev-build-<run-id>-<run-attempt>`. Für einen Entwicklungsbuild gib im `require` dieselbe konkrete `dev-…`-Version für Fachpaket und Common an. Die Runtime hat in Entwicklungsläufen die Version aus ihrem Quellmanifest. Für Vorschau-Builds kannst du eine Version explizit übergeben.
- GitHub Actions stellt die Dateien zum Download bereit. Die Vorbereitung für eine spätere Veröffentlichung auf Packagist ist im [Release-Ablauf](material/README.md#stabiler-release-für-packagist) beschrieben.

## Kompatibilität bei Spec-Updates

Führe nach einem OpenAPI-Update `./update.sh --no-tests --record-sdk` aus. Prüfe und committe den aktualisierten Snapshot, das Namensregister und das PHP-API-Inventar. Vor einem stabilen Versions-Tag muss das Inventar dem Build entsprechen.

Die CI vergleicht den Build mit dem Tag des zuletzt veröffentlichten stabilen GitHub-Releases. Neue Operationen und Klassen sind zulässig. Geänderte oder entfernte öffentliche Signaturen benötigen eine höhere SDK-Hauptversion. Vergebene Namen bleiben auch nach dem Entfernen einer Operation oder eines Modells reserviert. [Details zum Generator-Workflow](material/README.md#php-schnittstelle-festschreiben)

## Wichtige Pfade

- Split-Artefakte (temporär): `build-splits/`
- Generierte Pakete: `build-packages/`
- Test-Artefakte: `build-tests/`
- Doku-Artefakte: `build-docs/`
