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
-- IMPORTANT — MariaDB / MySQL DDL Implicit Commit Behavior:
--   ALTER TABLE statements in MariaDB/MySQL implicitly commit and CANNOT
--   be rolled back via a SQL transaction. Always take a verified backup
--   before running this migration.
--
-- Partial-Failure Recovery Procedure:
--   1. If execution stops after Step 4 (legacy FK dropped) and before
--      Step 5/6 (NOT NULL + RESTRICT FK added), the table is left in a
--      detectable partial state (nullable category_id, missing category FK).
--   2. Re-running this script safely detects that partial state and
--      completes Steps 5, 6, and 7 (post-execution verification).
--   3. If Step 2 aborts due to NULL/orphaned category_id rows or duplicate
--      category FKs, NO DDL has been executed; reassign/resolve those rows
--      or drop the duplicate FK manually, then re-run this migration.
--   4. Full rollback: restore the pre-007 SQL backup taken before migration.
--
-- Safety Guarantees:
--   - Forward-only, idempotent, compatible with MariaDB 10.4+/11.4/11.8 & MySQL 8+.
--   - Rejects unsupported schema states (missing tables/columns or multiple
--     duplicate category FKs) BEFORE running any DDL.
--   - Validates zero NULL or orphaned category_id rows BEFORE any DDL.
--   - Dynamically discovers actual FK name via single-table
--     information_schema.REFERENTIAL_CONSTRAINTS (no hardcoded FK names).
--   - Pure no-op if complaints.category_id is already NOT NULL + ON DELETE RESTRICT.
--   - Verifies resulting schema (NOT NULL + ON DELETE RESTRICT) after execution.
-- =====================================================================

-- 1. Guard against unsupported schema states BEFORE any DDL
SET @cat_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
);
SET @sql_007_guard_col := IF(
    @cat_col_exists <> 1,
    'SELECT * FROM `MIGRATION_007_UNSUPPORTED_SCHEMA_MISSING_CATEGORY_ID_COLUMN`',
    'SELECT 1'
);
PREPARE stmt_007_gcol FROM @sql_007_guard_col;
EXECUTE stmt_007_gcol;
DEALLOCATE PREPARE stmt_007_gcol;

SET @cat_tbl_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categories'
      AND COLUMN_NAME = 'category_id'
);
SET @sql_007_guard_tbl := IF(
    @cat_tbl_exists <> 1,
    'SELECT * FROM `MIGRATION_007_UNSUPPORTED_SCHEMA_MISSING_CATEGORIES_TABLE`',
    'SELECT 1'
);
PREPARE stmt_007_gtbl FROM @sql_007_guard_tbl;
EXECUTE stmt_007_gtbl;
DEALLOCATE PREPARE stmt_007_gtbl;

SET @cat_fk_count := (
    SELECT COUNT(*)
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND REFERENCED_TABLE_NAME = 'categories'
);
SET @sql_007_guard_dupfk := IF(
    @cat_fk_count > 1,
    'SELECT * FROM `MIGRATION_007_UNSUPPORTED_SCHEMA_MULTIPLE_CATEGORY_FKS`',
    'SELECT 1'
);
PREPARE stmt_007_gfk FROM @sql_007_guard_dupfk;
EXECUTE stmt_007_gfk;
DEALLOCATE PREPARE stmt_007_gfk;

-- 2. Validate existing data BEFORE any schema modification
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

-- 3. Inspect current category_id nullability and FK metadata (single-table lookups)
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

-- Replace FK if one exists with non-RESTRICT delete rule (e.g., SET NULL or CASCADE)
SET @need_drop_cat_fk := (@cat_fk_name IS NOT NULL AND @cat_fk_rule <> 'RESTRICT');
-- Add RESTRICT FK if no FK exists at all OR we just dropped a non-RESTRICT FK
SET @need_add_cat_fk := (@cat_fk_name IS NULL OR @need_drop_cat_fk);
-- Alter column to NOT NULL if currently nullable
SET @need_not_null := (UPPER(COALESCE(@cat_is_nullable, 'YES')) = 'YES');

-- 4. Drop non-RESTRICT category FK first (required before making a SET NULL column NOT NULL)
SET @sql_007_drop := IF(
    @need_drop_cat_fk,
    CONCAT('ALTER TABLE complaints DROP FOREIGN KEY `', REPLACE(@cat_fk_name, '`', '``'), '`'),
    'SELECT 1'
);
PREPARE stmt_007_drop FROM @sql_007_drop;
EXECUTE stmt_007_drop;
DEALLOCATE PREPARE stmt_007_drop;

-- 5. Enforce complaints.category_id INT NOT NULL if currently nullable
SET @sql_007_notnull := IF(
    @need_not_null,
    'ALTER TABLE complaints MODIFY COLUMN category_id INT NOT NULL',
    'SELECT 1'
);
PREPARE stmt_007_notnull FROM @sql_007_notnull;
EXECUTE stmt_007_notnull;
DEALLOCATE PREPARE stmt_007_notnull;

-- 6. Add ON DELETE RESTRICT foreign key if missing or replaced
SET @sql_007_add := IF(
    @need_add_cat_fk,
    'ALTER TABLE complaints ADD CONSTRAINT fk_complaints_category_restrict FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE stmt_007_add FROM @sql_007_add;
EXECUTE stmt_007_add;
DEALLOCATE PREPARE stmt_007_add;

-- 7. Post-execution verification: confirm canonical NOT NULL + ON DELETE RESTRICT state
SET @post_nullable := (
    SELECT IS_NULLABLE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @post_fk_rule := (
    SELECT DELETE_RULE
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND REFERENCED_TABLE_NAME = 'categories'
    LIMIT 1
);
SET @sql_007_postverify := IF(
    UPPER(COALESCE(@post_nullable, 'YES')) <> 'NO' OR UPPER(COALESCE(@post_fk_rule, '')) <> 'RESTRICT',
    'SELECT * FROM `MIGRATION_007_POST_VERIFICATION_FAILED_SCHEMA_NOT_CONFORMANT`',
    'SELECT 1'
);
PREPARE stmt_007_post FROM @sql_007_postverify;
EXECUTE stmt_007_post;
DEALLOCATE PREPARE stmt_007_post;
