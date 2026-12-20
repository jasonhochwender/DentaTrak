
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `admin_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `admin_user_id` bigint(20) unsigned NOT NULL,
  `admin_email` varchar(255) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `details_json` text,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_user_id` (`admin_user_id`),
  KEY `idx_action` (`action`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=953 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `admin_email_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `admin_user_id` bigint(20) unsigned NOT NULL,
  `admin_email` varchar(255) DEFAULT NULL,
  `recipient_user_id` bigint(20) unsigned NOT NULL,
  `recipient_email` varchar(255) NOT NULL,
  `practice_id` bigint(20) unsigned NOT NULL,
  `email_type` varchar(64) NOT NULL,
  `email_subject` varchar(255) NOT NULL,
  `sent_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `success` tinyint(1) NOT NULL DEFAULT '0',
  `provider` varchar(64) DEFAULT NULL,
  `error_message` text,
  PRIMARY KEY (`id`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_recipient_user_id` (`recipient_user_id`),
  KEY `idx_admin_user_id` (`admin_user_id`),
  KEY `idx_sent_at` (`sent_at`)
) ENGINE=InnoDB AUTO_INCREMENT=148 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `admin_hidden_practices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `admin_user_id` bigint(20) unsigned NOT NULL,
  `practice_id` bigint(20) unsigned NOT NULL,
  `hidden_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_admin_practice` (`admin_user_id`,`practice_id`),
  KEY `idx_admin_user_id` (`admin_user_id`),
  KEY `idx_practice_id` (`practice_id`)
) ENGINE=InnoDB AUTO_INCREMENT=25 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `admin_plan_overrides` (
  `owner_user_id` bigint(20) unsigned NOT NULL,
  `plan` varchar(20) NOT NULL,
  `reason` text,
  `set_by_user_id` bigint(20) unsigned NOT NULL,
  `set_by_email` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`owner_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `agreement_acceptances` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `country_code` char(2) COLLATE utf8mb4_unicode_ci NOT NULL,
  `region` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `agreement_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `document_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `document_version` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `document_language` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `document_snapshot` mediumtext COLLATE utf8mb4_unicode_ci,
  `signer_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `signer_title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `consent_flags` json DEFAULT NULL,
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(512) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `accepted_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_agreement_acceptances_practice` (`practice_id`),
  KEY `idx_agreement_acceptances_user` (`user_id`),
  KEY `idx_agreement_acceptances_agreement` (`agreement_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ai_recommendation_generations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `locale` varchar(16) NOT NULL DEFAULT 'en-US',
  `provider` varchar(20) NOT NULL DEFAULT 'gemini',
  `data_signature` char(32) NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `source` varchar(10) NOT NULL DEFAULT 'ai',
  `error_code` varchar(50) DEFAULT NULL,
  `generated_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_practice_locale` (`practice_id`,`locale`,`generated_at`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ai_recommendation_states` (
  `practice_id` int(10) unsigned NOT NULL,
  `rec_key` varchar(160) NOT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'new',
  `data_signature` char(32) DEFAULT NULL,
  `snapshot_json` text,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`practice_id`,`rec_key`),
  KEY `idx_practice_status` (`practice_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `announcement_dismissals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `announcement_id` int(10) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `dismissed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ann_dismissal` (`announcement_id`,`user_id`),
  KEY `ix_ann_dismiss_user` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `announcements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(200) DEFAULT NULL,
  `message` text NOT NULL,
  `type` enum('info','warning','critical','success') NOT NULL DEFAULT 'info',
  `audience` varchar(20) NOT NULL DEFAULT 'all',
  `visible_to` varchar(20) NOT NULL DEFAULT 'all',
  `display_start_utc` datetime NOT NULL,
  `display_end_utc` datetime NOT NULL,
  `display_timezone` varchar(64) NOT NULL DEFAULT 'UTC',
  `published` tinyint(1) NOT NULL DEFAULT '0',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_ann_window` (`published`,`enabled`,`display_start_utc`,`display_end_utc`),
  KEY `ix_ann_audience` (`audience`)
) ENGINE=InnoDB AUTO_INCREMENT=73 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ask_dentatrak_usage` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `locale` varchar(10) DEFAULT NULL,
  `category` varchar(32) NOT NULL,
  `intent` varchar(32) DEFAULT NULL,
  `normalized_topic` varchar(64) DEFAULT NULL,
  `tool_used` varchar(96) DEFAULT NULL,
  `outcome` varchar(32) NOT NULL,
  `latency_ms` int(10) unsigned DEFAULT NULL,
  `feedback` tinyint(4) DEFAULT NULL COMMENT '1 = positive, -1 = negative, NULL = none',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_practice_created` (`practice_id`,`created_at`),
  KEY `idx_user_created` (`user_id`,`created_at`),
  KEY `idx_category_outcome` (`category`,`outcome`),
  KEY `idx_topic` (`normalized_topic`)
) ENGINE=InnoDB AUTO_INCREMENT=663 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `billing_information` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `plan_type` enum('free','basic','premium','enterprise') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'free',
  `billing_status` enum('active','past_due','canceled','trial') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'trial',
  `subscription_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_method_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `card_last_four` varchar(4) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `card_brand` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `card_expiry_month` tinyint(3) unsigned DEFAULT NULL,
  `card_expiry_year` smallint(5) unsigned DEFAULT NULL,
  `trial_ends_at` timestamp NULL DEFAULT NULL,
  `subscription_ends_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `idx_subscription_id` (`subscription_id`),
  KEY `idx_billing_status` (`billing_status`),
  CONSTRAINT `billing_information_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `billing_transactions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `billing_info_id` int(10) unsigned NOT NULL,
  `transaction_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `currency` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'USD',
  `status` enum('pending','completed','failed','refunded') COLLATE utf8mb4_unicode_ci NOT NULL,
  `transaction_type` enum('charge','refund','credit') COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `billing_info_id` (`billing_info_id`),
  KEY `idx_transaction_id` (`transaction_id`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `billing_transactions_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `billing_transactions_ibfk_2` FOREIGN KEY (`billing_info_id`) REFERENCES `billing_information` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_activity_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(64) NOT NULL,
  `event_type` varchar(64) NOT NULL,
  `old_status` varchar(100) DEFAULT NULL,
  `new_status` varchar(100) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `user_email` varchar(255) DEFAULT NULL,
  `meta_json` longtext,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_event_type` (`event_type`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=16163 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_assignments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `assigned_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_case_user` (`case_id`,`user_id`),
  KEY `user_id` (`user_id`),
  KEY `assigned_by` (`assigned_by`),
  KEY `idx_case_id` (`case_id`),
  CONSTRAINT `case_assignments_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `case_assignments_ibfk_2` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=87 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(64) NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `user_name` varchar(255) NOT NULL,
  `user_email` varchar(255) NOT NULL,
  `comment_text` text NOT NULL,
  `mentions_json` text,
  `is_deleted` tinyint(1) DEFAULT '0',
  `deleted_at` datetime DEFAULT NULL,
  `deleted_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `attachments_json` text,
  PRIMARY KEY (`id`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_is_deleted` (`is_deleted`)
) ENGINE=InnoDB AUTO_INCREMENT=510 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_lab_acknowledgments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(64) NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `lab_key` varchar(64) NOT NULL COMMENT 'Stable identity: user:<id> or label:<id>',
  `lab_assignee_type` enum('user','label') NOT NULL,
  `lab_user_id` bigint(20) unsigned DEFAULT NULL,
  `lab_label_id` bigint(20) unsigned DEFAULT NULL,
  `lab_display_name` varchar(255) NOT NULL,
  `status` enum('awaiting','needs_info','awaiting_lab_review','confirmed','superseded') NOT NULL DEFAULT 'awaiting',
  `promised_return_date` varchar(50) DEFAULT NULL,
  `promised_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `promised_at` datetime DEFAULT NULL,
  `info_requested_by` bigint(20) unsigned DEFAULT NULL,
  `info_requested_at` datetime DEFAULT NULL,
  `info_request_comment_id` bigint(20) unsigned DEFAULT NULL,
  `confirmed_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `confirmed_by_name` varchar(255) DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `confirmation_source` enum('lab','staff') DEFAULT NULL,
  `confirmation_method` enum('portal','phone','email') DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `superseded_at` datetime DEFAULT NULL,
  `response_comment_id` bigint(20) unsigned DEFAULT NULL,
  `responded_by` bigint(20) unsigned DEFAULT NULL,
  `responded_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_practice_status` (`practice_id`,`status`),
  KEY `idx_lab_user` (`lab_user_id`),
  KEY `idx_lab_label` (`lab_label_id`)
) ENGINE=InnoDB AUTO_INCREMENT=170 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_lab_assignment_periods` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(64) NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `assignee_type` enum('user','label') NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `label_id` int(10) unsigned DEFAULT NULL,
  `label_text_normalized` varchar(255) DEFAULT NULL,
  `assignee_display_name_snapshot` varchar(255) NOT NULL,
  `is_lab_snapshot` tinyint(1) NOT NULL DEFAULT '1',
  `started_at` datetime NOT NULL,
  `ended_at` datetime DEFAULT NULL,
  `end_reason` enum('reassigned_to_lab','reassigned_to_internal','lab_designation_removed','case_archived','case_deleted','delivered') DEFAULT NULL,
  `history_quality` enum('observed','backfilled_unknown_start') NOT NULL DEFAULT 'observed',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `case_type_snapshot` varchar(100) DEFAULT NULL COMMENT 'cases_cache.case_type value captured when this period opened',
  `due_date_snapshot` varchar(50) DEFAULT NULL COMMENT 'cases_cache.due_date value captured when this period opened',
  PRIMARY KEY (`id`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_practice_lab_active` (`practice_id`,`is_lab_snapshot`,`ended_at`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_label_id` (`label_id`),
  KEY `idx_history_quality` (`history_quality`)
) ENGINE=InnoDB AUTO_INCREMENT=471 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_label_assignments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(64) NOT NULL,
  `label_id` int(10) unsigned NOT NULL,
  `assigned_by` int(10) unsigned NOT NULL,
  `assigned_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_case_label` (`case_id`,`label_id`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_label_id` (`label_id`),
  KEY `assigned_by` (`assigned_by`),
  CONSTRAINT `case_label_assignments_ibfk_1` FOREIGN KEY (`label_id`) REFERENCES `case_labels` (`id`) ON DELETE CASCADE,
  CONSTRAINT `case_label_assignments_ibfk_2` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_labels` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `color` varchar(7) DEFAULT '#6b7280',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_label_per_practice` (`practice_id`,`name`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `case_labels_ibfk_1` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `case_labels_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_remake_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(64) NOT NULL,
  `practice_id` bigint(20) unsigned NOT NULL,
  `remake_number` int(10) unsigned NOT NULL,
  `reason_code` varchar(50) NOT NULL,
  `attribution` varchar(50) NOT NULL,
  `notes` text,
  `initiated_at` datetime NOT NULL,
  `completed_at` datetime DEFAULT NULL,
  `lab_period_id` bigint(20) unsigned DEFAULT NULL,
  `created_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_case_remake_number` (`case_id`,`remake_number`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_lab_period_id` (`lab_period_id`)
) ENGINE=InnoDB AUTO_INCREMENT=393 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `case_updates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(64) NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `update_type` enum('create','update','status','assignment','delete') NOT NULL,
  `updated_by` varchar(255) DEFAULT NULL,
  `previous_status` varchar(100) DEFAULT NULL,
  `previous_assigned_to` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_practice_updated` (`practice_id`,`updated_at`),
  KEY `idx_case_id` (`case_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6589 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `cases_cache` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` varchar(64) NOT NULL,
  `drive_folder_id` varchar(128) DEFAULT NULL,
  `patient_first_name` varchar(255) DEFAULT NULL,
  `patient_last_name` varchar(255) DEFAULT NULL,
  `patient_dob` varchar(500) DEFAULT NULL,
  `dentist_name` varchar(255) DEFAULT NULL,
  `case_type` varchar(100) DEFAULT NULL,
  `tooth_shade` varchar(50) DEFAULT NULL,
  `material` varchar(100) DEFAULT NULL,
  `due_date` varchar(50) DEFAULT NULL,
  `creation_date` varchar(50) DEFAULT NULL,
  `last_update_date` varchar(50) DEFAULT NULL,
  `status` varchar(100) DEFAULT NULL,
  `notes` text,
  `assigned_to` varchar(255) DEFAULT NULL,
  `attachments_json` longtext,
  `revisions_json` longtext,
  `archived` tinyint(1) DEFAULT '0',
  `archived_date` varchar(50) DEFAULT NULL,
  `practice_id` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delivered_at` timestamp NULL DEFAULT NULL,
  `backup_folder_id` varchar(128) DEFAULT NULL,
  `status_changed_at` datetime DEFAULT NULL,
  `patient_gender` varchar(20) DEFAULT NULL,
  `clinical_details_json` longtext,
  `revision_count` int(10) unsigned NOT NULL DEFAULT '0' COMMENT 'Number of times case was returned to Originated',
  `version` int(10) unsigned NOT NULL DEFAULT '1' COMMENT 'Optimistic locking version for concurrent edit detection',
  `created_by_user_id` int(10) unsigned DEFAULT NULL,
  `carrier` varchar(100) DEFAULT NULL,
  `tracking_number` varchar(255) DEFAULT NULL,
  `custom_carrier` varchar(255) DEFAULT NULL,
  `patient_appointment_date` varchar(50) DEFAULT NULL,
  `demo_generation_run_id` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `reviewed_by_user_id` int(10) unsigned DEFAULT NULL,
  `lab_ack_status` varchar(20) DEFAULT NULL COMMENT 'Denormalized open lab-acknowledgment status: awaiting|needs_info|confirmed',
  `lab_promised_date` varchar(50) DEFAULT NULL COMMENT 'Lab-promised return date (distinct from due_date and OD-owned patient_appointment_date)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `case_id` (`case_id`),
  KEY `idx_status` (`status`),
  KEY `idx_due_date` (`due_date`),
  KEY `idx_archived` (`archived`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_created_by_user_id` (`created_by_user_id`),
  KEY `idx_demo_generation_run_id` (`demo_generation_run_id`),
  KEY `idx_reviewed_at` (`reviewed_at`),
  KEY `idx_reviewed_by_user_id` (`reviewed_by_user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=11090 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `data_exports` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `export_type` varchar(32) NOT NULL DEFAULT 'legacy_json',
  `format` varchar(16) DEFAULT NULL,
  `status` enum('pending','processing','completed','failed','expired','queued','cancelled') NOT NULL DEFAULT 'pending',
  `download_token` varchar(64) DEFAULT NULL COMMENT 'Secure token for download link',
  `file_path` varchar(500) DEFAULT NULL COMMENT 'Path to export file',
  `file_size` bigint(20) unsigned DEFAULT NULL,
  `gcs_bucket` varchar(255) DEFAULT NULL,
  `gcs_object` varchar(1024) DEFAULT NULL,
  `sha256` char(64) DEFAULT NULL,
  `manifest_json` mediumtext,
  `progress` tinyint(3) unsigned DEFAULT NULL,
  `sections_done` json DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL COMMENT 'When download link expires',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completed_at` datetime DEFAULT NULL,
  `url_issued_at` datetime DEFAULT NULL,
  `url_issued_count` int(10) unsigned NOT NULL DEFAULT '0',
  `error_message` text,
  `claimed_at` datetime DEFAULT NULL,
  `claimed_by` varchar(64) DEFAULT NULL,
  `attempts` int(10) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `download_token` (`download_token`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_status` (`status`),
  KEY `idx_download_token` (`download_token`),
  KEY `idx_data_exports_claimable` (`status`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=26 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `demo_generation_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `dataset_size` varchar(32) NOT NULL,
  `created_by_user_id` bigint(20) unsigned NOT NULL,
  `created_by_email` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `active_case_count` int(10) unsigned NOT NULL DEFAULT '0',
  `historical_case_count` int(10) unsigned NOT NULL DEFAULT '0',
  `status` varchar(32) NOT NULL DEFAULT 'pending',
  PRIMARY KEY (`id`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `demo_request_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ip_hash` char(64) NOT NULL,
  `email_hash` char(64) DEFAULT NULL,
  `fingerprint` char(64) DEFAULT NULL,
  `reason` varchar(32) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ip_time` (`ip_hash`,`created_at`),
  KEY `idx_fp_time` (`fingerprint`,`created_at`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dscore_oauth_attempts` (
  `id` char(36) NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `connection_id` bigint(20) unsigned DEFAULT NULL,
  `code_verifier_encrypted` text NOT NULL,
  `expires_at` datetime NOT NULL,
  `consumed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_dsoa_expiry` (`expires_at`),
  KEY `idx_dsoa_connection` (`connection_id`),
  KEY `fk_dsoa_practice` (`practice_id`),
  KEY `fk_dsoa_user` (`user_id`),
  CONSTRAINT `fk_dsoa_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_dsoa_practice` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_dsoa_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `early_access_requests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL COMMENT 'Requesting user when signed in',
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `practice_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `country_code` char(2) COLLATE utf8mb4_unicode_ci NOT NULL,
  `state_province` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `postal_code` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `locale` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `timezone` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `message` text COLLATE utf8mb4_unicode_ci,
  `demo_practice_id` int(11) DEFAULT NULL COMMENT 'Practice id when a sample-data demo was created',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'new',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_country` (`country_code`),
  KEY `idx_email` (`email`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `email_verification_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `token` varchar(64) NOT NULL,
  `expires_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `used` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token` (`token`),
  KEY `idx_token` (`token`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_expires_at` (`expires_at`),
  CONSTRAINT `email_verification_tokens_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `gmail_users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_email_per_user` (`user_id`,`email`),
  KEY `idx_user_id` (`user_id`),
  CONSTRAINT `gmail_users_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_admin_alerts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `alert_type` varchar(48) NOT NULL,
  `severity` varchar(16) NOT NULL DEFAULT 'warning',
  `title` varchar(200) NOT NULL,
  `message` varchar(1000) NOT NULL,
  `recommended_action` varchar(500) DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'open',
  `occurrence_count` int(11) NOT NULL DEFAULT '1',
  `first_seen_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolved_by_user_id` int(10) unsigned DEFAULT NULL,
  `resolution` varchar(48) DEFAULT NULL,
  `cooldown_until` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_conn_status` (`connection_id`,`status`),
  KEY `idx_practice` (`practice_id`),
  KEY `idx_type_status` (`alert_type`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=467 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_backfill_rows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `sync_run_id` bigint(20) unsigned NOT NULL,
  `row_key` varchar(64) NOT NULL,
  `external_id` varchar(128) DEFAULT NULL,
  `scan_offset` int(10) unsigned NOT NULL DEFAULT '0',
  `eligibility` varchar(32) NOT NULL,
  `lifecycle_state` varchar(32) NOT NULL DEFAULT 'unknown',
  `upstream_created_at` varchar(32) DEFAULT NULL,
  `upstream_tstamp` varchar(32) DEFAULT NULL,
  `upstream_due_date` varchar(32) DEFAULT NULL,
  `was_present` tinyint(1) NOT NULL DEFAULT '0',
  `import_status` varchar(32) NOT NULL DEFAULT 'not_eligible',
  `event_id` bigint(20) unsigned DEFAULT NULL,
  `first_seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_backfill_run_row` (`sync_run_id`,`row_key`),
  KEY `idx_backfill_conn_run` (`connection_id`,`sync_run_id`),
  KEY `idx_backfill_external` (`connection_id`,`external_id`),
  KEY `idx_backfill_status` (`sync_run_id`,`eligibility`,`import_status`)
) ENGINE=InnoDB AUTO_INCREMENT=5387 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_connections` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `provider` varchar(32) NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'pending',
  `external_account_id` varchar(255) DEFAULT NULL,
  `config_json` longtext,
  `last_sync_at` datetime DEFAULT NULL,
  `last_success_at` datetime DEFAULT NULL,
  `last_error` text,
  `sync_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_by_user_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_integration_practice_provider` (`practice_id`,`provider`),
  KEY `idx_integration_sync_candidates` (`sync_enabled`,`status`),
  KEY `fk_ic_creator` (`created_by_user_id`),
  CONSTRAINT `fk_ic_creator` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ic_practice` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=999174 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_credentials` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `credential_key` varchar(64) NOT NULL,
  `credential_value_encrypted` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_integration_credential_key` (`connection_id`,`credential_key`),
  CONSTRAINT `fk_icred_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=511 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_entity_mappings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `entity_type` varchar(32) NOT NULL,
  `external_id` varchar(128) NOT NULL,
  `internal_type` varchar(32) DEFAULT NULL,
  `internal_id` varchar(64) DEFAULT NULL,
  `external_parent_id` varchar(128) DEFAULT NULL,
  `metadata_json` longtext,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` datetime DEFAULT NULL,
  `source_deleted_at` datetime DEFAULT NULL,
  `upstream_missing_count` smallint(5) unsigned NOT NULL DEFAULT '0',
  `upstream_missing_checked_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_integration_entity` (`connection_id`,`entity_type`,`external_id`),
  KEY `idx_integration_reverse_lookup` (`connection_id`,`entity_type`,`internal_id`),
  CONSTRAINT `fk_iem_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2195 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_external_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `provider_event_id` varchar(64) NOT NULL,
  `external_entity_type` varchar(32) NOT NULL,
  `external_entity_id` varchar(128) NOT NULL,
  `event_watermark` varchar(64) DEFAULT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'received',
  `attempts` int(10) unsigned NOT NULL DEFAULT '0',
  `last_error` text,
  `next_retry_at` datetime DEFAULT NULL,
  `received_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `claimed_at` datetime DEFAULT NULL,
  `processed_at` datetime DEFAULT NULL,
  `failure_category` varchar(32) DEFAULT NULL,
  `auto_recovery_count` int(10) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_external_event` (`connection_id`,`provider_event_id`),
  KEY `idx_external_events_due` (`status`,`next_retry_at`),
  KEY `idx_external_events_connection` (`connection_id`,`received_at`),
  CONSTRAINT `fk_iee_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=1687 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_field_conflicts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `case_id` varchar(64) NOT NULL,
  `external_id` varchar(128) NOT NULL,
  `field_name` varchar(48) NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'open',
  `first_seen_event_id` bigint(20) unsigned DEFAULT NULL,
  `last_seen_event_id` bigint(20) unsigned DEFAULT NULL,
  `local_last_manual_edit_at` datetime DEFAULT NULL,
  `upstream_tstamp` varchar(32) DEFAULT NULL,
  `divergence_fingerprint` varchar(64) DEFAULT NULL,
  `occurrence_count` int(10) unsigned NOT NULL DEFAULT '1',
  `first_seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolved_at` datetime DEFAULT NULL,
  `resolved_by_user_id` int(10) unsigned DEFAULT NULL,
  `resolution` varchar(32) DEFAULT NULL,
  `resolved_fingerprint` varchar(64) DEFAULT NULL,
  `resolution_detail` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_field_conflict` (`connection_id`,`case_id`,`field_name`),
  KEY `idx_field_conflict_conn` (`connection_id`,`status`),
  KEY `idx_field_conflict_practice` (`practice_id`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=97 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_outbound_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `entity_type` varchar(32) NOT NULL DEFAULT 'case',
  `internal_entity_id` varchar(64) NOT NULL,
  `external_entity_id` varchar(128) DEFAULT NULL,
  `operation` varchar(32) NOT NULL,
  `payload_json` text,
  `expected_remote_json` text,
  `origin` varchar(24) NOT NULL DEFAULT 'dentatrak',
  `actor_user_id` int(10) unsigned DEFAULT NULL,
  `dedup_key` varchar(64) NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'queued',
  `attempts` int(10) unsigned NOT NULL DEFAULT '0',
  `last_error` text,
  `next_retry_at` datetime DEFAULT NULL,
  `claimed_at` datetime DEFAULT NULL,
  `processed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_outbound_dedup` (`connection_id`,`dedup_key`),
  KEY `idx_outbound_due` (`status`,`next_retry_at`),
  KEY `idx_outbound_entity` (`connection_id`,`entity_type`,`internal_entity_id`,`status`),
  KEY `idx_outbound_practice` (`practice_id`),
  CONSTRAINT `fk_ioe_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=180 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_reconciliation_candidates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `external_id` varchar(128) NOT NULL,
  `candidate_case_id` varchar(64) NOT NULL,
  `match_signals_json` text,
  `status` varchar(24) NOT NULL DEFAULT 'pending',
  `created_event_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolved_at` datetime DEFAULT NULL,
  `resolved_by_user_id` int(10) unsigned DEFAULT NULL,
  `resolution` varchar(24) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_conn_ext_case` (`connection_id`,`external_id`,`candidate_case_id`),
  KEY `idx_conn_status` (`connection_id`,`status`),
  KEY `idx_case` (`candidate_case_id`)
) ENGINE=InnoDB AUTO_INCREMENT=46 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_recovery_actions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `action_type` varchar(48) NOT NULL,
  `target_type` varchar(32) NOT NULL,
  `target_id` varchar(128) NOT NULL,
  `status` varchar(24) NOT NULL,
  `actor_type` varchar(16) NOT NULL DEFAULT 'system',
  `actor_user_id` int(10) unsigned DEFAULT NULL,
  `detail_json` text,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_recovery_conn_time` (`connection_id`,`created_at`),
  KEY `idx_recovery_practice` (`practice_id`,`created_at`),
  KEY `idx_recovery_target` (`target_type`,`target_id`),
  KEY `idx_recovery_type` (`action_type`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=681 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_subscription_health` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `subscription_num` int(11) NOT NULL,
  `watch_table` varchar(64) NOT NULL,
  `remote_active` tinyint(1) NOT NULL DEFAULT '0',
  `date_time_stop` varchar(32) DEFAULT NULL,
  `subsequent_failures` int(11) NOT NULL DEFAULT '0',
  `failure_reason` varchar(500) DEFAULT NULL,
  `last_delivery_at` datetime DEFAULT NULL,
  `last_check_at` datetime DEFAULT NULL,
  `last_check_ok_at` datetime DEFAULT NULL,
  `consecutive_failures` int(11) NOT NULL DEFAULT '0',
  `status` varchar(24) NOT NULL DEFAULT 'unknown',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_conn_sub` (`connection_id`,`subscription_num`),
  KEY `idx_conn` (`connection_id`)
) ENGINE=InnoDB AUTO_INCREMENT=231 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_sync_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sync_run_id` bigint(20) unsigned NOT NULL,
  `connection_id` bigint(20) unsigned NOT NULL,
  `entity_type` varchar(32) NOT NULL,
  `external_id` varchar(128) DEFAULT NULL,
  `action` varchar(32) NOT NULL,
  `case_id` varchar(64) DEFAULT NULL,
  `message` text,
  `detail_json` longtext,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_integration_events_run` (`sync_run_id`),
  KEY `idx_integration_events_connection` (`connection_id`,`created_at`),
  CONSTRAINT `fk_ise_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ise_run` FOREIGN KEY (`sync_run_id`) REFERENCES `integration_sync_runs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `integration_sync_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `run_type` varchar(32) NOT NULL DEFAULT 'scheduled',
  `status` varchar(32) NOT NULL DEFAULT 'running',
  `started_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at` datetime DEFAULT NULL,
  `cursor_start` varchar(255) DEFAULT NULL,
  `cursor_end` varchar(255) DEFAULT NULL,
  `cases_seen` int(10) unsigned NOT NULL DEFAULT '0',
  `cases_created` int(10) unsigned NOT NULL DEFAULT '0',
  `cases_updated` int(10) unsigned NOT NULL DEFAULT '0',
  `cases_skipped` int(10) unsigned NOT NULL DEFAULT '0',
  `errors_count` int(10) unsigned NOT NULL DEFAULT '0',
  `error_summary` text,
  PRIMARY KEY (`id`),
  KEY `idx_integration_runs_connection` (`connection_id`,`started_at`),
  KEY `idx_integration_runs_status` (`status`,`started_at`),
  CONSTRAINT `fk_isr_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=113 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `login_attempts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `attempt_time` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `ip_address` varchar(45) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_email` (`email`),
  KEY `idx_attempt_time` (`attempt_time`),
  KEY `idx_email_time` (`email`,`attempt_time`)
) ENGINE=InnoDB AUTO_INCREMENT=73 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_email` varchar(190) NOT NULL,
  `action` varchar(60) NOT NULL,
  `campaign_id` char(36) DEFAULT NULL,
  `detail` mediumtext,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_mal_campaign` (`campaign_id`),
  KEY `ix_mal_created` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=261 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_batch_recipients` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `batch_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(320) COLLATE utf8mb4_unicode_ci NOT NULL,
  `eligible` tinyint(4) NOT NULL,
  `eligible_reason` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `gmail_message_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `error` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sheet_synced_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_batch_email` (`batch_id`,`email`)
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_batches` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `campaign` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `subject` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `html` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `content_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'preview',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_campaign_recipients` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `campaign_id` char(36) NOT NULL,
  `contact_id` bigint(20) unsigned DEFAULT NULL,
  `sheet_row` int(10) unsigned DEFAULT NULL,
  `prospect_email` varchar(320) NOT NULL,
  `prospect_org` varchar(255) DEFAULT NULL,
  `prospect_contact` varchar(255) DEFAULT NULL,
  `subject` text,
  `body_html` mediumtext,
  `body_text` mediumtext,
  `status` enum('draft','ready','approved','sending','sent','failed','skipped','suppressed','uncertain') NOT NULL DEFAULT 'draft',
  `skip_reason` varchar(190) DEFAULT NULL,
  `is_edited` tinyint(1) NOT NULL DEFAULT '0',
  `gen_attempts` int(10) unsigned NOT NULL DEFAULT '0',
  `gen_error` varchar(255) DEFAULT NULL,
  `gmail_message_id` varchar(80) DEFAULT NULL,
  `gmail_thread_id` varchar(80) DEFAULT NULL,
  `error` varchar(255) DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `thread_status` varchar(20) DEFAULT NULL,
  `thread_reason` varchar(80) DEFAULT NULL,
  `thread_source` varchar(30) DEFAULT NULL,
  `thread_subject` varchar(500) DEFAULT NULL,
  `thread_date` varchar(40) DEFAULT NULL,
  `thread_rfc_message_id` varchar(320) DEFAULT NULL,
  `thread_references` text,
  `sheet_sync_status` enum('none','pending','synced','failed') NOT NULL DEFAULT 'none',
  `sheet_sync_attempts` int(10) unsigned NOT NULL DEFAULT '0',
  `sheet_sync_error` varchar(255) DEFAULT NULL,
  `sheet_synced_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mcr_campaign_email` (`campaign_id`,`prospect_email`),
  KEY `ix_mcr_status` (`status`),
  KEY `ix_mcr_sheet_row` (`sheet_row`),
  KEY `ix_mcr_sheet_sync` (`sheet_sync_status`),
  KEY `ix_mcr_email` (`prospect_email`(191)),
  KEY `ix_mcr_contact` (`contact_id`),
  KEY `ix_mcr_campaign_status` (`campaign_id`,`status`),
  KEY `ix_mcr_gen` (`campaign_id`,`status`,`gen_attempts`)
) ENGINE=InnoDB AUTO_INCREMENT=1027 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_campaigns` (
  `id` char(36) NOT NULL,
  `name` varchar(160) NOT NULL,
  `kind` enum('initial','followup') NOT NULL DEFAULT 'initial',
  `status` enum('draft','ready','approved','sending','completed','partial','failed') NOT NULL DEFAULT 'draft',
  `created_by` varchar(190) DEFAULT NULL,
  `approved_by` varchar(190) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `content_hash` char(64) DEFAULT NULL,
  `new_thread_ack` tinyint(1) NOT NULL DEFAULT '0',
  `template_id` int(10) unsigned DEFAULT NULL,
  `description` text,
  `recipient_count` int(10) unsigned NOT NULL DEFAULT '0',
  `sent_count` int(10) unsigned NOT NULL DEFAULT '0',
  `skipped_count` int(10) unsigned NOT NULL DEFAULT '0',
  `failed_count` int(10) unsigned NOT NULL DEFAULT '0',
  `send_requested` tinyint(1) NOT NULL DEFAULT '0',
  `send_paused` tinyint(1) NOT NULL DEFAULT '0',
  `send_authorized` tinyint(1) NOT NULL DEFAULT '0',
  `send_authorized_by` varchar(190) DEFAULT NULL,
  `send_authorized_at` datetime DEFAULT NULL,
  `gen_requested` tinyint(1) NOT NULL DEFAULT '0',
  `gen_scope` varchar(20) NOT NULL DEFAULT 'missing',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_mc_status` (`status`),
  KEY `ix_mc_created` (`created_at`),
  KEY `ix_mc_send` (`status`,`send_requested`,`send_paused`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_contacts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `org_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `first_name` varchar(120) DEFAULT NULL,
  `last_name` varchar(120) DEFAULT NULL,
  `full_name` varchar(255) DEFAULT NULL,
  `email` varchar(320) DEFAULT NULL,
  `email_normalized` varchar(320) DEFAULT NULL,
  `title` varchar(120) DEFAULT NULL,
  `phone` varchar(60) DEFAULT NULL,
  `status` varchar(60) NOT NULL DEFAULT 'new',
  `priority` varchar(40) DEFAULT NULL,
  `fit` varchar(40) DEFAULT NULL,
  `owner_email` varchar(190) DEFAULT NULL,
  `source` varchar(60) NOT NULL DEFAULT 'sheet_import',
  `user_registered_at` date DEFAULT NULL,
  `tags` json DEFAULT NULL,
  `notes` mediumtext,
  `dnc` tinyint(1) NOT NULL DEFAULT '0',
  `first_contact_date` date DEFAULT NULL,
  `last_contact_date` date DEFAULT NULL,
  `followup_date` date DEFAULT NULL,
  `response` varchar(255) DEFAULT NULL,
  `campaign_ref` varchar(160) DEFAULT NULL,
  `outreach_method` varchar(60) DEFAULT NULL,
  `sheet_row` int(10) unsigned DEFAULT NULL,
  `needs_review` tinyint(1) NOT NULL DEFAULT '0',
  `review_reason` varchar(255) DEFAULT NULL,
  `extra_fields` json DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `version` int(10) unsigned NOT NULL DEFAULT '1',
  `demo_status` varchar(60) DEFAULT NULL,
  `trial_status` varchar(60) DEFAULT NULL,
  `outcome` varchar(120) DEFAULT NULL,
  `objection_reason` varchar(255) DEFAULT NULL,
  `unsubscribed_at` date DEFAULT NULL,
  `unsubscribe_source` varchar(60) DEFAULT NULL,
  `contact_notes` mediumtext,
  `outreach_reactivated_at` datetime DEFAULT NULL,
  `outreach_reactivated_by` varchar(190) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_mc_org` (`org_id`),
  KEY `ix_mc_email_norm` (`email_normalized`(191)),
  KEY `ix_mc_status` (`status`),
  KEY `ix_mc_priority` (`priority`),
  KEY `ix_mc_owner` (`owner_email`),
  KEY `ix_mc_sheet_row` (`sheet_row`),
  KEY `ix_mc_followup` (`followup_date`),
  KEY `ix_mc_name` (`full_name`),
  KEY `ix_mc_user` (`user_id`),
  CONSTRAINT `fk_mc_org` FOREIGN KEY (`org_id`) REFERENCES `marketing_orgs` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=6372 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_email_holds` (
  `email_normalized` varchar(320) NOT NULL,
  `source` varchar(60) NOT NULL,
  `reason` varchar(200) DEFAULT NULL,
  `fail_count` int(11) NOT NULL DEFAULT '1',
  `first_seen_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  `hold_until` datetime NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`email_normalized`),
  KEY `ix_meh_hold` (`status`,`hold_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_import_rows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `sheet_row` int(10) unsigned NOT NULL,
  `contact_id` bigint(20) unsigned DEFAULT NULL,
  `org_id` int(10) unsigned DEFAULT NULL,
  `disposition` varchar(30) NOT NULL,
  `reason` varchar(190) DEFAULT NULL,
  `field_hash` char(32) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_mir_run_row` (`run_id`,`sheet_row`),
  KEY `ix_mir_contact` (`contact_id`),
  KEY `ix_mir_disposition` (`disposition`),
  KEY `fk_mir_org` (`org_id`),
  CONSTRAINT `fk_mir_contact` FOREIGN KEY (`contact_id`) REFERENCES `marketing_contacts` (`id`),
  CONSTRAINT `fk_mir_org` FOREIGN KEY (`org_id`) REFERENCES `marketing_orgs` (`id`),
  CONSTRAINT `fk_mir_run` FOREIGN KEY (`run_id`) REFERENCES `marketing_import_runs` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=6887 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_import_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `mode` varchar(10) NOT NULL DEFAULT 'dry_run',
  `source` varchar(60) NOT NULL DEFAULT 'google_sheet',
  `stats_json` mediumtext,
  `started_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_mir_started` (`started_at`)
) ENGINE=InnoDB AUTO_INCREMENT=77 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_org_suppressions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `org_ref` varchar(253) NOT NULL,
  `source` varchar(60) NOT NULL DEFAULT 'email_unsubscribe',
  `reason` varchar(200) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `org_id` int(10) unsigned DEFAULT NULL,
  `created_by` varchar(190) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_org_ref` (`org_ref`),
  KEY `ix_mos_org` (`org_id`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_orgs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `normalized_name` varchar(255) NOT NULL,
  `parent_org_id` int(10) unsigned DEFAULT NULL,
  `practice_id` int(10) unsigned DEFAULT NULL,
  `registered_at` date DEFAULT NULL,
  `org_type` varchar(60) DEFAULT NULL,
  `website` varchar(500) DEFAULT NULL,
  `domain` varchar(255) DEFAULT NULL,
  `location` varchar(255) DEFAULT NULL,
  `country_code` char(2) DEFAULT NULL,
  `phone` varchar(60) DEFAULT NULL,
  `status` varchar(40) NOT NULL DEFAULT 'active',
  `source` varchar(60) NOT NULL DEFAULT 'sheet_import',
  `tags` json DEFAULT NULL,
  `sheet_row` int(10) unsigned DEFAULT NULL,
  `needs_review` tinyint(1) NOT NULL DEFAULT '0',
  `review_reason` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `dnc` tinyint(1) NOT NULL DEFAULT '0',
  `dnc_at` datetime DEFAULT NULL,
  `dnc_by` varchar(190) DEFAULT NULL,
  `dnc_reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_mo_parent` (`parent_org_id`),
  KEY `ix_mo_normname` (`normalized_name`),
  KEY `ix_mo_domain` (`domain`),
  KEY `ix_mo_sheet_row` (`sheet_row`),
  KEY `ix_mo_orgtype` (`org_type`),
  KEY `ix_mo_practice` (`practice_id`),
  KEY `ix_mo_dnc` (`dnc`),
  CONSTRAINT `fk_mo_parent` FOREIGN KEY (`parent_org_id`) REFERENCES `marketing_orgs` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=5135 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_prospect_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `contact_id` bigint(20) unsigned DEFAULT NULL,
  `org_id` int(10) unsigned DEFAULT NULL,
  `event_type` varchar(40) NOT NULL,
  `details` mediumtext,
  `actor` varchar(190) DEFAULT NULL,
  `source` varchar(60) NOT NULL DEFAULT 'sheet_import',
  `dedupe_key` varchar(160) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_mpe_dedupe` (`dedupe_key`),
  KEY `ix_mpe_contact` (`contact_id`,`created_at`),
  KEY `ix_mpe_org` (`org_id`),
  KEY `ix_mpe_type` (`event_type`),
  CONSTRAINT `fk_mpe_contact` FOREIGN KEY (`contact_id`) REFERENCES `marketing_contacts` (`id`),
  CONSTRAINT `fk_mpe_org` FOREIGN KEY (`org_id`) REFERENCES `marketing_orgs` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=15922 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_reply_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `gmail_message_id` varchar(80) NOT NULL,
  `gmail_thread_id` varchar(80) DEFAULT NULL,
  `contact_id` bigint(20) unsigned DEFAULT NULL,
  `campaign_id` char(36) DEFAULT NULL,
  `campaign_recipient_id` bigint(20) unsigned DEFAULT NULL,
  `matched_via` varchar(30) NOT NULL DEFAULT 'none',
  `classification` varchar(30) NOT NULL,
  `review_status` varchar(20) NOT NULL DEFAULT 'new',
  `ambiguous` tinyint(1) NOT NULL DEFAULT '0',
  `from_email` varchar(320) DEFAULT NULL,
  `from_name` varchar(190) DEFAULT NULL,
  `subject` varchar(500) DEFAULT NULL,
  `snippet` varchar(600) DEFAULT NULL,
  `gmail_internal_date` datetime DEFAULT NULL,
  `gmail_url` varchar(300) DEFAULT NULL,
  `bounce_kind` varchar(20) DEFAULT NULL,
  `unsubscribe_confidence` varchar(20) DEFAULT NULL,
  `failed_recipient` varchar(320) DEFAULT NULL,
  `action_taken` varchar(40) DEFAULT NULL,
  `bounce_processed_at` datetime DEFAULT NULL,
  `details` json DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reviewed_at` datetime DEFAULT NULL,
  `reviewed_by` varchar(190) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_mre_msg` (`gmail_message_id`),
  KEY `ix_mre_review` (`review_status`,`classification`),
  KEY `ix_mre_contact` (`contact_id`),
  KEY `ix_mre_campaign` (`campaign_id`),
  KEY `ix_mre_thread` (`gmail_thread_id`),
  KEY `ix_mre_class_date` (`classification`,`gmail_internal_date`),
  KEY `ix_mre_bounce` (`bounce_kind`)
) ENGINE=InnoDB AUTO_INCREMENT=79 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_send_approvals` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `content_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `recipient_count` int(10) unsigned NOT NULL DEFAULT '0',
  `eligible_count` int(10) unsigned NOT NULL DEFAULT '0',
  `requested_by_user_id` int(10) unsigned NOT NULL,
  `requested_by_email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `approved_by_user_id` int(10) unsigned DEFAULT NULL,
  `approved_by_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `consumed_at` datetime DEFAULT NULL,
  `denied_by_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `denied_at` datetime DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batch` (`batch_id`),
  KEY `idx_status_expiry` (`status`,`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_sends` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `campaign_ref` varchar(160) NOT NULL,
  `email_normalized` varchar(320) NOT NULL,
  `status` enum('running','sent','skipped_suppressed','failed','uncertain') NOT NULL,
  `gmail_message_id` varchar(80) DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `idempotency_key` char(64) DEFAULT NULL,
  `attempts` int(10) unsigned NOT NULL DEFAULT '0',
  `attempt_started_at` datetime DEFAULT NULL,
  `gmail_thread_id` varchar(80) DEFAULT NULL,
  `last_error` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_send_camp_email` (`campaign_ref`,`email_normalized`),
  UNIQUE KEY `ux_send_idempotency` (`idempotency_key`)
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_settings` (
  `sk` varchar(64) NOT NULL,
  `sval` mediumtext,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`sk`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_suppressions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email_normalized` varchar(320) NOT NULL,
  `unsubscribed_at` datetime NOT NULL,
  `source` varchar(60) NOT NULL DEFAULT 'email_unsubscribe',
  `campaign_ref` varchar(160) DEFAULT NULL,
  `sync_status` enum('pending','synced','no_match','failed','disabled') NOT NULL DEFAULT 'pending',
  `sync_attempts` smallint(5) unsigned NOT NULL DEFAULT '0',
  `sync_last_error` varchar(500) DEFAULT NULL,
  `synced_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_supp_email` (`email_normalized`)
) ENGINE=InnoDB AUTO_INCREMENT=36 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_sync_queue` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `suppression_id` int(10) unsigned NOT NULL,
  `status` enum('queued','running','done','failed') NOT NULL DEFAULT 'queued',
  `attempts` smallint(5) unsigned NOT NULL DEFAULT '0',
  `next_attempt_at` datetime NOT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_syncq_due` (`status`,`next_attempt_at`),
  KEY `ix_syncq_supp` (`suppression_id`)
) ENGINE=InnoDB AUTO_INCREMENT=75 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_templates` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `kind` enum('initial','followup') NOT NULL DEFAULT 'initial',
  `subject_tpl` varchar(255) NOT NULL,
  `body_tpl` mediumtext NOT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT '0',
  `created_by` varchar(190) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_mt_kind` (`kind`,`is_default`)
) ENGINE=InnoDB AUTO_INCREMENT=39 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `marketing_unsub_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `token_hash` char(64) NOT NULL,
  `email_normalized` varchar(320) NOT NULL,
  `campaign_ref` varchar(160) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_utok_hash` (`token_hash`),
  KEY `ix_utok_email` (`email_normalized`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `mcp_access_tokens` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `client_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scope` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'marketing',
  `expires_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resource` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `user_id` (`user_id`),
  KEY `expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `mcp_auth_codes` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `client_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `redirect_uri` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `code_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pkce_challenge` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pkce_method` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'S256',
  `expires_at` datetime NOT NULL,
  `consumed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resource` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code_hash` (`code_hash`),
  KEY `expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `mcp_clients` (
  `client_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `secret_hash` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `redirect_uris` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`client_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `mcp_refresh_tokens` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `client_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `rotated_to` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `medit_api_throttle` (
  `scope_key` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `next_at` datetime(6) NOT NULL,
  PRIMARY KEY (`scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `medit_oauth_attempts` (
  `id` char(36) NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `connection_id` bigint(20) unsigned DEFAULT NULL,
  `secret_encrypted` text NOT NULL,
  `expires_at` datetime NOT NULL,
  `consumed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_moa_expiry` (`expires_at`),
  KEY `idx_moa_connection` (`connection_id`),
  KEY `fk_moa_practice` (`practice_id`),
  KEY `fk_moa_user` (`user_id`),
  CONSTRAINT `fk_moa_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_moa_practice` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_moa_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `medit_webhook_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `event_code` varchar(64) NOT NULL DEFAULT '',
  `case_uuid` varchar(64) DEFAULT NULL,
  `payload_json` text,
  `dedup_key` char(64) NOT NULL,
  `status` enum('received','processing','processed','failed') NOT NULL DEFAULT 'received',
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `received_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `processed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_mwe_dedup` (`dedup_key`),
  KEY `idx_mwe_status` (`status`),
  KEY `idx_mwe_connection` (`connection_id`),
  KEY `fk_mwe_practice` (`practice_id`),
  CONSTRAINT `fk_mwe_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mwe_practice` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notification_email_queue` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` bigint(20) unsigned NOT NULL,
  `notification_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `locale` varchar(35) NOT NULL,
  `subject_key` varchar(120) NOT NULL,
  `body_key` varchar(120) NOT NULL,
  `template_data_json` longtext,
  `category_keys_json` longtext,
  `status` enum('pending','processing','sent','failed','cancelled') DEFAULT 'pending',
  `retry_count` int(10) unsigned DEFAULT '0',
  `error_message` text,
  `scheduled_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `locked_at` datetime DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_queue_notification_user` (`notification_id`,`user_id`),
  KEY `idx_status_scheduled` (`status`,`scheduled_at`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1315 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notification_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `case_id` varchar(64) NOT NULL,
  `actor_user_id` bigint(20) unsigned NOT NULL,
  `event_type` varchar(50) NOT NULL,
  `event_categories` json NOT NULL,
  `metadata_json` longtext,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_practice_created` (`practice_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=1773 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `password_reset_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `used` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token` (`token`),
  KEY `idx_token` (`token`),
  KEY `idx_expires_at` (`expires_at`)
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `password_setup_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `token` varchar(64) NOT NULL,
  `expires_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `used` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token` (`token`),
  KEY `idx_token` (`token`),
  KEY `idx_user_id` (`user_id`),
  CONSTRAINT `password_setup_tokens_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `phi_access_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `user_email` varchar(255) DEFAULT NULL,
  `practice_id` bigint(20) unsigned NOT NULL,
  `case_id` varchar(64) DEFAULT NULL,
  `access_type` varchar(50) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text,
  `accessed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resource_type` varchar(50) DEFAULT NULL,
  `resource_id` varchar(500) DEFAULT NULL,
  `meta_json` text,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_access_type` (`access_type`),
  KEY `idx_accessed_at` (`accessed_at`),
  KEY `idx_practice_accessed` (`practice_id`,`accessed_at`)
) ENGINE=InnoDB AUTO_INCREMENT=1791 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `php_session_rotations` (
  `old_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `new_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` int(10) unsigned NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`old_hash`),
  KEY `idx_expires_at` (`expires_at`),
  KEY `idx_new_hash` (`new_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `php_sessions` (
  `session_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` mediumblob,
  `updated_at` int(10) unsigned NOT NULL,
  `expires_at` int(10) unsigned NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`session_hash`),
  KEY `idx_expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `platform_settings` (
  `sk` varchar(64) NOT NULL,
  `sval` mediumtext,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`sk`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `practice_assignment_label_recipients` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `label_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_label_user` (`label_id`,`user_id`),
  KEY `idx_practice_user` (`practice_id`,`user_id`),
  KEY `idx_label_id` (`label_id`),
  KEY `fk_palr_user` (`user_id`),
  CONSTRAINT `fk_palr_label` FOREIGN KEY (`label_id`) REFERENCES `practice_assignment_labels` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_palr_practice` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_palr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=175 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `practice_assignment_labels` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `label` varchar(255) NOT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `is_lab` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'If true, this assignment label represents an external dental lab (Lab Insights)',
  PRIMARY KEY (`id`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_practice_label` (`practice_id`,`label`),
  CONSTRAINT `practice_assignment_labels_ibfk_1` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=176 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `practice_storage_usage` (
  `practice_id` int(10) unsigned NOT NULL,
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'idle',
  `claimed_at` datetime DEFAULT NULL,
  `total_bytes` bigint(20) unsigned DEFAULT NULL,
  `image_bytes` bigint(20) unsigned DEFAULT NULL,
  `image_files` int(10) unsigned DEFAULT NULL,
  `scan_bytes` bigint(20) unsigned DEFAULT NULL,
  `scan_files` int(10) unsigned DEFAULT NULL,
  `other_bytes` bigint(20) unsigned DEFAULT NULL,
  `other_files` int(10) unsigned DEFAULT NULL,
  `branding_bytes` bigint(20) unsigned DEFAULT NULL,
  `branding_files` int(10) unsigned DEFAULT NULL,
  `unmeasured_files` int(10) unsigned DEFAULT NULL,
  `measurement_notes` text COLLATE utf8mb4_unicode_ci,
  `calculated_at` datetime DEFAULT NULL,
  `last_attempt_at` datetime DEFAULT NULL,
  `last_error` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`practice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `practice_users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `role` enum('admin','user') NOT NULL DEFAULT 'user',
  `is_owner` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `limited_visibility` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'If true, user can only see cases assigned to them',
  `can_view_analytics` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'If true, user can view the analytics tab',
  `can_edit_cases` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'If true, user can create and edit cases',
  `can_add_users` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'If true, user can add new users to the practice',
  `can_add_labels` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'If true, user can create new labels',
  `is_lab` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'If true, this user represents an external dental lab (Lab Insights)',
  `practice_insights_viewed_at` datetime DEFAULT NULL,
  `lab_insights_viewed_at` datetime DEFAULT NULL,
  `case_view_preferences` json DEFAULT NULL,
  `can_view_incoming_scans` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `practice_id` (`practice_id`,`user_id`),
  KEY `fk_practice_users_user_id` (`user_id`),
  CONSTRAINT `fk_practice_users_practice_id` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_practice_users_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3669003690 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `practices` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` varchar(36) NOT NULL COMMENT 'UUID for the practice',
  `practice_name` varchar(255) NOT NULL,
  `drive_root_id` varchar(255) DEFAULT NULL,
  `logo_path` varchar(500) DEFAULT NULL COMMENT 'Path to uploaded practice logo file',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `legal_name` varchar(255) DEFAULT NULL COMMENT 'Immutable legal practice name set at BAA acceptance',
  `display_name` varchar(255) DEFAULT NULL COMMENT 'Editable display name for UI',
  `practice_address` text COMMENT 'Practice address for BAA',
  `state_province` varchar(100) DEFAULT NULL COMMENT 'State / province / estado',
  `postal_code` varchar(20) DEFAULT NULL COMMENT 'Postal / ZIP code',
  `timezone` varchar(64) DEFAULT NULL COMMENT 'IANA timezone identifier',
  `country_code` char(2) DEFAULT NULL,
  `baa_accepted` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'Whether BAA has been accepted',
  `baa_accepted_at` timestamp NULL DEFAULT NULL COMMENT 'When BAA was accepted',
  `baa_version` varchar(50) DEFAULT NULL COMMENT 'Version of BAA that was accepted',
  `baa_accepted_by_user_id` int(10) unsigned DEFAULT NULL COMMENT 'User ID who accepted the BAA',
  `baa_signer_name` varchar(255) DEFAULT NULL COMMENT 'Name of authorized signer',
  `baa_signer_title` varchar(255) DEFAULT NULL COMMENT 'Title of authorized signer',
  `agreement_type` varchar(40) DEFAULT NULL COMMENT 'Governing agreement id (us_baa, configured per-country id, early_access)',
  `is_demo` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'Sample-data demo practice (agreement pending)',
  `is_active` tinyint(1) DEFAULT '1',
  `deactivated_at` datetime DEFAULT NULL,
  `deactivated_by` bigint(20) unsigned DEFAULT NULL,
  `deactivation_reason` text,
  `data_deletion_eligible_at` datetime DEFAULT NULL,
  `last_activity_at` datetime DEFAULT NULL,
  `google_drive_folder_id` varchar(255) DEFAULT NULL,
  `google_drive_backup_enabled` tinyint(1) DEFAULT '0',
  `stripe_customer_id` varchar(255) DEFAULT NULL COMMENT 'Stripe customer object ID (cus_...)',
  `stripe_subscription_id` varchar(255) DEFAULT NULL COMMENT 'Stripe subscription ID (sub_...)',
  `stripe_price_id` varchar(255) DEFAULT NULL COMMENT 'Stripe Price ID driving the subscription (price_...)',
  `subscription_plan` varchar(64) DEFAULT NULL COMMENT 'Human-readable plan slug: operate | control',
  `billing_interval` enum('month','year') DEFAULT NULL COMMENT 'Billing cadence selected by the practice',
  `subscription_status` varchar(32) DEFAULT NULL COMMENT 'Stripe subscription status: trialing | active | past_due | canceled | unpaid',
  `trial_ends_at` datetime DEFAULT NULL COMMENT 'UTC datetime when the Stripe trial period ends',
  `current_period_ends_at` datetime DEFAULT NULL COMMENT 'UTC datetime of the current billing period end',
  `cancel_at_period_end` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = subscription will cancel at period end, 0 = renewing',
  `subscription_updated_at` datetime DEFAULT NULL COMMENT 'UTC datetime of last webhook update to subscription fields',
  `stripe_event_created` datetime DEFAULT NULL COMMENT 'Stripe event created timestamp of the last applied webhook event; used for stale-event ordering guard',
  `workflow_stage_labels` text COMMENT 'JSON map of internal workflow status -> practice-specific display label override; only overridden stages are stored, NULL/empty means all defaults',
  `default_locale` varchar(35) NOT NULL DEFAULT 'en-US',
  `workflow_columns` longtext COMMENT 'JSON array of workflow column definitions: id, label, position, archived',
  `organization_type` varchar(64) DEFAULT NULL,
  `case_review_tracking_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `require_2fa` tinyint(1) NOT NULL DEFAULT '0',
  `fabg_pilot` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = practice enrolled in the FABG pilot program (attribution only; no billing or trial effect)',
  `fabg_welcome_shown` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = FABG pilot welcome message already shown/dismissed for this practice',
  `lab_acknowledgment_enabled` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'Optional lab acknowledgment workflow (Settings > Display & Behavior)',
  `show_case_history_tab` tinyint(1) DEFAULT NULL,
  `allow_card_delete` tinyint(1) DEFAULT NULL,
  `delivered_hide_days` int(11) DEFAULT NULL,
  `highlight_past_due` tinyint(1) DEFAULT NULL,
  `past_due_days` int(11) DEFAULT NULL,
  `highlight_coming_due` tinyint(1) DEFAULT NULL,
  `coming_due_days` int(11) DEFAULT NULL,
  `highlight_appointment_risk` tinyint(1) DEFAULT NULL,
  `appointment_risk_days` int(11) DEFAULT NULL,
  `display_settings_migrated` tinyint(1) NOT NULL DEFAULT '0',
  `session_timeout_default` int(10) unsigned DEFAULT NULL COMMENT 'Practice inactivity default seconds; NULL = deployment SESSION_TIMEOUT',
  `session_timeout_customize` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'Allow members to override the practice timeout within the maximum',
  `session_timeout_max` int(10) unsigned DEFAULT NULL COMMENT 'Ceiling for member-selected timeout seconds; NULL = practice default',
  PRIMARY KEY (`id`),
  UNIQUE KEY `practice_id` (`practice_id`),
  KEY `fk_practices_created_by` (`created_by`),
  KEY `fk_practices_baa_accepted_by` (`baa_accepted_by_user_id`),
  KEY `idx_practices_stripe_customer_id` (`stripe_customer_id`),
  CONSTRAINT `fk_practices_baa_accepted_by` FOREIGN KEY (`baa_accepted_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_practices_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3686 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `remember_me_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `selector` varchar(64) NOT NULL,
  `token_hash` varchar(255) NOT NULL,
  `expires_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `selector` (`selector`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_selector` (`selector`),
  KEY `idx_expires` (`expires_at`),
  CONSTRAINT `remember_me_tokens_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `scanner_incoming_scans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `practice_id` int(10) unsigned NOT NULL,
  `connection_id` bigint(20) unsigned DEFAULT NULL,
  `vendor` varchar(32) NOT NULL,
  `source_account` varchar(128) DEFAULT NULL,
  `remote_ref` varchar(255) DEFAULT NULL,
  `external_scan_id` varchar(128) NOT NULL,
  `external_patient_ref` varchar(128) DEFAULT NULL,
  `patient_first_name` text,
  `patient_last_name` text,
  `patient_dob` varchar(190) DEFAULT NULL,
  `patient_gender` text,
  `scan_at` datetime DEFAULT NULL,
  `instructions` mediumtext,
  `order_items` text,
  `status` varchar(24) NOT NULL DEFAULT 'received',
  `error_code` varchar(64) DEFAULT NULL,
  `error_detail` varchar(255) DEFAULT NULL,
  `case_id` varchar(64) DEFAULT NULL,
  `linked_by_user_id` int(10) unsigned DEFAULT NULL,
  `linked_at` datetime DEFAULT NULL,
  `dismissed_by_user_id` int(10) unsigned DEFAULT NULL,
  `dismissed_at` datetime DEFAULT NULL,
  `import_attempts` int(10) unsigned NOT NULL DEFAULT '0',
  `claimed_at` datetime DEFAULT NULL,
  `is_synthetic` tinyint(1) NOT NULL DEFAULT '0',
  `dedup_key` char(64) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `file_recheck_at` datetime DEFAULT NULL,
  `file_recheck_attempts` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_scan_dedup` (`dedup_key`),
  KEY `idx_scans_practice_status` (`practice_id`,`status`,`created_at`),
  KEY `idx_scans_practice_case` (`practice_id`,`case_id`),
  KEY `fk_sis_connection` (`connection_id`),
  KEY `fk_sis_linker` (`linked_by_user_id`),
  KEY `fk_sis_dismisser` (`dismissed_by_user_id`),
  CONSTRAINT `fk_sis_connection` FOREIGN KEY (`connection_id`) REFERENCES `integration_connections` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sis_dismisser` FOREIGN KEY (`dismissed_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sis_linker` FOREIGN KEY (`linked_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sis_practice` FOREIGN KEY (`practice_id`) REFERENCES `practices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=16485 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `scanner_scan_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `scan_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `event` varchar(48) NOT NULL,
  `detail` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_scan_events_scan` (`scan_id`,`created_at`),
  KEY `idx_scan_events_practice` (`practice_id`,`created_at`),
  CONSTRAINT `fk_sse_scan` FOREIGN KEY (`scan_id`) REFERENCES `scanner_incoming_scans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=380 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `scanner_scan_files` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `scan_id` bigint(20) unsigned NOT NULL,
  `external_file_id` varchar(128) NOT NULL,
  `revision` varchar(64) NOT NULL DEFAULT '',
  `remote_ref` varchar(255) DEFAULT NULL,
  `file_name` varchar(255) NOT NULL,
  `content_type` varchar(128) DEFAULT NULL,
  `file_role` varchar(64) DEFAULT NULL,
  `declared_size` bigint(20) unsigned DEFAULT NULL,
  `checksum_sha256` char(64) DEFAULT NULL,
  `storage_driver` varchar(16) DEFAULT NULL,
  `storage_path` varchar(512) DEFAULT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'pending',
  `attached_case_id` varchar(64) DEFAULT NULL,
  `attached_at` datetime DEFAULT NULL,
  `download_attempts` int(10) unsigned NOT NULL DEFAULT '0',
  `claimed_at` datetime DEFAULT NULL,
  `error_code` varchar(64) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_scan_file_rev` (`scan_id`,`external_file_id`,`revision`),
  KEY `idx_scan_files_scan` (`scan_id`,`status`),
  KEY `idx_scan_files_case` (`attached_case_id`),
  CONSTRAINT `fk_ssf_scan` FOREIGN KEY (`scan_id`) REFERENCES `scanner_incoming_scans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=1527 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `sessions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `session_token` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` text COLLATE utf8mb4_unicode_ci,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_activity_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_token` (`session_token`),
  KEY `user_id` (`user_id`),
  KEY `idx_session_token` (`session_token`),
  KEY `idx_expires_at` (`expires_at`),
  CONSTRAINT `sessions_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=243 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `stripe_webhook_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `stripe_event_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Unique Stripe event ID (evt_...)',
  `event_type` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'e.g. customer.subscription.updated',
  `processing_status` enum('pending','processed','failed','skipped') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending' COMMENT 'Current processing state of this event',
  `stripe_event_created` bigint(20) DEFAULT NULL COMMENT 'Unix timestamp from event.created; stored for audit and ordering',
  `processed_at` datetime DEFAULT NULL COMMENT 'UTC datetime when processing completed (success or permanent failure)',
  `error_message` text COLLATE utf8mb4_unicode_ci COMMENT 'Sanitized error detail if processing_status = failed',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stripe_event_id` (`stripe_event_id`),
  KEY `idx_swh_status_created` (`processing_status`,`created_at`),
  KEY `idx_swh_event_type` (`event_type`)
) ENGINE=InnoDB AUTO_INCREMENT=296 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Idempotency log for incoming Stripe webhook events';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `subscriptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `owner_user_id` int(10) unsigned NOT NULL COMMENT 'FK to users.id - the subscription owner/account. Exactly one row per owner.',
  `stripe_customer_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Stripe customer object ID (cus_...)',
  `stripe_subscription_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Stripe subscription ID (sub_...)',
  `stripe_price_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Stripe Price ID driving the subscription (price_...)',
  `plan` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'operate | control | scale',
  `billing_interval` enum('month','year') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'trialing | active | past_due | unpaid | canceled | incomplete | incomplete_expired',
  `trial_ends_at` datetime DEFAULT NULL COMMENT 'UTC datetime the account-level DentaTrak trial ends. Set once, never reset - shared by every practice this owner creates.',
  `current_period_ends_at` datetime DEFAULT NULL,
  `cancel_at_period_end` tinyint(1) NOT NULL DEFAULT '0',
  `fabg_discount` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'FABG recurring discount flag',
  `subscription_updated_at` datetime DEFAULT NULL,
  `stripe_event_created` datetime DEFAULT NULL COMMENT 'Stripe event.created timestamp of the last applied webhook event; stale-event ordering guard',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_subscriptions_owner_user_id` (`owner_user_id`),
  KEY `idx_subscriptions_stripe_customer_id` (`stripe_customer_id`),
  CONSTRAINT `fk_subscriptions_owner_user` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2586 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='One row per subscription owner/account. Practices owned (practice_users.is_owner=1) by this user share this single plan, trial, and billing cycle.';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_answers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `response_id` bigint(20) unsigned NOT NULL,
  `question_key` varchar(100) NOT NULL,
  `value_text` text,
  `value_num` int(11) DEFAULT NULL,
  `na_flag` tinyint(1) NOT NULL DEFAULT '0',
  `phi_flag` tinyint(1) NOT NULL DEFAULT '0',
  `redacted_at` datetime DEFAULT NULL,
  `redacted_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_response` (`response_id`),
  KEY `idx_question` (`question_key`)
) ENGINE=InnoDB AUTO_INCREMENT=57 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_user_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `entity_type` varchar(50) NOT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `detail_json` longtext,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_entity` (`entity_type`,`entity_id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_campaigns` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `survey_version_id` bigint(20) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `status` enum('draft','active','paused','completed','cancelled','archived') NOT NULL DEFAULT 'draft',
  `audience_json` longtext,
  `channels_json` longtext,
  `schedule_json` longtext,
  `incentive_json` longtext,
  `fatigue_guard` tinyint(1) NOT NULL DEFAULT '1',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `activated_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_version` (`survey_version_id`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_consents` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `response_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `survey_version_id` bigint(20) unsigned NOT NULL,
  `choice` enum('name_practice','practice_only','anonymous','private') NOT NULL DEFAULT 'private',
  `wording_version` varchar(40) NOT NULL,
  `status` enum('active','withdrawn') NOT NULL DEFAULT 'active',
  `granted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `withdrawn_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_response` (`response_id`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_incentives` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `campaign_id` bigint(20) unsigned NOT NULL,
  `response_id` bigint(20) unsigned NOT NULL,
  `type` varchar(50) DEFAULT NULL,
  `reward_value` varchar(100) DEFAULT NULL,
  `status` enum('eligible','fulfilled','cancelled') NOT NULL DEFAULT 'eligible',
  `disclosure_required` tinyint(1) NOT NULL DEFAULT '0',
  `fulfilled_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_response` (`response_id`),
  KEY `idx_campaign` (`campaign_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_invitations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `campaign_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `respondent_role` enum('owner','staff') NOT NULL DEFAULT 'staff',
  `token_hash` char(64) NOT NULL,
  `token_enc` text,
  `status` enum('pending','sent','opened','completed','expired','revoked','bounced','cancelled') NOT NULL DEFAULT 'pending',
  `channel_sent_json` longtext,
  `is_test` tinyint(1) NOT NULL DEFAULT '0',
  `send_after` datetime DEFAULT NULL,
  `reminder_due_at` datetime DEFAULT NULL,
  `reminder_count` int(11) NOT NULL DEFAULT '0',
  `last_reminder_at` datetime DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `opened_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `dismissed_at` datetime DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `notification_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_campaign_user` (`campaign_id`,`user_id`),
  UNIQUE KEY `uq_token_hash` (`token_hash`),
  KEY `idx_status_send` (`status`,`send_after`),
  KEY `idx_reminder` (`status`,`reminder_due_at`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_marketing_stats` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `survey_id` bigint(20) unsigned NOT NULL,
  `survey_version_id` bigint(20) unsigned DEFAULT NULL,
  `campaign_id` bigint(20) unsigned DEFAULT NULL,
  `metric_key` varchar(100) NOT NULL,
  `metric_value` varchar(255) DEFAULT NULL,
  `claim_text` varchar(500) DEFAULT NULL,
  `sample_size` int(11) NOT NULL DEFAULT '0',
  `respondent_count` int(11) NOT NULL DEFAULT '0',
  `practice_count` int(11) NOT NULL DEFAULT '0',
  `eligible_count` int(11) NOT NULL DEFAULT '0',
  `methodology` varchar(500) DEFAULT NULL,
  `population_notes` varchar(500) DEFAULT NULL,
  `supporting_json` longtext,
  `period_start` date DEFAULT NULL,
  `period_end` date DEFAULT NULL,
  `computed_by` bigint(20) unsigned DEFAULT NULL,
  `computed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_notes` varchar(500) DEFAULT NULL,
  `status` enum('recorded','approved','published','retracted') NOT NULL DEFAULT 'recorded',
  PRIMARY KEY (`id`),
  KEY `idx_survey` (`survey_id`),
  KEY `idx_metric` (`metric_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_opt_outs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `scope` enum('surveys','all_feedback') NOT NULL DEFAULT 'surveys',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_responses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `invitation_id` bigint(20) unsigned DEFAULT NULL,
  `campaign_id` bigint(20) unsigned DEFAULT NULL,
  `survey_version_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `respondent_role` enum('owner','staff') NOT NULL DEFAULT 'staff',
  `flag_reasons_json` longtext,
  `context_json` longtext,
  `followup_status` enum('new','required','in_progress','resolved','no_action') NOT NULL DEFAULT 'new',
  `followup_priority` enum('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
  `followup_due` date DEFAULT NULL,
  `followup_assignee` varchar(255) DEFAULT NULL,
  `followup_notes_json` longtext,
  `has_flagged_content` tinyint(1) NOT NULL DEFAULT '0',
  `submitted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invitation` (`invitation_id`),
  KEY `idx_campaign` (`campaign_id`),
  KEY `idx_practice` (`practice_id`),
  KEY `idx_followup` (`followup_status`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_testimonials` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `response_id` bigint(20) unsigned NOT NULL,
  `consent_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `original_text` text,
  `proposed_text` text,
  `attribution_pref` enum('name_practice','practice_only','anonymous') NOT NULL DEFAULT 'anonymous',
  `status` enum('candidate','draft','pending_approval','approved','published','rejected','withdrawn') NOT NULL DEFAULT 'candidate',
  `customer_token_hash` char(64) DEFAULT NULL,
  `customer_token_expires` datetime DEFAULT NULL,
  `incentive_disclosure` tinyint(1) NOT NULL DEFAULT '0',
  `approved_at` datetime DEFAULT NULL,
  `publication_json` longtext,
  `language` varchar(35) DEFAULT NULL,
  `country_code` char(2) DEFAULT NULL,
  `review_text` text,
  `review_attribution` varchar(30) DEFAULT NULL,
  `approved_text` text,
  `approved_attribution` varchar(30) DEFAULT NULL,
  `customer_attribution` varchar(30) DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `unpublished_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_response` (`response_id`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `survey_versions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `survey_id` bigint(20) unsigned NOT NULL,
  `version_no` int(11) NOT NULL,
  `definition_json` longtext NOT NULL,
  `published_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_survey_version` (`survey_id`,`version_no`),
  KEY `idx_survey` (`survey_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `surveys` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `description` text,
  `intro_text` text,
  `status` enum('draft','active','closed','archived') NOT NULL DEFAULT 'draft',
  `current_version_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `two_factor_reset_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `requested_by_user_id` int(10) unsigned DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `used` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_expires_at` (`expires_at`)
) ENGINE=InnoDB AUTO_INCREMENT=28 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_activity_log` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `activity_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `idx_activity_type` (`activity_type`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `user_activity_log_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=7315 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_auth_methods` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `auth_type` enum('google','email') NOT NULL,
  `provider_id` varchar(255) DEFAULT NULL COMMENT 'Google sub ID for OAuth',
  `password_hash` varchar(255) DEFAULT NULL COMMENT 'Bcrypt hash for email auth',
  `email_verified` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_user_auth` (`user_id`,`auth_type`),
  UNIQUE KEY `unique_google_id` (`provider_id`),
  KEY `idx_user_id` (`user_id`),
  CONSTRAINT `user_auth_methods_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=101 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_notification_preferences` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `event_type` varchar(50) NOT NULL,
  `channel` varchar(20) NOT NULL DEFAULT 'email',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_practice_event_channel` (`user_id`,`practice_id`,`event_type`,`channel`),
  KEY `idx_practice_user` (`practice_id`,`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=277 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `practice_id` int(10) unsigned NOT NULL,
  `notification_type` varchar(50) NOT NULL DEFAULT 'mention',
  `case_id` varchar(64) DEFAULT NULL,
  `comment_id` bigint(20) unsigned DEFAULT NULL,
  `from_user_id` bigint(20) unsigned NOT NULL,
  `from_user_name` varchar(255) NOT NULL,
  `preview_text` varchar(255) DEFAULT NULL,
  `is_read` tinyint(1) DEFAULT '0',
  `read_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `metadata_json` longtext,
  `expires_at` datetime DEFAULT NULL,
  `event_id` bigint(20) unsigned DEFAULT NULL,
  `dismissed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_practice_id` (`practice_id`),
  KEY `idx_is_read` (`is_read`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_case_id` (`case_id`),
  KEY `idx_expires_at` (`expires_at`),
  KEY `idx_event_id` (`event_id`),
  KEY `idx_user_notifications_expires` (`expires_at`),
  KEY `idx_user_notifications_event` (`event_id`),
  KEY `idx_dismissed_at` (`dismissed_at`)
) ENGINE=InnoDB AUTO_INCREMENT=1844 DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_preferences` (
  `user_id` int(10) unsigned NOT NULL,
  `theme` enum('light','dark','system') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'light',
  `allow_card_delete` tinyint(1) NOT NULL DEFAULT '0',
  `highlight_past_due` tinyint(1) NOT NULL DEFAULT '1',
  `past_due_days` int(10) unsigned NOT NULL DEFAULT '7',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delivered_hide_days` int(11) NOT NULL DEFAULT '0',
  `preferred_practice_id` int(10) unsigned DEFAULT NULL,
  `dev_environment` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT 'development',
  `tour_completed` tinyint(1) DEFAULT '0',
  `google_drive_backup` tinyint(1) DEFAULT '0',
  `highlight_coming_due` tinyint(1) DEFAULT '0',
  `coming_due_days` int(11) DEFAULT '5',
  `highlight_appointment_risk` tinyint(1) DEFAULT '1',
  `appointment_risk_days` int(11) DEFAULT '3',
  `locale` varchar(35) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show_case_history_tab` tinyint(1) DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `user_preferences_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `billing_tier` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'evaluate',
  `case_count` int(11) DEFAULT '0',
  `google_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `first_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `profile_picture` text COLLATE utf8mb4_unicode_ci,
  `role` enum('admin','user') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'user',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `last_login_at` timestamp NULL DEFAULT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Bcrypt hashed password for email/password auth',
  `auth_method` enum('google','email','both') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'google' COMMENT 'How user authenticates',
  `email_verified` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'Whether email has been verified for email auth',
  `totp_secret` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Encrypted TOTP secret for 2FA',
  `totp_enabled` tinyint(1) NOT NULL DEFAULT '0' COMMENT '2FA enabled flag',
  `totp_enabled_at` datetime DEFAULT NULL COMMENT 'When 2FA was enabled',
  `locale` varchar(35) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `organization_type` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `organization_type_other` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `terms_accepted_version` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `terms_accepted_at` datetime DEFAULT NULL,
  `lab_practice_creation_approved` tinyint(1) NOT NULL DEFAULT '0',
  `last_env_browser` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_env_os` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_env_seen_at` datetime DEFAULT NULL,
  `remember_me_revoked_after` datetime DEFAULT NULL,
  `session_version` int(10) unsigned NOT NULL DEFAULT '0',
  `require_fresh_auth_at` datetime DEFAULT NULL,
  `session_timeout_pref` int(10) unsigned DEFAULT NULL COMMENT 'Inactivity timeout seconds; NULL = practice default',
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `google_id` (`google_id`),
  KEY `idx_email` (`email`),
  KEY `idx_google_id` (`google_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3763 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `waitlist` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `source` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT 'landing_page',
  `promo_emails_sent` int(11) DEFAULT '0',
  `last_promo_sent_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

