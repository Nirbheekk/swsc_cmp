-- =====================================================================
-- SWSC Complaint Portal - Migration 007: Normalize complaints.category_id
-- Nullability (NOT NULL) and Foreign Key (ON DELETE RESTRICT)
--
-- Canonical Policy Decision:
--   Every institutional complaint MUST belong to a valid category, and
--   deleting a category referenced by existing complaints MUST be blocked
--   (ON DELETE RESTRICT) to preserve reporting and governance integrity.
--   This aligns upgraded legacy databases with fresh database.sql installs.
--
-- Safety Guarantees:
--   - Forward-only, idempotent, compatible with MariaDB 10.4+/11.4/11.8 & MySQL 8+.
--   - Validates existing data BEFORE any DDL change: aborts cleanly with an
--     explicit error if any complaint has NULL or orphaned category_id (never
--     deletes complaints or silently alters category associations).
--   - Dynamically inspects actual FK constraint name via single-table
--     information_schema.REFERENTIAL_CONSTRAINTS (never hardcodes constraint names).
--   - Pure no-op if complaints.category_id is already NOT NULL with ON DELETE RESTRICT.
--
-- Backup before applying:
--   mariadb-dump -u <MIGRATOR_USER> -p --single-transaction swsc_cmp_db > swsc_cmp_pre007_backup.sql
--
-- Rollback (only if you intentionally need to revert to legacy SET NULL):
--   1. Preferred: restore swsc_cmp_pre007_backup.sql
--   2. Manual DDL:
--      Inspect constraint name via:
--        SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
--        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' AND REFERENCED_TABLE_NAME = 'categories';
--      Drop that constraint, MODIFY COLUMN category_id INT DEFAULT NULL, and re-add ON DELETE SET NULL.
-- =====================================================================

-- 1. Validate existing data BEFORE any schema modification
SET @bad_cat_count := (
    SELECT COUNT(*)
    FROM complaints c
    LEFT JOIN categories cat ON c.category_id = cat.category_id
    WHERE c.category_id IS NULL OR cat.category_id IS NULL
);

SET @sql_007_validate := IF(
    @bad_cat_count > 0,
    'SELECT * FROM `MIGRATION_007_ABORTED_NULL_OR_ORPHANED_CATEGORY_ID_IN_COMPLAINTS`',
    'SELECT 1'
);
PREPARE stmt_007_val FROM @sql_007_validate;
EXECUTE stmt_007_val;
DEALLOCATE PREPARE stmt_007_val;

-- 2. Inspect current category_id nullability and FK metadata (single-table lookups)
SET @cat_is_nullable := (
    SELECT IS_NULLABLE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);

SET @cat_fk_name := (
    SELECT CONSTRAINT_NAME
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND REFERENCED_TABLE_NAME = 'categories'
    LIMIT 1
);

SET @cat_fk_rule := (
    SELECT DELETE_RULE
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND REFERENCED_TABLE_NAME = 'categories'
    LIMIT 1
);

-- Need to replace FK if one exists with non-RESTRICT delete rule (e.g., SET NULL or CASCADE)
SET @need_drop_cat_fk := (@cat_fk_name IS NOT NULL AND @cat_fk_rule <> 'RESTRICT');
-- Need to add RESTRICT FK if no FK exists at all OR we just dropped a non-RESTRICT FK
SET @need_add_cat_fk := (@cat_fk_name IS NULL OR @need_drop_cat_fk);
-- Need to alter column to NOT NULL if currently nullable
SET @need_not_null := (UPPER(COALESCE(@cat_is_nullable, 'YES')) = 'YES');

-- 3. Drop non-RESTRICT category FK first (required before making a SET NULL column NOT NULL)
SET @sql_007_drop := IF(
    @need_drop_cat_fk,
    CONCAT('ALTER TABLE complaints DROP FOREIGN KEY `', REPLACE(@cat_fk_name, '`', '``'), '`'),
    'SELECT 1'
);
PREPARE stmt_007_drop FROM @sql_007_drop;
EXECUTE stmt_007_drop;
DEALLOCATE PREPARE stmt_007_drop;

-- 4. Enforce complaints.category_id INT NOT NULL if currently nullable
SET @sql_007_notnull := IF(
    @need_not_null,
    'ALTER TABLE complaints MODIFY COLUMN category_id INT NOT NULL',
    'SELECT 1'
);
PREPARE stmt_007_notnull FROM @sql_007_notnull;
EXECUTE stmt_007_notnull;
DEALLOCATE PREPARE stmt_007_notnull;

-- 5. Add ON DELETE RESTRICT foreign key if missing or replaced
SET @sql_007_add := IF(
    @need_add_cat_fk,
    'ALTER TABLE complaints ADD CONSTRAINT fk_complaints_category_restrict FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE stmt_007_add FROM @sql_007_add;
EXECUTE stmt_007_add;
DEALLOCATE PREPARE stmt_007_add;
