#!/usr/bin/env bash
set -euo pipefail

spec_dir=material/openapi
requested=${REQUESTED_VERSION:-}
latest=${PREVIOUS_RELEASE_TAG:-}
stable='^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$'

if [[ -n "$requested" ]]; then
  version=${requested#v}
  if [[ ! "$version" =~ $stable ]]; then
    echo "Expected a stable version for resuming a release." >&2
    exit 1
  fi
else
  bash ./fetch-openapi.sh --apply --strict
  version="$(php "$spec_dir/read-snapshot-version.php" "$spec_dir/openapi.json" "$spec_dir/snapshot-version.json")"
fi

tag="v$version"
latest_version=${latest#v}
if [[ "$version" == "$latest_version" ]]; then
  echo "::notice::ChurchTools $version is already published. Its snapshot and package tags are immutable."
  exit 0
fi
if [[ "$latest_version" =~ $stable && "$(printf '%s\n' "$latest_version" "$version" | sort -V | head -n 1)" == "$version" ]]; then
  echo "::notice::ChurchTools $version is older than the last release $latest_version."
  exit 0
fi

existing_tag="$(git ls-remote --refs --tags origin "refs/tags/$tag")"
if [[ -n "$existing_tag" ]]; then
  git fetch --no-tags origin "refs/tags/$tag"
  git checkout --force --detach FETCH_HEAD
  captured="$(php "$spec_dir/read-snapshot-version.php" "$spec_dir/openapi.json" "$spec_dir/snapshot-version.json")"
  if [[ "$captured" != "$version" ]]; then
    echo "Existing tag $tag does not match its verified snapshot." >&2
    exit 1
  fi
  frozen=true
elif [[ -n "$requested" ]]; then
  echo "No frozen release found at $tag. Leave version empty to import the current upstream snapshot." >&2
  exit 1
else
  frozen=false
  if [[ -n "${PREVIOUS_RELEASE_COMMIT:-}" ]]; then
    git show "$PREVIOUS_RELEASE_COMMIT:$spec_dir/openapi.json" |
      jq -cS 'del(.info.version)' > "$RUNNER_TEMP/previous-canonical-openapi.json"
    jq -cS 'del(.info.version)' "$spec_dir/openapi.json" > "$RUNNER_TEMP/current-canonical-openapi.json"
    if cmp -s "$RUNNER_TEMP/previous-canonical-openapi.json" "$RUNNER_TEMP/current-canonical-openapi.json" &&
      git diff --quiet "$PREVIOUS_RELEASE_COMMIT" HEAD -- \
        "$spec_dir"/{codegen,templates,generator-version.txt,generate-packages.php,sdk-layout.php,sdk-api.php,split-openapi.php,split-packages.json,swagger.conf.json} \
        packages/churchtools-runtime-client/{src,composer.json}; then
      echo "::notice::No changes to OpenAPI, code generation or runtime since $latest. Skipping release $version."
      exit 0
    fi
  fi

  jq -e --slurpfile previous "$RUNNER_TEMP/release-php-names.json" '
    . as $branch
    | $previous[0] as $released
    | [
        $released | to_entries[] | .key as $group | .value | to_entries[]
        | select($branch[$group][.key] != null and $branch[$group][.key] != .value)
        | "\(.key) in \($group)"
      ] as $conflicts
    | if $conflicts == [] then $branch * $released
      else error("Synchronize the released name registry first: " + ($conflicts | join(", ")))
      end
  ' "$spec_dir/php-names.json" > "$RUNNER_TEMP/merged-php-names.json"
  mv "$RUNNER_TEMP/merged-php-names.json" "$spec_dir/php-names.json"
fi

{
  printf 'version=%s\n' "$version"
  printf 'release=true\n'
  printf 'publish=true\n'
  printf 'frozen=%s\n' "$frozen"
  printf 'source_sha=%s\n' "$(git rev-parse HEAD)"
} >> "$GITHUB_OUTPUT"
