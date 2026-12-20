#!/bin/bash
# ===========================================
# Export live infrastructure configuration into infrastructure/ (idempotent)
# ===========================================
# Captures everything needed to reconstruct the environment that is NOT in
# the repo: Cloud Run service specs (env var names + non-secret values +
# secret REFERENCES — never secret values), scheduler jobs, the Cloud Armor
# policy, and the Cloud SQL instance configuration.
#
# SAFETY: secret VALUES are never exported. Cloud Run service specs contain
# secretKeyRef references only. Plaintext non-secret env values (price IDs,
# feature flags) are configuration, not credentials — but review the diff
# before committing.
#
# Re-run after any intentional infrastructure change; commit the result.
# Usage: ./scripts/export-infrastructure-config.sh
# ===========================================

set -e
set -o pipefail

PROJECT="dtk-prod-core"
REGION="us-east1"
OUT="$(dirname "$0")/../infrastructure"
mkdir -p "$OUT"

# Redaction filter: keys/tokens that live as plaintext env vars are
# configuration secrets and must never enter the repo. The publishable
# Stripe key is public-by-design and stays.
redact() {
    sed -E \
        -e '/name: (OPEN_DENTAL_DEVELOPER_PORTAL_KEY|OUTREACH_API_TOKEN)/{n;s/value: .*/value: <redacted-plain-env-secret>/}' \
        -e 's/(cert: |certificate: |-----BEGIN)[^ ].*/<redacted-certificate>/'
}

echo "== Cloud Run service specs =="
for SVC in dtk-app-prod dtk-app-candidate; do
    gcloud run services describe "$SVC" --region="$REGION" --project="$PROJECT" \
        --format=yaml | redact > "$OUT/cloud-run-${SVC}.yaml"
    echo "exported cloud-run-${SVC}.yaml ($(wc -l < "$OUT/cloud-run-${SVC}.yaml") lines)"
done

echo "== Cloud SQL instance config =="
# CA certs are public-key material but are noise in the repo - strip the
# whole BEGIN/END CERTIFICATE block plus the field scaffolding.
gcloud sql instances describe dtk-sql-prod --project="$PROJECT" --format=yaml \
    | awk '/BEGIN CERTIFICATE/,/END CERTIFICATE/{next} 1' \
    | grep -vE "serverCaCert|instanceCaCert|privateKey" | redact > "$OUT/cloud-sql-dtk-sql-prod.yaml"
echo "exported cloud-sql-dtk-sql-prod.yaml"

echo "== Scheduler jobs =="
gcloud scheduler jobs list --location="$REGION" --project="$PROJECT" --format=yaml \
    > "$OUT/scheduler-jobs.yaml"
echo "exported scheduler-jobs.yaml"

echo "== Cloud Armor policy =="
gcloud compute security-policies describe dtk-edge-armor --project="$PROJECT" --format=yaml \
    > "$OUT/dtk-edge-armor.yaml" 2>/dev/null \
    && echo "exported dtk-edge-armor.yaml" \
    || echo "armor export failed - verify policy name"

echo "== Alert policies =="
gcloud alpha monitoring policies list --project="$PROJECT" --format=yaml \
    > "$OUT/alert-policies.yaml"
echo "exported alert-policies.yaml"

echo "== Sanity scan for secret-shaped values =="
if grep -nE "re_[A-Za-z0-9]{20}|sk_live|whsec|ya29\.|-----BEGIN" "$OUT"/*.yaml 2>/dev/null | head -5; then
    echo "WARNING: secret-shaped content found - review before committing"
else
    echo "clean: no secret-shaped values in exports"
fi

echo "DONE. Review the diff and commit the infrastructure/ directory."
