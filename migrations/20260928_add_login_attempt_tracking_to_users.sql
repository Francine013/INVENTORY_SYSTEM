-- ---------------------------------------------------------------------------
-- Login attempt tracking
--
-- Adds the two columns the temporary lockout needs on top of the existing
-- `Login_Attempts` counter (which already counts down 3 -> 0 per failed login).
--
--   Login_Locked_Until  expiry of a *temporary* lockout. It is written only when
--                       an ADMIN spends the last of the 3 attempts, because an
--                       admin lock lifts itself once this moment has passed. A
--                       spent Login_Attempts with this column NULL is a
--                       CASHIER / INVENTORY_STAFF lockout, which never expires
--                       on its own and is cleared by an admin reset from
--                       users.php (User Management).
--   Last_Failed_Login   timestamp of the most recent failed attempt, kept for
--                       traceability alongside the audit log rows. It is not
--                       cleared by a successful login.
--
-- Safe to run more than once: each column is only added when it is missing, so
-- a second run is a no-op. (MySQL has no `ADD COLUMN IF NOT EXISTS`, hence the
-- information_schema check; the application does the same check in
-- includes/login_guard.php, so running this file is optional.)
-- ---------------------------------------------------------------------------

SET @sql := IF(
  EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME   = 'users'
       AND COLUMN_NAME  = 'Login_Locked_Until'
  ),
  'SELECT ''Login_Locked_Until already exists'' AS info',
  'ALTER TABLE `users` ADD COLUMN `Login_Locked_Until` DATETIME NULL DEFAULT NULL'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(
  EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME   = 'users'
       AND COLUMN_NAME  = 'Last_Failed_Login'
  ),
  'SELECT ''Last_Failed_Login already exists'' AS info',
  'ALTER TABLE `users` ADD COLUMN `Last_Failed_Login` DATETIME NULL DEFAULT NULL'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
