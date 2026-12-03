/*M!999999\- enable the sandbox mode */ 
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;
DROP TABLE IF EXISTS `academic_semesters`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;

CREATE TABLE `academic_semesters` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `status` enum('ACTIVE','INACTIVE') NOT NULL DEFAULT 'INACTIVE',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `academic_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `academic_sessions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `status` enum('ACTIVE','INACTIVE') NOT NULL DEFAULT 'INACTIVE',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `admins`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `admins` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `first_name` varchar(255) NOT NULL,
  `last_name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `admins_email_unique` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `application_forms`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `application_forms` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `gender` varchar(255) NOT NULL,
  `lga` varchar(255) NOT NULL,
  `hometown` varchar(255) DEFAULT NULL,
  `hometown_address` varchar(255) NOT NULL,
  `contact_address` varchar(255) NOT NULL,
  `religion` varchar(255) DEFAULT NULL,
  `disability` varchar(255) NOT NULL,
  `other_disability` varchar(255) DEFAULT NULL,
  `dob` varchar(255) DEFAULT NULL,
  `program_id` bigint(20) DEFAULT NULL,
  `sponsor_name` varchar(255) DEFAULT NULL,
  `sponsor_relationship` varchar(255) DEFAULT NULL,
  `sponsor_phone_number` varchar(255) DEFAULT NULL,
  `sponsor_email` varchar(255) DEFAULT NULL,
  `sponsor_contact_address` varchar(255) DEFAULT NULL,
  `awaiting_result` tinyint(1) NOT NULL DEFAULT 0,
  `first_sitting` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `second_sitting` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`second_sitting`)),
  `passport` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `undergraduateDegree` text DEFAULT NULL,
  `university` varchar(150) DEFAULT NULL,
  `gpa` varchar(150) DEFAULT NULL,
  `graduationYear` varchar(150) DEFAULT NULL,
  `workExperience` varchar(150) DEFAULT NULL,
  `currentPosition` varchar(150) DEFAULT NULL,
  `company` varchar(150) DEFAULT NULL,
  `yearsOfExperience` varchar(150) DEFAULT NULL,
  `program` varchar(150) DEFAULT NULL,
  `startTerm` varchar(150) DEFAULT NULL,
  `studyMode` varchar(150) DEFAULT NULL,
  `personalStatement` text DEFAULT NULL,
  `other_documents` text DEFAULT NULL,
  `agreeToTerms` enum('TRUE','FALSE') DEFAULT NULL,
  `careerGoals` varchar(150) DEFAULT NULL,
  `has_sponsor` tinyint(1) DEFAULT 0,
  `next_of_kin_name` varchar(255) DEFAULT NULL,
  `next_of_kin_relationship` varchar(255) DEFAULT NULL,
  `next_of_kin_phone_number` varchar(255) DEFAULT NULL,
  `is_next_of_kin_primary_contact` tinyint(1) NOT NULL DEFAULT 1,
  `next_of_kin_alternate_phone_number` varchar(255) DEFAULT NULL,
  `next_of_kin_email` varchar(255) DEFAULT NULL,
  `next_of_kin_address` varchar(255) DEFAULT NULL,
  `next_of_kin_occupation` varchar(255) DEFAULT NULL,
  `next_of_kin_workplace` varchar(255) DEFAULT NULL,
  `first_school_leaving` varchar(255) DEFAULT NULL,
  `o_level` varchar(255) DEFAULT NULL,
  `degree` varchar(255) DEFAULT NULL,
  `college` varchar(255) DEFAULT NULL,
  `ond` varchar(255) DEFAULT NULL,
  `hnd` varchar(255) DEFAULT NULL,
  `masters` varchar(255) DEFAULT NULL,
  `phd` varchar(255) DEFAULT NULL,
  `professional` varchar(255) DEFAULT NULL,
  `degree_transcript` varchar(255) DEFAULT NULL,
  `academic_session` varchar(255) DEFAULT NULL,
  `first_sitting_type` varchar(255) DEFAULT NULL,
  `first_sitting_year` year(4) DEFAULT NULL,
  `first_sitting_exam_number` varchar(50) DEFAULT NULL,
  `first_sitting_result` varchar(255) DEFAULT NULL,
  `second_sitting_type` varchar(255) DEFAULT NULL,
  `second_sitting_year` year(4) DEFAULT NULL,
  `second_sitting_exam_number` varchar(50) DEFAULT NULL,
  `second_sitting_result` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `application_forms_user_id_foreign` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `application_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `application_payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `last_name` varchar(255) NOT NULL,
  `first_name` varchar(255) NOT NULL,
  `other_name` varchar(255) DEFAULT NULL,
  `username` varchar(255) DEFAULT NULL,
  `dob` date DEFAULT NULL,
  `role` enum('ADMIN','STUDENT','TEACHER','MANAGER') NOT NULL DEFAULT 'STUDENT',
  `start_year` varchar(255) DEFAULT NULL,
  `program` varchar(255) DEFAULT NULL,
  `program_id` varchar(255) DEFAULT NULL,
  `level` varchar(255) DEFAULT NULL,
  `academic_session` varchar(255) DEFAULT NULL,
  `current_academic_session` varchar(255) NOT NULL DEFAULT '2025-2026',
  `faculty_id` bigint(20) DEFAULT NULL,
  `department_id` bigint(20) DEFAULT NULL,
  `nationality` varchar(255) NOT NULL,
  `state` varchar(255) DEFAULT NULL,
  `phone_number` varchar(255) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `gender` varchar(20) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `reference` varchar(255) DEFAULT NULL,
  `amount` int(11) NOT NULL,
  `reg_number` varchar(255) DEFAULT NULL,
  `is_applied` tinyint(1) NOT NULL DEFAULT 0,
  `reason_for_denial` text DEFAULT NULL,
  `admission_status` enum('ADMITTED','NOT_ADMITTED','PENDING','INPROGRESS') DEFAULT 'PENDING',
  `acceptance_fee_payment_status` enum('FULLY_PAID','UNPAID','PART_PAID') NOT NULL DEFAULT 'UNPAID',
  `tuition_amount_paid` int(30) NOT NULL DEFAULT 0,
  `tuition_payment_status` enum('UNPAID','PART_PAID','FULLY_PAID') DEFAULT 'UNPAID',
  `application_payment_status` enum('UNPAID','PART_PAID','FULLY_PAID') NOT NULL DEFAULT 'UNPAID',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `progress_status` enum('NOT_OFFERED','OFFERED','ACCEPTED','REJECTED') NOT NULL DEFAULT 'NOT_OFFERED',
  `has_sponsor` tinyint(1) NOT NULL DEFAULT 0,
  `academic_semester` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `application_payments_reg_number_unique` (`reg_number`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `reference` (`reference`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `application_payments2`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `application_payments2` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `last_name` varchar(255) NOT NULL,
  `first_name` varchar(255) NOT NULL,
  `other_name` varchar(255) DEFAULT NULL,
  `username` varchar(100) DEFAULT NULL,
  `role` enum('ADMIN','STUDENT','TEACHER','MANAGER') NOT NULL,
  `program` enum('DEGREE','PHD','PGD','MSC') DEFAULT 'DEGREE',
  `level` varchar(255) DEFAULT NULL,
  `academic_session` varchar(100) DEFAULT NULL,
  `faculty_id` bigint(20) DEFAULT NULL,
  `department_id` bigint(20) DEFAULT NULL,
  `nationality` varchar(255) NOT NULL,
  `state` varchar(255) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `phone_number` varchar(255) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `gender` varchar(20) DEFAULT NULL,
  `dob` varchar(50) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `reference` varchar(255) NOT NULL,
  `amount` int(11) NOT NULL,
  `reg_number` varchar(255) DEFAULT NULL,
  `is_applied` tinyint(1) NOT NULL DEFAULT 0,
  `reason_for_denial` text DEFAULT NULL,
  `admission_status` enum('admitted','not admitted','pending') NOT NULL DEFAULT 'pending',
  `acceptance_fee_payment_status` tinyint(1) NOT NULL DEFAULT 0,
  `tuition_amount_paid` int(30) NOT NULL DEFAULT 0,
  `tuition_payment_status` tinyint(1) NOT NULL DEFAULT 0,
  `application_payment_status` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `hometown_address` varchar(255) DEFAULT NULL,
  `lga` varchar(255) DEFAULT NULL,
  `residential_address` varchar(255) DEFAULT NULL,
  `religion` varchar(255) DEFAULT NULL,
  `disability` varchar(255) DEFAULT NULL,
  `other_disability` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `application_payments2_reg_number_unique` (`reg_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `course_assignments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `course_assignments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint(20) unsigned NOT NULL,
  `course_category_id` bigint(20) unsigned NOT NULL,
  `credit_load` int(11) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `course_assignments_course_id_foreign` (`course_id`),
  KEY `course_assignments_course_category_id_foreign` (`course_category_id`),
  CONSTRAINT `course_assignments_course_category_id_foreign` FOREIGN KEY (`course_category_id`) REFERENCES `course_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `course_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `course_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `faculty_id` bigint(20) unsigned NOT NULL,
  `department_id` bigint(20) unsigned NOT NULL,
  `level` varchar(255) NOT NULL,
  `semester` varchar(255) NOT NULL,
  `short_code` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `course_categories_faculty_id_foreign` (`faculty_id`),
  KEY `course_categories_department_id_foreign` (`department_id`),
  CONSTRAINT `course_categories_department_id_foreign` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`),
  CONSTRAINT `course_categories_faculty_id_foreign` FOREIGN KEY (`faculty_id`) REFERENCES `faculties` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `courses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `courses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `course_title` varchar(255) NOT NULL,
  `course_code` varchar(255) NOT NULL,
  `description` varchar(1000) DEFAULT NULL,
  `image_url` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `departments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `departments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `faculty_id` bigint(20) unsigned NOT NULL,
  `department_name` varchar(255) NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `department_code` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `departments_faculty_id_foreign` (`faculty_id`),
  CONSTRAINT `departments_faculty_id_foreign` FOREIGN KEY (`faculty_id`) REFERENCES `faculties` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `enrollments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `enrollments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `first_name` varchar(255) NOT NULL,
  `last_name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `reg_number` varchar(255) NOT NULL,
  `phone` varchar(255) NOT NULL,
  `department` varchar(255) NOT NULL,
  `programme` varchar(255) NOT NULL,
  `gender` varchar(255) DEFAULT NULL,
  `academic_session` varchar(255) NOT NULL,
  `paying_for` varchar(255) NOT NULL,
  `amount` varchar(255) NOT NULL,
  `reference` varchar(255) NOT NULL,
  `payment_status` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `enrollments_email_unique` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `faculties`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `faculties` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `faculty_name` varchar(255) NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `faculty_code` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `failed_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `failed_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) NOT NULL,
  `connection` text NOT NULL,
  `queue` text NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `feedbacks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `feedbacks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `user_role` varchar(100) DEFAULT NULL,
  `to_email` varchar(150) DEFAULT NULL,
  `sender_email` varchar(255) DEFAULT NULL,
  `category` enum('BUG_REPORT','FEATURE_REQUEST','GENERAL_FEEDBACK') DEFAULT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `feedbacks_user_id_foreign` (`user_id`),
  CONSTRAINT `feedbacks_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `grade_backups`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `grade_backups` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `migration_run_id` bigint(20) DEFAULT NULL,
  `user_id` bigint(20) DEFAULT NULL,
  `course_id` bigint(20) DEFAULT NULL,
  `grade_item_id` bigint(20) DEFAULT NULL,
  `final_grade` decimal(10,5) DEFAULT NULL,
  `raw_grade` decimal(10,5) DEFAULT NULL,
  `time_modified` bigint(20) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `local_governments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `local_governments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `state_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `local_governments_state_id_foreign` (`state_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `migration_locks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `migration_locks` (
  `name` varchar(50) NOT NULL,
  `locked_at` datetime DEFAULT NULL,
  PRIMARY KEY (`name`),
  UNIQUE KEY `uniq_migration_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `migration_runs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `migration_runs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `academic_year_from` varchar(10) DEFAULT NULL,
  `academic_year_to` varchar(10) DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `status` enum('pending','running','failed','completed') DEFAULT NULL,
  `created_by` bigint(20) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `password_reset_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `password_reset_tokens` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `payment_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `payment_type` varchar(255) NOT NULL,
  `amount` int(11) NOT NULL,
  `reference` varchar(255) NOT NULL,
  `status` varchar(255) NOT NULL,
  `mode` enum('FULL','INSTALLMENT') DEFAULT NULL,
  `academic_session` varchar(100) DEFAULT NULL,
  `academic_semester` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `payment_logs_user_id_foreign` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `personal_access_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `personal_access_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tokenable_type` varchar(255) NOT NULL,
  `tokenable_id` bigint(20) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `token` varchar(64) NOT NULL,
  `abilities` text DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `states`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `states` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `student_course_enrolments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `student_course_enrolments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `course_id` bigint(20) unsigned NOT NULL,
  `credit_load` int(11) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `student_course_enrolments_user_id_foreign` (`user_id`),
  KEY `student_course_enrolments_course_id_foreign` (`course_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `student_results`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `student_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `course_id` bigint(20) unsigned NOT NULL,
  `course_code` varchar(255) DEFAULT NULL,
  `course_title` varchar(255) DEFAULT NULL,
  `credit_load` int(11) NOT NULL DEFAULT 0,
  `quality_point` varchar(255) NOT NULL DEFAULT '0',
  `level` varchar(255) DEFAULT NULL,
  `session` varchar(255) NOT NULL,
  `semester` varchar(255) DEFAULT NULL,
  `assignment` varchar(255) DEFAULT '0',
  `quiz` varchar(255) DEFAULT '0',
  `in_course` float(8,2) DEFAULT NULL,
  `exam` varchar(255) DEFAULT '0',
  `bonus_points_applied` varchar(255) DEFAULT '0',
  `score` decimal(5,2) NOT NULL,
  `grade` varchar(255) NOT NULL,
  `remarks` varchar(255) DEFAULT NULL,
  `status` varchar(255) NOT NULL DEFAULT 'published',
  `date_of_result` varchar(255) DEFAULT NULL,
  `batch_id` varchar(255) DEFAULT NULL,
  `imported_from` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `student_results_course_id_foreign` (`course_id`),
  KEY `student_results_user_id_foreign` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tutor_course_assignment`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tutor_course_assignment` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tutor_id` bigint(20) unsigned NOT NULL,
  `program_id` bigint(20) unsigned DEFAULT NULL,
  `program_title` bigint(20) unsigned DEFAULT NULL,
  `course_id` bigint(20) unsigned NOT NULL,
  `academic_session` varchar(255) DEFAULT NULL,
  `academic_semester` varchar(255) DEFAULT NULL,
  `type` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tutor_course_assignment_tutor_id_foreign` (`tutor_id`),
  KEY `tutor_course_assignment_course_id_foreign` (`course_id`),
  CONSTRAINT `tutor_course_assignment_course_id_foreign` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tutor_course_assignment_tutor_id_foreign` FOREIGN KEY (`tutor_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `last_name` varchar(255) NOT NULL,
  `first_name` varchar(255) NOT NULL,
  `other_name` varchar(255) DEFAULT NULL,
  `username` varchar(255) DEFAULT NULL,
  `role` enum('ADMIN','STUDENT','TEACHER','MANAGER') NOT NULL DEFAULT 'STUDENT',
  `start_year` text DEFAULT NULL,
  `program` enum('DEGREE','PHD','PGD','MSC') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci DEFAULT 'DEGREE',
  `program_id` bigint(20) DEFAULT NULL,
  `level` varchar(255) DEFAULT NULL,
  `academic_semester` enum('1','2') DEFAULT NULL,
  `academic_session` varchar(100) DEFAULT NULL,
  `is_moved` tinyint(4) NOT NULL DEFAULT 0,
  `faculty_id` bigint(20) DEFAULT NULL,
  `department_id` bigint(20) DEFAULT NULL,
  `nationality` varchar(255) NOT NULL,
  `state` varchar(255) DEFAULT NULL,
  `phone_number` varchar(255) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `gender` varchar(20) DEFAULT NULL,
  `status` enum('active','inactive','graduated','suspended') NOT NULL DEFAULT 'active',
  `password` varchar(255) NOT NULL,
  `reference` varchar(255) DEFAULT NULL,
  `amount` int(11) NOT NULL,
  `reg_number` varchar(255) DEFAULT NULL,
  `is_applied` tinyint(1) NOT NULL DEFAULT 0,
  `reason_for_denial` text DEFAULT NULL,
  `admission_status` enum('ADMITTED','NOT_ADMITTED','PENDING') NOT NULL DEFAULT 'PENDING',
  `acceptance_fee_payment_status` enum('UNPAID','PART_PAID','FULLY_PAID') DEFAULT 'UNPAID',
  `tuition_amount_paid` int(30) NOT NULL DEFAULT 0,
  `tuition_payment_status` enum('UNPAID','PART_PAID','FULLY_PAID') DEFAULT 'UNPAID',
  `application_payment_status` enum('UNPAID','PART_PAID','FULLY_PAID') DEFAULT 'UNPAID',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `application_payments_reg_number_unique` (`reg_number`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `reference` (`reference`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `users2`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users2` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `first_name` varchar(255) NOT NULL,
  `last_name` varchar(255) NOT NULL,
  `login` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `phone` varchar(255) NOT NULL,
  `reg_number` varchar(255) NOT NULL,
  `level` varchar(255) DEFAULT NULL,
  `department_id` bigint(20) DEFAULT NULL,
  `is_enroll` tinyint(1) NOT NULL DEFAULT 0,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

/*M!999999\- enable the sandbox mode */ 
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (1,'2014_10_12_000000_create_users_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (2,'2014_10_12_100000_create_password_reset_tokens_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (3,'2019_08_19_000000_create_failed_jobs_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (4,'2019_12_14_000001_create_personal_access_tokens_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (5,'2024_05_28_141419_create_application_payments_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (6,'2024_05_29_091305_create_application_forms_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (7,'2024_05_30_183120_create_admins_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (8,'2024_05_31_172854_create_payment_logs_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (9,'2024_06_05_101010_create_enrollments_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (10,'2024_10_24_113958_create_faculties_table',2);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (11,'2024_10_24_114028_create_departments_table',2);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (12,'2024_10_24_115207_create_courses_table',2);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (13,'2024_10_24_115917_create_course_categories_table',2);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (14,'2024_11_05_111639_create_course_assignments_table',2);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (15,'2024_11_11_084647_create_student_course_enrolments_table',3);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (17,'2025_06_30_093250_add_academic_session_to_users_table',4);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (18,'2025_06_25_120138_create_student_results_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (19,'2025_07_01_095102_add_assignment_quiz_exam_to_student_results_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (20,'2025_07_03_103319_add_faculty_code_to_faculties_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (21,'2025_07_03_105711_add_department_code_to_departments_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (22,'2025_07_10_122722_create_academic_sessions_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (23,'2025_07_10_123234_create_academic_semesters_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (24,'2025_07_14_102847_add_fields_to_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (25,'2025_07_17_101055_change_tuition_payment_status_in_users_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (26,'2025_07_17_105545_change_tuition_payment_status_in_application_payments_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (27,'2025_07_18_010510_modify_application_payments_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (28,'2025_07_19_064629_add_program_id_to_application_payments_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (29,'2025_07_19_132452_add_program_id_to_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (30,'2025_07_19_141631_add_program_id_to_users_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (31,'2025_07_19_142600_add_start_year_to_users_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (32,'2025_07_19_142649_add_start_year_to_application_payments_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (33,'2025_07_19_180039_create_tutor_course_assignment_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (34,'2025_07_22_111047_add_self_sponsored_to_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (35,'2025_07_22_123633_make_sponsor_fields_nullable_in_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (36,'2025_07_22_125601_make_dob_field_nullable_in_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (37,'2025_07_22_142218_create_feedbacks_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (38,'2025_07_22_203849_add_rejection_column_to_application_payments_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (39,'2025_07_22_211002_rename_self_sponsored_in_application_payments_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (40,'2025_07_24_085557_add_others_to_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (41,'2025_07_24_130247_add_documents_to_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (42,'2025_07_31_092347_rename_images_to_other_documents_in_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (43,'2025_07_31_093052_drop_others_in_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (44,'2025_07_31_132257_add_sender_email_to_feedbacks_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (45,'2025_07_31_144525_remove_requires_visa_from_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (46,'2025_08_12_120818_rename_images_to_other_documents_in_application_forms_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (47,'2025_08_14_110036_change_program_from_enum_to_string_in_application_payments_table',5);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (48,'2025_10_09_123024_add_first_and_second_sitting_columns_to_application_forms_table',6);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (49,'2025_10_14_162333_add_columns_in_application_payments_table',7);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (50,'2025_10_15_111411_drop_columns_in_application_payments_table',8);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (51,'2025_10_15_114444_rename_column_in_application_forms_table',9);
