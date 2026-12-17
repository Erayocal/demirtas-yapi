-- Demirtaş Yapı Market veritabanı şeması (MySQL 8 / MariaDB 10.6+)
-- Para: kuruş (BIGINT), miktar: milli-birim (BIGINT, ×1000). Bakiye ve stok saklanmaz; hareketlerin toplamıdır.
-- bin/console setup bu dosyayı çalıştırır; tüm ifadeler tekrar çalıştırılabilir (IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'satisci',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  KEY `users_role_index` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `warehouses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(10) NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `warehouses_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(20) NOT NULL,
  `type` enum('customer','supplier') NOT NULL,
  `name` varchar(255) NOT NULL,
  `tax_id` varchar(11) DEFAULT NULL,
  `tax_id_type` varchar(4) DEFAULT NULL,
  `tax_office` varchar(255) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `city` varchar(50) DEFAULT NULL,
  `district` varchar(50) DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'TRY',
  `risk_limit` bigint(20) DEFAULT NULL,
  `risk_unlimited` tinyint(1) NOT NULL DEFAULT 0,
  `payment_term_days` smallint(5) unsigned NOT NULL DEFAULT 30,
  `cash_only` tinyint(1) NOT NULL DEFAULT 0,
  `sales_blocked` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `salesperson_id` bigint(20) unsigned DEFAULT NULL,
  `last_activity_date` date DEFAULT NULL,
  `note` text DEFAULT NULL,
  `legacy_key` varchar(40) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounts_code_unique` (`code`),
  UNIQUE KEY `accounts_legacy_key_unique` (`legacy_key`),
  KEY `accounts_salesperson_id_foreign` (`salesperson_id`),
  KEY `accounts_tax_id_index` (`tax_id`),
  CONSTRAINT `accounts_salesperson_id_foreign` FOREIGN KEY (`salesperson_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(20) NOT NULL,
  `name` varchar(255) NOT NULL,
  `category` varchar(50) NOT NULL,
  `unit` varchar(10) NOT NULL,
  `vat_rate` tinyint(3) unsigned NOT NULL,
  `cost_price` bigint(20) DEFAULT NULL,
  `sale_price` bigint(20) DEFAULT NULL,
  `critical_stock` bigint(20) DEFAULT NULL,
  `barcode` varchar(14) DEFAULT NULL,
  `supplier_account_id` bigint(20) unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `legacy_key` varchar(40) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `products_code_unique` (`code`),
  UNIQUE KEY `products_barcode_unique` (`barcode`),
  UNIQUE KEY `products_legacy_key_unique` (`legacy_key`),
  KEY `products_supplier_account_id_foreign` (`supplier_account_id`),
  KEY `products_category_index` (`category`),
  CONSTRAINT `products_supplier_account_id_foreign` FOREIGN KEY (`supplier_account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_units` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `unit` varchar(10) NOT NULL,
  `factor_num` int(10) unsigned NOT NULL,
  `factor_den` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_units_product_id_unit_unique` (`product_id`,`unit`),
  CONSTRAINT `product_units_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `stock_movements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `warehouse_id` bigint(20) unsigned NOT NULL,
  `qty` bigint(20) NOT NULL,
  `type` varchar(20) NOT NULL,
  `moved_at` datetime NOT NULL,
  `document_type` varchar(255) DEFAULT NULL,
  `document_id` bigint(20) unsigned DEFAULT NULL,
  `transfer_group` char(36) DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `legacy_key` varchar(40) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `stock_movements_legacy_key_unique` (`legacy_key`),
  KEY `stock_movements_warehouse_id_foreign` (`warehouse_id`),
  KEY `stock_movements_document_type_document_id_index` (`document_type`,`document_id`),
  KEY `stock_movements_user_id_foreign` (`user_id`),
  KEY `stock_movements_product_id_warehouse_id_moved_at_index` (`product_id`,`warehouse_id`,`moved_at`),
  KEY `stock_movements_moved_at_index` (`moved_at`),
  KEY `stock_movements_transfer_group_index` (`transfer_group`),
  CONSTRAINT `stock_movements_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `stock_movements_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `stock_movements_warehouse_id_foreign` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(20) NOT NULL,
  `client_uuid` char(36) NOT NULL,
  `account_id` bigint(20) unsigned NOT NULL,
  `salesperson_id` bigint(20) unsigned DEFAULT NULL,
  `warehouse_id` bigint(20) unsigned NOT NULL,
  `order_date` date NOT NULL,
  `status` varchar(20) NOT NULL,
  `general_discount_type` varchar(6) DEFAULT NULL,
  `general_discount_value` decimal(12,2) NOT NULL DEFAULT 0.00,
  `general_discount_applied` bigint(20) NOT NULL DEFAULT 0,
  `total` bigint(20) NOT NULL DEFAULT 0,
  `approval_reason` varchar(255) DEFAULT NULL,
  `approved_by` bigint(20) unsigned DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `source` varchar(10) NOT NULL DEFAULT 'web',
  `note` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `orders_number_unique` (`number`),
  UNIQUE KEY `orders_client_uuid_unique` (`client_uuid`),
  KEY `orders_account_id_foreign` (`account_id`),
  KEY `orders_salesperson_id_foreign` (`salesperson_id`),
  KEY `orders_warehouse_id_foreign` (`warehouse_id`),
  KEY `orders_approved_by_foreign` (`approved_by`),
  KEY `orders_status_index` (`status`),
  CONSTRAINT `orders_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`),
  CONSTRAINT `orders_approved_by_foreign` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `orders_salesperson_id_foreign` FOREIGN KEY (`salesperson_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `orders_warehouse_id_foreign` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_lines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `unit` varchar(10) NOT NULL,
  `qty` bigint(20) NOT NULL,
  `base_qty` bigint(20) NOT NULL,
  `unit_price` bigint(20) NOT NULL,
  `discount_bp` smallint(5) unsigned NOT NULL DEFAULT 0,
  `vat_rate` tinyint(3) unsigned NOT NULL,
  `shipped_base_qty` bigint(20) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `order_lines_order_id_foreign` (`order_id`),
  KEY `order_lines_product_id_foreign` (`product_id`),
  CONSTRAINT `order_lines_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_lines_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(16) NOT NULL,
  `uuid` char(36) NOT NULL,
  `direction` varchar(8) NOT NULL DEFAULT 'sales',
  `account_id` bigint(20) unsigned NOT NULL,
  `issue_date` date NOT NULL,
  `due_date` date NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'TRY',
  `fx_rate` decimal(12,6) DEFAULT NULL,
  `gross_total` bigint(20) NOT NULL,
  `line_discount_total` bigint(20) NOT NULL,
  `general_discount_total` bigint(20) NOT NULL,
  `tax_base_total` bigint(20) NOT NULL,
  `vat_total` bigint(20) NOT NULL,
  `grand_total` bigint(20) NOT NULL,
  `vat_breakdown` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`vat_breakdown`)),
  `status` varchar(12) NOT NULL DEFAULT 'issued',
  `return_of_id` bigint(20) unsigned DEFAULT NULL,
  `return_reason` varchar(255) DEFAULT NULL,
  `return_document_type` varchar(20) DEFAULT NULL,
  `return_document_no` varchar(50) DEFAULT NULL,
  `supplier_document_no` varchar(50) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `invoices_number_unique` (`number`),
  UNIQUE KEY `invoices_uuid_unique` (`uuid`),
  KEY `invoices_account_id_foreign` (`account_id`),
  KEY `invoices_user_id_foreign` (`user_id`),
  CONSTRAINT `invoices_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`),
  CONSTRAINT `invoices_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dispatches` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(20) NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `warehouse_id` bigint(20) unsigned NOT NULL,
  `dispatched_at` datetime NOT NULL,
  `invoice_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dispatches_number_unique` (`number`),
  KEY `dispatches_order_id_foreign` (`order_id`),
  KEY `dispatches_warehouse_id_foreign` (`warehouse_id`),
  KEY `dispatches_user_id_foreign` (`user_id`),
  CONSTRAINT `dispatches_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`),
  CONSTRAINT `dispatches_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `dispatches_warehouse_id_foreign` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dispatch_lines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `dispatch_id` bigint(20) unsigned NOT NULL,
  `order_line_id` bigint(20) unsigned NOT NULL,
  `base_qty` bigint(20) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `dispatch_lines_dispatch_id_foreign` (`dispatch_id`),
  KEY `dispatch_lines_order_line_id_foreign` (`order_line_id`),
  CONSTRAINT `dispatch_lines_dispatch_id_foreign` FOREIGN KEY (`dispatch_id`) REFERENCES `dispatches` (`id`) ON DELETE CASCADE,
  CONSTRAINT `dispatch_lines_order_line_id_foreign` FOREIGN KEY (`order_line_id`) REFERENCES `order_lines` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoice_lines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `dispatch_line_id` bigint(20) unsigned DEFAULT NULL,
  `unit` varchar(10) NOT NULL,
  `qty` bigint(20) NOT NULL,
  `unit_price` bigint(20) NOT NULL,
  `discount_bp` smallint(5) unsigned NOT NULL,
  `vat_rate` tinyint(3) unsigned NOT NULL,
  `gross` bigint(20) NOT NULL,
  `line_discount` bigint(20) NOT NULL,
  `general_discount_share` bigint(20) NOT NULL,
  `tax_base` bigint(20) NOT NULL,
  `vat` bigint(20) NOT NULL,
  `unit_cost` bigint(20) DEFAULT NULL,
  `return_of_line_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `invoice_lines_return_of_line_id_index` (`return_of_line_id`),
  KEY `invoice_lines_invoice_id_foreign` (`invoice_id`),
  KEY `invoice_lines_product_id_foreign` (`product_id`),
  CONSTRAINT `invoice_lines_invoice_id_foreign` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `invoice_lines_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(20) NOT NULL,
  `account_id` bigint(20) unsigned NOT NULL,
  `direction` varchar(8) NOT NULL DEFAULT 'in',
  `method` varchar(10) NOT NULL,
  `date` date NOT NULL,
  `amount` bigint(20) NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'TRY',
  `fx_amount` bigint(20) DEFAULT NULL,
  `fx_rate` decimal(12,6) DEFAULT NULL,
  `cheque_due_date` date DEFAULT NULL,
  `cheque_bank` varchar(255) DEFAULT NULL,
  `cheque_number` varchar(255) DEFAULT NULL,
  `cheque_status` varchar(12) DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `client_uuid` char(36) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payments_number_unique` (`number`),
  UNIQUE KEY `payments_client_uuid_unique` (`client_uuid`),
  KEY `payments_account_id_foreign` (`account_id`),
  KEY `payments_user_id_foreign` (`user_id`),
  KEY `payments_cheque_due_date_index` (`cheque_due_date`),
  CONSTRAINT `payments_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`),
  CONSTRAINT `payments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `account_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `account_id` bigint(20) unsigned NOT NULL,
  `date` date NOT NULL,
  `due_date` date NOT NULL,
  `type` varchar(30) NOT NULL,
  `document_type` varchar(255) DEFAULT NULL,
  `document_id` bigint(20) unsigned DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `debit` bigint(20) NOT NULL DEFAULT 0,
  `credit` bigint(20) NOT NULL DEFAULT 0,
  `currency` char(3) NOT NULL DEFAULT 'TRY',
  `fx_amount` bigint(20) DEFAULT NULL,
  `fx_rate` decimal(12,6) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `legacy_key` varchar(40) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `account_transactions_legacy_key_unique` (`legacy_key`),
  KEY `account_transactions_document_type_document_id_index` (`document_type`,`document_id`),
  KEY `account_transactions_user_id_foreign` (`user_id`),
  KEY `account_transactions_account_id_date_index` (`account_id`,`date`),
  KEY `account_transactions_date_index` (`date`),
  KEY `account_transactions_due_date_index` (`due_date`),
  CONSTRAINT `account_transactions_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`),
  CONSTRAINT `account_transactions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sequences` (
  `name` varchar(30) NOT NULL,
  `year` smallint(5) unsigned NOT NULL,
  `value` bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`name`,`year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `exchange_rates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL,
  `currency` char(3) NOT NULL,
  `buying` decimal(12,6) NOT NULL,
  `selling` decimal(12,6) NOT NULL,
  `source` varchar(20) NOT NULL DEFAULT 'TCMB',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `exchange_rates_date_currency_unique` (`date`,`currency`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `import_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `file_name` varchar(255) NOT NULL,
  `file_sha1` varchar(40) NOT NULL,
  `summary` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`summary`)),
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `import_runs_user_id_foreign` (`user_id`),
  CONSTRAINT `import_runs_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `import_row_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `import_run_id` bigint(20) unsigned NOT NULL,
  `sheet` varchar(20) NOT NULL,
  `excel_row` int(10) unsigned NOT NULL,
  `original_code` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `status` varchar(30) NOT NULL,
  `new_code` varchar(255) DEFAULT NULL,
  `corrections` text DEFAULT NULL,
  `warnings` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `import_row_results_import_run_id_foreign` (`import_run_id`),
  KEY `import_row_results_status_index` (`status`),
  CONSTRAINT `import_row_results_import_run_id_foreign` FOREIGN KEY (`import_run_id`) REFERENCES `import_runs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `password_resets_token_hash_unique` (`token_hash`),
  KEY `password_resets_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `event` varchar(20) NOT NULL,
  `auditable_type` varchar(255) NOT NULL,
  `auditable_id` bigint(20) unsigned DEFAULT NULL,
  `old_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`old_values`)),
  `new_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`new_values`)),
  `ip` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `audit_logs_user_id_foreign` (`user_id`),
  KEY `audit_logs_auditable_type_auditable_id_index` (`auditable_type`,`auditable_id`),
  KEY `audit_logs_created_at_index` (`created_at`),
  CONSTRAINT `audit_logs_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `demo_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `company` varchar(255) NOT NULL,
  `phone` varchar(30) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `city` varchar(50) NOT NULL,
  `field_sales` varchar(10) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `utm_source` varchar(100) DEFAULT NULL,
  `utm_medium` varchar(100) DEFAULT NULL,
  `utm_campaign` varchar(150) DEFAULT NULL,
  `utm_term` varchar(150) DEFAULT NULL,
  `gclid` varchar(255) DEFAULT NULL,
  `fbclid` varchar(255) DEFAULT NULL,
  `landing_page` varchar(255) DEFAULT NULL,
  `kvkk_consent` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'new',
  `ip` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `token` char(64) NOT NULL COMMENT 'SHA-256 özeti; token''ın kendisi saklanmaz',
  `last_used_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `api_tokens_token_unique` (`token`),
  KEY `api_tokens_user_id_index` (`user_id`),
  CONSTRAINT `api_tokens_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
  `key` char(64) NOT NULL,
  `hits` int(10) unsigned NOT NULL,
  `reset_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
