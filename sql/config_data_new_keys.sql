-- =====================================================================================================
-- config_data: 22 additional storefront keys (source of truth: docs/config-data-audit.md, 14 Nov 2026).
-- MariaDB 10.6.28 compatible (also runs on MySQL 8). Review, edit the 3 image URLs below, then run MANUALLY on the
-- TESTING database only:
--     mysql -u <user> -p --default-character-set=utf8mb4 <testing_database> < sql/config_data_new_keys.sql
-- NOT executed by Claude. Do not run on production until the testing run has been verified.
--
-- Prerequisites : sql/config_data.sql has been applied (the 19 existing rows stay untouched: this file never
--                 updates or deletes any row), and admin_users has a row with id = 1 (modified_by = 1).
-- Repeatable    : every INSERT ends with ON DUPLICATE KEY UPDATE `key` = `key`. Re-running never duplicates a key and
--                 never overwrites a value an admin has changed. To change a value afterwards, use the Admin screen.
-- Contents      : A) 3 image URLs you must supply (header_logo, footer_logo, seo_default_share_image)
--                 B) 18 rows copied exactly from the audit's "Complete key list"
--                 C) social_links, built from the existing site_settings values (data migration)
--                 D) verification queries (read-only)
-- =====================================================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------------------------------
-- A) IMAGE URLS: MANUAL REPLACEMENT REQUIRED
--    The audit only gives placeholders (https://res.cloudinary.com/<cloud>/...). No logo or share image has been
--    uploaded to Cloudinary yet, so no real URL exists and none is invented here.
--    1. Upload the files (header logo 365x66 PNG/JPG, footer logo, 1200x630 share image) to Cloudinary.
--    2. Replace each REPLACE_ME value below with the full https URL ending in .png / .jpg / .jpeg.
--    A row whose URL is still REPLACE_ME, not https, or not PNG/JPG is SKIPPED (not inserted), so a placeholder can
--    never reach the database. Verification query D1 lists any key that is still missing.
--    Fixed values from the audit: header_logo / footer_logo are 365 x 66 (the real storefront logo.png is 365x66).
--    footer_logo may be JSON null instead of an object (hides the footer logo): after running, set it to null in the
--    Admin screen, or replace the footer_logo statement below with VALUES ('footer_logo', 'null', 1).
-- -----------------------------------------------------------------------------------------------------
SET @header_logo_url = 'REPLACE_ME https://res.cloudinary.com/<cloud>/image/upload/<path>/logo.png';
SET @footer_logo_url = 'REPLACE_ME https://res.cloudinary.com/<cloud>/image/upload/<path>/logo-footer.png';
SET @share_image_url = 'REPLACE_ME https://res.cloudinary.com/<cloud>/image/upload/<path>/share.jpg';

INSERT INTO `config_data` (`key`, `data`, `modified_by`)
SELECT 'header_logo', JSON_OBJECT('url', @header_logo_url, 'width', 365, 'height', 66), 1 FROM DUAL
WHERE @header_logo_url LIKE 'https://%' AND @header_logo_url NOT LIKE '%REPLACE_ME%' AND (LOWER(@header_logo_url) LIKE '%.png' OR LOWER(@header_logo_url) LIKE '%.jpg' OR LOWER(@header_logo_url) LIKE '%.jpeg')
ON DUPLICATE KEY UPDATE `key` = `key`;

INSERT INTO `config_data` (`key`, `data`, `modified_by`)
SELECT 'footer_logo', JSON_OBJECT('url', @footer_logo_url, 'width', 365, 'height', 66), 1 FROM DUAL
WHERE @footer_logo_url LIKE 'https://%' AND @footer_logo_url NOT LIKE '%REPLACE_ME%' AND (LOWER(@footer_logo_url) LIKE '%.png' OR LOWER(@footer_logo_url) LIKE '%.jpg' OR LOWER(@footer_logo_url) LIKE '%.jpeg')
ON DUPLICATE KEY UPDATE `key` = `key`;

INSERT INTO `config_data` (`key`, `data`, `modified_by`)
SELECT 'seo_default_share_image', JSON_QUOTE(@share_image_url), 1 FROM DUAL
WHERE @share_image_url LIKE 'https://%' AND @share_image_url NOT LIKE '%REPLACE_ME%' AND (LOWER(@share_image_url) LIKE '%.png' OR LOWER(@share_image_url) LIKE '%.jpg' OR LOWER(@share_image_url) LIKE '%.jpeg')
ON DUPLICATE KEY UPDATE `key` = `key`;

-- -----------------------------------------------------------------------------------------------------
-- B) 18 keys with the exact example values from the audit (text, links, copy). Review the wording before running.
--    Notes from the audit: home_launch_offer is enabled=false (its date has passed and the 25% discount is not
--    implemented); footer_payment_badges is ["Cash on Delivery"] because card payments are off until Stripe is ready;
--    the audit's placeholders (:year, :brand, :deposit, :balance, ...) are kept as-is for the storefront to fill in.
-- -----------------------------------------------------------------------------------------------------
INSERT INTO `config_data` (`key`, `data`, `modified_by`) VALUES
('footer_logo_link', '"/"', 1),
('header_nav_extra_links', '{"start":[{"label":"New Arrivals","href":"/products?sort=newest"}],"end":[{"label":"Bulk Orders","href":"/bulk-order"}]}', 1),
('search_placeholder', '"Search fashion, home decor, jute, handicrafts..."', 1),
('footer_description', '"An Australian ecommerce brand offering thoughtfully curated lifestyle pieces — from fashion and handcrafted decor to natural jute items and gifts."', 1),
('footer_shop_column', '{"heading":"Shop","links_before":[{"label":"All Products","href":"/products"},{"label":"New Arrivals","href":"/products?sort=newest"}],"links_after":[{"label":"Pre-order","href":"/products?category=preorder"}]}', 1),
('footer_link_columns', '[{"heading":"Customer Care","links":[{"label":"My Account","href":"/account"},{"label":"Contact Us","href":"/contact"},{"label":"Shipping","href":"/shipping"},{"label":"Payments & Pre-orders","href":"/payments"},{"label":"Returns","href":"/returns"},{"label":"Request Product Sourcing","href":"/request"},{"label":"Bulk & Corporate Orders","href":"/bulk-order"}]},{"heading":"About","links":[{"label":"Terms of Sale","href":"/terms"},{"label":"Privacy","href":"/privacy"}]}]', 1),
('footer_copyright', '"© :year :brand. Curated artisan goods for Australia."', 1),
('footer_payment_badges', '["Cash on Delivery"]', 1),
('home_launch_offer', '{"enabled":false,"badge":"INAUGURAL OFFER · 25% OFF","title":"Celebrate Our Launch","description":"Enjoy 25% off selected introductory ranges. Applied automatically at checkout.","cta_label":"Shop Curated Range →","cta_link":"#products-section","ends_at":"2026-10-15T23:59:59+10:00","expired_message":"Launch offer has concluded. Explore our full permanent collection below."}', 1),
('home_popular_section', '{"title":"Popular Right Now","description":"A selection of pieces we''re excited to bring to Australia.","link_label":"Show All →","link_url":"/products"}', 1),
('home_categories_section', '{"title":"Shop by Category","description":"Explore fashion, home & living, natural jute, handcrafted pieces and thoughtful gifts.","link_label":"View All Products →","link_url":"/products"}', 1),
('home_sourcing_card', '{"kicker":"LOOKING FOR SOMETHING UNIQUE?","title":"Request Custom Sourcing","text":"Have a custom piece or unlisted item in mind? Tell us what you''re looking for and we’ll source it.","cta_label":"Make a Request","cta_link":"/request"}', 1),
('home_bulk_card', '{"kicker":"VOLUME & EVENTS","title":"Bulk & Corporate Orders","text":"Planning a wedding, corporate gift set, or retail order? Request special volume pricing & custom variants.","cta_label":"Request Bulk Order","cta_link":"/bulk-order"}', 1),
('home_newsletter', '{"kicker":"STAY IN THE LOOP","title":"Stay in the Loop","text":"Be the first to know about new arrivals, special offers and upcoming collections.","button_label":"Join the List"}', 1),
('product_badge_labels', '{"new":"NEW","launch":"LAUNCH OFFER","lowstock":"LOW STOCK","preorder":"PRE-ORDER"}', 1),
('payment_option_copy', '{"card":{"label":"Credit or Debit Card","title":"Online Payment","desc":"Pay just :deposit now to pre-book your order.","note":"Secure payment via Credit / Debit Card. Remaining :balance payable later.","desc_mobile":"Pay :deposit now to pre-book.","note_mobile":"Pay the remaining :balance later by card."},"cod":{"label":"Cash on Delivery","title":"Cash on Delivery","desc_delivery":"Pay the full amount when your order arrives.","desc_pickup":"Pay the full amount when you collect your order.","note":"No advance payment required."}}', 1),
('request_response_times', '{"sourcing":"24–48 hours","bulk":"24 hours"}', 1),
('page_meta', '{"home":{"title":"Shaotal - Crafted for YOU","description":"Discover thoughtfully selected fashion, home decor, natural jute, handcrafted pieces and gifts curated for Australian living."},"products":{"title":"All Products","description":""},"product":{"title":"Product Details","description":"Handcrafted fashion, home decor, natural jute products and artisan pieces curated for Australia."},"checkout":{"title":"Checkout","description":"Fast and secure Australian checkout. Complete your artisan-crafted order with delivery nationwide."},"account":{"title":"My Account","description":"Manage your Shaotal profile, orders, wishlist, saved bag and sourcing requests."},"request":{"title":"Request Product Sourcing","description":"Have a unique handcrafted product in mind? Tell us what you are after and Shaotal will source it and deliver it to your door."},"bulk_order":{"title":"Bulk & Corporate Orders","description":"Request bulk volume pricing, corporate gift sets, wedding favours and custom product orders from Shaotal."},"verify_email":{"title":"Verify your email","description":"Confirm your email address to finish creating your Shaotal account."},"contact":{"title":"Contact Us","description":"Send a message to the Shaotal team about an order, a product or a request."},"shipping":{"title":"Shipping","description":"Where Shaotal delivers, shipping costs and how to follow your order."},"returns":{"title":"Returns","description":"What to do if something is not right with your Shaotal order."},"payments":{"title":"Payments & Pre-orders","description":"How paying for a Shaotal order works: cash on delivery, the online payment deposit and pre-orders."},"terms":{"title":"Terms of Sale","description":"How buying from Shaotal works: accounts, prices, payment and orders."},"privacy":{"title":"Privacy","description":"What personal information the Shaotal website collects and how it is used."}}', 1)
ON DUPLICATE KEY UPDATE `key` = `key`;

-- -----------------------------------------------------------------------------------------------------
-- C) social_links: data migration from site_settings (single source of truth afterwards)
--    Actual schema: site_settings(setting_key VARCHAR UNIQUE, setting_value JSON) holding JSON strings, e.g.
--    social_facebook = "https://www.facebook.com/...". The Admin has no screen that writes these three rows, and the
--    storefront reads them in App\Models\Storefront::build().
--    Each URL is copied as it is today; a missing row, JSON null, non-string or blank value becomes JSON null (hides
--    that icon). Nothing is invented and nothing in site_settings is changed or deleted.
--    After this runs, config_data.social_links is the only source. The old site_settings rows are NOT deleted; they
--    simply stop being used once the storefront release that reads StoreConfig 'social_links' replaces the
--    site_settings read in Storefront::build() (social_facebook / social_instagram / social_tiktok are dropped from
--    Catalog::settings() there). The three old rows can be removed later, manually, once that release is live.
-- -----------------------------------------------------------------------------------------------------
INSERT INTO `config_data` (`key`, `data`, `modified_by`)
SELECT 'social_links', JSON_OBJECT(
  'facebook',  (SELECT CASE WHEN JSON_TYPE(s.setting_value) = 'STRING' AND TRIM(JSON_UNQUOTE(s.setting_value)) <> '' THEN TRIM(JSON_UNQUOTE(s.setting_value)) END FROM site_settings s WHERE s.setting_key = 'social_facebook'),
  'instagram', (SELECT CASE WHEN JSON_TYPE(s.setting_value) = 'STRING' AND TRIM(JSON_UNQUOTE(s.setting_value)) <> '' THEN TRIM(JSON_UNQUOTE(s.setting_value)) END FROM site_settings s WHERE s.setting_key = 'social_instagram'),
  'tiktok',    (SELECT CASE WHEN JSON_TYPE(s.setting_value) = 'STRING' AND TRIM(JSON_UNQUOTE(s.setting_value)) <> '' THEN TRIM(JSON_UNQUOTE(s.setting_value)) END FROM site_settings s WHERE s.setting_key = 'social_tiktok')
), 1 FROM DUAL
ON DUPLICATE KEY UPDATE `key` = `key`;

-- -----------------------------------------------------------------------------------------------------
-- D) VERIFICATION (read-only). Expected after a correct run: D1 returns no rows, D2 total = 41, D3 returns no rows,
--    D4 shows the migrated social URLs next to the old site_settings values.
-- -----------------------------------------------------------------------------------------------------
-- D1: any of the 22 keys still missing (e.g. an image URL not replaced yet)
SELECT e.k AS missing_key FROM (
  SELECT 'header_logo' AS k
  UNION ALL SELECT 'footer_logo' AS k
  UNION ALL SELECT 'footer_logo_link' AS k
  UNION ALL SELECT 'header_nav_extra_links' AS k
  UNION ALL SELECT 'search_placeholder' AS k
  UNION ALL SELECT 'seo_default_share_image' AS k
  UNION ALL SELECT 'footer_description' AS k
  UNION ALL SELECT 'social_links' AS k
  UNION ALL SELECT 'footer_shop_column' AS k
  UNION ALL SELECT 'footer_link_columns' AS k
  UNION ALL SELECT 'footer_copyright' AS k
  UNION ALL SELECT 'footer_payment_badges' AS k
  UNION ALL SELECT 'home_launch_offer' AS k
  UNION ALL SELECT 'home_popular_section' AS k
  UNION ALL SELECT 'home_categories_section' AS k
  UNION ALL SELECT 'home_sourcing_card' AS k
  UNION ALL SELECT 'home_bulk_card' AS k
  UNION ALL SELECT 'home_newsletter' AS k
  UNION ALL SELECT 'product_badge_labels' AS k
  UNION ALL SELECT 'payment_option_copy' AS k
  UNION ALL SELECT 'request_response_times' AS k
  UNION ALL SELECT 'page_meta' AS k
) e LEFT JOIN `config_data` c ON c.`key` = e.k WHERE c.id IS NULL;

-- D2: total rows (19 existing + 22 new = 41)
SELECT COUNT(*) AS total_rows, SUM(JSON_VALID(`data`)) AS valid_json_rows FROM `config_data`;

-- D3: any stored value that still contains a placeholder
SELECT `key` FROM `config_data` WHERE `data` LIKE '%REPLACE_ME%' OR `data` LIKE '%<cloud>%';

-- D4: social migration check (new JSON vs old rows)
SELECT (SELECT `data` FROM `config_data` WHERE `key` = 'social_links') AS social_links,
       (SELECT GROUP_CONCAT(CONCAT(setting_key, ' = ', setting_value) SEPARATOR ' | ') FROM site_settings WHERE setting_key LIKE 'social\_%') AS old_site_settings;
