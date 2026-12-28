-- ============================================================================
-- BookNest Publications - SQLite Schema & Initial Seed Data
-- ============================================================================

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS `sessions` (
  `sid` TEXT PRIMARY KEY,
  `sess` TEXT NOT NULL,
  `expires_at` INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS `users` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `name` TEXT NOT NULL,
  `email` TEXT NOT NULL UNIQUE,
  `password_hash` TEXT NOT NULL,
  `role` TEXT NOT NULL DEFAULT 'customer' CHECK (`role` IN ('customer', 'author', 'admin')),
  `phone` TEXT DEFAULT NULL,
  `address` TEXT DEFAULT NULL,
  `city` TEXT DEFAULT NULL,
  `state` TEXT DEFAULT NULL,
  `pincode` TEXT DEFAULT NULL,
  `status` TEXT NOT NULL DEFAULT 'active' CHECK (`status` IN ('active', 'blocked')),
  `email_verified_at` TEXT DEFAULT NULL,
  `email_verification_token_hash` TEXT DEFAULT NULL,
  `email_verification_expires_at` TEXT DEFAULT NULL,
  `reset_token_hash` TEXT DEFAULT NULL,
  `reset_token_expires_at` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS `authors` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `user_id` INTEGER NOT NULL UNIQUE,
  `pen_name` TEXT NOT NULL,
  `bio` TEXT DEFAULT NULL,
  `qualification` TEXT DEFAULT NULL,
  `website` TEXT DEFAULT NULL,
  `upi_id` TEXT DEFAULT NULL,
  `upi_qr_image` TEXT DEFAULT NULL,
  `bank_details` TEXT DEFAULT NULL,
  `verified` INTEGER NOT NULL DEFAULT 0,
  `trial_status` TEXT NOT NULL DEFAULT 'active' CHECK (`trial_status` IN ('active', 'completed')),
  `trial_ended_at` TEXT DEFAULT NULL,
  `first_order_id` INTEGER DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `categories` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `name` TEXT NOT NULL UNIQUE,
  `slug` TEXT NOT NULL UNIQUE,
  `description` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS `books` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `author_id` INTEGER NOT NULL,
  `category_id` INTEGER NOT NULL,
  `title` TEXT NOT NULL,
  `slug` TEXT NOT NULL UNIQUE,
  `isbn` TEXT DEFAULT NULL,
  `description` TEXT NOT NULL,
  `language` TEXT NOT NULL DEFAULT 'English',
  `pages` INTEGER DEFAULT NULL,
  `publication_year` INTEGER DEFAULT NULL,
  `cover_image` TEXT DEFAULT NULL,
  `ebook_file` TEXT DEFAULT NULL,
  `is_featured` INTEGER NOT NULL DEFAULT 0,
  `status` TEXT NOT NULL DEFAULT 'pending' CHECK (`status` IN ('pending', 'approved', 'rejected', 'archived')),
  `published_at` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS `book_formats` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `book_id` INTEGER NOT NULL,
  `format_type` TEXT NOT NULL CHECK (`format_type` IN ('ebook', 'physical')),
  `is_available` INTEGER NOT NULL DEFAULT 1,
  UNIQUE (`book_id`, `format_type`),
  FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `book_prices` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `book_id` INTEGER NOT NULL,
  `format_type` TEXT NOT NULL CHECK (`format_type` IN ('ebook', 'physical')),
  `price` REAL NOT NULL,
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  UNIQUE (`book_id`, `format_type`),
  FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `inventory` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `book_id` INTEGER NOT NULL UNIQUE,
  `stock_quantity` INTEGER NOT NULL DEFAULT 0,
  `low_stock_threshold` INTEGER NOT NULL DEFAULT 5,
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `book_submissions` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `book_id` INTEGER NOT NULL UNIQUE,
  `author_id` INTEGER NOT NULL,
  `submission_status` TEXT NOT NULL DEFAULT 'pending' CHECK (`submission_status` IN ('pending', 'approved', 'rejected')),
  `admin_remarks` TEXT DEFAULT NULL,
  `reviewed_by` INTEGER DEFAULT NULL,
  `submitted_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `reviewed_at` TEXT DEFAULT NULL,
  FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `cart` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `user_id` INTEGER NOT NULL,
  `book_id` INTEGER NOT NULL,
  `format_type` TEXT NOT NULL CHECK (`format_type` IN ('ebook', 'physical')),
  `quantity` INTEGER NOT NULL DEFAULT 1,
  `added_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  UNIQUE (`user_id`, `book_id`, `format_type`),
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `orders` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `order_number` TEXT NOT NULL UNIQUE,
  `user_id` INTEGER NOT NULL,
  `total_amount` REAL NOT NULL,
  `payment_status` TEXT NOT NULL DEFAULT 'pending' CHECK (`payment_status` IN ('pending', 'proof_submitted', 'paid', 'failed', 'rejected', 'refunded')),
  `order_status` TEXT NOT NULL DEFAULT 'placed' CHECK (`order_status` IN ('placed', 'processing', 'shipped', 'delivered', 'completed', 'cancelled')),
  `is_demo` INTEGER NOT NULL DEFAULT 0,
  `shipping_name` TEXT DEFAULT NULL,
  `shipping_phone` TEXT DEFAULT NULL,
  `shipping_house` TEXT DEFAULT NULL,
  `shipping_street` TEXT DEFAULT NULL,
  `shipping_address` TEXT DEFAULT NULL,
  `shipping_city` TEXT DEFAULT NULL,
  `shipping_state` TEXT DEFAULT NULL,
  `shipping_pincode` TEXT DEFAULT NULL,
  `shipping_country` TEXT DEFAULT 'India',
  `confirmation_email_sent_at` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `order_items` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `order_id` INTEGER NOT NULL,
  `book_id` INTEGER NOT NULL,
  `format_type` TEXT NOT NULL CHECK (`format_type` IN ('ebook', 'physical')),
  `quantity` INTEGER NOT NULL DEFAULT 1,
  `unit_price` REAL NOT NULL,
  `subtotal` REAL NOT NULL,
  `ebook_access` TEXT NOT NULL DEFAULT 'locked' CHECK (`ebook_access` IN ('locked', 'unlocked', 'revoked')),
  `author_approval_status` TEXT NOT NULL DEFAULT 'not_required' CHECK (`author_approval_status` IN ('not_required', 'pending_author', 'approved', 'rejected')),
  `author_reviewed_by` INTEGER DEFAULT NULL,
  `author_reviewed_at` TEXT DEFAULT NULL,
  `author_remarks` TEXT DEFAULT NULL,
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`author_reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `payments` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `order_id` INTEGER NOT NULL UNIQUE,
  `author_id` INTEGER DEFAULT NULL,
  `user_id` INTEGER NOT NULL,
  `payment_gateway` TEXT NOT NULL DEFAULT 'manual_utr_proof',
  `gateway_order_id` TEXT DEFAULT NULL,
  `transaction_id` TEXT NOT NULL,
  `utr_number` TEXT DEFAULT NULL UNIQUE,
  `screenshot_path` TEXT DEFAULT NULL,
  `screenshot_sha256` TEXT DEFAULT NULL UNIQUE,
  `screenshot_dhash` TEXT DEFAULT NULL,
  `amount` REAL NOT NULL,
  `currency` TEXT NOT NULL DEFAULT 'INR',
  `payment_method` TEXT NOT NULL DEFAULT 'upi',
  `is_demo` INTEGER NOT NULL DEFAULT 0,
  `payment_mode` TEXT NOT NULL DEFAULT 'manual',
  `ocr_raw_text` TEXT DEFAULT NULL,
  `ocr_utr_matched` INTEGER NOT NULL DEFAULT 0,
  `ocr_amount_matched` INTEGER NOT NULL DEFAULT 0,
  `is_suspicious` INTEGER NOT NULL DEFAULT 0,
  `suspicion_reasons` TEXT DEFAULT NULL,
  `verification_status` TEXT NOT NULL DEFAULT 'proof_submitted',
  `submitted_at` TEXT DEFAULT NULL,
  `verified_by` INTEGER DEFAULT NULL,
  `verified_at` TEXT DEFAULT NULL,
  `verification_remarks` TEXT DEFAULT NULL,
  `status` TEXT NOT NULL DEFAULT 'pending',
  `gateway_response` TEXT DEFAULT NULL,
  `paid_at` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE SET NULL,
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `downloads` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `user_id` INTEGER NOT NULL,
  `book_id` INTEGER NOT NULL,
  `order_id` INTEGER NOT NULL,
  `download_count` INTEGER NOT NULL DEFAULT 1,
  `last_downloaded_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `ip_address` TEXT DEFAULT NULL,
  UNIQUE (`user_id`, `book_id`, `order_id`),
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `reviews` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `book_id` INTEGER NOT NULL,
  `user_id` INTEGER NOT NULL,
  `rating` INTEGER NOT NULL,
  `comment` TEXT NOT NULL,
  `status` TEXT NOT NULL DEFAULT 'visible' CHECK (`status` IN ('visible', 'hidden')),
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  UNIQUE (`book_id`, `user_id`),
  FOREIGN KEY (`book_id`) REFERENCES `books` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `contact_messages` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `name` TEXT NOT NULL,
  `email` TEXT NOT NULL,
  `subject` TEXT NOT NULL,
  `message` TEXT NOT NULL,
  `is_read` INTEGER NOT NULL DEFAULT 0,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS `payment_audit_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `payment_id` INTEGER DEFAULT NULL,
  `order_id` INTEGER NOT NULL,
  `actor_user_id` INTEGER DEFAULT NULL,
  `actor_role` TEXT NOT NULL DEFAULT 'system',
  `action` TEXT NOT NULL,
  `details` TEXT DEFAULT NULL,
  `ip_address` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `subscription_plans` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `name` TEXT NOT NULL,
  `slug` TEXT NOT NULL UNIQUE,
  `price` REAL NOT NULL,
  `duration_days` INTEGER NOT NULL,
  `description` TEXT DEFAULT NULL,
  `is_active` INTEGER NOT NULL DEFAULT 1,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS `author_subscriptions` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `author_id` INTEGER NOT NULL,
  `plan_id` INTEGER NOT NULL,
  `status` TEXT NOT NULL DEFAULT 'pending' CHECK (`status` IN ('pending', 'active', 'expired', 'rejected', 'suspended')),
  `start_date` TEXT DEFAULT NULL,
  `expiry_date` TEXT DEFAULT NULL,
  `is_renewal` INTEGER NOT NULL DEFAULT 0,
  `admin_remarks` TEXT DEFAULT NULL,
  `reviewed_by` INTEGER DEFAULT NULL,
  `reviewed_at` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `subscription_payments` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `subscription_id` INTEGER NOT NULL,
  `author_id` INTEGER NOT NULL,
  `plan_id` INTEGER NOT NULL,
  `amount` REAL NOT NULL,
  `utr_number` TEXT NOT NULL UNIQUE,
  `payment_method` TEXT NOT NULL DEFAULT 'upi_qr',
  `payment_status` TEXT NOT NULL DEFAULT 'pending' CHECK (`payment_status` IN ('pending', 'approved', 'rejected')),
  `rejection_reason` TEXT DEFAULT NULL,
  `payment_date` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `verified_by` INTEGER DEFAULT NULL,
  `verified_at` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`subscription_id`) REFERENCES `author_subscriptions` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `subscription_payment_proofs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `subscription_payment_id` INTEGER NOT NULL UNIQUE,
  `author_id` INTEGER NOT NULL,
  `screenshot_path` TEXT NOT NULL,
  `screenshot_sha256` TEXT NOT NULL UNIQUE,
  `file_size` INTEGER NOT NULL DEFAULT 0,
  `mime_type` TEXT NOT NULL DEFAULT 'image/png',
  `uploaded_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`subscription_payment_id`) REFERENCES `subscription_payments` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `order_shipments` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `order_id` INTEGER NOT NULL,
  `order_item_id` INTEGER NOT NULL UNIQUE,
  `author_id` INTEGER NOT NULL,
  `courier_service` TEXT NOT NULL DEFAULT 'Blue Dart',
  `consignment_number` TEXT NOT NULL,
  `tracking_url` TEXT DEFAULT NULL,
  `shipping_notes` TEXT DEFAULT NULL,
  `receipt_image` TEXT NOT NULL DEFAULT '',
  `receipt_sha256` TEXT NOT NULL DEFAULT '',
  `dispatch_date` TEXT NOT NULL,
  `shipping_status` TEXT NOT NULL DEFAULT 'shipped' CHECK (`shipping_status` IN ('shipped', 'delivered')),
  `is_locked` INTEGER NOT NULL DEFAULT 1,
  `correction_requested` INTEGER NOT NULL DEFAULT 0,
  `correction_reason` TEXT DEFAULT NULL,
  `correction_status` TEXT NOT NULL DEFAULT 'none' CHECK (`correction_status` IN ('none', 'pending_admin', 'approved', 'rejected')),
  `correction_unlocked_by` INTEGER DEFAULT NULL,
  `correction_unlocked_at` TEXT DEFAULT NULL,
  `delivered_at` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`correction_unlocked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `user_id` INTEGER NOT NULL,
  `order_id` INTEGER DEFAULT NULL,
  `order_item_id` INTEGER DEFAULT NULL,
  `event_type` TEXT NOT NULL CHECK (`event_type` IN ('order_accepted', 'book_dispatched', 'tracking_added', 'order_delivered')),
  `title` TEXT NOT NULL,
  `message` TEXT NOT NULL,
  `is_read` INTEGER NOT NULL DEFAULT 0,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `demo_payment_sessions` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `order_id` INTEGER NOT NULL UNIQUE,
  `session_token` TEXT NOT NULL UNIQUE,
  `status` TEXT NOT NULL DEFAULT 'pending',
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS `author_vendors` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `author_id` INTEGER NOT NULL UNIQUE,
  `cashfree_vendor_id` TEXT NOT NULL UNIQUE,
  `onboarding_status` TEXT NOT NULL DEFAULT 'PENDING',
  `test_settlement_info` TEXT DEFAULT NULL,
  `environment` TEXT NOT NULL DEFAULT 'sandbox' CHECK (`environment` IN ('sandbox', 'production')),
  `last_api_response` TEXT DEFAULT NULL,
  `onboarded_at` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `cashfree_easy_split_config` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `environment` TEXT NOT NULL UNIQUE DEFAULT 'sandbox',
  `status` TEXT NOT NULL DEFAULT 'NOT_CHECKED',
  `last_checked_at` TEXT DEFAULT NULL,
  `last_error` TEXT DEFAULT NULL,
  `raw_response` TEXT DEFAULT NULL,
  `updated_by` INTEGER DEFAULT NULL,
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `cashfree_orders` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `order_id` INTEGER NOT NULL UNIQUE,
  `merchant_order_id` TEXT NOT NULL UNIQUE,
  `cf_order_id` TEXT DEFAULT NULL,
  `payment_session_id` TEXT DEFAULT NULL,
  `cf_payment_id` TEXT DEFAULT NULL,
  `qr_code_base64` TEXT DEFAULT NULL,
  `order_amount` REAL NOT NULL,
  `delivery_charge` REAL NOT NULL DEFAULT 0.00,
  `order_status` TEXT NOT NULL DEFAULT 'ACTIVE',
  `environment` TEXT NOT NULL DEFAULT 'sandbox',
  `easy_split_applied` INTEGER NOT NULL DEFAULT 1,
  `raw_response` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `cashfree_payment_transactions` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `cashfree_order_id` INTEGER NOT NULL,
  `order_id` INTEGER NOT NULL,
  `cf_payment_id` TEXT NOT NULL UNIQUE,
  `payment_status` TEXT NOT NULL,
  `payment_method` TEXT DEFAULT 'upi_qrcode',
  `payment_amount` REAL NOT NULL,
  `bank_reference` TEXT DEFAULT NULL,
  `payment_time` TEXT DEFAULT NULL,
  `raw_response` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`cashfree_order_id`) REFERENCES `cashfree_orders` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `cashfree_vendor_allocations` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `order_id` INTEGER NOT NULL,
  `order_item_id` INTEGER NOT NULL UNIQUE,
  `author_id` INTEGER NOT NULL,
  `cashfree_vendor_id` TEXT NOT NULL,
  `allocated_amount` REAL NOT NULL,
  `commission_amount` REAL NOT NULL DEFAULT 0.00,
  `settlement_status` TEXT NOT NULL DEFAULT 'pending' CHECK (`settlement_status` IN ('pending', 'initiated', 'settled', 'failed', 'refunded')),
  `settlement_ref` TEXT DEFAULT NULL,
  `environment` TEXT NOT NULL DEFAULT 'sandbox',
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS `cashfree_settlements` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `settlement_ref` TEXT DEFAULT NULL,
  `order_id` INTEGER DEFAULT NULL,
  `author_id` INTEGER NOT NULL,
  `cashfree_vendor_id` TEXT NOT NULL,
  `amount` REAL NOT NULL,
  `entity_status` TEXT NOT NULL,
  `error_reason` TEXT DEFAULT NULL,
  `environment` TEXT NOT NULL DEFAULT 'sandbox',
  `raw_response` TEXT DEFAULT NULL,
  `simulated_by` INTEGER DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`simulated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `cashfree_webhook_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `event_id` TEXT DEFAULT NULL,
  `event_type` TEXT NOT NULL,
  `merchant_order_id` TEXT DEFAULT NULL,
  `signature_valid` INTEGER NOT NULL DEFAULT 0,
  `payload_hash` TEXT DEFAULT NULL UNIQUE,
  `raw_payload` TEXT DEFAULT NULL,
  `processed` INTEGER NOT NULL DEFAULT 0,
  `processing_note` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS `cashfree_refunds` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `refund_id` TEXT NOT NULL UNIQUE,
  `order_id` INTEGER NOT NULL,
  `cf_refund_id` TEXT DEFAULT NULL,
  `refund_amount` REAL NOT NULL,
  `refund_status` TEXT NOT NULL,
  `refund_note` TEXT DEFAULT NULL,
  `environment` TEXT NOT NULL DEFAULT 'sandbox',
  `raw_response` TEXT DEFAULT NULL,
  `created_by` INTEGER DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `cashfree_subscription_orders` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `merchant_order_id` TEXT NOT NULL UNIQUE,
  `author_id` INTEGER NOT NULL,
  `user_id` INTEGER NOT NULL,
  `plan_id` INTEGER NOT NULL,
  `subscription_id` INTEGER DEFAULT NULL,
  `cf_order_id` TEXT DEFAULT NULL,
  `payment_session_id` TEXT DEFAULT NULL,
  `cf_payment_id` TEXT DEFAULT NULL,
  `qr_code_base64` TEXT DEFAULT NULL,
  `order_amount` REAL NOT NULL,
  `payment_status` TEXT NOT NULL DEFAULT 'pending' CHECK (`payment_status` IN ('pending', 'paid', 'failed')),
  `bank_reference` TEXT DEFAULT NULL,
  `environment` TEXT NOT NULL DEFAULT 'sandbox',
  `raw_response` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  `updated_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
  FOREIGN KEY (`author_id`) REFERENCES `authors` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`subscription_id`) REFERENCES `author_subscriptions` (`id`) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS `email_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `recipient_email` TEXT NOT NULL,
  `subject` TEXT NOT NULL,
  `email_type` TEXT NOT NULL,
  `event_key` TEXT DEFAULT NULL,
  `order_number` TEXT DEFAULT NULL,
  `html_body` TEXT DEFAULT NULL,
  `text_body` TEXT DEFAULT NULL,
  `status` TEXT NOT NULL DEFAULT 'logged',
  `retry_count` INTEGER NOT NULL DEFAULT 0,
  `last_attempt_at` TEXT DEFAULT NULL,
  `error_message` TEXT DEFAULT NULL,
  `preview_note` TEXT DEFAULT NULL,
  `created_at` TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- ============================================================================
-- Seed Data
-- ============================================================================

INSERT INTO `users` (`id`, `name`, `email`, `password_hash`, `role`, `phone`, `address`, `city`, `state`, `pincode`, `status`, `email_verified_at`) VALUES
(1, 'BookNest Admin', 'admin@booknest.local', 'NEEDS_PASSWORD_INIT', 'admin', '9876543210', 'BookNest Publishing House, MG Road', 'Pune', 'Maharashtra', '411001', 'active', datetime('now', 'localtime')),
(2, 'Aarav Kulkarni', 'aarav@booknest.local', 'NEEDS_PASSWORD_INIT', 'author', '9822011223', '14 Sahyadri Colony, Kothrud', 'Pune', 'Maharashtra', '411038', 'active', datetime('now', 'localtime')),
(3, 'Meera Deshmukh', 'meera@booknest.local', 'NEEDS_PASSWORD_INIT', 'author', '9890044556', '22 Lakeview Apartments, Indiranagar', 'Bengaluru', 'Karnataka', '560038', 'active', datetime('now', 'localtime')),
(4, 'Priya Sharma', 'priya@booknest.local', 'NEEDS_PASSWORD_INIT', 'customer', '9765432109', 'Flat 304, Rose Residency, Baner', 'Pune', 'Maharashtra', '411045', 'active', datetime('now', 'localtime')),
(5, 'Vikram Rao', 'vikram@booknest.local', 'NEEDS_PASSWORD_INIT', 'author', '9811223344', '9 Residency Road', 'Hyderabad', 'Telangana', '500001', 'active', datetime('now', 'localtime'));

INSERT INTO `authors` (`id`, `user_id`, `pen_name`, `bio`, `qualification`, `website`, `upi_id`, `upi_qr_image`, `bank_details`, `verified`, `trial_status`) VALUES
(1, 2, 'Aarav Kulkarni', 'Software educator and technical writer focusing on practical web development, databases, and computer science fundamentals for diploma and engineering students.', 'M.E. Computer Engineering', 'https://aaravwrites.example.com', 'aarav.books@upi', 'qr_author_1.png', 'HDFC Bank - A/C 50100022994821 - IFSC HDFC0000104', 1, 'completed'),
(2, 3, 'Meera Deshmukh', 'Contemporary fiction author and essayist writing thoughtful stories about everyday resilience, coastal towns, and modern Indian families.', 'M.A. English Literature', 'https://meeradeshmukh.example.com', 'meera.books@upi', 'qr_author_2.png', 'SBI - A/C 30450011999104 - IFSC SBIN0000455', 1, 'completed'),
(3, 5, 'Vikram Rao', 'Computer science instructor authoring concise handbooks on algorithms, Python, and technical interview preparation.', 'M.Tech Data Science', 'https://vikramrao.example.com', NULL, NULL, 'ICICI Bank - A/C 000401998877 - IFSC ICIC0000004', 1, 'completed');

INSERT INTO `author_vendors` (`author_id`, `cashfree_vendor_id`, `onboarding_status`, `test_settlement_info`, `environment`) VALUES
(1, 'BN_AUTHOR_001', 'PENDING', '{"sandbox_upi":"success@upi","schedule_option":1,"mode":"sandbox_test_only"}', 'sandbox'),
(2, 'BN_AUTHOR_002', 'PENDING', '{"sandbox_upi":"success@upi","schedule_option":1,"mode":"sandbox_test_only"}', 'sandbox'),
(3, 'BN_AUTHOR_003', 'PENDING', '{"sandbox_upi":"success@upi","schedule_option":1,"mode":"sandbox_test_only"}', 'sandbox');

INSERT INTO `subscription_plans` (`id`, `name`, `slug`, `price`, `duration_days`, `description`, `is_active`) VALUES
(1, 'Monthly Plan', 'monthly-plan', 199.00, 30, 'Publish and sell unlimited books for 30 days with 0% sales commission.', 1),
(2, 'Quarterly Plan', 'quarterly-plan', 499.00, 90, 'Best value for active authors: 90 days of unlimited publishing with 0% commission.', 1),
(3, 'Yearly Plan', 'yearly-plan', 1499.00, 365, 'Full-year publishing access for 365 days with maximum savings and 0% commission.', 1);

INSERT INTO `author_subscriptions` (`id`, `author_id`, `plan_id`, `status`, `start_date`, `expiry_date`, `is_renewal`, `admin_remarks`, `reviewed_by`, `reviewed_at`) VALUES
(1, 1, 3, 'active', '2026-11-01 10:00:00', datetime('now', '+320 days'), 0, 'Initial yearly subscription approved by Admin.', 1, '2026-11-01 10:15:00'),
(2, 2, 2, 'active', '2026-11-15 12:00:00', datetime('now', '+65 days'), 0, 'Initial quarterly subscription approved by Admin.', 1, '2026-11-15 12:15:00'),
(3, 3, 1, 'active', '2026-12-01 10:00:00', datetime('now', '+30 days'), 0, 'Initial monthly subscription approved by Admin.', 1, '2026-12-01 10:15:00');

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
(1, 1, 1, 'Practical PHP & MySQL for Beginners', 'practical-php-mysql-for-beginners', '978-93-5401-101-2', 'A step-by-step handbook covering modern backend syntax, prepared statements, relational schema design, session authentication, and building real web applications from scratch.', 'English', 284, 2026, 'cover_php_mysql.png', 'ebook_php_mysql.pdf', 1, 'approved', '2026-11-10 10:00:00'),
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
(1, 35, 5), (2, 28, 5), (3, 42, 5), (4, 19, 5), (5, 24, 5), (6, 15, 5), (7, 0, 5), (8, 20, 5), (9, 25, 5);

INSERT INTO `book_submissions` (`book_id`, `author_id`, `submission_status`, `admin_remarks`, `reviewed_by`, `submitted_at`, `reviewed_at`) VALUES
(1, 1, 'approved', 'Well-structured technical manuscript. Approved for publication.', 1, '2026-11-08 11:00:00', '2026-11-10 10:00:00'),
(2, 2, 'approved', 'Cover and manuscript verified.', 1, '2026-11-13 09:30:00', '2026-11-15 14:30:00'),
(3, 1, 'approved', 'Approved for Academic & Textbooks category.', 1, '2026-11-18 15:00:00', '2026-11-20 09:15:00'),
(4, 2, 'approved', 'Approved.', 1, '2026-11-23 10:20:00', '2026-11-25 11:45:00'),
(5, 1, 'approved', 'Approved.', 1, '2026-11-29 14:10:00', '2026-12-01 16:00:00'),
(6, 2, 'approved', 'Physical edition approved.', 1, '2026-12-01 17:00:00', '2026-12-03 12:20:00'),
(7, 1, 'approved', 'eBook edition approved.', 1, '2026-12-04 12:00:00', '2026-12-05 08:30:00'),
(8, 2, 'pending', NULL, NULL, '2026-12-06 16:40:00', NULL),
(9, 3, 'approved', 'Approved.', 1, '2026-12-05 16:00:00', '2026-12-06 10:00:00');

-- Clean Sample Orders (3 demo orders showcasing full workflows)
INSERT INTO `orders` (`id`, `order_number`, `user_id`, `total_amount`, `payment_status`, `order_status`, `shipping_name`, `shipping_phone`, `shipping_address`, `shipping_city`, `shipping_state`, `shipping_pincode`, `created_at`) VALUES
(1, 'BN-20261204-1001', 4, 548.00, 'paid', 'delivered', 'Priya Sharma', '9765432109', 'Flat 304, Rose Residency, Baner', 'Pune', 'Maharashtra', '411045', '2026-12-04 15:20:00'),
(2, 'BN-20261208-72C640', 4, 320.00, 'paid', 'placed', 'Priya Sharma', '9765432109', 'Flat 304, Rose Residency, Baner', 'Pune', 'Maharashtra', '411045', '2026-12-08 14:11:00'),
(3, 'BN-20261208-DC7A99', 4, 450.00, 'paid', 'processing', 'Priya Sharma', '9765432109', 'Flat 304, Rose Residency, Baner', 'Pune', 'Maharashtra', '411045', '2026-12-08 14:14:00');

INSERT INTO `order_items` (`id`, `order_id`, `book_id`, `format_type`, `quantity`, `unit_price`, `subtotal`, `ebook_access`, `author_approval_status`, `author_reviewed_by`, `author_reviewed_at`) VALUES
(1, 1, 1, 'ebook', 1, 199.00, 199.00, 'unlocked', 'not_required', NULL, NULL),
(2, 1, 2, 'physical', 1, 349.00, 349.00, 'locked', 'approved', 3, '2026-12-04 15:30:00'),
(3, 2, 6, 'physical', 1, 320.00, 320.00, 'locked', 'approved', 3, '2026-12-08 14:15:00'),
(4, 3, 3, 'physical', 1, 450.00, 450.00, 'locked', 'approved', 2, '2026-12-08 14:18:00');

INSERT INTO `payments` (`id`, `order_id`, `author_id`, `user_id`, `payment_gateway`, `gateway_order_id`, `transaction_id`, `utr_number`, `screenshot_path`, `screenshot_sha256`, `screenshot_dhash`, `amount`, `currency`, `payment_method`, `ocr_raw_text`, `ocr_utr_matched`, `ocr_amount_matched`, `is_suspicious`, `verification_status`, `submitted_at`, `verified_by`, `verified_at`, `verification_remarks`, `status`, `gateway_response`, `paid_at`, `created_at`) VALUES
(1, 1, 1, 4, 'manual_utr_proof', 'BN_ORD_1001', '433912884120', '433912884120', 'seed_payment_1.png', '2c7e01ccefd9fc6f02b534665321f3c4dc51a4e34425444a3fa4f9767d71b948', '0000000000000000', 548.00, 'INR', 'upi', 'UPI Payment Successful Rs 548.00 UTR 433912884120', 1, 1, 0, 'verified', '2026-12-04 15:20:05', 1, '2026-12-04 15:32:00', 'Initial verified sample payment record', 'success', '{"mode":"manual_utr_proof","note":"Seed verified payment"}', '2026-12-04 15:32:00', '2026-12-04 15:20:10'),
(2, 2, 2, 4, 'manual_utr_proof', 'BN_ORD_1002', '574575275758', '574575275758', 'seed_payment_1.png', 'aabbcc0000000000000000000000000000000000000000000000000000000002', '0000000000000000', 320.00, 'INR', 'netbanking', 'Payment Verified Rs 320.00', 1, 1, 0, 'verified', '2026-12-08 14:11:05', 1, '2026-12-08 14:15:00', 'Verified sample physical order ready for dispatch', 'success', '{"mode":"manual_utr_proof"}', '2026-12-08 14:15:00', '2026-12-08 14:11:05'),
(3, 3, 1, 4, 'manual_utr_proof', 'BN_ORD_1003', '4354354354354', '4354354354354', 'seed_payment_1.png', 'aabbcc0000000000000000000000000000000000000000000000000000000003', '0000000000000000', 450.00, 'INR', 'imps', 'Payment Verified Rs 450.00', 1, 1, 0, 'verified', '2026-12-08 14:14:05', 1, '2026-12-08 14:18:00', 'Verified sample physical order', 'success', '{"mode":"manual_utr_proof"}', '2026-12-08 14:18:00', '2026-12-08 14:14:05');

INSERT INTO `payment_audit_logs` (`payment_id`, `order_id`, `actor_user_id`, `actor_role`, `action`, `details`, `ip_address`, `created_at`) VALUES
(1, 1, 4, 'customer', 'proof_submitted', 'UTR 433912884120 submitted for Order BN-20261204-1001', '127.0.0.1', '2026-12-04 15:20:05'),
(1, 1, 3, 'author', 'author_approved_physical', 'Author Meera Deshmukh approved physical item #2 after verifying payment', '127.0.0.1', '2026-12-04 15:30:00'),
(1, 1, 1, 'admin', 'admin_verified_payment', 'Admin verified payment #1 for Order BN-20261204-1001', '127.0.0.1', '2026-12-04 15:32:00');

INSERT INTO `downloads` (`user_id`, `book_id`, `order_id`, `download_count`, `last_downloaded_at`, `ip_address`) VALUES
(4, 1, 1, 1, '2026-12-04 15:25:00', '127.0.0.1');

INSERT INTO `reviews` (`book_id`, `user_id`, `rating`, `comment`, `status`, `created_at`) VALUES
(1, 4, 5, 'Very clear explanations of backend concepts and SQL joins. Helped me build my final-year project smoothly.', 'visible', '2026-12-05 10:15:00'),
(2, 4, 5, 'Beautifully written and the paperback print quality is crisp. Loved every chapter.', 'visible', '2026-12-06 18:05:00');

INSERT INTO `order_shipments` (`id`, `order_id`, `order_item_id`, `author_id`, `courier_service`, `consignment_number`, `tracking_url`, `shipping_notes`, `receipt_image`, `receipt_sha256`, `dispatch_date`, `shipping_status`, `is_locked`, `delivered_at`) VALUES
(1, 1, 2, 2, 'Blue Dart', '40123456789', 'https://www.bluedart.com/tracking', 'Sample Blue Dart shipment delivered to Pune hub.', 'seed_receipt_1.png', '196227876b8ae6e2486ce6ab6b78ce0bf8d1b0874bbbc1eb9d8680bb97e33e09', '2026-12-05', 'delivered', 1, '2026-12-07 14:15:00');

INSERT INTO `notifications` (`user_id`, `order_id`, `order_item_id`, `event_type`, `title`, `message`, `is_read`, `created_at`) VALUES
(4, 1, 2, 'order_accepted', 'Order Accepted by Author', 'Author Meera Deshmukh accepted Order #BN-20261204-1001 for "Letters from the Konkan Coast".', 1, '2026-12-04 15:30:00'),
(4, 1, 2, 'book_dispatched', 'Book Dispatched via Blue Dart', 'Your book "Letters from the Konkan Coast" (Order #BN-20261204-1001) was dispatched on 05 Dec 2026 via Blue Dart.', 1, '2026-12-05 11:00:00'),
(4, 1, 2, 'tracking_added', 'Blue Dart Tracking Added: 40123456789', 'AWB / Tracking number 40123456789 was added for Order #BN-20261204-1001. Track your parcel using your Blue Dart tracking number.', 1, '2026-12-05 11:00:05'),
(4, 1, 2, 'order_delivered', 'Order Delivered', 'Your physical book "Letters from the Konkan Coast" (Order #BN-20261204-1001) has been confirmed delivered.', 1, '2026-12-07 14:15:00');
