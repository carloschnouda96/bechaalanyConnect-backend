-- Run on the STAGING database only, right after restoring a production backup into it.
-- It makes the copy safe: no real customer can be emailed, no reseller webhook can fire,
-- no production login token or queued job carries over.
--
--   mysql -u STAGING_DBUSER -p STAGING_DBNAME < database/staging/scrub-production-copy.sql
--
-- Safety net: refuses to run unless the current database name contains "staging".

DELIMITER //
DROP PROCEDURE IF EXISTS bc_scrub_guard //
CREATE PROCEDURE bc_scrub_guard()
BEGIN
  IF DATABASE() NOT LIKE '%staging%' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Refusing: database name does not contain "staging".';
  END IF;
END //
DELIMITER ;
CALL bc_scrub_guard();
DROP PROCEDURE bc_scrub_guard;

SET FOREIGN_KEY_CHECKS = 0;

-- Nothing queued in production may run here.
TRUNCATE TABLE jobs;
TRUNCATE TABLE failed_jobs;
TRUNCATE TABLE job_batches;

-- No production login, reseller webhook or reseller key carries over.
TRUNCATE TABLE personal_access_tokens;
TRUNCATE TABLE api_webhooks;
UPDATE api_keys SET revoked_at = NOW() WHERE revoked_at IS NULL;

-- Customers: an address nobody receives, no recovery state, no phone.
UPDATE users SET
  email = CONCAT('user', id, '@staging.invalid'),
  phone_number = NULL,
  google_id = NULL,
  password_reset_token = NULL,
  verification_token = NULL,
  account_verification_code = NULL;

-- Contact-form senders.
UPDATE contact_form_request SET email = CONCAT('contact', id, '@staging.invalid'), phone = NULL;

-- Where the site sends admin notifications: point it at nobody.
UPDATE fixed_settings SET admin_email = 'admin@staging.invalid';

-- Customer phone numbers on orders (needed only by suppliers, which are off here).
UPDATE orders SET recipient_phone_number = CONCAT('03', LPAD(id % 1000000, 6, '0')) WHERE recipient_phone_number IS NOT NULL;

-- Request logs may hold production URLs and payloads.
TRUNCATE TABLE http_logs;

SET FOREIGN_KEY_CHECKS = 1;

SELECT 'scrub done' AS result,
       (SELECT COUNT(*) FROM users WHERE email NOT LIKE '%@staging.invalid') AS real_emails_left,
       (SELECT COUNT(*) FROM api_webhooks) AS webhooks_left,
       (SELECT COUNT(*) FROM jobs) AS jobs_left;
