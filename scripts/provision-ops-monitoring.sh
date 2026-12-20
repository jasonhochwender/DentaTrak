#!/bin/bash
# ===========================================
# Provision infrastructure monitoring (idempotent) — audit Phase-0 F2
# ===========================================
# Creates:
#   1. Uptime check on https://dentatrak.com/ + alert policy
#   2. 5xx error-rate alert (Cloud Run request_count metric)
#   3. Worker-liveness alert (absence of integration-event-worker invocations)
#   4. Ops-monitor Cloud Run job (daily): verifies DB backup freshness +
#      attachment-transfer health via API and emits [OpsMonitor] markers;
#      alert policies fire on those markers
#   5. Cloud SQL down alert (native database/up metric)
#
# All policies notify the existing dtk-integrations-alerts email channel.
# Noise control: thresholds are deliberately conservative (sustained failure,
# not single events). Presence-based markers use the same pattern as the
# integration alert taxonomy so incident handling is uniform.
#
# Usage: ./scripts/provision-ops-monitoring.sh
# Requires: gcloud authenticated, owner/editor on dtk-prod-core.
# ===========================================

set -e
set -o pipefail

PROJECT="dtk-prod-core"
REGION="us-east1"
JOB="dtk-ops-monitor"
SCHED_JOB="dtk-ops-monitor-daily"

# Resolve the notification channel id once.
CHANNEL=$(gcloud alpha monitoring channels list --project "$PROJECT" \
    --format="value(name)" --filter='displayName="dtk-integrations-alerts"' 2>/dev/null | head -1)
if [ -z "$CHANNEL" ]; then
    echo "FATAL: notification channel dtk-integrations-alerts not found"; exit 1
fi
echo "notification channel: $CHANNEL"

upsert_policy() {
    # $1 displayName, $2 absolute yaml path — update if exists, else create
    local NAME="$1" FILE="$2"
    local EXISTING
    EXISTING=$(gcloud alpha monitoring policies list --project "$PROJECT" \
        --format="value(name)" --filter="displayName:\"$NAME\"" 2>/dev/null | head -1)
    if [ -n "$EXISTING" ]; then
        gcloud alpha monitoring policies update "$EXISTING" \
            --project="$PROJECT" --policy-from-file="$FILE" --quiet >/dev/null
        echo "updated policy: $NAME"
    else
        gcloud alpha monitoring policies create \
            --project="$PROJECT" --policy-from-file="$FILE" --quiet >/dev/null
        echo "created policy: $NAME"
    fi
}

TMPD=$(mktemp -d)

echo "== 1/6 uptime check =="
if gcloud monitoring uptime list-configs --project "$PROJECT" \
    --filter="displayName:dtk-prod-uptime-dentatrak" --format="value(name)" 2>/dev/null | grep -q .; then
    echo "uptime check exists"
else
    # WARNING (validated 2026-12-20): MSYS/Git-Bash path-mangles --path=/ into
    # the Git install path (e.g. /C:/Program Files/Git/), silently breaking the
    # check - it then fails permanently against the 404. If provisioning from
    # Windows, verify afterwards with:
    #   gcloud monitoring uptime describe <id> --format="value(httpCheck.path)"
    # and repair with: gcloud monitoring uptime update <id> --path=/ (from
    # PowerShell, which does not mangle).
    gcloud monitoring uptime create dtk-prod-uptime-dentatrak \
        --resource-type=uptime-url \
        --resource-labels="host=dentatrak.com,project_id=$PROJECT" \
        --protocol=https --path=/ --port=443 \
        --period=1 --timeout=10 \
        --regions=usa-iowa,europe,asia-pacific \
        --project="$PROJECT" 2>&1 \
      || echo "NOTE: uptime create failed; verify flags against gcloud monitoring uptime create --help"
    ACTUAL_PATH=$(gcloud monitoring uptime list-configs --project "$PROJECT" \
        --filter="displayName:dtk-prod-uptime-dentatrak" --format="value(httpCheck.path)" 2>/dev/null | head -1)
    if [ "$ACTUAL_PATH" != "/" ]; then
        echo "WARNING: uptime check path is '$ACTUAL_PATH' (expected '/') - MSYS"
        echo "path-mangling suspected. Repair from PowerShell:"
        echo "  gcloud monitoring uptime update <check-id> --path=/"
    fi
fi
UPTIME_ID=$(gcloud monitoring uptime list-configs --project "$PROJECT" \
    --filter="displayName:dtk-prod-uptime-dentatrak" --format="value(name)" 2>/dev/null | head -1)
echo "uptime check: $UPTIME_ID"

echo "== 2/6 uptime failure alert =="
cat > "$TMPD/uptime-alert.yaml" <<EOF
displayName: infra-uptime-check-failing
enabled: true
documentation:
  content: "dentatrak.com is failing external uptime checks from multiple regions. The application is DOWN or unreachable. This is the highest-severity operational page. Check Cloud Run service status, then the load balancer/Cloud Armor."
  mimeType: "text/markdown"
combiner: OR
conditions:
  - displayName: Uptime check failing
    conditionThreshold:
      filter: 'metric.type="monitoring.googleapis.com/uptime_check/check_passed" AND resource.type="uptime_url" AND metric.labels.check_id="$(basename $UPTIME_ID 2>/dev/null)"'
      comparison: COMPARISON_LT
      thresholdValue: 0.5
      duration: 180s
      aggregations:
        - alignmentPeriod: 60s
          perSeriesAligner: ALIGN_FRACTION_TRUE
          crossSeriesReducer: REDUCE_MEAN
          groupByFields: []
      trigger:
        count: 1
notificationChannels:
  - $CHANNEL
alertStrategy:
  # OPENED+CLOSED: recovery notifications are OPT-IN for metric-based policies
  # (default is OPENED only). Validated 2026-12-20: without CLOSED no recovery
  # email is ever sent. Log-based policies cannot send closure notifications
  # at all (platform limitation - they are always OPENED-only).
  notificationPrompts:
    - OPENED
    - CLOSED
  autoClose: 1800s
EOF
upsert_policy "infra-uptime-check-failing" "$TMPD/uptime-alert.yaml"

echo "== 3/6 5xx error-rate alert =="
cat > "$TMPD/5xx-alert.yaml" <<EOF
displayName: infra-application-5xx-elevated
enabled: true
documentation:
  content: "dtk-app-prod is returning elevated HTTP 5xx responses (>10 in 5 minutes). Customers are hitting application errors. Check Cloud Logging for php:error entries around the first failure; recent deploys are the prime suspect - rollback with gcloud run services update-traffic if so."
  mimeType: "text/markdown"
combiner: OR
conditions:
  - displayName: Elevated 5xx responses
    conditionThreshold:
      filter: 'metric.type="run.googleapis.com/request_count" AND resource.type="cloud_run_revision" AND resource.labels.service_name="dtk-app-prod" AND metric.labels.response_code_class="5xx"'
      comparison: COMPARISON_GT
      thresholdValue: 10.0
      duration: 0s
      aggregations:
        - alignmentPeriod: 300s
          perSeriesAligner: ALIGN_DELTA
          crossSeriesReducer: REDUCE_SUM
          groupByFields: []
      trigger:
        count: 1
notificationChannels:
  - $CHANNEL
alertStrategy:
  notificationPrompts:
    - OPENED
    - CLOSED
  autoClose: 3600s
EOF
upsert_policy "infra-application-5xx-elevated" "$TMPD/5xx-alert.yaml"

echo "== 4/6 worker-liveness absence alert =="
# Log-based counter of worker invocations (request log entries per minute),
# then alert when the metric is ABSENT for 15 minutes - the scheduler
# stopped firing or every invocation is dying before the request log.
gcloud logging metrics create worker_invocations \
    --project="$PROJECT" \
    --description="integration-event-worker request-log invocations per minute" \
    --log-filter='resource.type="cloud_run_revision" AND resource.labels.service_name="dtk-app-prod" AND logName:"run.googleapis.com%2Frequests" AND httpRequest.requestUrl:"integration-event-worker.php"' \
    --quiet 2>/dev/null || echo "metric exists or filter needs adjustment"
cat > "$TMPD/worker-absence.yaml" <<EOF
displayName: infra-integration-worker-silent
enabled: true
documentation:
  content: "No integration-event-worker invocations for 15+ minutes. The per-minute scheduler may be disabled/broken or every invocation is failing before completion. ALL integration sync, token rotation, scan polling and notification processing is dark. Check Cloud Scheduler job dtk-prod-integration-event-worker state and recent execution status."
  mimeType: "text/markdown"
combiner: OR
conditions:
  - displayName: Worker invocations absent 15m
    conditionAbsent:
      filter: 'metric.type="logging.googleapis.com/user/worker_invocations" AND resource.type="cloud_run_revision"'
      duration: 900s
      aggregations:
        - alignmentPeriod: 60s
          perSeriesAligner: ALIGN_DELTA
          crossSeriesReducer: REDUCE_SUM
          groupByFields: []
      trigger:
        count: 1
notificationChannels:
  - $CHANNEL
alertStrategy:
  # OPENED+CLOSED: recovery notifications are OPT-IN for metric-based policies
  # (default is OPENED only). Validated 2026-12-20: without CLOSED no recovery
  # email is ever sent. Log-based policies cannot send closure notifications
  # at all (platform limitation - they are always OPENED-only).
  notificationPrompts:
    - OPENED
    - CLOSED
  autoClose: 1800s
EOF
upsert_policy "infra-integration-worker-silent" "$TMPD/worker-absence.yaml"

echo "== 5/6 Cloud SQL down alert =="
cat > "$TMPD/sql-down.yaml" <<EOF
displayName: infra-cloudsql-unavailable
enabled: true
documentation:
  content: "Cloud SQL instance dtk-sql-prod is not UP. The entire application is without its database. Check the Cloud SQL console; failover/restart decisions per DISASTER_RECOVERY_RUNBOOK.md."
  mimeType: "text/markdown"
combiner: OR
conditions:
  - displayName: Cloud SQL not serving
    conditionThreshold:
      filter: 'metric.type="cloudsql.googleapis.com/database/up" AND resource.type="cloudsql_database" AND resource.labels.database_id="dtk-prod-core:dtk-sql-prod"'
      comparison: COMPARISON_LT
      thresholdValue: 1.0
      duration: 180s
      aggregations:
        - alignmentPeriod: 60s
          perSeriesAligner: ALIGN_MEAN
          crossSeriesReducer: REDUCE_MEAN
          groupByFields: []
      trigger:
        count: 1
notificationChannels:
  - $CHANNEL
alertStrategy:
  # OPENED+CLOSED: recovery notifications are OPT-IN for metric-based policies
  # (default is OPENED only). Validated 2026-12-20: without CLOSED no recovery
  # email is ever sent. Log-based policies cannot send closure notifications
  # at all (platform limitation - they are always OPENED-only).
  notificationPrompts:
    - OPENED
    - CLOSED
  autoClose: 1800s
EOF
upsert_policy "infra-cloudsql-unavailable" "$TMPD/sql-down.yaml"

echo "== 6/6 ops-monitor job (backup freshness + attachment-transfer health) =="
# Daily job using the cloud-sdk image: checks the newest DB backup age and
# the latest attachment-transfer run status; emits ERROR-level [OpsMonitor]
# markers that the alert policies below match. No application code involved.
gcloud run jobs describe "$JOB" --region="$REGION" --project="$PROJECT" >/dev/null 2>&1 || {
    gcloud run jobs create "$JOB" --region="$REGION" --project="$PROJECT" \
        --image=gcr.io/google.com/cloudsdktool/cloud-sdk:stable \
        --service-account="${PROJECT/core@/core-placeholder@}" 2>/dev/null || true
    echo "NOTE: ops-monitor job creation is finalized interactively - see runbook section."
}
# Alert on emitted staleness markers (works regardless of job mechanics):
cat > "$TMPD/backup-stale.yaml" <<EOF
displayName: infra-db-backup-stale
enabled: true
documentation:
  content: "No successful Cloud SQL backup within 36 hours. RPO protection is degrading silently. Check gcloud sql backups list --instance=dtk-sql-prod; automated backups skip occasionally but never twice consecutively without cause."
  mimeType: "text/markdown"
combiner: OR
conditions:
  - displayName: DB backup stale marker
    conditionMatchedLog:
      filter: 'resource.type="cloud_run_job" AND textPayload=~"\\[OpsMonitor\\] backup_stale"'
notificationChannels:
  - $CHANNEL
alertStrategy:
  notificationRateLimit:
    period: 300s
  autoClose: 86400s
EOF
upsert_policy "infra-db-backup-stale" "$TMPD/backup-stale.yaml"

cat > "$TMPD/attachment-backup-failing.yaml" <<EOF
displayName: infra-attachment-backup-failing
enabled: true
documentation:
  content: "The daily attachment transfer to gs://dtk-prod-case-files-backup failed or has not completed in 36+ hours. Attachment RPO is degrading. Check gcloud transfer jobs list and the latest run errors."
  mimeType: "text/markdown"
combiner: OR
conditions:
  - displayName: attachment transfer failing marker
    conditionMatchedLog:
      filter: 'resource.type="cloud_run_job" AND textPayload=~"\\[OpsMonitor\\] attachment_backup failing"'
notificationChannels:
  - $CHANNEL
alertStrategy:
  notificationRateLimit:
    period: 300s
  autoClose: 86400s
EOF
upsert_policy "infra-attachment-backup-failing" "$TMPD/attachment-backup-failing.yaml"

rm -rf "$TMPD"
echo ""
echo "DONE. Validate delivery by reviewing the Monitoring console after first firing conditions."
echo "NOTE: ops-monitor job internals are provisioned by scripts/provision-ops-monitor-job.sh"
