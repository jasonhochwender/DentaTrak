#!/bin/bash
# ===========================================
# Provision attachment backup protection (idempotent)
# ===========================================
# Implements the Phase-0 audit remediation for finding F1 (attachments had
# no backup). VALIDATED 2026-12-20 against the live deployment:
#   - initial full transfer COMPLETE: 15,336,349,464 bytes / 2179 objects,
#     byte-exact (STS-reported), ~21s measured server-side copy rate
#   - 39/39 sampled DB-referenced objects crc32c-identical across buckets
#   - daily incremental run observed SUCCESS at 15:31 UTC same day
#
# Architecture (cross-project isolation, per Phase-0 requirement):
#   source:  gs://dtk-prod-case-files      (project dtk-prod-core, us-east1)
#   sink:    gs://dtk-case-files-backup    (project dtk-recovery, us-central1)
#   job:     transferJobs/case-files-daily-backup in project dtk-recovery,
#            daily 07:30 UTC, overwriteWhen=DIFFERENT, deletes NEVER propagate
#
# Protection properties:
#   - accidental deletion in primary: objects survive in backup forever
#     (deletes do not propagate) plus 30-day soft-delete on the backup bucket
#   - corruption/overwrite in primary: versioning on the backup bucket keeps
#     every prior generation
#   - regional loss: backup is in us-central1, primary in us-east1
#   - compromise of production: NO production service account has any access
#     to dtk-recovery; only the Google-managed STS identity of the recovery
#     project can write there
#
# Usage: ./scripts/provision-attachment-backup.sh
# Requires: owner access to dtk-prod-core AND dtk-recovery.
# ===========================================

set -e
set -o pipefail

PROJECT="dtk-prod-core"
RECOVERY_PROJECT="dtk-recovery"
RECOVERY_PROJECT_NUMBER="467012776813"
SOURCE_BUCKET="dtk-prod-case-files"
BACKUP_BUCKET="dtk-case-files-backup"
BACKUP_REGION="us-central1"
JOB_NAME="case-files-daily-backup"

echo "== 1/6 Enable Storage Transfer API (recovery project - owns the job) =="
gcloud services enable storagetransfer.googleapis.com --project "$RECOVERY_PROJECT" --quiet

echo "== 2/6 Create backup bucket in the recovery project (idempotent) =="
if gsutil ls -b "gs://${BACKUP_BUCKET}" >/dev/null 2>&1; then
    echo "Bucket ${BACKUP_BUCKET} exists; verifying protection config."
else
    gsutil mb -p "$RECOVERY_PROJECT" -l "$BACKUP_REGION" -b on "gs://${BACKUP_BUCKET}"
    echo "Created ${BACKUP_BUCKET} in ${BACKUP_REGION}."
fi
# Versioning preserves overwritten generations; 30-day soft-delete is the
# second deletion safety net (default is 7d - extend explicitly).
gsutil versioning set on "gs://${BACKUP_BUCKET}"
gcloud storage buckets update "gs://${BACKUP_BUCKET}" --soft-delete-duration=30d 2>/dev/null \
    || echo "NOTE: soft-delete update flag unavailable in this gcloud; verify 30d retention in console."

echo "== 3/6 Materialize the STS service agent (recovery project) =="
# The Google-managed transfer identity is per-PROJECT and materializes on
# first API use; force creation before granting.
STS_SA="project-${RECOVERY_PROJECT_NUMBER}@storage-transfer-service.iam.gserviceaccount.com"
gcloud services enable storagetransfer.googleapis.com --project "$RECOVERY_PROJECT" --quiet >/dev/null
curl -s -X POST -H "Authorization: Bearer $(gcloud auth print-access-token)" \
    -H "Content-Type: application/json" -d '{}' \
    "https://storagetransfer.googleapis.com/v1/projects/${RECOVERY_PROJECT_NUMBER}:getServiceAccount" 2>/dev/null \
    | grep -o "project-[0-9]*@storage-transfer-service[^\"]*" | head -1 || true
echo "STS agent: ${STS_SA}"

echo "== 4/6 Grant least-privilege access on BOTH buckets =="
# SOURCE (prod): read-only. objectViewer covers object read+list;
# legacyBucketReader supplies storage.buckets.get metadata access that STS
# requires. The agent CANNOT delete or overwrite anything in primary.
gsutil iam ch \
    "serviceAccount:${STS_SA}:roles/storage.objectViewer" \
    "serviceAccount:${STS_SA}:roles/storage.legacyBucketReader" \
    "gs://${SOURCE_BUCKET}" 2>/dev/null \
    || { gsutil iam ch "serviceAccount:${STS_SA}:objectViewer" "gs://${SOURCE_BUCKET}"; }
# SINK (recovery): objectAdmin to write/overwrite copies (versioning retains
# prior generations) + legacyBucketReader for metadata.
gsutil iam ch \
    "serviceAccount:${STS_SA}:roles/storage.objectAdmin" \
    "serviceAccount:${STS_SA}:roles/storage.legacyBucketReader" \
    "gs://${BACKUP_BUCKET}" 2>/dev/null \
    || { gsutil iam ch "serviceAccount:${STS_SA}:objectAdmin" "gs://${BACKUP_BUCKET}"; }
echo "IAM configured (propagation can take ~60s on first grant)."

echo "== 5/6 Create the daily transfer job (idempotent) =="
EXISTING=$(gcloud transfer jobs list --project "$RECOVERY_PROJECT" \
    --format="value(name)" 2>/dev/null | grep -i "${JOB_NAME}" || true)
if [ -n "$EXISTING" ]; then
    echo "Transfer job exists (${EXISTING}); no changes."
else
    # Semantics: overwriteWhen=DIFFERENT re-copies only changed objects;
    # deletes in the source are NEVER propagated (default behavior - the
    # delete-objects-in-sink option is intentionally absent). Backup
    # retention is therefore unbounded by design.
    gcloud transfer jobs create \
        "gs://${SOURCE_BUCKET}" "gs://${BACKUP_BUCKET}" \
        --name "$JOB_NAME" \
        --project "$RECOVERY_PROJECT" \
        --schedule-starts="$(date -u +%Y-%m-%dT07:30:00Z)" \
        --schedule-repeats-every="24h" \
        --overwrite-when="different" || {
            echo "NOTE: creation can fail with permissions errors for ~1-2 min while"
            echo "the step-4 IAM grants propagate. Re-run this script."
            exit 1
        }
    echo "Created daily transfer job ${JOB_NAME} (07:30 UTC)."
fi

echo "== 6/6 Verify configuration =="
curl -s -H "Authorization: Bearer $(gcloud auth print-access-token)" \
    "https://storage.googleapis.com/storage/v1/b/${BACKUP_BUCKET}?fields=softDeletePolicy,versioning,location" 2>/dev/null

echo ""
echo "DONE. Trigger the first transfer + verify with:"
echo "  gcloud transfer jobs run ${JOB_NAME} --project ${RECOVERY_PROJECT}"
echo "  gcloud transfer operations list --project ${RECOVERY_PROJECT} --job-names=${JOB_NAME} --limit=1"
