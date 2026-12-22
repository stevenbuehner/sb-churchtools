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
  Erzeugt die Composer-Pakete aus den Splits.
- `fetch-openapi.sh` im Repo-Root ruft die öffentliche Spezifikation ab, validiert sie und zeigt Änderungen zum lokalen Snapshot.
- `update.sh` (Repo-Root)  
  Orchestriert den lokalen End-to-End-Lauf.

## Voraussetzungen

- PHP 8.2+
- OpenAPI Generator in der Version aus `material/openapi/generator-version.txt` als CLI im PATH oder als JAR über `OPENAPI_GENERATOR_JAR`
- `jq`
- `curl`
- Java Runtime (für OpenAPI Generator)

## Lokaler Ablauf

### 1) OpenAPI-Spezifikation abrufen und übernehmen

```bash
./fetch-openapi.sh
```

Der Abruf legt die Antwort in einer temporären Datei ab. Er prüft JSON, die OpenAPI-Grundstruktur und die lokalen Referenzen mit dem bestehenden Splitter. Die Ausgabe enthält die Dateistatistik, Änderungen an Pfaden, Methoden und `operationId` sowie unzugeordnete Pfade. `--full-diff` zeigt zusätzlich den vollständigen JSON-Diff, etwa für geänderte Modelle oder Antworten. Vorschau und fehlgeschlagene Prüfungen lassen den Snapshot unverändert.

```bash
./fetch-openapi.sh --apply
git diff --stat -- material/openapi/openapi.json
```

`--apply` lädt den aktuellen Stand erneut herunter, validiert ihn und übernimmt ihn bei Erfolg. Prüfe deshalb den Diff des tatsächlich übernommenen Stands vor dem Commit. Mit `--strict` führen unzugeordnete Pfade auch beim Import zu einem Abbruch. Abruf und Übernahme erzeugen keine PHP-Pakete.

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
git add -- material/openapi/openapi.json
git commit -m "Öffentliche ChurchTools-Spezifikation aktualisieren"
git push
```

## Ausgabe-Verzeichnisse

- Split-Artefakte: `build-splits/`
- Generierte Pakete: `build-packages/`
- Test-Artefakte: `build-tests/`
- Doku-Artefakte: `build-docs/`

## Hinweise zu Tests

- Tests werden pro generiertem Paket ausgeführt (wenn vorhanden).
- Test-Warnungen sind non-blocking.
- Test-/Doku-Dateien werden aus den veröffentlichbaren Paketordnern entfernt und separat abgelegt.

## CI / GitHub Actions

Der Workflow unter:

- `.github/workflows/generate-packages.yml`

erstellt im Job `prepare` einmalig die Splits aus der im Repository gespeicherten OpenAPI-Datei. Der Workflow lädt die Splits mit Bericht als `openapi-splits` hoch und verwendet sie in allen Paketjobs der Matrix. Beim manuellen Start lässt sich `strict` aktivieren. Dann beendet ein Split mit unzugeordneten Pfaden den Job vor der Paketmatrix, und der Bericht bleibt als Artefakt verfügbar.
