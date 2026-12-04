<?php
/**
 * Customer Feedback framework migration
 *
 * Creates survey, version, campaign, invitation, response, consent,
 * testimonial, incentive and opt-out tables, and seeds the initial
 * "Customer Experience and Trial Feedback" survey plus the draft
 * "FABG - 90-Day Trial Feedback" campaign. Idempotent; preserves data.
 *
 * Execution:
 *   php migrations/2026_12_04_customer_feedback.php
 */

require_once __DIR__ . '/../api/bootstrap.php';
require_once __DIR__ . '/../api/appConfig.php';

function dtSurveyDefinitionSeed(): array
{
    return [
        'questions' => [
            ['key' => 'ease_of_use', 'type' => 'rating5', 'required' => true,
             'label' => 'How easy is DentaTrak to use?',
             'labels' => ['1' => 'Very difficult', '2' => 'Somewhat difficult', '3' => 'Neither easy nor difficult', '4' => 'Easy', '5' => 'Very easy'],
             'na_allowed' => false],
            ['key' => 'usefulness', 'type' => 'rating5', 'required' => true,
             'label' => 'How useful is DentaTrak in managing your dental cases?',
             'labels' => ['1' => 'Not useful', '2' => 'Slightly useful', '3' => 'Moderately useful', '4' => 'Very useful', '5' => 'Extremely useful'],
             'na_allowed' => false],
            ['key' => 'value', 'type' => 'rating5', 'required' => true,
             'label' => 'How much value does DentaTrak provide to your practice?',
             'labels' => ['1' => 'No value', '2' => 'Limited value', '3' => 'Moderate value', '4' => 'High value', '5' => 'Significant value'],
             'na_allowed' => false],
            ['key' => 'responsiveness', 'type' => 'rating5', 'required' => true,
             'label' => 'How satisfied are you with the responsiveness of the DentaTrak team?',
             'labels' => ['1' => 'Very dissatisfied', '2' => 'Dissatisfied', '3' => 'Neither satisfied nor dissatisfied', '4' => 'Satisfied', '5' => 'Very satisfied'],
             'na_allowed' => true,
             'na_label' => 'Not applicable - I have not needed assistance'],
            ['key' => 'subscription_intent', 'type' => 'single', 'required' => true,
             'label' => 'How likely are you to continue using DentaTrak after your trial ends?',
             'options' => ['Definitely will', 'Probably will', 'Undecided', 'Probably will not', 'Definitely will not', 'Not involved in the subscription decision']],
            ['key' => 'biggest_benefit', 'type' => 'text', 'required' => false,
             'label' => 'What has been the biggest benefit of using DentaTrak in your practice?'],
            ['key' => 'improvement', 'type' => 'text', 'required' => false,
             'label' => 'What could we do to make DentaTrak more valuable to your practice?'],
        ],
        'consent' => [
            'enabled' => true,
            'wording_version' => 'v1',
            'heading' => 'Permission to share your feedback',
            'body' => 'With your permission, we may feature your feedback on the DentaTrak website or in other marketing materials.',
            'note' => 'Your selection will not affect your subscription, trial, benefits or access to DentaTrak.',
            'options' => [
                'name_practice' => 'Yes, with my name and practice name.',
                'practice_only' => 'Yes, with my practice name only.',
                'anonymous' => 'Yes, anonymously.',
                'private' => 'No, please keep my feedback private.',
            ],
            'default' => 'private',
        ],
    ];
}

function runCustomerFeedbackMigration(PDO $pdo): array
{
    $result = ['success' => true, 'performed' => [], 'errors' => []];

    $tables = [
        'surveys' => "
            CREATE TABLE surveys (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                description TEXT,
                intro_text TEXT,
                status ENUM('draft','active','closed','archived') NOT NULL DEFAULT 'draft',
                current_version_id BIGINT UNSIGNED NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_versions' => "
            CREATE TABLE survey_versions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                survey_id BIGINT UNSIGNED NOT NULL,
                version_no INT NOT NULL,
                definition_json LONGTEXT NOT NULL,
                published_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_survey_version (survey_id, version_no),
                INDEX idx_survey (survey_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_campaigns' => "
            CREATE TABLE survey_campaigns (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                survey_version_id BIGINT UNSIGNED NOT NULL,
                name VARCHAR(255) NOT NULL,
                status ENUM('draft','active','paused','completed','cancelled','archived') NOT NULL DEFAULT 'draft',
                audience_json LONGTEXT,
                channels_json LONGTEXT,
                schedule_json LONGTEXT,
                incentive_json LONGTEXT,
                fatigue_guard TINYINT(1) NOT NULL DEFAULT 1,
                created_by BIGINT UNSIGNED NULL,
                activated_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_status (status),
                INDEX idx_version (survey_version_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_invitations' => "
            CREATE TABLE survey_invitations (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_id BIGINT UNSIGNED NOT NULL,
                practice_id INT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                respondent_role ENUM('owner','staff') NOT NULL DEFAULT 'staff',
                token_hash CHAR(64) NOT NULL,
                status ENUM('pending','sent','opened','completed','expired','revoked','bounced','cancelled') NOT NULL DEFAULT 'pending',
                channel_sent_json LONGTEXT,
                is_test TINYINT(1) NOT NULL DEFAULT 0,
                send_after DATETIME NULL,
                reminder_due_at DATETIME NULL,
                reminder_count INT NOT NULL DEFAULT 0,
                last_reminder_at DATETIME NULL,
                sent_at DATETIME NULL,
                opened_at DATETIME NULL,
                completed_at DATETIME NULL,
                expires_at DATETIME NULL,
                revoked_at DATETIME NULL,
                notification_id BIGINT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_campaign_user (campaign_id, user_id),
                UNIQUE KEY uq_token_hash (token_hash),
                INDEX idx_status_send (status, send_after),
                INDEX idx_reminder (status, reminder_due_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_responses' => "
            CREATE TABLE survey_responses (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                invitation_id BIGINT UNSIGNED NULL,
                campaign_id BIGINT UNSIGNED NULL,
                survey_version_id BIGINT UNSIGNED NOT NULL,
                practice_id INT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                respondent_role ENUM('owner','staff') NOT NULL DEFAULT 'staff',
                flag_reasons_json LONGTEXT,
                followup_status ENUM('new','required','in_progress','resolved','no_action') NOT NULL DEFAULT 'new',
                followup_assignee VARCHAR(255) NULL,
                followup_notes_json LONGTEXT,
                has_flagged_content TINYINT(1) NOT NULL DEFAULT 0,
                submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_invitation (invitation_id),
                INDEX idx_campaign (campaign_id),
                INDEX idx_practice (practice_id),
                INDEX idx_followup (followup_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_answers' => "
            CREATE TABLE survey_answers (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                response_id BIGINT UNSIGNED NOT NULL,
                question_key VARCHAR(100) NOT NULL,
                value_text TEXT NULL,
                value_num INT NULL,
                na_flag TINYINT(1) NOT NULL DEFAULT 0,
                phi_flag TINYINT(1) NOT NULL DEFAULT 0,
                redacted_at DATETIME NULL,
                redacted_by BIGINT UNSIGNED NULL,
                reviewed_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_response (response_id),
                INDEX idx_question (question_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_consents' => "
            CREATE TABLE survey_consents (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                response_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                practice_id INT UNSIGNED NOT NULL,
                survey_version_id BIGINT UNSIGNED NOT NULL,
                choice ENUM('name_practice','practice_only','anonymous','private') NOT NULL DEFAULT 'private',
                wording_version VARCHAR(40) NOT NULL,
                status ENUM('active','withdrawn') NOT NULL DEFAULT 'active',
                granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                withdrawn_at DATETIME NULL,
                UNIQUE KEY uq_response (response_id),
                INDEX idx_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_testimonials' => "
            CREATE TABLE survey_testimonials (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                response_id BIGINT UNSIGNED NOT NULL,
                consent_id BIGINT UNSIGNED NOT NULL,
                practice_id INT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                original_text TEXT,
                proposed_text TEXT,
                attribution_pref ENUM('name_practice','practice_only','anonymous') NOT NULL DEFAULT 'anonymous',
                status ENUM('candidate','draft','pending_approval','approved','published','rejected','withdrawn') NOT NULL DEFAULT 'candidate',
                customer_token_hash CHAR(64) NULL,
                customer_token_expires DATETIME NULL,
                incentive_disclosure TINYINT(1) NOT NULL DEFAULT 0,
                approved_at DATETIME NULL,
                publication_json LONGTEXT,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_status (status),
                INDEX idx_response (response_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_incentives' => "
            CREATE TABLE survey_incentives (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_id BIGINT UNSIGNED NOT NULL,
                response_id BIGINT UNSIGNED NOT NULL,
                type VARCHAR(50) NULL,
                reward_value VARCHAR(100) NULL,
                status ENUM('eligible','fulfilled','cancelled') NOT NULL DEFAULT 'eligible',
                disclosure_required TINYINT(1) NOT NULL DEFAULT 0,
                fulfilled_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_response (response_id),
                INDEX idx_campaign (campaign_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_opt_outs' => "
            CREATE TABLE survey_opt_outs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NULL,
                email VARCHAR(255) NULL,
                scope ENUM('surveys','all_feedback') NOT NULL DEFAULT 'surveys',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user (user_id),
                INDEX idx_email (email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'survey_audit_log' => "
            CREATE TABLE survey_audit_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                actor_user_id BIGINT UNSIGNED NULL,
                action VARCHAR(100) NOT NULL,
                entity_type VARCHAR(50) NOT NULL,
                entity_id BIGINT UNSIGNED NULL,
                detail_json LONGTEXT,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_entity (entity_type, entity_id),
                INDEX idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    $existing = static function (string $table) use ($pdo): bool {
        $check = $pdo->prepare("SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1");
        $check->execute([$table]);
        return (bool)$check->fetchColumn();
    };

    foreach ($tables as $name => $ddl) {
        try {
            if ($existing($name)) {
                $result['performed'][] = "$name already exists";
            } else {
                $pdo->exec($ddl);
                $result['performed'][] = "$name created";
            }
        } catch (PDOException $e) {
            $result['success'] = false;
            $result['errors'][] = "$name: " . $e->getMessage();
        }
    }

    if (!$result['success']) {
        return $result;
    }

    // Seed the reusable survey + draft FABG campaign (idempotent on title).
    try {
        $seed = $pdo->prepare("SELECT id FROM surveys WHERE title = ? LIMIT 1");
        $seed->execute(['Customer Experience and Trial Feedback']);
        $surveyId = (int)$seed->fetchColumn();

        if (!$surveyId) {
            $pdo->prepare("INSERT INTO surveys (title, description, intro_text, status) VALUES (?, ?, ?, 'draft')")
                ->execute([
                    'Customer Experience and Trial Feedback',
                    'Reusable customer experience and trial feedback survey.',
                    'Your feedback helps us improve DentaTrak and better support your practice. Please take a minute to tell us about your experience.',
                ]);
            $surveyId = (int)$pdo->lastInsertId();
            $result['performed'][] = 'seeded survey Customer Experience and Trial Feedback';
        }

        $ver = $pdo->prepare("SELECT id, version_no FROM survey_versions WHERE survey_id = ? ORDER BY version_no DESC LIMIT 1");
        $ver->execute([$surveyId]);
        $version = $ver->fetch(PDO::FETCH_ASSOC);
        $versionId = $version ? (int)$version['id'] : 0;

        if (!$versionId) {
            $pdo->prepare("INSERT INTO survey_versions (survey_id, version_no, definition_json, published_at) VALUES (?, 1, ?, NOW())")
                ->execute([$surveyId, json_encode(dtSurveyDefinitionSeed(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            $versionId = (int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE surveys SET current_version_id = ?, status = 'active' WHERE id = ?")->execute([$versionId, $surveyId]);
            $result['performed'][] = 'seeded survey version 1 (published)';
        }

        $camp = $pdo->prepare("SELECT id FROM survey_campaigns WHERE name = ? LIMIT 1");
        $camp->execute(['FABG - 90-Day Trial Feedback']);
        if (!$camp->fetchColumn()) {
            $audience = [
                'groups' => ['fabg'],
                'roles' => ['owner', 'staff'],
                'paid' => null,
            ];
            $channels = ['email' => true, 'inapp' => true, 'dashboard' => false];
            $schedule = [
                'mode' => 'trial_relative',
                'invite_before_expiry_days' => 20,
                'reminder_before_expiry_days' => 8,
                'max_reminders' => 1,
                'token_ttl_days' => 45,
            ];
            $incentive = ['enabled' => false, 'type' => null, 'value' => null];
            $pdo->prepare("INSERT INTO survey_campaigns
                (survey_version_id, name, status, audience_json, channels_json, schedule_json, incentive_json, fatigue_guard)
                VALUES (?, ?, 'draft', ?, ?, ?, ?, 1)")
                ->execute([
                    $versionId,
                    'FABG - 90-Day Trial Feedback',
                    json_encode($audience),
                    json_encode($channels),
                    json_encode($schedule),
                    json_encode($incentive),
                ]);
            $result['performed'][] = 'seeded draft campaign FABG - 90-Day Trial Feedback';
        } else {
            $result['performed'][] = 'FABG campaign already exists';
        }
    } catch (PDOException $e) {
        $result['success'] = false;
        $result['errors'][] = 'seed: ' . $e->getMessage();
    }

    return $result;
}

if (PHP_SAPI === 'cli') {
    $result = runCustomerFeedbackMigration($pdo);
    echo json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL;
    exit($result['success'] ? 0 : 1);
}

// Web guard: do not run automatically on inclusion.
return runCustomerFeedbackMigration($pdo);
