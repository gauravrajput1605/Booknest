-- ============================================================================
-- BookNest - Book Publication & Selling Platform
-- MySQL Database Schema & Initial Sample Data
-- Compatible with MySQL 5.7+ / MariaDB 10.4+ (XAMPP)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `booknest_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `booknest_db`;

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `cashfree_refunds`;
DROP TABLE IF EXISTS `cashfree_webhook_logs`;
DROP TABLE IF EXISTS `cashfree_settlements`;
DROP TABLE IF EXISTS `cashfree_vendor_allocations`;
DROP TABLE IF EXISTS `cashfree_payment_transactions`;
DROP TABLE IF EXISTS `cashfree_orders`;
DROP TABLE IF EXISTS `cashfree_easy_split_config`;
DROP TABLE IF EXISTS `author_vendors`;
DROP TABLE IF EXISTS `demo_withdrawal_requests`;
DROP TABLE IF EXISTS `author_payment_allocations`;
DROP TABLE IF EXISTS `demo_payment_sessions`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `order_shipments`;
DROP TABLE IF EXISTS `subscription_payment_proofs`;
DROP TABLE IF EXISTS `subscription_payments`;
DROP TABLE IF EXISTS `author_subscriptions`;
DROP TABLE IF EXISTS `subscription_plans`;
DROP TABLE IF EXISTS `payment_audit_logs`;
DROP TABLE IF EXISTS `contact_messages`;
DROP TABLE IF EXISTS `commissions`;
DROP TABLE IF EXISTS `reviews`;
DROP TABLE IF EXISTS `downloads`;
DROP TABLE IF EXISTS `payments`;
DROP TABLE IF EXISTS `order_items`;
DROP TABLE IF EXISTS `orders`;
DROP TABLE IF EXISTS `cart`;
DROP TABLE IF EXISTS `book_submissions`;
DROP TABLE IF EXISTS `inventory`;
DROP TABLE IF EXISTS `book_prices`;
DROP TABLE IF EXISTS `book_formats`;
DROP TABLE IF EXISTS `books`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `authors`;
DROP TABLE IF EXISTS `users`;

SET FOREIGN_KEY_CHECKS = 1;

-- 1. Users Table
CREATE TABLE `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('customer', 'author', 'admin') NOT NULL DEFAULT 'customer',
  `phone` VARCHAR(25) DEFAULT NULL,
  `address` VARCHAR(255) DEFAULT NULL,
  `city` VARCHAR(100) DEFAULT NULL,
  `state` VARCHAR(100) DEFAULT NULL,
  `pincode` VARCHAR(20) DEFAULT NULL,
  `status` ENUM('active', 'blocked') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Authors Table (Direct UPI QR & Bank Details â€” 0% Platform Commission)
CREATE TABLE `authors` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `pen_name` VARCHAR(120) NOT NULL,
  `bio` TEXT DEFAULT NULL,
  `qualification` VARCHAR(180) DEFAULT NULL,
  `website` VARCHAR(200) DEFAULT NULL,
  `upi_id` VARCHAR(120) DEFAULT NULL,
  `upi_qr_image` VARCHAR(255) DEFAULT NULL,
  `bank_details` VARCHAR(255) DEFAULT NULL,
  `verified` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_authors_user_id` (`user_id`),
  CONSTRAINT `fk_authors_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Categories Table
CREATE TABLE `categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `slug` VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_name` (`name`),
  UNIQUE KEY `uq_categories_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Books Table
CREATE TABLE `books` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `author_id` INT UNSIGNED NOT NULL,
  `category_id` INT UNSIGNED NOT NULL,
  `title` VARCHAR(200) NOT NULL,
  `slug` VARCHAR(220) NOT NULL,
  `isbn` VARCHAR(30) DEFAULT NULL,
  `description` TEXT NOT NULL,
  `language` VARCHAR(50) NOT NULL DEFAULT 'English',
  `pages` INT UNSIGNED DEFAULT NULL,
  `publication_year` SMALLINT UNSIGNED DEFAULT NULL,
  `cover_image` VARCHAR(255) DEFAULT NULL,
  `ebook_file` VARCHAR(255) DEFAULT NULL,
  `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
  `status` ENUM('pending', 'approved', 'rejected', 'archived') NOT NULL DEFAULT 'pending',
  `published_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_books_slug` (`slug`),
  KEY `idx_books_status` (`status`),
  KEY `idx_books_featured` (`is_featured`),
  KEY `idx_books_author` (`author_id`),
  KEY `idx_books_category` (`category_id`),
  CONSTRAINT `fk_books_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_books_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Book Formats Table
CREATE TABLE `book_formats` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `book_id` INT UNSIGNED NOT NULL,
  `format_type` ENUM('ebook', 'physical') NOT NULL,
  `is_available` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_book_format` (`book_id`, `format_type`),
  CONSTRAINT `fk_book_formats_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Book Prices Table (Independent Pricing for eBook and Physical Book)
CREATE TABLE `book_prices` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `book_id` INT UNSIGNED NOT NULL,
  `format_type` ENUM('ebook', 'physical') NOT NULL,
  `price` DECIMAL(10,2) NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_book_price` (`book_id`, `format_type`),
  CONSTRAINT `fk_book_prices_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Inventory Table (Physical Book Stock)
CREATE TABLE `inventory` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `book_id` INT UNSIGNED NOT NULL,
  `stock_quantity` INT NOT NULL DEFAULT 0,
  `low_stock_threshold` INT NOT NULL DEFAULT 5,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inventory_book` (`book_id`),
  CONSTRAINT `fk_inventory_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Book Submissions Table
CREATE TABLE `book_submissions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `book_id` INT UNSIGNED NOT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `submission_status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `admin_remarks` TEXT DEFAULT NULL,
  `reviewed_by` INT UNSIGNED DEFAULT NULL,
  `submitted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reviewed_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_submissions_status` (`submission_status`),
  CONSTRAINT `fk_submissions_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_submissions_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_submissions_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Cart Table
CREATE TABLE `cart` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `book_id` INT UNSIGNED NOT NULL,
  `format_type` ENUM('ebook', 'physical') NOT NULL,
  `quantity` INT NOT NULL DEFAULT 1,
  `added_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cart_user_book_format` (`user_id`, `book_id`, `format_type`),
  CONSTRAINT `fk_cart_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cart_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Orders Table
CREATE TABLE `orders` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_number` VARCHAR(40) NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `total_amount` DECIMAL(10,2) NOT NULL,
  `payment_status` ENUM('pending', 'proof_submitted', 'paid', 'failed', 'rejected', 'refunded') NOT NULL DEFAULT 'pending',
  `order_status` ENUM('placed', 'processing', 'shipped', 'delivered', 'completed', 'cancelled') NOT NULL DEFAULT 'placed',
  `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
  `shipping_name` VARCHAR(120) DEFAULT NULL,
  `shipping_phone` VARCHAR(25) DEFAULT NULL,
  `shipping_address` VARCHAR(255) DEFAULT NULL,
  `shipping_city` VARCHAR(100) DEFAULT NULL,
  `shipping_state` VARCHAR(100) DEFAULT NULL,
  `shipping_pincode` VARCHAR(20) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_orders_number` (`order_number`),
  KEY `idx_orders_user` (`user_id`),
  CONSTRAINT `fk_orders_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Order Items Table
CREATE TABLE `order_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `book_id` INT UNSIGNED NOT NULL,
  `format_type` ENUM('ebook', 'physical') NOT NULL,
  `quantity` INT NOT NULL DEFAULT 1,
  `unit_price` DECIMAL(10,2) NOT NULL,
  `subtotal` DECIMAL(10,2) NOT NULL,
  `ebook_access` ENUM('locked', 'unlocked', 'revoked') NOT NULL DEFAULT 'locked',
  `author_approval_status` ENUM('not_required', 'pending_author', 'approved', 'rejected') NOT NULL DEFAULT 'not_required',
  `author_reviewed_by` INT UNSIGNED DEFAULT NULL,
  `author_reviewed_at` DATETIME DEFAULT NULL,
  `author_remarks` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order_items_order` (`order_id`),
  KEY `idx_order_items_book` (`book_id`),
  KEY `idx_order_items_author_approval` (`author_approval_status`),
  CONSTRAINT `fk_order_items_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_order_items_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_order_items_reviewer` FOREIGN KEY (`author_reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Payments Table (Mandatory UTR + Screenshot Verification & Audit Fields)
CREATE TABLE `payments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `author_id` INT UNSIGNED DEFAULT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `payment_gateway` VARCHAR(50) NOT NULL DEFAULT 'manual_utr_proof',
  `gateway_order_id` VARCHAR(100) DEFAULT NULL,
  `transaction_id` VARCHAR(100) DEFAULT NULL,
  `utr_number` VARCHAR(64) DEFAULT NULL,
  `screenshot_path` VARCHAR(255) DEFAULT NULL,
  `screenshot_sha256` CHAR(64) DEFAULT NULL,
  `screenshot_dhash` CHAR(16) DEFAULT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'INR',
  `payment_method` VARCHAR(50) NOT NULL DEFAULT 'upi',
  `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
  `payment_mode` VARCHAR(30) NOT NULL DEFAULT 'manual',
  `ocr_raw_text` TEXT DEFAULT NULL,
  `ocr_utr_matched` TINYINT(1) NOT NULL DEFAULT 0,
  `ocr_amount_matched` TINYINT(1) NOT NULL DEFAULT 0,
  `is_suspicious` TINYINT(1) NOT NULL DEFAULT 0,
  `suspicion_reasons` TEXT DEFAULT NULL,
  `verification_status` ENUM('pending_author', 'auto_unlocked', 'flagged', 'verified', 'rejected', 'cod_pending') NOT NULL DEFAULT 'pending_author',
  `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `verified_by` INT UNSIGNED DEFAULT NULL,
  `verified_at` DATETIME DEFAULT NULL,
  `verification_remarks` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('pending', 'submitted', 'success', 'failed') NOT NULL DEFAULT 'submitted',
  `gateway_response` TEXT DEFAULT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payments_transaction_id` (`transaction_id`),
  UNIQUE KEY `uq_payments_utr` (`utr_number`),
  UNIQUE KEY `uq_payments_screenshot_sha256` (`screenshot_sha256`),
  KEY `idx_payments_order` (`order_id`),
  KEY `idx_payments_author` (`author_id`),
  KEY `idx_payments_user` (`user_id`),
  KEY `idx_payments_verification` (`verification_status`),
  CONSTRAINT `fk_payments_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payments_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_payments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payments_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12b. Payment Verification Audit Logs Table
CREATE TABLE `payment_audit_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payment_id` INT UNSIGNED DEFAULT NULL,
  `order_id` INT UNSIGNED DEFAULT NULL,
  `actor_user_id` INT UNSIGNED DEFAULT NULL,
  `actor_role` VARCHAR(30) NOT NULL,
  `action` VARCHAR(60) NOT NULL,
  `details` TEXT DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_payment` (`payment_id`),
  KEY `idx_audit_order` (`order_id`),
  KEY `idx_audit_action` (`action`),
  CONSTRAINT `fk_audit_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_audit_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_audit_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. Downloads Table
CREATE TABLE `downloads` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `book_id` INT UNSIGNED NOT NULL,
  `order_id` INT UNSIGNED NOT NULL,
  `download_count` INT NOT NULL DEFAULT 0,
  `last_downloaded_at` DATETIME DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_downloads_user_book_order` (`user_id`, `book_id`, `order_id`),
  CONSTRAINT `fk_downloads_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_downloads_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_downloads_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. Reviews Table
CREATE TABLE `reviews` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `book_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `rating` TINYINT NOT NULL,
  `comment` TEXT NOT NULL,
  `status` ENUM('visible', 'hidden') NOT NULL DEFAULT 'visible',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reviews_book_user` (`book_id`, `user_id`),
  CONSTRAINT `fk_reviews_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_reviews_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. Subscription Plans Table (Managed by Admin)
CREATE TABLE `subscription_plans` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `slug` VARCHAR(120) NOT NULL,
  `price` DECIMAL(10,2) NOT NULL,
  `duration_days` INT UNSIGNED NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_subscription_plans_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. Author Subscriptions Table
CREATE TABLE `author_subscriptions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `author_id` INT UNSIGNED NOT NULL,
  `plan_id` INT UNSIGNED NOT NULL,
  `status` ENUM('pending', 'active', 'expired', 'rejected', 'suspended') NOT NULL DEFAULT 'pending',
  `start_date` DATETIME DEFAULT NULL,
  `expiry_date` DATETIME DEFAULT NULL,
  `is_renewal` TINYINT(1) NOT NULL DEFAULT 0,
  `admin_remarks` VARCHAR(255) DEFAULT NULL,
  `reviewed_by` INT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_author_subs_author` (`author_id`),
  KEY `idx_author_subs_status` (`status`),
  KEY `idx_author_subs_expiry` (`expiry_date`),
  CONSTRAINT `fk_author_subs_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_author_subs_plan` FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_author_subs_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. Subscription Payments Table (BookNest Subscription Revenue Only)
CREATE TABLE `subscription_payments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `subscription_id` INT UNSIGNED NOT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `plan_id` INT UNSIGNED NOT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `utr_number` VARCHAR(64) NOT NULL,
  `payment_method` VARCHAR(40) NOT NULL DEFAULT 'upi_qr',
  `payment_status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `rejection_reason` VARCHAR(255) DEFAULT NULL,
  `payment_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `verified_by` INT UNSIGNED DEFAULT NULL,
  `verified_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sub_payments_utr` (`utr_number`),
  KEY `idx_sub_payments_author` (`author_id`),
  KEY `idx_sub_payments_status` (`payment_status`),
  CONSTRAINT `fk_sub_payments_subscription` FOREIGN KEY (`subscription_id`) REFERENCES `author_subscriptions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sub_payments_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sub_payments_plan` FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_sub_payments_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 18. Subscription Payment Proofs Table (Stored Outside Public Access)
CREATE TABLE `subscription_payment_proofs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `subscription_payment_id` INT UNSIGNED NOT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `screenshot_path` VARCHAR(255) NOT NULL,
  `screenshot_sha256` CHAR(64) NOT NULL,
  `file_size` INT UNSIGNED NOT NULL DEFAULT 0,
  `mime_type` VARCHAR(60) NOT NULL DEFAULT 'image/png',
  `uploaded_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sub_proof_sha256` (`screenshot_sha256`),
  KEY `idx_sub_proofs_payment` (`subscription_payment_id`),
  CONSTRAINT `fk_sub_proofs_payment` FOREIGN KEY (`subscription_payment_id`) REFERENCES `subscription_payments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sub_proofs_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 19. Order Shipments Table (Author-Managed Blue Dart Dispatch)
CREATE TABLE `order_shipments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `order_item_id` INT UNSIGNED NOT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `courier_service` VARCHAR(80) NOT NULL DEFAULT 'Blue Dart',
  `consignment_number` VARCHAR(30) NOT NULL,
  `tracking_url` VARCHAR(500) DEFAULT NULL,
  `shipping_notes` TEXT DEFAULT NULL,
  `receipt_image` VARCHAR(255) NOT NULL,
  `receipt_sha256` CHAR(64) NOT NULL,
  `dispatch_date` DATE NOT NULL,
  `shipping_status` ENUM('shipped', 'delivered') NOT NULL DEFAULT 'shipped',
  `is_locked` TINYINT(1) NOT NULL DEFAULT 1,
  `correction_requested` TINYINT(1) NOT NULL DEFAULT 0,
  `correction_reason` VARCHAR(255) DEFAULT NULL,
  `correction_status` ENUM('none', 'pending_admin', 'approved', 'rejected') NOT NULL DEFAULT 'none',
  `correction_unlocked_by` INT UNSIGNED DEFAULT NULL,
  `correction_unlocked_at` DATETIME DEFAULT NULL,
  `delivered_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shipments_order_item` (`order_item_id`),
  KEY `idx_shipments_order` (`order_id`),
  KEY `idx_shipments_author` (`author_id`),
  KEY `idx_shipments_consignment` (`consignment_number`),
  CONSTRAINT `fk_shipments_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_shipments_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_shipments_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_shipments_unlocker` FOREIGN KEY (`correction_unlocked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. BookNest In-App Customer Notifications Table
CREATE TABLE `notifications` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `order_id` INT UNSIGNED DEFAULT NULL,
  `order_item_id` INT UNSIGNED DEFAULT NULL,
  `event_type` ENUM('order_accepted', 'book_dispatched', 'tracking_added', 'order_delivered') NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `message` TEXT NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user` (`user_id`, `is_read`),
  CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notifications_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notifications_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. Contact Messages Table (for Contact Us form)
CREATE TABLE `contact_messages` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `subject` VARCHAR(180) NOT NULL,
  `message` TEXT NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 22. Demo Payment Sessions Table (One Cart -> One Order -> One Simulated Session)
CREATE TABLE `demo_payment_sessions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_token` VARCHAR(64) NOT NULL,
  `order_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'INR',
  `payment_method` VARCHAR(40) NOT NULL DEFAULT 'demo_upi',
  `gateway_mode` VARCHAR(30) NOT NULL DEFAULT 'demo',
  `status` ENUM('pending', 'paid', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
  `transaction_id` VARCHAR(100) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completed_at` DATETIME DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_demo_session_token` (`session_token`),
  UNIQUE KEY `uq_demo_session_order` (`order_id`),
  UNIQUE KEY `uq_demo_session_txn` (`transaction_id`),
  KEY `idx_demo_session_user` (`user_id`),
  CONSTRAINT `fk_demo_session_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_demo_session_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 23. Multi-Author Payment Allocations Ledger (0% Commission Default)
CREATE TABLE `author_payment_allocations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `order_item_id` INT UNSIGNED NOT NULL,
  `payment_id` INT UNSIGNED DEFAULT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `book_id` INT UNSIGNED NOT NULL,
  `gross_amount` DECIMAL(10,2) NOT NULL,
  `platform_commission` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `allocated_amount` DECIMAL(10,2) NOT NULL,
  `is_demo` TINYINT(1) NOT NULL DEFAULT 1,
  `settlement_status` ENUM('pending', 'settled', 'cancelled') NOT NULL DEFAULT 'pending',
  `withdrawal_id` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_alloc_order_item` (`order_item_id`),
  KEY `idx_alloc_order` (`order_id`),
  KEY `idx_alloc_author` (`author_id`),
  KEY `idx_alloc_settlement` (`settlement_status`),
  CONSTRAINT `fk_alloc_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_alloc_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_alloc_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_alloc_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_alloc_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 24. Demo Author Withdrawal Requests (Simulated Admin Settlement)
CREATE TABLE `demo_withdrawal_requests` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_ref` VARCHAR(50) NOT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `payout_note` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `is_demo` TINYINT(1) NOT NULL DEFAULT 1,
  `reviewed_by` INT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `admin_remarks` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_demo_wd_ref` (`request_ref`),
  KEY `idx_demo_wd_author` (`author_id`),
  KEY `idx_demo_wd_status` (`status`),
  CONSTRAINT `fk_demo_wd_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_demo_wd_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 25. Cashfree Author Vendors Table (Easy Split Vendor Mapping)
CREATE TABLE `author_vendors` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `author_id` INT UNSIGNED NOT NULL,
  `cashfree_vendor_id` VARCHAR(64) NOT NULL,
  `onboarding_status` VARCHAR(40) NOT NULL DEFAULT 'PENDING',
  `test_settlement_info` TEXT DEFAULT NULL,
  `environment` ENUM('sandbox', 'production') NOT NULL DEFAULT 'sandbox',
  `last_api_response` TEXT DEFAULT NULL,
  `onboarded_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_author_vendor_author` (`author_id`),
  UNIQUE KEY `uq_author_vendor_cf_id` (`cashfree_vendor_id`),
  CONSTRAINT `fk_av_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 26. Cashfree Easy Split Sandbox Status Cache Table
CREATE TABLE `cashfree_easy_split_config` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `environment` ENUM('sandbox', 'production') NOT NULL DEFAULT 'sandbox',
  `status` VARCHAR(40) NOT NULL DEFAULT 'NOT_CHECKED',
  `last_checked_at` DATETIME DEFAULT NULL,
  `last_error` VARCHAR(255) DEFAULT NULL,
  `raw_response` TEXT DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cf_es_env` (`environment`),
  CONSTRAINT `fk_cf_es_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 27. Cashfree Orders Table
CREATE TABLE `cashfree_orders` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `merchant_order_id` VARCHAR(64) NOT NULL,
  `cf_order_id` VARCHAR(80) DEFAULT NULL,
  `payment_session_id` VARCHAR(255) DEFAULT NULL,
  `cf_payment_id` VARCHAR(80) DEFAULT NULL,
  `qr_code_base64` MEDIUMTEXT DEFAULT NULL,
  `order_amount` DECIMAL(10,2) NOT NULL,
  `delivery_charge` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `order_status` VARCHAR(40) NOT NULL DEFAULT 'ACTIVE',
  `environment` ENUM('sandbox', 'production') NOT NULL DEFAULT 'sandbox',
  `easy_split_applied` TINYINT(1) NOT NULL DEFAULT 1,
  `raw_response` MEDIUMTEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cf_orders_order` (`order_id`),
  UNIQUE KEY `uq_cf_orders_merchant` (`merchant_order_id`),
  CONSTRAINT `fk_cf_orders_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 28. Cashfree Payment Transactions Table
CREATE TABLE `cashfree_payment_transactions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `cashfree_order_id` INT UNSIGNED NOT NULL,
  `order_id` INT UNSIGNED NOT NULL,
  `cf_payment_id` VARCHAR(80) NOT NULL,
  `payment_status` VARCHAR(40) NOT NULL,
  `payment_method` VARCHAR(50) DEFAULT 'upi_qrcode',
  `payment_amount` DECIMAL(10,2) NOT NULL,
  `bank_reference` VARCHAR(100) DEFAULT NULL,
  `payment_time` DATETIME DEFAULT NULL,
  `raw_response` MEDIUMTEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cf_pt_cf_payment` (`cf_payment_id`),
  KEY `idx_cf_pt_order` (`order_id`),
  CONSTRAINT `fk_cf_pt_cf_order` FOREIGN KEY (`cashfree_order_id`) REFERENCES `cashfree_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cf_pt_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 29. Cashfree Order-Level Vendor Allocations Table
CREATE TABLE `cashfree_vendor_allocations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `order_item_id` INT UNSIGNED NOT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `cashfree_vendor_id` VARCHAR(64) NOT NULL,
  `allocated_amount` DECIMAL(10,2) NOT NULL,
  `commission_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `settlement_status` ENUM('pending', 'initiated', 'settled', 'failed', 'refunded') NOT NULL DEFAULT 'pending',
  `settlement_ref` VARCHAR(100) DEFAULT NULL,
  `environment` ENUM('sandbox', 'production') NOT NULL DEFAULT 'sandbox',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cf_va_item` (`order_item_id`),
  KEY `idx_cf_va_order` (`order_id`),
  KEY `idx_cf_va_author` (`author_id`),
  CONSTRAINT `fk_cf_va_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cf_va_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cf_va_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 30. Cashfree Settlements Table
CREATE TABLE `cashfree_settlements` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `settlement_ref` VARCHAR(100) NOT NULL,
  `order_id` INT UNSIGNED DEFAULT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `cashfree_vendor_id` VARCHAR(64) NOT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `entity_status` VARCHAR(40) NOT NULL,
  `error_reason` VARCHAR(255) DEFAULT NULL,
  `environment` ENUM('sandbox', 'production') NOT NULL DEFAULT 'sandbox',
  `raw_response` TEXT DEFAULT NULL,
  `simulated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cf_settle_ref` (`settlement_ref`),
  KEY `idx_cf_settle_order` (`order_id`),
  KEY `idx_cf_settle_author` (`author_id`),
  CONSTRAINT `fk_cf_settle_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cf_settle_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cf_settle_user` FOREIGN KEY (`simulated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 31. Cashfree Webhook Event Logs Table
CREATE TABLE `cashfree_webhook_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` VARCHAR(120) NOT NULL,
  `event_type` VARCHAR(80) NOT NULL,
  `merchant_order_id` VARCHAR(64) DEFAULT NULL,
  `signature_valid` TINYINT(1) NOT NULL DEFAULT 0,
  `payload_hash` CHAR(64) NOT NULL,
  `raw_payload` MEDIUMTEXT NOT NULL,
  `processed` TINYINT(1) NOT NULL DEFAULT 0,
  `processing_note` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cf_wh_event` (`event_id`),
  UNIQUE KEY `uq_cf_wh_hash` (`payload_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 32. Cashfree Refunds Table
CREATE TABLE `cashfree_refunds` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `refund_id` VARCHAR(64) NOT NULL,
  `order_id` INT UNSIGNED NOT NULL,
  `cf_refund_id` VARCHAR(80) DEFAULT NULL,
  `refund_amount` DECIMAL(10,2) NOT NULL,
  `refund_status` VARCHAR(40) NOT NULL,
  `refund_note` VARCHAR(255) DEFAULT NULL,
  `environment` ENUM('sandbox', 'production') NOT NULL DEFAULT 'sandbox',
  `raw_response` TEXT DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cf_refund_id` (`refund_id`),
  KEY `idx_cf_refund_order` (`order_id`),
  CONSTRAINT `fk_cf_refund_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cf_refund_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 33. Cashfree Author Subscription Orders Table (BookNest Revenue - Separate from Book Sales)
CREATE TABLE `cashfree_subscription_orders` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `merchant_order_id` VARCHAR(64) NOT NULL,
  `author_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `plan_id` INT UNSIGNED NOT NULL,
  `subscription_id` INT UNSIGNED DEFAULT NULL,
  `cf_order_id` VARCHAR(80) DEFAULT NULL,
  `payment_session_id` VARCHAR(255) DEFAULT NULL,
  `cf_payment_id` VARCHAR(80) DEFAULT NULL,
  `qr_code_base64` MEDIUMTEXT DEFAULT NULL,
  `order_amount` DECIMAL(10,2) NOT NULL,
  `payment_status` ENUM('pending', 'paid', 'failed') NOT NULL DEFAULT 'pending',
  `bank_reference` VARCHAR(100) DEFAULT NULL,
  `environment` ENUM('sandbox', 'production') NOT NULL DEFAULT 'sandbox',
  `raw_response` MEDIUMTEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cf_sub_ord_merchant` (`merchant_order_id`),
  KEY `idx_cf_sub_author` (`author_id`),
  KEY `idx_cf_sub_status` (`payment_status`),
  CONSTRAINT `fk_cf_sub_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cf_sub_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cf_sub_plan` FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cf_sub_record` FOREIGN KEY (`subscription_id`) REFERENCES `author_subscriptions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Seed Data (Demo Accounts, Categories, Realistic Sample Books, Orders & Reviews)
-- Note: On first page load, includes/init.php automatically replaces
-- 'NEEDS_PASSWORD_INIT' with genuine PHP password_hash() bcrypt hashes.
-- Demo Credentials:
--   Admin:    admin@booknest.local    / Admin@123
--   Author 1: aarav@booknest.local    / Author@123
--   Author 2: meera@booknest.local    / Author@123
--   Author 3: vikram@booknest.local   / Author@123
--   Customer: priya@booknest.local    / Customer@123
-- ============================================================================

INSERT INTO `users` (`id`, `name`, `email`, `password_hash`, `role`, `phone`, `address`, `city`, `state`, `pincode`, `status`) VALUES
(1, 'BookNest Admin', 'admin@booknest.local', 'NEEDS_PASSWORD_INIT', 'admin', '9876543210', 'BookNest Publishing House, MG Road', 'Pune', 'Maharashtra', '411001', 'active'),
(2, 'Aarav Kulkarni', 'aarav@booknest.local', 'NEEDS_PASSWORD_INIT', 'author', '9822011223', '14 Sahyadri Colony, Kothrud', 'Pune', 'Maharashtra', '411038', 'active'),
(3, 'Meera Deshmukh', 'meera@booknest.local', 'NEEDS_PASSWORD_INIT', 'author', '9890044556', '22 Lakeview Apartments, Indiranagar', 'Bengaluru', 'Karnataka', '560038', 'active'),
(4, 'Priya Sharma', 'priya@booknest.local', 'NEEDS_PASSWORD_INIT', 'customer', '9765432109', 'Flat 304, Rose Residency, Baner', 'Pune', 'Maharashtra', '411045', 'active'),
(5, 'Vikram Rao', 'vikram@booknest.local', 'NEEDS_PASSWORD_INIT', 'author', '9811223344', '9 Residency Road', 'Hyderabad', 'Telangana', '500001', 'active');

INSERT INTO `authors` (`id`, `user_id`, `pen_name`, `bio`, `qualification`, `website`, `upi_id`, `upi_qr_image`, `bank_details`, `verified`) VALUES
(1, 2, 'Aarav Kulkarni', 'Software educator and technical writer focusing on practical web development, databases, and computer science fundamentals for diploma and engineering students.', 'M.E. Computer Engineering', 'https://aaravwrites.example.com', 'aarav.books@upi', 'qr_author_1.png', 'HDFC Bank - A/C 50100022994821 - IFSC HDFC0000104', 1),
(2, 3, 'Meera Deshmukh', 'Contemporary fiction author and essayist writing thoughtful stories about everyday resilience, coastal towns, and modern Indian families.', 'M.A. English Literature', 'https://meeradeshmukh.example.com', 'meera.books@upi', 'qr_author_2.png', 'SBI - A/C 30450011999104 - IFSC SBIN0000455', 1),
(3, 5, 'Vikram Rao', 'Computer science instructor authoring concise handbooks on algorithms, Python, and technical interview preparation.', 'M.Tech Data Science', 'https://vikramrao.example.com', NULL, NULL, 'ICICI Bank - A/C 000401998877 - IFSC ICIC0000004', 1);

INSERT INTO `author_vendors` (`author_id`, `cashfree_vendor_id`, `onboarding_status`, `test_settlement_info`, `environment`) VALUES
(1, 'BN_AUTHOR_001', 'PENDING', '{"sandbox_upi":"success@upi","schedule_option":1,"mode":"sandbox_test_only"}', 'sandbox'),
(2, 'BN_AUTHOR_002', 'PENDING', '{"sandbox_upi":"success@upi","schedule_option":1,"mode":"sandbox_test_only"}', 'sandbox'),
(3, 'BN_AUTHOR_003', 'PENDING', '{"sandbox_upi":"success@upi","schedule_option":1,"mode":"sandbox_test_only"}', 'sandbox');

INSERT INTO `subscription_plans` (`id`, `name`, `slug`, `price`, `duration_days`, `description`, `is_active`) VALUES
(1, 'Monthly Plan', 'monthly-plan', 199.00, 30, 'Publish and sell unlimited books for 30 days with 0% sales commission.', 1),
(2, 'Quarterly Plan', 'quarterly-plan', 499.00, 90, 'Best value for active authors: 90 days of unlimited publishing with 0% commission.', 1),
(3, 'Yearly Plan', 'yearly-plan', 1499.00, 365, 'Full-year publishing access for 365 days with maximum savings and 0% commission.', 1);

INSERT INTO `author_subscriptions` (`id`, `author_id`, `plan_id`, `status`, `start_date`, `expiry_date`, `is_renewal`, `admin_remarks`, `reviewed_by`, `reviewed_at`) VALUES
(1, 1, 3, 'active', '2026-11-01 10:00:00', DATE_ADD(NOW(), INTERVAL 320 DAY), 0, 'Initial yearly subscription approved by Admin.', 1, '2026-11-01 10:15:00'),
(2, 2, 2, 'active', '2026-11-15 12:00:00', DATE_ADD(NOW(), INTERVAL 65 DAY), 0, 'Initial quarterly subscription approved by Admin.', 1, '2026-11-15 12:15:00'),
(3, 3, 1, 'active', '2026-12-01 10:00:00', DATE_ADD(NOW(), INTERVAL 30 DAY), 0, 'Initial monthly subscription approved by Admin.', 1, '2026-12-01 10:15:00');

INSERT INTO `subscription_payments` (`id`, `subscription_id`, `author_id`, `plan_id`, `amount`, `utr_number`, `payment_method`, `payment_status`, `payment_date`, `verified_by`, `verified_at`) VALUES
(1, 1, 1, 3, 1499.00, '430112233445', 'upi_qr', 'approved', '2026-11-01 09:55:00', 1, '2026-11-01 10:15:00'),
(2, 2, 2, 2, 499.00, '431556677889', 'upi_qr', 'approved', '2026-11-15 11:50:00', 1, '2026-11-15 12:15:00');

INSERT INTO `subscription_payment_proofs` (`id`, `subscription_payment_id`, `author_id`, `screenshot_path`, `screenshot_sha256`, `file_size`, `mime_type`) VALUES
(1, 1, 1, 'seed_sub_1.png', 'feb551dc496d1c90d792223b307d8ba14cba2475ed28ff0242ab87ab48551cfd', 7023, 'image/png'),
(2, 2, 2, 'seed_sub_2.png', '13337b3ea5947a08f192f3d32ee12972e43f2c68bb24e77209d930417bc3b4d8', 7363, 'image/png');

INSERT INTO `categories` (`id`, `name`, `slug`, `description`) VALUES
(1, 'Technology & Programming', 'technology-programming', 'Practical textbooks, coding guides, and software engineering handbooks.'),
(2, 'Fiction & Literature', 'fiction-literature', 'Novels, short story collections, and contemporary literary works.'),
(3, 'Academic & Textbooks', 'academic-textbooks', 'Structured reference material for diploma and undergraduate courses.'),
(4, 'Self-Help & Productivity', 'self-help-productivity', 'Guides on study habits, focus, and career growth.'),
(5, 'Business & Finance', 'business-finance', 'Entrepreneurship, personal finance, and small business basics.');

INSERT INTO `books` (`id`, `author_id`, `category_id`, `title`, `slug`, `isbn`, `description`, `language`, `pages`, `publication_year`, `cover_image`, `ebook_file`, `is_featured`, `status`, `published_at`) VALUES
(1, 1, 1, 'Practical PHP & MySQL for Beginners', 'practical-php-mysql-for-beginners', '978-93-5401-101-2', 'A step-by-step handbook covering PHP 8 syntax, PDO prepared statements, MySQL relational schema design, session authentication, and building real web applications from scratch.', 'English', 284, 2026, 'cover_php_mysql.png', 'ebook_php_mysql.pdf', 1, 'approved', '2026-11-10 10:00:00'),
(2, 2, 2, 'Letters from the Konkan Coast', 'letters-from-the-konkan-coast', '978-93-5401-102-9', 'Set in a quiet coastal village during the monsoon, this warm novel follows three generations of a family rediscovering handwritten letters tucked inside an old library trunk.', 'English', 228, 2026, 'cover_konkan_coast.png', 'ebook_konkan_coast.pdf', 1, 'approved', '2026-11-15 14:30:00'),
(3, 1, 3, 'Database Systems Simplified', 'database-systems-simplified', '978-93-5401-103-6', 'Designed for diploma and B.Sc. computer science students, explaining ER diagrams, normalization up to BCNF, SQL joins, indexing, and ACID transactions with solved examples.', 'English', 310, 2026, 'cover_db_systems.png', 'ebook_db_systems.pdf', 1, 'approved', '2026-11-20 09:15:00'),
(4, 2, 4, 'Quiet Mornings, Clear Mind', 'quiet-mornings-clear-mind', '978-93-5401-104-3', 'A practical, grounded guide to building sustainable morning routines, reducing digital clutter, and finishing meaningful creative work without burnout.', 'English', 176, 2026, 'cover_quiet_mornings.png', 'ebook_quiet_mornings.pdf', 1, 'approved', '2026-11-25 11:45:00'),
(5, 1, 1, 'Clean HTML, CSS & Bootstrap 5', 'clean-html-css-bootstrap-5', '978-93-5401-105-0', 'Learn responsive layout principles, semantic HTML5, CSS grid and flexbox fundamentals, and clean Bootstrap 5 components for real-world student and freelance projects.', 'English', 240, 2026, 'cover_html_bootstrap.png', 'ebook_html_bootstrap.pdf', 0, 'approved', '2026-12-01 16:00:00'),
(6, 2, 5, 'Small Studio, Steady Income', 'small-studio-steady-income', '978-93-5401-106-7', 'An honest handbook for independent writers, designers, and developers on pricing projects fairly, managing cash flow, and building client trust.', 'English', 198, 2026, 'cover_small_studio.png', NULL, 0, 'approved', '2026-12-03 12:20:00'),
(7, 1, 3, 'Computer Networks: Exam Companion', 'computer-networks-exam-companion', '978-93-5401-107-4', 'Concise notes on OSI layers, TCP/IP, subnetting practice problems, routing protocols, and HTTP security tailored for semester exam preparation.', 'English', 190, 2026, 'cover_networks.png', 'ebook_networks.pdf', 0, 'approved', '2026-12-05 08:30:00'),
(8, 2, 2, 'The Tea Stall at Platform Four', 'the-tea-stall-at-platform-four', '978-93-5401-108-1', 'Twelve interconnected short stories of commuters, students, and retired railway clerks whose paths cross over evening chai at a small-town junction.', 'English', 212, 2026, 'cover_platform_four.png', 'ebook_platform_four.pdf', 0, 'pending', NULL),
(9, 3, 1, 'Applied Data Structures in Python', 'applied-data-structures-in-python', '978-93-5401-109-8', 'Hands-on guide to arrays, linked lists, trees, graphs, and recursion patterns in Python with exam-ready complexity breakdowns.', 'English', 260, 2026, 'cover_db_systems.png', 'ebook_php_mysql.pdf', 0, 'approved', '2026-12-06 10:00:00');

INSERT INTO `book_formats` (`book_id`, `format_type`, `is_available`) VALUES
(1, 'ebook', 1), (1, 'physical', 1),
(2, 'ebook', 1), (2, 'physical', 1),
(3, 'ebook', 1), (3, 'physical', 1),
(4, 'ebook', 1), (4, 'physical', 1),
(5, 'ebook', 1), (5, 'physical', 1),
(6, 'physical', 1),
(7, 'ebook', 1),
(8, 'ebook', 1), (8, 'physical', 1),
(9, 'ebook', 1), (9, 'physical', 1);

INSERT INTO `book_prices` (`book_id`, `format_type`, `price`) VALUES
(1, 'ebook', 199.00), (1, 'physical', 399.00),
(2, 'ebook', 149.00), (2, 'physical', 349.00),
(3, 'ebook', 229.00), (3, 'physical', 450.00),
(4, 'ebook', 129.00), (4, 'physical', 299.00),
(5, 'ebook', 179.00), (5, 'physical', 369.00),
(6, 'physical', 320.00),
(7, 'ebook', 149.00),
(8, 'ebook', 159.00), (8, 'physical', 329.00),
(9, 'ebook', 150.00), (9, 'physical', 299.00);

INSERT INTO `inventory` (`book_id`, `stock_quantity`, `low_stock_threshold`) VALUES
(1, 35, 5),
(2, 28, 5),
(3, 42, 5),
(4, 19, 5),
(5, 24, 5),
(6, 15, 5),
(7, 0, 5),
(8, 20, 5),
(9, 25, 5);

INSERT INTO `book_submissions` (`book_id`, `author_id`, `submission_status`, `admin_remarks`, `reviewed_by`, `submitted_at`, `reviewed_at`) VALUES
(1, 1, 'approved', 'Well-structured technical manuscript. Approved for publication.', 1, '2026-11-08 11:00:00', '2026-11-10 10:00:00'),
(2, 2, 'approved', 'Cover and manuscript verified.', 1, '2026-11-13 09:30:00', '2026-11-15 14:30:00'),
(3, 1, 'approved', 'Approved for Academic & Textbooks category.', 1, '2026-11-18 15:00:00', '2026-11-20 09:15:00'),
(4, 2, 'approved', 'Approved.', 1, '2026-11-23 10:20:00', '2026-11-25 11:45:00'),
(5, 1, 'approved', 'Approved.', 1, '2026-11-29 14:10:00', '2026-12-01 16:00:00'),
(6, 2, 'approved', 'Physical edition approved.', 1, '2026-12-01 17:00:00', '2026-12-03 12:20:00'),
(7, 1, 'approved', 'eBook edition approved.', 1, '2026-12-04 12:00:00', '2026-12-05 08:30:00'),
(8, 2, 'pending', NULL, NULL, '2026-12-06 16:40:00', NULL);

-- Sample Paid Order for Customer Priya (includes 1 eBook + 1 Physical Book)
INSERT INTO `orders` (`id`, `order_number`, `user_id`, `total_amount`, `payment_status`, `order_status`, `shipping_name`, `shipping_phone`, `shipping_address`, `shipping_city`, `shipping_state`, `shipping_pincode`, `created_at`) VALUES
(1, 'BN-20261204-1001', 4, 548.00, 'paid', 'delivered', 'Priya Sharma', '9765432109', 'Flat 304, Rose Residency, Baner', 'Pune', 'Maharashtra', '411045', '2026-12-04 15:20:00');

INSERT INTO `order_items` (`id`, `order_id`, `book_id`, `format_type`, `quantity`, `unit_price`, `subtotal`, `ebook_access`, `author_approval_status`, `author_reviewed_by`, `author_reviewed_at`) VALUES
(1, 1, 1, 'ebook', 1, 199.00, 199.00, 'unlocked', 'not_required', NULL, NULL),
(2, 1, 2, 'physical', 1, 349.00, 349.00, 'locked', 'approved', 3, '2026-12-04 15:30:00');

INSERT INTO `payments` (`id`, `order_id`, `author_id`, `user_id`, `payment_gateway`, `gateway_order_id`, `transaction_id`, `utr_number`, `screenshot_path`, `screenshot_sha256`, `screenshot_dhash`, `amount`, `currency`, `payment_method`, `ocr_raw_text`, `ocr_utr_matched`, `ocr_amount_matched`, `is_suspicious`, `verification_status`, `submitted_at`, `verified_by`, `verified_at`, `verification_remarks`, `status`, `gateway_response`, `paid_at`, `created_at`) VALUES
(1, 1, 1, 4, 'manual_utr_proof', 'BN_ORD_1001', '433912884120', '433912884120', 'seed_payment_1.png', '2c7e01ccefd9fc6f02b534665321f3c4dc51a4e34425444a3fa4f9767d71b948', '0000000000000000', 548.00, 'INR', 'upi', 'UPI Payment Successful Rs 548.00 UTR 433912884120', 1, 1, 0, 'verified', '2026-12-04 15:20:05', 1, '2026-12-04 15:32:00', 'Initial verified sample payment record', 'success', '{"mode":"manual_utr_proof","note":"Seed verified payment"}', '2026-12-04 15:32:00', '2026-12-04 15:20:10');

INSERT INTO `payment_audit_logs` (`payment_id`, `order_id`, `actor_user_id`, `actor_role`, `action`, `details`, `ip_address`, `created_at`) VALUES
(1, 1, 4, 'customer', 'proof_submitted', 'UTR 433912884120 submitted with payment screenshot for Order BN-20261204-1001', '127.0.0.1', '2026-12-04 15:20:05'),
(1, 1, 3, 'author', 'author_approved_physical', 'Author Meera Deshmukh approved physical item #2 after verifying UTR 433912884120', '127.0.0.1', '2026-12-04 15:30:00'),
(1, 1, 1, 'admin', 'admin_verified_payment', 'Admin verified payment #1 for Order BN-20261204-1001', '127.0.0.1', '2026-12-04 15:32:00');

INSERT INTO `downloads` (`user_id`, `book_id`, `order_id`, `download_count`, `last_downloaded_at`, `ip_address`) VALUES
(4, 1, 1, 1, '2026-12-04 15:25:00', '127.0.0.1');

INSERT INTO `reviews` (`book_id`, `user_id`, `rating`, `comment`, `status`, `created_at`) VALUES
(1, 4, 5, 'Very clear explanations of PDO and MySQL joins. Helped me build my final-year diploma project smoothly.', 'visible', '2026-12-05 10:15:00'),
(2, 4, 5, 'Beautifully written and the paperback print quality is crisp. Loved every chapter.', 'visible', '2026-12-06 18:05:00');

INSERT INTO `order_shipments` (`id`, `order_id`, `order_item_id`, `author_id`, `courier_service`, `consignment_number`, `tracking_url`, `shipping_notes`, `receipt_image`, `receipt_sha256`, `dispatch_date`, `shipping_status`, `is_locked`, `delivered_at`) VALUES
(1, 1, 2, 2, 'Blue Dart', '40123456789', 'https://www.bluedart.com/tracking', 'Sample Blue Dart shipment delivered to Pune hub.', 'seed_receipt_1.png', '196227876b8ae6e2486ce6ab6b78ce0bf8d1b0874bbbc1eb9d8680bb97e33e09', '2026-12-05', 'delivered', 1, '2026-12-07 14:15:00');

INSERT INTO `notifications` (`user_id`, `order_id`, `order_item_id`, `event_type`, `title`, `message`, `is_read`, `created_at`) VALUES
(4, 1, 2, 'order_accepted', 'Order Accepted by Author', 'Author Meera Deshmukh accepted Order #BN-20261204-1001 for "Letters from the Konkan Coast".', 1, '2026-12-04 15:30:00'),
(4, 1, 2, 'book_dispatched', 'Book Dispatched via Blue Dart', 'Your book "Letters from the Konkan Coast" (Order #BN-20261204-1001) was dispatched on 05 Dec 2026 via Blue Dart.', 1, '2026-12-05 11:00:00'),
(4, 1, 2, 'tracking_added', 'Blue Dart Tracking Added: 40123456789', 'AWB / Tracking number 40123456789 was added for Order #BN-20261204-1001. Track your parcel using your Blue Dart tracking number.', 1, '2026-12-05 11:00:05'),
(4, 1, 2, 'order_delivered', 'Order Delivered', 'Your physical book "Letters from the Konkan Coast" (Order #BN-20261204-1001) has been confirmed delivered.', 1, '2026-12-07 14:15:00');
