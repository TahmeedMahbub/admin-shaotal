-- =====================================================================================================
-- config_data: storefront configuration owned by the Admin app, read directly by the Storefront.
-- MariaDB 10.6.28 compatible (also runs on MySQL 8). Review, then run MANUALLY on the TESTING database first:
--     mysql -u <user> -p <testing_database> < sql/config_data.sql
-- Do NOT run on production until the testing run has been verified.
--
-- Prerequisites : table admin_users exists and has a row with id = 1 (initial rows use modified_by = 1,
--                 and modified_by is a foreign key to admin_users.id).
-- Repeatable    : CREATE TABLE IF NOT EXISTS + INSERT ... ON DUPLICATE KEY UPDATE `key` = `key`.
--                 Re-running never duplicates a key and never overwrites a value an admin has changed.
-- Rules         : every `data` value is JSON (strings quoted, true/false, null, lists, objects). A row must always
--                 exist for each key: use the documented "off" value to disable a setting, never delete the row.
-- =====================================================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `config_data` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`         VARCHAR(100)    NOT NULL,
  `data`        JSON            NOT NULL,
  `modified_by` BIGINT UNSIGNED NULL,
  `modified_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_config_data_key` (`key`),
  KEY `idx_config_data_modified_by` (`modified_by`),
  CONSTRAINT `fk_config_data_modified_by` FOREIGN KEY (`modified_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_config_data_json` CHECK (JSON_VALID(`data`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `config_data` (`key`, `data`, `modified_by`) VALUES
('shipping_fee_adelaide', '5.00', 1),
('shipping_fee_australia', '12.00', 1),
('free_shipping_threshold', '299.00', 1),
('pickup_enabled', 'true', 1),
('pickup_location', '{"label":"Free Pickup – West Croydon","suburb":"West Croydon","state":"SA","postcode":"5008","details":null}', 1),
('payment_methods', '["card","cod"]', 1),
('online_payment_discount_percent', '2', 1),
('online_payment_deposit_percent', '30', 1),
('online_payment_balance_terms', '"The remaining :balance is payable later and is never charged automatically."', 1),
('gift_wrap_base_fee', '1.99', 1),
('gift_wrap_base_items', '2', 1),
('gift_wrap_extra_fee', '1.00', 1),
('customer_cancellable_statuses', '["pending"]', 1),
('returns_enabled', 'false', 1),
('returns_window_days', 'null', 1),
('return_reasons', '["Damaged or faulty","Wrong item received","Item not as described","Other"]', 1),
('approved_info_pages', '[]', 1),
('contact_details', '{"email":null,"phone":null,"hours":null}', 1),
('delivery_copy', '{"announcement":"Delivery across Australia · Free shipping on orders of :free_over or more","checkout_subtitle":"Secure checkout with delivery within Australia.","checkout_promise":"Secure checkout · Delivery within Australia","estimate":null,"dispatch_status":"In Stock","timeframe_title":"Delivery Within Australia","timeframe":"We currently deliver to addresses within Australia only. You can follow your order’s progress in My Orders.","rates_title":"Shipping Rates","rates":"Adelaide delivery :adelaide, rest of Australia :flat, free pickup from West Croydon. Free delivery on orders of :free_over or more.","returns_title":"Returns","returns_text":"Our returns policy is being finalised. If there is a problem with your order, please contact us."}', 1)
ON DUPLICATE KEY UPDATE `key` = `key`;
