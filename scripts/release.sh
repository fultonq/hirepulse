#!/usr/bin/env bash
# Cut a release: bump the deploy default, tag, wait for CI to publish images, create the GitHub release.
#
#   scripts/release.sh 1.0.2              release v1.0.2
#   scripts/release.sh 1.0.2 --dry-run    run every check and show the plan; change nothing
#
# Before running:
#   1. Add a "## 1.0.2" section to CHANGELOG.md (it becomes the release notes). It may be
#      uncommitted; it is included in the release commit.
#   2. Be on an up-to-date, otherwise clean main branch, with `gh` logged in.
#
# Steps: preflight checks -> set APP_VERSION in .env.example -> local gates -> commit
#        -> push main -> tag + push -> wait for the tag's CI run -> verify images on GHCR
#        -> create the GitHub release (marked latest).
# If CI fails, no release is created. The tag stays: fix forward with a new patch version.
set -euo pipefail

cd "$(dirname "$0")/.."

REGISTRY_OWNER="fultonq"
IMAGES=(hirepulse-app hirepulse-web)
WORKFLOW="ci"

die() { echo "error: $*" >&2; exit 1; }
step() { echo "==> $*"; }

usage() { sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; }

version=""
dry_run=false
for arg in "$@"; do
  case "$arg" in
    --dry-run) dry_run=true ;;
    -h|--help) usage; exit 0 ;;
    -*) die "unknown option: $arg (see --help)" ;;
    *) [ -z "$version" ] || die "only one version may be given"; version="${arg#v}" ;;
  esac
done
[ -n "$version" ] || { usage; exit 2; }
[[ "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]] \
  || die "version must be MAJOR.MINOR.PATCH (e.g. 1.0.2), got '$version'"
tag="v$version"

# ------------------------------------------------------------------ preflight
step "Preflight checks for $tag"

for cmd in git gh python3 php curl; do
  command -v "$cmd" >/dev/null || die "'$cmd' is required"
done
gh auth status >/dev/null 2>&1 || die "gh is not logged in (run: gh auth login)"

branch="$(git rev-parse --abbrev-ref HEAD)"
[ "$branch" = main ] || die "releases are cut from main (current branch: $branch)"

dirty="$(git status --porcelain | grep -Ev '^[ M][ M] CHANGELOG.md$' || true)"
[ -z "$dirty" ] || die "working tree has changes other than CHANGELOG.md:"$'\n'"$dirty"

git fetch --quiet --tags origin
[ "$(git rev-parse HEAD)" = "$(git rev-parse origin/main)" ] \
  || die "local main differs from origin/main (pull or push first)"

if git rev-parse -q --verify "refs/tags/$tag" >/dev/null; then
  die "tag $tag already exists"
fi

latest="$(git tag --list 'v*' | sed 's/^v//' | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' \
  | sort -t. -k1,1n -k2,2n -k3,3n | tail -n1 || true)"
if [ -n "$latest" ]; then
  newest="$(printf '%s\n%s\n' "$latest" "$version" | sort -t. -k1,1n -k2,2n -k3,3n | tail -n1)"
  [ "$newest" = "$version" ] && [ "$latest" != "$version" ] \
    || die "$tag is not newer than the latest release v$latest"
fi

notes_body="$(awk -v v="$version" '
  $0 ~ "^## " v "([^0-9.]|$)" { found = 1; next }
  found && /^## / { exit }
  found { print }
' CHANGELOG.md | sed -e '/./,$!d')"
[ -n "$(printf '%s' "$notes_body" | tr -d '[:space:]')" ] \
  || die "CHANGELOG.md has no non-empty '## $version' section"

previous="${latest:+v$latest}"
echo "    branch main @ $(git rev-parse --short HEAD), previous release: ${previous:-none}"

if $dry_run; then
  echo
  echo "Dry run: all checks passed. Would:"
  echo "  - set APP_VERSION=$tag in .env.example"
  echo "  - run static checks, secret scan and unit tests"
  echo "  - commit 'Release $tag', push main, create and push tag $tag"
  echo "  - wait for the '$WORKFLOW' workflow on $tag, verify ${IMAGES[*]} :$tag on ghcr.io/$REGISTRY_OWNER"
  echo "  - create GitHub release '$tag' (latest) with these notes:"
  echo "--------------------------------------------------------------------"
  printf '%s\n' "$notes_body"
  echo "--------------------------------------------------------------------"
  exit 0
fi

# ------------------------------------------------------------------ prepare
step "Setting APP_VERSION=$tag in .env.example"
grep -q '^APP_VERSION=' .env.example || die ".env.example has no APP_VERSION line"
tmp="$(mktemp)"
sed "s/^APP_VERSION=.*/APP_VERSION=$tag/" .env.example > "$tmp" && cat "$tmp" > .env.example && rm -f "$tmp"

step "Running local release gates"
python3 tests/static_check.py
python3 scripts/secret_scan.py
APP_ENV=testing DB_NAME= php tests/run.php | tail -n 1   # unit tests; CI runs the integration suite
find . -name __pycache__ -type d -prune -exec rm -rf {} +

step "Committing and pushing"
git add CHANGELOG.md .env.example
if git diff --cached --quiet; then
  echo "    nothing to commit (CHANGELOG and .env.example already up to date)"
else
  git commit --quiet -m "Release $tag"
fi
git push --quiet origin main

step "Tagging $tag"
git tag -a "$tag" -m "HirePulse $version"
git push --quiet origin "$tag"
sha="$(git rev-parse HEAD)"

# ------------------------------------------------------------------ CI
step "Waiting for the '$WORKFLOW' run on $tag"
run_id=""
for _ in $(seq 1 30); do
  run_id="$(gh run list --workflow "$WORKFLOW" --branch "$tag" --limit 5 \
    --json databaseId,headSha -q ".[] | select(.headSha == \"$sha\") | .databaseId" | head -n1)"
  [ -n "$run_id" ] && break
  sleep 5
done
[ -n "$run_id" ] || die "no CI run appeared for $tag; check the Actions tab, then create the release manually"
echo "    run $run_id: $(gh run view "$run_id" --json url -q .url)"

if ! gh run watch "$run_id" --exit-status --interval 15 >/dev/null; then
  gh run view "$run_id" | sed -n '/JOBS/,/^$/p' >&2
  die "CI failed for $tag, so no release was created. Fix on main and release the next patch version."
fi

# ------------------------------------------------------------------ verify images
step "Verifying published images"
for image in "${IMAGES[@]}"; do
  token="$(curl -fsS "https://ghcr.io/token?scope=repository:$REGISTRY_OWNER/$image:pull" \
    | python3 -c 'import sys, json; print(json.load(sys.stdin)["token"])')"
  curl -fsS -o /dev/null -H "Authorization: Bearer $token" \
    -H "Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json" \
    "https://ghcr.io/v2/$REGISTRY_OWNER/$image/manifests/$tag" \
    || die "ghcr.io/$REGISTRY_OWNER/$image:$tag is not publicly pullable; release not created"
  echo "    ghcr.io/$REGISTRY_OWNER/$image:$tag ok"
done

# ------------------------------------------------------------------ release
step "Creating GitHub release $tag"
notes_file="$(mktemp)"
trap 'rm -f "$notes_file"' EXIT
repo_url="$(gh repo view --json url -q .url)"
{
  printf '%s\n\n' "$notes_body"
  echo "## Deploy"
  echo
  echo '```sh'
  echo "set -a; . ./.env; set +a"
  echo "APP_VERSION=$tag scripts/deploy.sh"
  echo '```'
  echo
  echo "## Container images"
  echo
  echo '```sh'
  for image in "${IMAGES[@]}"; do echo "docker pull ghcr.io/$REGISTRY_OWNER/$image:$tag"; done
  echo '```'
  echo
  echo "Images passed the CI vulnerability scan (no fixable HIGH or CRITICAL findings) at release time."
  if [ -n "$latest" ]; then
    echo
    echo "**Full changelog:** $repo_url/compare/v$latest...$tag"
  fi
} > "$notes_file"

gh release create "$tag" --title "HirePulse $version" --notes-file "$notes_file" --verify-tag --latest >/dev/null
echo "==> Released $tag: $repo_url/releases/tag/$tag"
