# Material / Generator-Doku

## Zweck

Dieses Verzeichnis enthält die Build- und Generatorlogik, um aus der versionierten
`material/openapi/openapi.json` mehrere ChurchTools-Composer-Pakete zu erzeugen.

## Wichtige Dateien

- `material/openapi/openapi.json`  
  Versionierte OpenAPI-Spezifikation (Source of Truth).
- `material/openapi/split-packages.json`  
  Segmentierung der Endpunkte in Zielpakete.
- `material/openapi/split-openapi.php`  
  Erstellt Split-Spezifikationen pro Paket.
- `material/openapi/generate-packages.php`  
  Vereint die Splits für einen PHP-Generatorlauf und verteilt den erzeugten Code. `sdk-layout.php` prüft Operationen und leitet Paketabhängigkeiten ab.
- `fetch-openapi.sh` im Repo-Root ruft die öffentliche Spezifikation ab, validiert sie und zeigt Änderungen zum lokalen Snapshot.
- `update.sh` (Repo-Root)  
  Orchestriert den lokalen End-to-End-Lauf.

## Voraussetzungen

- PHP 8.2+
- OpenAPI-Generator-CLI-JAR in der Version aus `material/openapi/generator-version.txt`. Setze `OPENAPI_GENERATOR_JAR` auf dessen absoluten Dateipfad.
- `jq`
- `curl`
- JDK 21 mit `java` und `javac` im PATH

## Lokaler Ablauf

### 1) OpenAPI-Spezifikation abrufen und übernehmen

```bash
./fetch-openapi.sh
```

Der Abruf legt die Antwort in einer temporären Datei ab und liest `/api/info` unmittelbar vor und nach dem Download. Version und Build müssen in beiden Antworten übereinstimmen. Der Abruf prüft JSON, die OpenAPI-Grundstruktur und die lokalen Referenzen mit dem bestehenden Splitter. Die Ausgabe enthält die Dateistatistik, Änderungen an Pfaden, Methoden und `operationId` sowie unzugeordnete Pfade. `--full-diff` zeigt zusätzlich den vollständigen JSON-Diff, etwa für geänderte Modelle oder Antworten. Vorschau und fehlgeschlagene Prüfungen lassen den Snapshot unverändert.

```bash
./fetch-openapi.sh --apply
git diff --stat -- material/openapi/openapi.json
```

`--apply` lädt den aktuellen Stand erneut herunter, validiert ihn und übernimmt bei Erfolg Snapshot und `material/openapi/snapshot-version.json`. Committe beide Dateien gemeinsam. Mit `--strict` führen unzugeordnete Pfade auch beim Import zu einem Abbruch. Abruf und Übernahme erzeugen keine PHP-Pakete.

### 2) Testen, ob der Build laufen wird

Schneller Dry-Run:

```bash
./update.sh --dry-run --version 1.2.3
```

Split prüfen:

```bash
php -d memory_limit=512M ./material/openapi/split-openapi.php --input=./material/openapi/openapi.json
```

Unzugeordnete Pfade stehen im Split-Bericht. Mit `--strict` brechen `update.sh`, der Splitter und der Generator bei solchen Pfaden ab. Beim normalen Generieren genügt der Generatoraufruf. Er erstellt den Split selbst. Mit `--use-existing-splits` verwendet er einen vorhandenen Split samt Bericht aus dem per `--splits` angegebenen Ordner.

`sdk-layout.php` legt pro Operation ein Paket und einen Generierungstag fest. Es vergibt PHP-Namen für Methoden und Felder. `codegen/GreenfieldPhpCodegen.java` vergibt eindeutige Modellnamen, nachdem OpenAPI Generator die Inline-Schemas benannt hat. Kollisionen erhalten deterministische numerische Suffixe. Die API-Methoden tragen Namen wie `callGetPersons()`. Bei Modellfeldern bleibt der originale JSON-Name für die Serialisierung erhalten.

Generierung lokal prüfen (ohne Tests):

```bash
php ./material/openapi/generate-packages.php --version=1.2.3 --no-run-tests
```

Optional mit Tests:

```bash
php ./material/openapi/generate-packages.php --version=1.2.3
```

### 3) Push zu GitHub

```bash
git add -- material/openapi/openapi.json material/openapi/snapshot-version.json
git commit -m "Öffentliche ChurchTools-Spezifikation aktualisieren"
git push
```

## PHP-Schnittstelle festschreiben

`./update.sh --no-tests --record-sdk` ergänzt die Datei `material/openapi/php-names.json` und aktualisiert `material/openapi/php-api.json`. Das Namensregister speichert die Zuordnungen für API-Klassen, HTTP-Operationen, Felder und Modelle. Entfernte Einträge bleiben darin reserviert. Bei einer neuen Kollision erhält der neue Eintrag einen Suffix. Neue Pfade werden in der Verarbeitungsreihenfolge angehängt, damit OpenAPI Generator bei identischen Inline-Schemas die bisherigen Modelltypen wiederverwendet. Normale Builds verlangen, dass neu vergebene Namen vorher eingecheckt wurden.

Das API-Inventar prüft Paketzuordnung, öffentliche PHP-Typen und Member, Argumentsignaturen einschließlich Parameternamen sowie Typangaben aus PHPDoc. Bei stabilen Tags muss es mit dem aus diesem Commit erzeugten Inventar übereinstimmen. Sobald ein stabiler GitHub-Release existiert, liest die CI dessen Inventar und Namensregister direkt aus dem Release-Tag. Bis dahin verwendet sie das eingecheckte Inventar. Bei erneutem Build eines veröffentlichten Tags zieht sie den vorherigen Release zum Vergleich heran.

Die CI meldet Änderungen an vorhandenen Signaturen konservativ, auch wenn sie in bestimmten Anwendungen kompatibel sein können. Ein beabsichtigter Bruch braucht eine höhere Hauptversion. Zusätzlich prüft die CI, ob früher vergebene Namen im Register erhalten bleiben. Das Inventar erfasst den generierten SDK-Code. Der handgeschriebene Runtime-Code und Änderungen am Verhalten der ChurchTools-API fallen außerhalb dieses Vergleichs.

## Stabiler Release für Packagist

### Einmalige Einrichtung

1. Lege für jedes aktive Paket aus der CI-Paketmatrix sowie für `churchtools-runtime-client` ein leeres öffentliches GitHub-Repository an. Der Repository-Name entspricht dem Paketnamen ohne Composer-Vendor, zum Beispiel `churchtools-people`. Verwende für alle denselben GitHub-Owner. Standardmäßig ist dies der Owner des Generator-Repositories. Ein anderer Owner lässt sich mit der Actions-Variable `PACKAGIST_RELEASE_OWNER` konfigurieren.
2. Installiere eine GitHub App mit Repository-Berechtigung **Contents: Read and write** auf diesen Release-Repositories. Hinterlege im Generator-Repository die Client-ID als Actions-Variable `PACKAGIST_APP_CLIENT_ID` und den privaten App-Schlüssel als Actions-Secret `PACKAGIST_APP_PRIVATE_KEY`. Beim Veröffentlichen fordert die CI einen kurzlebigen Token für die konkreten Paket-Repositories des Builds an. Der eingebaute GitHub-Token verwaltet den Tag und den Release im Generator-Repository. [GitHub App in Actions verwenden](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/making-authenticated-api-requests-with-a-github-app-in-a-github-actions-workflow)
3. Sobald die Workflow-Datei auf dem Default-Branch liegt und die App eingerichtet ist, kannst du **Generate ChurchTools Packages** auf dem Default-Branch mit `publish: true` und leerem Feld `version` starten. Nach dem ersten erfolgreichen Lauf registrierst du jedes Paket-Repository einmal bei Packagist.org und verknüpfst dort deinen GitHub-Account für die automatische Synchronisierung. Packagist liest die folgenden Versionen aus den Paket-Tags. [Pakete registrieren und mit GitHub synchronisieren](https://packagist.org/about)

Neue Fachpakete benötigen ebenfalls ein eigenes öffentliches Repository, Zugriff für die App und nach dem ersten Tag einen Packagist-Eintrag.

Mit `package-matrix.json` aus dem Artefakt `sdk-build-workspace` kannst du die leeren Repositories gesammelt anlegen. Setze `release_owner` auf das vorgesehene GitHub-Konto oder die Organisation.

```bash
set -euo pipefail
release_owner=stevenbuehner
jq -er '[.include[].name, "churchtools-runtime-client"] | .[]' package-matrix.json |
  while IFS= read -r package; do
    if ! gh repo view "$release_owner/$package" --json name >/dev/null 2>&1; then
      gh repo create "$release_owner/$package" --public
    fi
  done
```

### Täglicher Ablauf und Wiederaufnahme

Der Workflow läuft täglich um 03:37 UTC auf dem Default-Branch, sobald die App-Client-ID konfiguriert ist. Er erfasst `/api/info` vor und nach dem OpenAPI-Download, prüft den Snapshot und baut aus demselben Stand alle Pakete einschließlich der Runtime. Unzugeordnete Pfade, Namenskonflikte mit dem letzten Release oder inkompatible PHP-Signaturen bei gleicher Hauptversion blockieren die Veröffentlichung.

Nach der Paketvalidierung sichert der Workflow Snapshot, Versionsnachweis, Namensregister und PHP-Inventar in einem Commit mit dem Tag `v<ChurchTools-Version>` im Generator-Repository. Die Release-Repositories erhalten ihren Paketcode in der Reihenfolge der Composer-Abhängigkeiten, das Manifest ohne explizites `version`-Feld und denselben Tag. Der GitHub-Release im Generator-Repository entsteht nach erfolgreicher Veröffentlichung aller Paket-Tags. Er ist die Kompatibilitätsbasis für Folgeversionen. Der Snapshot-Commit liegt am Release-Tag. Für einen Branch-Build kannst du die Snapshot- und Inventardateien von dort übernehmen.

Bei einer Teilveröffentlichung kannst du auf dem Default-Branch mit `publish: true` und der bereits gesicherten `version` erneut starten, auch wenn ChurchTools inzwischen eine neuere Version meldet. Der Workflow baut den eingefrorenen Stand erneut, überspringt Paket-Tags mit identischem Inhalt und bricht bei abweichendem Inhalt ab. Ein täglicher Lauf überspringt bereits veröffentlichte oder ältere Versionsnummern. Ein geänderter Snapshot unter einer bereits veröffentlichten Version kann als Entwicklungsbuild geprüft werden.

Nach dem ersten Release überspringt der Workflow auch **neue Versionsnummern ohne Änderungen** am OpenAPI-Vertrag, an der Generatorlogik oder an der Runtime. Beim OpenAPI-Vergleich bleiben Leerraum, die Reihenfolge von JSON-Objektschlüsseln und die reine Angabe unter `info.version` ohne Wirkung. Der erste Release schafft die Vergleichsbasis.

## Ausgabe-Verzeichnisse

- Split-Artefakte: `build-splits/`
- Generierte Pakete: `build-packages/`
- Test-Artefakte: `build-tests/`
- Doku-Artefakte: `build-docs/`

## Hinweise zu Tests

- Die vorhandenen generierten Tests laufen gegen das gemeinsame SDK vor der Paketaufteilung.
- Test-Warnungen sind non-blocking.
- Tests und Dokumentation sind als gemeinsame SDK-Artefakte verfügbar. Die Composer-Paketordner enthalten das Manifest und die PHP-Quellen.

## CI / GitHub Actions

Der Workflow unter:

- `.github/workflows/generate-packages.yml`

erstellt im Job `prepare` die Splits und führt die PHP-Generierung einmal aus. Die vorhandenen Paketprüfungen laufen vor dem Upload. Die aus dem Build abgeleitete Matrix lädt anschließend jedes Composer-Paket separat hoch. `sdk-report.json` im SDK-Artefakt enthält die Zuordnung der Operationen und die Abhängigkeiten. Beim manuellen Start lässt sich `strict` aktivieren. Dann beendet ein Split mit unzugeordneten Pfaden den Job vor der Paketmatrix, und der Bericht bleibt als Artefakt verfügbar.
