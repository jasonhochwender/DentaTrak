<?php
/**
 * Customer Feedback — Phase 3 schema.
 * Testimonial lifecycle provenance (reviewed/approved snapshots, publish
 * timestamps, language/region) and marketing-stat review fields.
 */

require_once __DIR__ . '/../api/bootstrap.php';
require_once __DIR__ . '/../api/appConfig.php';

function p3col(PDO $pdo, string $table, string $col): bool {
    $q = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
    $q->execute([$table, $col]);
    return (int)$q->fetchColumn() > 0;
}

$adds = [
    'survey_testimonials' => [
        'language'              => "ALTER TABLE survey_testimonials ADD COLUMN language varchar(35) NULL AFTER publication_json",
        'country_code'          => "ALTER TABLE survey_testimonials ADD COLUMN country_code char(2) NULL AFTER language",
        'review_text'           => "ALTER TABLE survey_testimonials ADD COLUMN review_text text NULL AFTER country_code",
        'review_attribution'    => "ALTER TABLE survey_testimonials ADD COLUMN review_attribution varchar(30) NULL AFTER review_text",
        'approved_text'         => "ALTER TABLE survey_testimonials ADD COLUMN approved_text text NULL AFTER review_attribution",
        'approved_attribution'  => "ALTER TABLE survey_testimonials ADD COLUMN approved_attribution varchar(30) NULL AFTER approved_text",
        'customer_attribution'  => "ALTER TABLE survey_testimonials ADD COLUMN customer_attribution varchar(30) NULL AFTER approved_attribution",
        'published_at'          => "ALTER TABLE survey_testimonials ADD COLUMN published_at datetime NULL AFTER customer_attribution",
        'unpublished_at'        => "ALTER TABLE survey_testimonials ADD COLUMN unpublished_at datetime NULL AFTER published_at",
    ],
    'survey_marketing_stats' => [
        'claim_text'        => "ALTER TABLE survey_marketing_stats ADD COLUMN claim_text varchar(500) NULL AFTER metric_value",
        'respondent_count'  => "ALTER TABLE survey_marketing_stats ADD COLUMN respondent_count int(11) NOT NULL DEFAULT 0 AFTER sample_size",
        'practice_count'    => "ALTER TABLE survey_marketing_stats ADD COLUMN practice_count int(11) NOT NULL DEFAULT 0 AFTER respondent_count",
        'eligible_count'    => "ALTER TABLE survey_marketing_stats ADD COLUMN eligible_count int(11) NOT NULL DEFAULT 0 AFTER practice_count",
        'population_notes'  => "ALTER TABLE survey_marketing_stats ADD COLUMN population_notes varchar(500) NULL AFTER methodology",
        'supporting_json'   => "ALTER TABLE survey_marketing_stats ADD COLUMN supporting_json longtext NULL AFTER population_notes",
        'reviewed_by'       => "ALTER TABLE survey_marketing_stats ADD COLUMN reviewed_by bigint(20) unsigned NULL AFTER computed_at",
        'reviewed_at'       => "ALTER TABLE survey_marketing_stats ADD COLUMN reviewed_at datetime NULL AFTER reviewed_by",
        'review_notes'      => "ALTER TABLE survey_marketing_stats ADD COLUMN review_notes varchar(500) NULL AFTER reviewed_at",
    ],
];

foreach ($adds as $table => $cols) {
    foreach ($cols as $col => $sql) {
        if (!p3col($pdo, $table, $col)) {
            $pdo->exec($sql);
            echo "added $table.$col\n";
        }
    }
}
echo "migration 2026_12_06 complete\n";
