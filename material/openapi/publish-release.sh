#!/usr/bin/env bash
set -euo pipefail

packages="$RUNNER_TEMP/release-packages"
snapshot="$RUNNER_TEMP/release-snapshot/snapshot-version.json"
work="$(mktemp -d "$RUNNER_TEMP/churchtools-release.XXXXXX")"
trap 'rm -rf -- "$work"' EXIT
tag="v$VERSION"
generator_url="https://github.com/$GITHUB_REPOSITORY/tree/$GENERATOR_COMMIT"

[[ "$VERSION" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]
[[ "$RELEASE_OWNER" =~ ^[A-Za-z0-9-]+$ && "$GENERATOR_COMMIT" =~ ^[a-f0-9]{40}$ ]]
if ! jq -e --arg version "$VERSION" '
  .version == $version and (.sha256 | test("^[a-f0-9]{64}$"))
' "$snapshot" >/dev/null; then
  echo "The release artifact does not carry the matching snapshot evidence." >&2
  exit 1
fi
printf '%s  %s\n' "$(jq -er .sha256 "$snapshot")" "$RUNNER_TEMP/release-snapshot/openapi.json" |
  sha256sum --check --status

jq -er '[.include[].name, "churchtools-runtime-client"] | .[]' \
  "$packages/package-matrix.json" > "$work/names"
: > "$work/dependencies"
while IFS= read -r name; do
  [[ "$name" =~ ^churchtools-[a-z0-9]+(-[a-z0-9]+)*$ ]]
  printf '%s %s\n' "$name" "$name" >> "$work/dependencies"
  jq -r --arg name "$name" --arg version "$VERSION" '
    if .name != ("stevenbuehner/" + $name) or .version != $version
    then error("Unexpected Composer package or version for " + $name)
    else (.require // {} | to_entries[]
      | select(.key | startswith("stevenbuehner/churchtools-"))
      | if .value != $version then error("Unexpected SDK dependency version: " + .key)
        else "\(.key | split("/")[1]) \($name)" end)
    end
  ' "$packages/$name/composer.json" >> "$work/dependencies"
done < "$work/names"
tsort "$work/dependencies" > "$work/order"
if ! cmp -s <(sort "$work/names") <(sort "$work/order"); then
  echo "The release is missing a required Composer package." >&2
  exit 1
fi

gh auth setup-git
# Prepare every repository before pushing any release tags.
while IFS= read -r name; do
  repo="$RELEASE_OWNER/$name"
  if [[ "${repo,,}" == "${GITHUB_REPOSITORY,,}" ]]; then
    echo "The generator repository cannot be a package destination." >&2
    exit 1
  fi
  branch="$(gh api "repos/$repo" --jq '
    if .visibility == "public" and .archived == false and .fork == false
    then .default_branch else error("Expected a writable public release repository") end
  ')"
  git check-ref-format "refs/heads/$branch"
  printf '%s\n' "$branch" > "$work/$name.branch"

  checkout="$work/$name"
  git init --quiet --initial-branch="$branch" "$checkout"
  git -C "$checkout" remote add origin "https://github.com/$repo.git"
  refs="$(git -C "$checkout" ls-remote --refs origin "refs/heads/$branch" "refs/tags/$tag")"
  if grep -Fq $'\t'"refs/heads/$branch" <<< "$refs"; then
    git -C "$checkout" fetch --quiet --depth=1 --no-tags origin "refs/heads/$branch"
    git -C "$checkout" reset --quiet --hard FETCH_HEAD
    if ! git -C "$checkout" show HEAD:composer.json |
      jq -e --arg name "stevenbuehner/$name" '.name == $name' >/dev/null; then
      echo "$repo must be empty or already contain the expected Composer package." >&2
      exit 1
    fi
    git -C "$checkout" rm -qr -- .
  fi

  cp -R "$packages/$name/src" "$checkout/src"
  jq 'del(.version)' "$packages/$name/composer.json" > "$checkout/composer.json"
  jq --arg repository "$GITHUB_REPOSITORY" --arg commit "$GENERATOR_COMMIT" \
    '. + {generator: $repository, commit: $commit}' "$snapshot" > "$checkout/sdk-release.json"

  if [[ "$name" == churchtools-runtime-client ]]; then
    cp "$packages/$name/LICENSE" "$checkout/LICENSE"
    sed "s|\.\./\.\./README\.md|$generator_url/README.md|g" "$packages/$name/README.md" > "$checkout/README.md"
  else
    cp LICENSE "$checkout/LICENSE"
    source_url='https://teambb.church.tools/system/runtime/swagger/openapi.json'
    license_url='https://creativecommons.org/licenses/by/4.0/'
    jq -e --arg license_url "$license_url" '.info.license.url == $license_url' \
      "$RUNNER_TEMP/release-snapshot/openapi.json" >/dev/null
    jq '.license = "MIT AND CC-BY-4.0"' "$checkout/composer.json" > "$checkout/manifest.json"
    mv "$checkout/manifest.json" "$checkout/composer.json"
    printf '# %s\n\nInstallation: %s\n\n[SDK-Dokumentation und Quellprojekt](%s)\n\nDie enthaltenen API-Beschreibungen basieren auf der [ChurchTools OpenAPI-Spezifikation](%s) unter [CC BY 4.0](%s). Sie wurden für die PHP-Generierung verarbeitet und auf Fachpakete verteilt. Der SDK-Code steht unter MIT.\n' \
      "$name" "\`composer require stevenbuehner/$name\`" "$generator_url" "$source_url" "$license_url" > "$checkout/README.md"
  fi

  git -C "$checkout" add -- .
  candidate_tree="$(git -C "$checkout" write-tree)"
  if grep -Fq $'\t'"refs/tags/$tag" <<< "$refs"; then
    git -C "$checkout" fetch --quiet --depth=1 --no-tags origin "refs/tags/$tag"
    if [[ "$(git -C "$checkout" rev-parse 'FETCH_HEAD^{tree}')" != "$candidate_tree" ]]; then
      echo "$repo already has $tag with different contents; refusing to replace it." >&2
      exit 1
    fi
    touch "$work/$name.published"
  else
    git -C "$checkout" -c user.name='ChurchTools SDK Release' \
      -c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
      commit --quiet --allow-empty -m "ChurchTools SDK $VERSION bereitstellen"
  fi
done < "$work/order"

while IFS= read -r name; do
  if [[ -f "$work/$name.published" ]]; then
    printf '%s ist bereits unter %s veröffentlicht.\n' "$name" "$tag"
    continue
  fi
  branch="$(cat "$work/$name.branch")"
  git -C "$work/$name" push --atomic origin "HEAD:refs/heads/$branch" "HEAD:refs/tags/$tag"
done < "$work/order"
