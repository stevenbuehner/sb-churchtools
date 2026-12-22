#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 1 ]]; then
  printf 'Aufruf: %s <Paketverzeichnis>\n' "$0" >&2
  exit 2
fi

package_dir="$(cd "$1" && pwd)"
manifest="$package_dir/composer.json"
work_dir="$(mktemp -d)"
trap 'rm -rf -- "$work_dir"' EXIT

if [[ ! -d "$package_dir/src" || -z "$(find "$package_dir/src" -type f -name '*.php' -print -quit)" ]]; then
  printf 'Keine PHP-Quelldateien in %s/src\n' "$package_dir" >&2
  exit 1
fi

find "$package_dir/src" -type f -name '*.php' -print0 | xargs -0 -n 1 php -l

composer --working-dir="$package_dir" --no-plugins --no-scripts validate --no-check-publish
# Strict PSR checks apply to the root package only. Keep the generated autoloader out of the artifact.
COMPOSER_VENDOR_DIR="$work_dir/package-autoload" \
  composer --working-dir="$package_dir" --no-plugins --no-scripts dump-autoload \
    --no-dev --optimize --strict-psr --strict-ambiguous

name="$(jq -er '.name' "$manifest")"
version="$(jq -er '.version' "$manifest")"
mkdir "$work_dir/consumer"
jq -n --arg name "$name" --arg version "$version" --arg package_paths "$(dirname "$package_dir")/churchtools-*" '
  {
    repositories: [{type: "path", url: $package_paths, options: {symlink: false}}],
    require: {($name): $version},
    "minimum-stability": (if $version | startswith("dev-") then "dev"
      elif $version | contains("-alpha") then "alpha"
      elif $version | contains("-beta") then "beta"
      elif $version | contains("-RC") then "RC"
      else "stable" end),
    "prefer-stable": true
  }
' > "$work_dir/consumer/composer.json"

# Install from the same kind of path repository that downstream applications use.
composer --working-dir="$work_dir/consumer" --no-plugins --no-scripts install \
  --no-dev --no-interaction --no-progress
