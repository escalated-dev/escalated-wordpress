#!/usr/bin/env bash
set -euo pipefail

if grep -Eq 'generate_release_notes:[[:space:]]*true' .github/workflows/release.yml; then
  echo 'Generating notes on every upload replaces the published changelog' >&2
  exit 1
fi

# Exercise both tag paths without credentials or network access.
export GITHUB_REF_NAME=v1.2.3
gh() {
  case "$1 $2" in
    'release view') [[ $3 == "$GITHUB_REF_NAME" && $exists == yes ]] ;;
    *) echo "$*" ;;
  esac
}

for exists in yes no; do
  if [[ $exists == yes ]]; then
    expected='release upload v1.2.3 release/escalated.zip --clobber'
  else
    expected='release create v1.2.3 release/escalated.zip --verify-tag --generate-notes'
  fi
  actual=$(source scripts/release.sh)
  if [[ $actual != "$expected" ]]; then
    echo "Expected '$expected', got '$actual'" >&2
    exit 1
  fi
done
