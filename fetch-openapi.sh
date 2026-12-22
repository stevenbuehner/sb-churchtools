#!/usr/bin/env bash
set -euo pipefail

root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
spec_dir="$root_dir/material/openapi"
snapshot="$spec_dir/openapi.json"
snapshot_version="$spec_dir/snapshot-version.json"
source_url="https://teambb.church.tools/system/runtime/swagger/openapi.json"
info_url="https://teambb.church.tools/api/info"
apply=false
full_diff=false
strict=false

usage() {
  cat <<'EOF'
Aufruf: ./fetch-openapi.sh [--apply] [--full-diff] [--strict]

Lädt den öffentlichen ChurchTools-Vertrag samt Instanzversion und zeigt die Änderungen.
  --apply       Validierten Snapshot und Versionsnachweis übernehmen
  --full-diff   Vollständigen JSON-Diff ausgeben
  --strict      Bei nicht zugeordneten Pfaden die Übernahme verweigern
EOF
}

for argument in "$@"; do
  case "$argument" in
    --apply) apply=true ;;
    --full-diff) full_diff=true ;;
    --strict) strict=true ;;
    -h|--help) usage; exit 0 ;;
    *) printf 'Unbekannte Option: %s\n' "$argument" >&2; usage >&2; exit 2 ;;
  esac
done

for dependency in curl jq php git; do
  if ! command -v "$dependency" >/dev/null; then
    printf 'Fehlendes Kommando: %s\n' "$dependency" >&2
    exit 1
  fi
done

work_dir="$(mktemp -d "$spec_dir/.openapi-import.XXXXXX")"
trap 'rm -rf -- "$work_dir"' EXIT

baseline="$work_dir/bisher.json"
candidate="$work_dir/abgerufen.json"
cp -p "$snapshot" "$baseline"
# Preserve the snapshot's permissions when the validated file replaces it.
cp -p "$baseline" "$candidate"
if [[ -f "$snapshot_version" ]]; then
  cp -p "$snapshot_version" "$work_dir/bisher-version.json"
fi

download() {
  curl --disable --fail --silent --show-error --location \
    --proto '=https' --proto-redir '=https' --connect-timeout 15 --max-time 300 \
    --retry 2 -H 'Cache-Control: no-cache' --output "$2" "$1"
}

read_instance_version() {
  download "$info_url" "$work_dir/api-info.json" || return
  jq --slurp --compact-output --exit-status '
    if length != 1 then error("Expected one response from /api/info")
    else .[0] | {version, build}
      | select((.version | type == "string" and test("^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)$"))
        and (.build | type == "string" and length > 0))
    end
  ' "$work_dir/api-info.json"
}

before_info="$(read_instance_version)"
printf 'Lade OpenAPI von %s\n' "$source_url"
download "$source_url" "$candidate"
after_info="$(read_instance_version)"
if [[ "$before_info" != "$after_info" ]]; then
  printf 'Version oder Build haben sich während des Abrufs geändert. Bitte den Abruf wiederholen.\n' >&2
  exit 1
fi
snapshot_hash="$(php -r '$digest = hash_file("sha256", $argv[1]); if ($digest === false) exit(1); echo $digest;' "$candidate")"
jq --arg sha256 "$snapshot_hash" '. + {sha256: $sha256}' <<< "$after_info" > "$work_dir/abgerufen-version.json"
printf 'ChurchTools %s\n' "$(jq -r '"\(.version) (Build \(.build))"' <<< "$after_info")"

if ! jq --slurp --exit-status '
  length == 1 and (.[0] |
    type == "object"
    and (.openapi | type == "string" and test("^3\\.[0-9]+\\.[0-9]+$"))
    and (.info | type == "object" and (.title | type == "string") and (.version | type == "string"))
    and (.paths | type == "object" and length > 0 and all(.[]; type == "object"))
    and ((has("components") | not) or (.components | type == "object"))
    and ((has("servers") | not) or (.servers | type == "array" and all(.[]; (.url | type == "string"))))
    and ((has("security") | not) or (.security | type == "array" and all(.[]; type == "object")))
  )
' "$candidate" >/dev/null; then
  printf 'Der Abruf enthält keinen gültigen OpenAPI-3-Snapshot mit Pfaden.\n' >&2
  exit 1
fi

# Reuse the same reference and package checks as the build, in an isolated output directory.
php -d memory_limit=512M "$spec_dir/split-openapi.php" \
  --input="$candidate" --out="$work_dir/splits"

show_diff() {
  local status=0
  git --no-pager diff --no-index --no-color --no-ext-diff --no-textconv "$@" || status=$?
  # Git returns 1 for differences and a higher exit code for errors.
  if [[ "$status" -gt 1 ]]; then
    return "$status"
  fi
}

list_operations() {
  jq -r '
    .paths | to_entries | sort_by(.key)[] | .key as $path
    | .value | to_entries | sort_by(.key)[]
    | select(.key | test("^(get|post|put|patch|delete|options|head|trace)$"))
    | [$path, .key, (.value.operationId // "")] | @tsv
  ' "$1"
}

if cmp -s "$baseline" "$candidate"; then
  printf 'Die abgerufene Spezifikation entspricht dem vorhandenen Snapshot.\n'
else
  printf '\nÄnderungen an der Spezifikationsdatei\n'
  show_diff --stat -- "$baseline" "$candidate"
  list_operations "$baseline" > "$work_dir/bisher.tsv"
  list_operations "$candidate" > "$work_dir/abgerufen.tsv"
  printf '\nDiff der Pfade, HTTP-Methoden und operationId-Werte\n'
  show_diff -- "$work_dir/bisher.tsv" "$work_dir/abgerufen.tsv"
  if $full_diff; then
    printf '\nVollständiger JSON-Diff\n'
    show_diff -- "$baseline" "$candidate"
  fi
fi

report="$work_dir/splits/split-report.json"
jq -r '.unmappedPaths | if length == 0 then empty else
  "\nNicht zugeordnete Pfade (\(length))", (.[] | "  - \(.)") end' "$report"
if $strict && ! jq -e '.unmappedPaths | length == 0' "$report" >/dev/null; then
  printf '\nStrict-Modus: Nicht zugeordnete Pfade verhindern die Übernahme.\n' >&2
  exit 1
fi

if $apply; then
  if ! cmp -s "$baseline" "$snapshot" ||
    { [[ -e "$snapshot_version" || -e "$work_dir/bisher-version.json" ]] &&
      ! cmp -s "$work_dir/bisher-version.json" "$snapshot_version"; }; then
    printf 'Der lokale Snapshot wurde während des Abrufs geändert. Bitte den Diff erneut erstellen.\n' >&2
    exit 1
  fi
  if ! cmp -s "$baseline" "$candidate"; then
    mv -f -- "$candidate" "$snapshot"
    printf '\nSnapshot aktualisiert: %s\n' "$snapshot"
  fi
  if ! cmp -s "$work_dir/abgerufen-version.json" "$snapshot_version"; then
    mv -f -- "$work_dir/abgerufen-version.json" "$snapshot_version"
    printf 'Versionsnachweis aktualisiert: %s\n' "$snapshot_version"
  fi
else
  printf '\nVorschau abgeschlossen. Mit --apply lässt sich der Abruf übernehmen.\n'
fi
