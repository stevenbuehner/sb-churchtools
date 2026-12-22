# AGENTS.md

## Projektauftrag

Aus der öffentlichen OpenAPI-3.1-Beschreibung von ChurchTools entstehen modulare **PHP-Clients** für Composer. Dieses Repository pflegt den versionierten API-Vertrag, seine Aufteilung, die Generatorlogik und das gemeinsame Runtime-Paket. Die ChurchTools-Instanz stellt die API bereit.

## Wo Änderungen hingehören

| Bereich                                                    | Datei oder Verzeichnis                                                                                   |
| ---------------------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| Stand des veröffentlichten API-Vertrags                    | `material/openapi/openapi.json`                                                                          |
| Paketnamen, Pfadpräfixe und Tag-Zuordnung                  | `material/openapi/split-packages.json`                                                                   |
| Pfadzuordnung, Komponenten und Split-Bericht               | `material/openapi/split-openapi.php`                                                                     |
| PHP-Generierung, Composer-Metadaten und Artefaktaufteilung | `material/openapi/generate-packages.php`, `swagger.conf.json` und `templates/` unter `material/openapi/` |
| Lokaler Einstieg und CI                                    | `fetch-openapi.sh`, `update.sh`, `.github/workflows/generate-packages.yml`                               |
| Gemeinsamer Guzzle-Transport, Login und Cookies            | `packages/churchtools-runtime-client/`                                                                   |

Pflege Generatoränderungen an ihren Eingaben, Regeln oder Vorlagen. Von `build-splits/`, `build-packages/`, `build-tests/` und `build-docs/` gehören nur die vorhandenen `.gitkeep`-Dateien ins Repository.

## Spezifikation aktualisieren

- Nutze `./fetch-openapi.sh` für die Vorschau. Der Abruf validiert den temporären Download und zeigt Dateistatistik, Endpunkt-Diff und unzugeordnete Pfade. Mit `--full-diff` siehst du die gesamte Änderung. `--apply` lädt den Stand erneut herunter und ersetzt den Snapshot erst nach erfolgreicher Prüfung. Prüfe den Diff des übernommenen Stands, bevor du ihn committest.
- Vergleiche beim Update mindestens hinzugefügte und entfernte Pfade und Methoden, `operationId`, Pflichtfelder, Typen und Antwortschemas. Prüfe die Paketzuordnung und neue `unmappedPaths`. Auch bei unverändertem `info.version` kann sich die PHP-Schnittstelle ändern.
- Builds verwenden den eingecheckten Snapshot. `update.sh` lädt die Spezifikation nicht herunter. In der CI kann ein manueller Dispatch einen anderen Spezifikationspfad im Checkout wählen.
- Verwende für HTTP-Aufrufe der erzeugten Clients die eigene ChurchTools-Instanz mit `/api` als Basis-URL. Zugangsdaten, Login-Token, Cookie-Dateien und private Schlüssel gehören weder in den Snapshot noch in Logs oder Artefakte.

## Verhalten bewahren

- **Zuordnung pro Pfad.** Der Splitter übernimmt das gesamte Path Item mit allen Methoden und Pfadparametern. Das längste literale Präfix gewinnt. Bei Gleichstand gewinnt der erste Eintrag in der Konfiguration. Ohne Präfixtreffer gilt der erste passende Paket-Tag aus den Tags aller Operationen des Pfads. Prüfe Überlappungen wie `/login` und `/login/totp`, wenn du die Regeln änderst.
- **Unzugeordnete Pfade sichtbar halten.** Der Fallback `churchtools-unmapped` ist ein Split-Artefakt außerhalb der Composer-Paketliste und der CI-Matrix. `split-report.json` listet die Pfade samt Vergleich zum vorherigen Bericht, falls vorhanden. Standardmäßig erscheinen sie im Bericht. Mit `--strict` bricht der lokale Ablauf ab, nachdem der Splitter den Bericht geschrieben hat. Die gleichnamige CI-Eingabe blockiert die Paketmatrix, der Bericht bleibt verfügbar.
- **Autonome Splits.** Der Splitter übernimmt transitive lokale Komponentenreferenzen, Discriminator-Zuordnungen und global oder pro Operation verwendete Security Schemes. Fehlende lokale JSON-Pointer-Ziele führen vor dem Schreiben neuer Splits zu einem Fehler. Prüfe bei Änderungen besonders zyklische Referenzen, Auth-Ausnahmen und die Form leerer JSON-Objekte.
- **Stabile PHP-Schnittstelle.** Behandle die erzeugten Composer-Namen und PHP-Klassen als gemeinsam versionierte SDK-Schnittstelle. Alle generierten Klassen verwenden `StevenBuehner\ChurchTools`. Ein Pfad mit HTTP-Methode hat einen Besitzer. Gemeinsam genutzte Modelle und Hilfsklassen gehören zu `churchtools-common`, Fachpakete beziehen ihre Abhängigkeit aus den erzeugten PHP-Referenzen. Halte den Runtime-Code von den fachlichen Endpunkten getrennt. Das [Runtime-README](packages/churchtools-runtime-client/README.md) zeigt den Konfigurationsadapter und die Übergabe des Guzzle-Clients an eine generierte API-Klasse.
- **Versionen und Artefakte.** CI verwendet PHP 8.2, Java 21 und OpenAPI Generator 7.21.0 mit der lokalen PHP-Generatorerweiterung. Alle generierten Segmente einschließlich Auth erhalten pro Lauf dieselbe SDK-Version. Die Runtime pflegt ihre Version separat. Anwendungen fordern Auth und Runtime nach Bedarf an. Der Workflow lädt SDK-, Runtime-, Test- und Doku-Artefakte hoch. Die [Installationsanleitung](README.md#installation-mit-composer) beschreibt die lokalen Composer-Repositories für Checkout und CI-Download.

## Lokal arbeiten und verifizieren

Bei Änderungen an CI-/Workflow-Konfiguration und zugehörigen Hilfsskripten keine Tests hinzufügen, erweitern oder ausführen, sofern der Nutzer dies nicht ausdrücklich beauftragt. Syntax-/Lint- und Sichtprüfung genügen. Diese Vorgabe gilt auch für PHP- oder JavaScript-Hilfsskripte. Bestehende automatische CI-Prüfungen bleiben bestehen.

Arbeitsänderungen in sinnvollen Teilabschnitten mit einer kurzen deutschen Commit-Beschreibung festhalten.

- Verwende je nach Änderung `bash -n update.sh`, `php -l <Datei>`, `jq` zur JSON-Syntaxprüfung sowie Sichtprüfung der YAML, Generatorargumente und Paketmetadaten. Für Diagnosen an generiertem Code dieselbe Generatorversion wie CI verwenden.
- Nach einem Spec-Update `./update.sh --no-tests --record-sdk` ausführen und die Änderungen an `material/openapi/php-names.json` und `php-api.json` prüfen. Bereits vergebene Namen im Register belassen, auch wenn ihre Route oder ihr Modell entfällt. Die CI vergleicht das generierte PHP-API-Inventar mit dem letzten veröffentlichten stabilen Release; ein inkompatibler Stand erfordert eine höhere SDK-Hauptversion.
- Für eine lokale Generierung ohne die vorhandenen Pakettests verwende `./update.sh --no-tests --version 1.2.3`. `--dry-run` zeigt den Aufruf, ohne den Generator zu starten oder einen vorhandenen Bericht auszuwerten. CI erstellt den Split und das SDK einmal im Job `prepare`. Die Matrix wird aus den erzeugten Paketen abgeleitet.
- Die Generierung ersetzt die Paket-, Test- und Doku-Ausgabewurzeln nach erfolgreicher Generierung und Aufteilung. Für isolierte Läufe neue temporäre Pfade über `--splits=…`, `--build=…`, `--build-tests=…` und `--build-docs=…` übergeben. Split-Verzeichnisse werden nicht vollständig geleert. Nutze einen frischen Split-Pfad, wenn Paketregeln oder Pfade entfernt wurden.
- Die bestehenden generierten Tests laufen einmal gegen das SDK vor der Aufteilung. Ein PHPUnit-Exitcode ungleich null wird als Warnung gesammelt. Vor dem Upload prüft `material/openapi/check-package.sh` für jedes SDK-Segment und die Runtime die PHP-Syntax, das Composer-Manifest und den PSR-4-Autoloader. Das Paket muss sich außerdem als Abhängigkeit einer frischen Composer-Anwendung aus einem `path`-Repository installieren lassen.

## Prioritäten für Folgeänderungen

1. **Generatorvalidierung klären.** Der Splitter prüft die Grundstruktur und lokale JSON-Pointer. `--skip-validate-spec` umgeht weiterhin die Generatorvalidierung. Kläre vor einer Änderung des Flags, welche zusätzlichen OpenAPI-Regeln der gepinnte Generator für die Upstream-Spezifikation und ihre Splits meldet.
2. **PHP-Vorlagen mit dem Generator pflegen.** `-t material/openapi/templates` lädt `model_generic.mustache` und `composer.mustache` direkt aus diesem Verzeichnis. Übernimm bei Generator-Upgrades die aktuelle PHP-Modellvorlage und trage den Guard für leere Property-Namen erneut ein. JMustache 1.16 behandelt leere Strings standardmäßig als wahr, daher prüft der Guard explizit `name.isEmpty`. [OpenAPI Generator – Template-Auflösung](https://openapi-generator.tech/docs/templating/)
3. **Composer-Verteilung pflegen.** Die Installation erfolgt aus versionierten Paketordnern über Composer-`path`-Repositories. CI-Entwicklungsstände erhalten eine Kennung pro Workflow-Ausführung. Bei einer künftigen Registry-Veröffentlichung stabile SDK-Versionen jeweils nur einem Paketstand zuordnen und die eigenständige Runtime-Version bei Änderungen dieses Pakets pflegen.
4. **Gemeinsame Build-Vorgaben pflegen.** Die Datei `material/openapi/generator-version.txt` legt die Generatorversion für lokale und CI-Builds fest. `--strict` oder die gleichnamige Workflow-Eingabe aktivieren den Abbruch bei unzugeordneten Pfaden. Die Paketmatrix stammt aus dem Inventar des gemeinsamen Builds. Prüfe Routenbestand, Modellnamen und Typreferenzen vor dem Upload.
5. **Upstream-Import prüfen.** Nutze den separaten Abruf mit Vorschau und bewerte die Spec-Änderungen im Git-Diff. Dokumentiere notwendige Upstream-Korrekturen und entscheide ausdrücklich über neue unzugeordnete Pfade, bevor sie in ein veröffentlichtes SDK einfließen.

## OpenAPI-Skill und Referenzen

- Nutze den Community-Skill [`wshobson/agents/openapi-spec-generation`](https://skills.sh/wshobson/agents/openapi-spec-generation) als ergänzende Anleitung, wenn du OpenAPI-3.1-Verträge, Komponenten oder Validierungsregeln bearbeitest. Ist der Skill lokal verfügbar, lies seine `SKILL.md`. Für PHP-Optionen und den ChurchTools-Workflow gelten die gepinnte Generatorversion und diese Datei. Beispiele des Skills zur Erstellung eigener API-Verträge oder SDKs anderer Sprachen sind für diesen Build optionales Hintergrundmaterial.
- Für PHP-Codegen und Mustache-Overrides verwende die [PHP-Generatoroptionen](https://openapi-generator.tech/docs/generators/php/), die [CLI-Dokumentation](https://openapi-generator.tech/docs/usage/) und die [PHP-Templates in v7.21.0](https://github.com/OpenAPITools/openapi-generator/tree/v7.21.0/modules/openapi-generator/src/main/resources/php).
