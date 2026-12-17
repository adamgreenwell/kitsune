#!/usr/bin/env bash
# Run after the trusted download step has checked the artifact metadata.
set -euo pipefail
work="$RUNNER_TEMP/plugin-review"
[[ "$PACKAGE_VERSION" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+([+-][A-Za-z0-9.+-]+)?$ ]] || exit 2
python3 -I .github/scripts/unpack-plugin-submission.py \
  "$work/submission.zip" "$ARTIFACT_SHA256" "$DISTRIBUTION_SHA256" "$work/package"
mkdir -m 700 "$work/reports"
jq --arg digest "sha256:$DISTRIBUTION_SHA256" --arg version "$PACKAGE_VERSION" '
  {artifact_id: .id, artifact_digest: .digest, workflow_run: .workflow_run,
   distribution_digest: $digest, version_declared_by_operator: $version}
' "$work/artifact.json" > "$work/reports/provenance.json"
php bin/check-plugin-distribution.php record "$work/package" "$PACKAGE_VERSION" > "$work/package.json"
jq -e 'type == "object"' "$work/package.json" >/dev/null
mv "$work/package.json" "$work/reports/package.json"

status=0
php bin/check-plugin.php --strict "$work/package" > "$work/source.json" || status=$?
case "$status" in
  0|1|3)
    jq -e 'type == "object"' "$work/source.json" >/dev/null
    mv "$work/source.json" "$work/reports/source.json"
    ;;
esac
printf '%s\n' "$status" > "$work/reports/scanner-exit-status.txt"
exit "$status"
