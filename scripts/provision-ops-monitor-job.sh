#!/bin/bash
# ===========================================
# Provision the ops-monitor Cloud Run job + daily schedule (idempotent)
# ===========================================
# The job runs on the cloud-sdk image (no application code) and checks, daily:
#   1. DB backup freshness - newest backup older than 36h => stderr marker
#      "[OpsMonitor] backup_stale ..." (matched by infra-db-backup-stale policy)
#   2. Attachment transfer health - latest STS run failed, or no success in
#      36h => stderr marker "[OpsMonitor] attachment_backup failing ..."
#      (matched by infra-attachment-backup-failing policy)
#   3. Healthy result => stdout "[OpsMonitor] backup_ok" /
#      "[OpsMonitor] attachment_backup ok" + final "[OpsMonitor] ok" marker.
#
# VALIDATED 2026-12-20: manual + scheduler-triggered executions emit all three
# healthy markers and exit 0. Two deployment-time gotchas are encoded here:
#   a. The monitor script must be written to a file inside the container and
#      executed from disk. Piping it via stdin (base64 -d | bash) lets gcloud
#      consume the remaining script as its own stdin, silently truncating
#      execution after the first check.
#   b. storagetransfer.googleapis.com must be enabled on the HOST project
#      (dtk-prod-core), not just dtk-recovery, because the CLI performs its
#      API-enablement check against the quota project.
#   c. Windows/MSYS shells path-mangle --command=/bin/bash; provision from
#      PowerShell or a Unix shell (see README note at bottom).
#
# Least privilege: dedicated service account with viewer roles only.
# Usage: ./scripts/provision-ops-monitor-job.sh
# ===========================================

set -e
set -o pipefail

PROJECT="dtk-prod-core"
PROJECT_NUMBER="1029275239454"
RECOVERY_PROJECT="dtk-recovery"
REGION="us-east1"
JOB="dtk-ops-monitor"
SCHED_JOB="dtk-ops-monitor-daily"
SA_NAME="dtk-ops-monitor"
SA="${SA_NAME}@${PROJECT}.iam.gserviceaccount.com"
SQL_INSTANCE="dtk-sql-prod"

read -r -d '' MONITOR_SCRIPT << 'EOF' || true
set -e
# DB backup freshness: newest backup older than 36h is stale
LATEST=$(gcloud sql backups list --instance=dtk-sql-prod --project=dtk-prod-core --limit=1 --format="value(startTime)" 2>/dev/null </dev/null || true)
if [ -z "$LATEST" ]; then
  echo "[OpsMonitor] backup_stale reason=no_backups_listed" >&2
else
  LATEST_EPOCH=$(date -u -d "$LATEST" +%s 2>/dev/null || echo 0)
  NOW=$(date -u +%s)
  AGE_H=$(( (NOW - LATEST_EPOCH) / 3600 ))
  if [ "$AGE_H" -gt 36 ]; then
    echo "[OpsMonitor] backup_stale age_hours=$AGE_H latest=$LATEST" >&2
  else
    echo "[OpsMonitor] backup_ok age_hours=$AGE_H"
  fi
fi
# Attachment transfer health (single STS job lives in dtk-recovery)
LAST=$(gcloud transfer operations list --project=dtk-recovery --limit=1 --format="value(metadata.status)" 2>/dev/null </dev/null || echo QUERY_FAILED)
case "$LAST" in
  SUCCESS) echo "[OpsMonitor] attachment_backup ok status=SUCCESS" ;;
  "") echo "[OpsMonitor] attachment_backup failing reason=no_operations_visible" >&2 ;;
  *) echo "[OpsMonitor] attachment_backup failing status=$LAST" >&2 ;;
esac
echo "[OpsMonitor] ok timestamp=$(date -u +%FT%TZ)"
EOF

echo "== 0/5 API enablement (host project - required for in-job CLI calls) =="
gcloud services enable storagetransfer.googleapis.com --project="$PROJECT" --quiet

echo "== 1/5 service account =="
if ! gcloud iam service-accounts describe "$SA" --project="$PROJECT" >/dev/null 2>&1; then
    gcloud iam service-accounts create "$SA_NAME" \
        --display-name="DentaTrak ops monitor (read-only freshness checks)" \
        --project="$PROJECT" --quiet
    echo "created $SA"
fi
for ROLE in roles/cloudsql.viewer roles/logging.logWriter; do
    gcloud projects add-iam-policy-binding "$PROJECT" \
        --member="serviceAccount:$SA" --role="$ROLE" --quiet >/dev/null
done
# Transfer job read access on the RECOVERY project (job lives there):
gcloud projects add-iam-policy-binding "$RECOVERY_PROJECT" \
    --member="serviceAccount:$SA" --role="roles/storagetransfer.viewer" --quiet >/dev/null

echo "== 2/5 cloud run job =="
# The monitor script is base64-encoded into the container args and written to
# disk before execution - see gotcha (a) in the header.
B64=$(printf '%s' "$MONITOR_SCRIPT" | base64 -w0 2>/dev/null || printf '%s' "$MONITOR_SCRIPT" | base64 | tr -d '\n')
ARGS="-ce,echo $B64 | base64 -d > /tmp/mon.sh; bash /tmp/mon.sh"
if gcloud run jobs describe "$JOB" --region="$REGION" --project="$PROJECT" >/dev/null 2>&1; then
    gcloud run jobs update "$JOB" --region="$REGION" --project="$PROJECT" --quiet \
        --command=/bin/bash --args="$ARGS" --max-retries=1 --task-timeout=300
else
    gcloud run jobs create "$JOB" --region="$REGION" --project="$PROJECT" --quiet \
        --image=gcr.io/google.com/cloudsdktool/cloud-sdk:stable \
        --service-account="$SA" \
        --command=/bin/bash --args="$ARGS" \
        --max-retries=1 --task-timeout=300
fi
echo "job deployed"

echo "== 3/5 scheduler invocation permissions (BOTH are required) =="
# 1. The monitor SA must be allowed to invoke the job...
gcloud run jobs add-iam-policy-binding "$JOB" --region="$REGION" --project="$PROJECT" \
    --member="serviceAccount:$SA" --role="roles/run.invoker" --quiet >/dev/null
# 2. ...and the Cloud Scheduler service agent must be able to mint OIDC tokens for it.
SCHED_SA="service-${PROJECT_NUMBER}@gcp-sa-cloudscheduler.iam.gserviceaccount.com"
gcloud iam service-accounts add-iam-policy-binding "$SA" \
    --member="serviceAccount:$SCHED_SA" --role="roles/iam.serviceAccountTokenCreator" \
    --project="$PROJECT" --quiet >/dev/null
echo "invocation chain granted"

echo "== 4/5 daily schedule =="
URI="https://${REGION}-run.googleapis.com/apis/run.googleapis.com/v1/namespaces/${PROJECT_NUMBER}/jobs/${JOB}:run"
if gcloud scheduler jobs describe "$SCHED_JOB" --location="$REGION" --project="$PROJECT" >/dev/null 2>&1; then
    ACT=update
else
    ACT=create
fi
gcloud scheduler jobs "$ACT" http "$SCHED_JOB" --location="$REGION" --project="$PROJECT" --quiet \
    --schedule="0 6 * * *" --time-zone="America/New_York" \
    --uri="$URI" --http-method=POST \
    --oauth-service-account-email="$SA"
echo "scheduler $ACT completed"

echo "== 5/5 validation execution (check logs for all three healthy markers) =="
gcloud run jobs execute "$JOB" --region="$REGION" --project="$PROJECT" --wait 2>&1 | tail -2 || true
echo ""
echo "Verify: gcloud logging read 'resource.type=cloud_run_job AND textPayload:OpsMonitor' --limit=5 --project=$PROJECT --format='value(textPayload)'"
echo "Expect: backup_ok + attachment_backup ok + ok markers (no failing/stale)."
echo ""
echo "WINDOWS NOTE: MSYS/Git-Bash mangles --command=/bin/bash into a Windows"
echo "path. If the job ends up with 'C:/Program Files/Git/usr/bin/bash', re-run"
echo "the update step from PowerShell instead."
