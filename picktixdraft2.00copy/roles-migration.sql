-- PickTix: user roles (customer / staff / admin). Run this ONCE in phpMyAdmin (SQL tab) on the picktix database.
-- It is safe to run again: every step checks first.
USE picktix;

-- 1) One role per account. Everybody who signs up on the customer site is a 'customer' by default.
ALTER TABLE users ADD COLUMN IF NOT EXISTS role ENUM('customer','staff','admin') NOT NULL DEFAULT 'customer';

-- 2) Columns the PHP code already reads/writes (does nothing if you already have them).
ALTER TABLE users        ADD COLUMN IF NOT EXISTS last_login  DATETIME NULL;
ALTER TABLE reservations ADD COLUMN IF NOT EXISTS showtime_id INT UNSIGNED NULL;

-- 3) Carry over the old admin flag, if your table still has an is_admin column.
DROP PROCEDURE IF EXISTS picktix_migrate_roles;
DELIMITER $$
CREATE PROCEDURE picktix_migrate_roles()
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_admin') THEN
    UPDATE users SET role = 'admin' WHERE is_admin = 1;
  END IF;
END$$
DELIMITER ;
CALL picktix_migrate_roles();
DROP PROCEDURE picktix_migrate_roles;

-- 4) Your existing admin account keeps working.
UPDATE users SET role = 'admin' WHERE email = 'admin@picktix.local';

-- 5) To create a staff account: sign up on the customer site first, then promote it (change the email):
-- UPDATE users SET role = 'staff' WHERE email = 'staff@picktix.local';
-- To change someone back to a normal customer:
-- UPDATE users SET role = 'customer' WHERE email = 'someone@example.com';