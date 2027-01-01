#!/usr/bin/env bash
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at https://mozilla.org/MPL/2.0/.
#
# Publish one package of this monorepo to its read-only mirror, for one release tag.
#
# Every input arrives in the environment, so nothing a tag is named can become shell:
#
#   TAG          the release being published, e.g. v0.1.0
#   SOURCE_SHA   the monorepo commit that tag points at
#   PREFIX       the package's directory, e.g. packages/core
#   REMOTE       where the mirror lives: a URL carrying the token in CI, a path in the tests
#   MIN_TAG      first stable tag (required for plugin-sdk and plugin-guidelines, v1.2.0 or later)
#   REVIEWED_SDK_TAG           SDK release tag covered by the reviewed pair
#   REVIEWED_CORE_REQUIREMENT  exact stable Core requirement covered by the reviewed pair
#   MAIN_REF     this clone's view of the monorepo's main branch, e.g. origin/main
#   RETRY_DELAY  seconds between attempts to move the mirror's main (default 5; the tests use 0)
#
# ⚠️ WHAT IT DOES, in the order it does it:
#
#   1. Refuses a tag that is not a release name Composer resolves. Git accepts `;`, `$`, `|` and backticks in ref
#      names, and a name is not a thing to run — but it also accepts `v1.0.0-01` and `v1.0.0-foo`, which Composer's
#      version parser rejects, so a looser check would publish a release Packagist cannot install. The accepted
#      forms are narrower than Composer's on purpose: `vX.Y.Z`, optionally `-alpha`, `-beta` or `-RC` with a number,
#      and no leading zeros anywhere.
#   2. Splits the package with `git subtree split`, so the mirror carries the package's real history — the
#      same commits, authors and messages, which is what makes consecutive releases fast-forwards of each other.
#   3. Pushes the tag. Tags are never forced: a release that already exists with different content is refused.
#   4. Moves the mirror's main to the release only when the tag is on the monorepo's main and the mirror's main
#      does not already contain it — so a release cut from an older line, or published late, cannot drag main
#      backwards.
#   5. Pushes main without force, retrying when a concurrent release got there first. The retry re-reads the
#      mirror, so losing the race to a newer release ends in "already contains", not in an overwrite.
#
# See .github/workflows/split-packages.yml for why this is not a marketplace action any more.
set -euo pipefail

: "${TAG:?TAG is required}"
: "${SOURCE_SHA:?SOURCE_SHA is required}"
: "${PREFIX:?PREFIX is required}"
: "${REMOTE:?REMOTE is required}"
: "${MAIN_REF:?MAIN_REF is required}"
RETRY_DELAY="${RETRY_DELAY:-5}"
MIN_TAG="${MIN_TAG:-}"
REVIEWED_SDK_TAG="${REVIEWED_SDK_TAG:-}"
REVIEWED_CORE_REQUIREMENT="${REVIEWED_CORE_REQUIREMENT:-}"

number='(0|[1-9][0-9]*)'

if [[ ! "$TAG" =~ ^v${number}\.${number}\.${number}(-(alpha|beta|RC)(\.?${number})?)?$ ]]; then
  echo "Refusing to publish [$TAG]: a release tag is vX.Y.Z, optionally followed by -alpha, -beta or -RC and a" >&2
  echo "number (v1.0.0-beta.2, v1.0.0-RC1), with no leading zeros — the forms Composer resolves." >&2
  exit 1
fi

if [[ ! "$PREFIX" =~ ^packages/([a-z][a-z0-9-]*)$ ]]; then
  echo "Refusing to publish: PREFIX must name one package directory." >&2
  exit 1
fi
package=${BASH_REMATCH[1]}

# Check the destination before even an early-tag skip, so wrong configuration cannot appear healthy.
# The real release remote names the fixed organisation; tests use an absolute local bare repository.
if [[ "$REMOTE" =~ ^https://x-access-token:[^/@]+@github\.com/kitsune-cms/${package}\.git$ ]]; then
  :
elif [[ "$REMOTE" == /* && "$REMOTE" == */"$package".git ]]; then
  :
else
  echo "Refusing to publish $package: the mirror destination does not match its package." >&2
  exit 1
fi

# Both arguments have validated decimal components without leading zeros. Compare lengths
# then digits so a version component cannot wrap around in shell arithmetic.
before_stable() {
  local LC_ALL=C version=${1#v} i
  local -a candidate minimum
  IFS=. read -r -a candidate <<< "${version%%-*}"
  IFS=. read -r -a minimum <<< "${2#v}"
  for i in 0 1 2; do
    if (( ${#candidate[i]} != ${#minimum[i]} )); then
      (( ${#candidate[i]} < ${#minimum[i]} ))
      return
    fi
    if [[ "${candidate[i]}" != "${minimum[i]}" ]]; then
      [[ "${candidate[i]}" < "${minimum[i]}" ]]
      return
    fi
  done
  [[ "$version" == *-* ]]
}

if [[ -n "$MIN_TAG" && ! "$MIN_TAG" =~ ^v${number}\.${number}\.${number}$ ]]; then
  echo "Refusing to publish: MIN_TAG must be a stable vX.Y.Z release." >&2
  exit 1
fi

if [[ "$package" == plugin-sdk || "$package" == plugin-guidelines ]]; then
  if [[ -z "$MIN_TAG" ]] || before_stable "$MIN_TAG" v1.2.0; then
    echo "Refusing to publish $package: set MIN_TAG to v1.2.0 or later." >&2
    exit 1
  fi
fi

if [[ -n "$MIN_TAG" ]] && before_stable "$TAG" "$MIN_TAG"; then
  echo "Skipping $PREFIX at $TAG: publication starts at $MIN_TAG."
  exit 0
fi

if [[ "$package" == plugin-sdk && "$TAG" != "$REVIEWED_SDK_TAG" ]]; then
  echo "Refusing to publish plugin-sdk: review the SDK/Core pair for $TAG." >&2
  exit 1
fi

split=$(git subtree split -q --prefix="$PREFIX" "$SOURCE_SHA")

if [[ ! "$split" =~ ^[0-9a-f]{40}$ ]]; then
  echo "Refusing to publish $TAG: the split of $PREFIX at $SOURCE_SHA did not produce a commit." >&2
  exit 1
fi

if [[ "$package" != core ]]; then
  if ! manifest=$(git show "${split}:composer.json") \
    || ! php -r '
      try { $manifest = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR); }
      catch (Throwable $error) { exit(1); }
      exit(($manifest["name"] ?? null) === $argv[1] ? 0 : 1);
    ' -- "kitsune/$package" <<< "$manifest"; then
    echo "Refusing to publish $package: its Composer name does not match the mirror." >&2
    exit 1
  fi

  if [[ "$package" == plugin-sdk ]]; then
    if [[ ! "$REVIEWED_CORE_REQUIREMENT" =~ ^${number}\.${number}\.${number}$ ]] \
      || ! php -r '
        try { $manifest = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR); }
        catch (Throwable $error) { exit(1); }
        exit(($manifest["require"]["kitsune/core"] ?? null) === $argv[1] ? 0 : 1);
      ' -- "$REVIEWED_CORE_REQUIREMENT" <<< "$manifest"; then
      echo "Refusing to publish plugin-sdk: its kitsune/core requirement has not been reviewed for this release." >&2
      exit 1
    fi
  fi
fi

git push --quiet "$REMOTE" "$split:refs/tags/$TAG"
echo "Published $TAG as $split."

if ! git merge-base --is-ancestor "$SOURCE_SHA" "$MAIN_REF"; then
  echo "$TAG is not on the monorepo's main, so the mirror's main is left where it is."
  exit 0
fi

mirror_main=refs/kitsune-split/mirror-main

for attempt in 1 2 3 4 5; do
  # An empty mirror has no main to fetch, and that is the first release rather than an error.
  if git fetch --quiet "$REMOTE" "+refs/heads/main:$mirror_main" 2>/dev/null \
    && git merge-base --is-ancestor "$split" "$mirror_main"; then
    echo "The mirror's main already contains $TAG."
    exit 0
  fi

  if git push --quiet "$REMOTE" "$split:refs/heads/main" 2>/dev/null; then
    echo "The mirror's main is now $TAG."
    exit 0
  fi

  sleep $((attempt * RETRY_DELAY))
done

echo "Could not move the mirror's main to $TAG: it holds history this split does not contain. A mirror" >&2
echo "created with a README or licence of its own is refused rather than overwritten; it must start empty." >&2
exit 1
