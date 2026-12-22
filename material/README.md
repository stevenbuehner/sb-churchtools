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

1. Übernimm den OpenAPI-Snapshot mit `./fetch-openapi.sh --apply` und committe den zugehörigen Versionsnachweis zusammen mit dem Namensregister und dem aktuellen PHP-API-Inventar.
2. Setze einen SDK-Tag mit der erfassten ChurchTools-Version, etwa `v3.140.2`. CI prüft die Übereinstimmung von Tag, `/api/info`-Version und Snapshot-Hash. Der geprüfte Build liefert SDK und Runtime mit dieser Version.
3. Für die spätere Veröffentlichung braucht jedes Composer-Paket einen öffentlichen VCS-Paketroot mit seiner eigenen `composer.json`. Verwende die Inhalte aus demselben stabilen Build und kläre Lizenzangaben und Attribution der übernommenen OpenAPI-Inhalte. Lasse beim Übertragen in das Paket-Repository die redundante `version` im Manifest weg und tagge den Paketstand mit der erfassten Version. Stelle `churchtools-common` zuerst bereit, weil die Fachpakete diese Version exakt anfordern. [Packagist – Pakete veröffentlichen](https://packagist.org/about)
4. Veröffentliche den stabilen GitHub-Release im Generator-Repository zum selben Tag, damit nachfolgende Builds dessen PHP-Inventar als Vergleichsbasis verwenden.

Eine bereits veröffentlichte ChurchTools-Version bleibt unveränderlich. Erscheint unter derselben Versionsnummer ein anderer Snapshot, kann er als Entwicklungsvorschau gebaut werden. Einen stabilen SDK-Build mit inkompatiblen PHP-Signaturen blockiert die bestehende Kompatibilitätsprüfung bei gleicher Hauptversion.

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
