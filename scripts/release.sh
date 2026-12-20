#!/usr/bin/env bash
set -euo pipefail

# The release PR supplies the changelog. Only generate notes for a standalone tag.
if gh release view "$GITHUB_REF_NAME" --json tagName >/dev/null; then
  gh release upload "$GITHUB_REF_NAME" release/escalated.zip --clobber
else
  gh release create "$GITHUB_REF_NAME" release/escalated.zip --verify-tag --generate-notes
fi
