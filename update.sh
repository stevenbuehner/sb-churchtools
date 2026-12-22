#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OPENAPI_FILE="$ROOT_DIR/material/openapi/openapi.json"

VERSION="dev-local"
RUN_TESTS=true
STRICT=false
DRY_RUN=false
RECORD_SDK=false

usage() {
  cat <<'EOF'
Usage: ./update.sh [options]

Options:
  --version <version>    Version fuer generierte Pakete (default: dev-local)
  --no-tests             Paket-Tests beim Generieren nicht ausfuehren
  --record-sdk           Neue PHP-Namen und die API-Schnittstelle festschreiben
  --strict               Bei nicht zugeordneten Pfaden abbrechen
  --no-strict            Nicht zugeordnete Pfade melden (Standard)
  --dry-run              Befehle nur anzeigen, nicht ausfuehren
  -h, --help             Hilfe anzeigen
EOF
}

log() {
  printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"
}

run() {
  if $DRY_RUN; then
    printf 'DRY-RUN:'
    printf ' %q' "$@"
    printf '\n'
    return 0
  fi
  "$@"
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --version)
      if [[ $# -lt 2 || -z "$2" || "$2" == --* ]]; then
        echo "--version benötigt einen Wert" >&2
        exit 2
      fi
      VERSION="$2"
      shift 2
      ;;
    --no-tests)
      RUN_TESTS=false
      shift
      ;;
    --record-sdk)
      RECORD_SDK=true
      shift
      ;;
    --no-strict)
      STRICT=false
      shift
      ;;
    --strict)
      STRICT=true
      shift
      ;;
    --dry-run)
      DRY_RUN=true
      shift
      ;;
    -h|--help)
      usage
      exit 0
      ;;
    *)
      echo "Unbekannte Option: $1" >&2
      usage
      exit 2
      ;;
  esac
done

log "Starte Update-Pipeline"
log "Repo: $ROOT_DIR"
log "Version: $VERSION"
log "Tests: $RUN_TESTS"
log "Strict: $STRICT"

if [[ ! -s "$OPENAPI_FILE" ]]; then
  echo "Lokale openapi.json nicht gefunden: $OPENAPI_FILE" >&2
  exit 1
fi
log "Nutze lokale OpenAPI Datei: $OPENAPI_FILE"

command=(php "$ROOT_DIR/material/openapi/generate-packages.php" "--version=$VERSION")
if $STRICT; then
  command+=(--strict)
fi
if ! $RUN_TESTS; then
  command+=(--no-run-tests)
fi
if $RECORD_SDK; then
  command+=(--record-sdk)
fi

if $DRY_RUN; then
  run "${command[@]}"
  exit 0
fi

command -v jq >/dev/null || { echo "Fehlendes Kommando: jq" >&2; exit 1; }
log "Splitte OpenAPI und generiere Composer-Pakete"
run "${command[@]}"

REPORT_FILE="$ROOT_DIR/build-splits/split-report.json"
log "Split-Bericht"
jq -r '"  paths=\(.pathCount) operations=\(.operationCount) unmapped=\(.unmappedPaths|length) packages=\(.packages|keys|length)", (.unmappedPaths[] | "  - \(.)")' "$REPORT_FILE"

log "Generierte Paketgrößen"
for package_dir in "$ROOT_DIR"/build-packages/*; do
  [[ -d "$package_dir/src" ]] || continue
  file_count="$(find "$package_dir/src" -type f -name '*.php' | wc -l | tr -d ' ')"
  printf '  %s: %s src-Dateien\n' "${package_dir##*/}" "$file_count"
done
log "Update abgeschlossen"
