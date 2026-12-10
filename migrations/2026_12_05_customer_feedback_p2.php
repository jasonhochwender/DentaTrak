<?php
/**
 * Customer Feedback Phase 2 + hardening migration.
 *
 * Adds: encrypted invitation token storage (reminder links stay valid),
 * follow-up priority/due-date fields, per-response adoption context snapshot,
 * marketing-statistics provenance table. Idempotent.
 *
 * Execution:
 *   php migrations/2026_12_05_customer_feedback_p2.php
 */

require_once __DIR__ . '/../api/bootstrap.php';
require_once __DIR__ . '/../api/appConfig.php';

function runCustomerFeedbackP2Migration(PDO $pdo): array
{
    $result = ['success' => true, 'performed' => [], 'errors' => []];

    $col = static function (string $table, string $name) use ($pdo): bool {
        $q = $pdo->prepare("SELECT 1 FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1");
        $q->execute([$table, $name]);
        return (bool)$q->fetchColumn();
    };

    $adds = [
        ['survey_invitations', 'token_enc', "ALTER TABLE survey_invitations ADD COLUMN token_enc TEXT NULL AFTER token_hash"],
        ['survey_invitations', 'dismissed_at', "ALTER TABLE survey_invitations ADD COLUMN dismissed_at DATETIME NULL AFTER completed_at"],
        ['survey_responses', 'followup_priority', "ALTER TABLE survey_responses ADD COLUMN followup_priority ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal' AFTER followup_status"],
        ['survey_responses', 'followup_due', "ALTER TABLE survey_responses ADD COLUMN followup_due DATE NULL AFTER followup_priority"],
        ['survey_responses', 'context_json', "ALTER TABLE survey_responses ADD COLUMN context_json LONGTEXT NULL AFTER flag_reasons_json"],
    ];
    foreach ($adds as [$t, $c, $ddl]) {
        try {
            if ($col($t, $c)) {
                $result['performed'][] = "$t.$c already exists";
            } else {
                $pdo->exec($ddl);
                $result['performed'][] = "$t.$c added";
            }
        } catch (Throwable $e) {
            $result['success'] = false;
            $result['errors'][] = "$t.$c: " . $e->getMessage();
        }
    }

    try {
        $exists = $pdo->query("SHOW TABLES LIKE 'survey_marketing_stats'")->fetchColumn();
        if ($exists) {
            $result['performed'][] = 'survey_marketing_stats already exists';
        } else {
            $pdo->exec("
                CREATE TABLE survey_marketing_stats (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    survey_id BIGINT UNSIGNED NOT NULL,
                    survey_version_id BIGINT UNSIGNED NULL,
                    campaign_id BIGINT UNSIGNED NULL,
                    metric_key VARCHAR(100) NOT NULL,
                    metric_value VARCHAR(255) NULL,
                    sample_size INT NOT NULL DEFAULT 0,
                    methodology VARCHAR(500) NULL,
                    period_start DATE NULL,
                    period_end DATE NULL,
                    computed_by BIGINT UNSIGNED NULL,
                    computed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    status ENUM('recorded','approved','published','retracted') NOT NULL DEFAULT 'recorded',
                    INDEX idx_survey (survey_id),
                    INDEX idx_metric (metric_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $result['performed'][] = 'survey_marketing_stats created';
        }
    } catch (Throwable $e) {
        $result['success'] = false;
        $result['errors'][] = 'survey_marketing_stats: ' . $e->getMessage();
    }

    return $result;
}

if (PHP_SAPI === 'cli') {
    $result = runCustomerFeedbackP2Migration($pdo);
    echo json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL;
    exit($result['success'] ? 0 : 1);
}
return runCustomerFeedbackP2Migration($pdo);
