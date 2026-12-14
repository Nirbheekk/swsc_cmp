-- =====================================================================
-- SWSC Complaint Portal - Migration 004: Replace complaints.user_id
-- ON DELETE CASCADE foreign key with ON DELETE SET NULL safely.
--
-- Forward-only, idempotent migration compatible with MariaDB 10.4+ / MySQL 8+.
-- Preserves all existing complaints, categories, and status-history rows.
-- If the database already uses ON DELETE SET NULL on complaints.user_id,
-- the existing foreign key constraint is left untouched.
--
-- Rollback (only if you intentionally need to restore CASCADE):
--   1. Preferred: restore pre-migration SQL backup.
--   2. Manual DDL (requires no NULL user_id rows):
--      ALTER TABLE complaints DROP FOREIGN KEY fk_complaints_user_set_null;
--      ALTER TABLE complaints MODIFY COLUMN user_id INT NOT NULL;
--      ALTER TABLE complaints ADD CONSTRAINT complaints_ibfk_1
--        FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE;
-- =====================================================================

-- Inspect existing FK referencing users on complaints using single-table metadata lookup
SET @old_user_fk := (
    SELECT CONSTRAINT_NAME
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND REFERENCED_TABLE_NAME = 'users'
      AND DELETE_RULE <> 'SET NULL'
    LIMIT 1
);

-- 1. Drop non-SET-NULL FK if and only if one exists
SET @sql_drop_fk := IF(
    @old_user_fk IS NOT NULL,
    CONCAT('ALTER TABLE complaints DROP FOREIGN KEY `', REPLACE(@old_user_fk, '`', '``'), '`'),
    'SELECT 1'
);
PREPARE stmt_004_drop FROM @sql_drop_fk;
EXECUTE stmt_004_drop;
DEALLOCATE PREPARE stmt_004_drop;

-- 2. Ensure complaints.user_id is nullable when migrating from CASCADE
SET @sql_nullable := IF(
    @old_user_fk IS NOT NULL,
    'ALTER TABLE complaints MODIFY COLUMN user_id INT DEFAULT NULL',
    'SELECT 1'
);
PREPARE stmt_004_null FROM @sql_nullable;
EXECUTE stmt_004_null;
DEALLOCATE PREPARE stmt_004_null;

-- 3. Add ON DELETE SET NULL FK if the old constraint was dropped
SET @sql_add_fk := IF(
    @old_user_fk IS NOT NULL,
    'ALTER TABLE complaints ADD CONSTRAINT fk_complaints_user_set_null FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt_004_add FROM @sql_add_fk;
EXECUTE stmt_004_add;
DEALLOCATE PREPARE stmt_004_add;
