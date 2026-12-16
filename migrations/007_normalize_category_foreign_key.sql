-- =====================================================================
-- SWSC Complaint Portal - Migration 007: Normalize complaints.category_id
-- Nullability (NOT NULL) and Foreign Key (ON DELETE RESTRICT ON UPDATE RESTRICT)
--
-- Canonical Schema Policy:
--   - Child table / column:       complaints.category_id (signed INT NOT NULL)
--   - Referenced table / column:  categories.category_id (signed INT NOT NULL)
--   - Foreign-key rules:          ON DELETE RESTRICT, ON UPDATE RESTRICT
--   Every institutional complaint MUST reference a valid category, and
--   deleting a category referenced by complaints MUST be blocked so
--   classification and reporting history cannot be silently cleared.
--   Both categories.category_id and complaints.category_id MUST be canonical
--   signed INT (not BIGINT, SMALLINT, or UNSIGNED) before any DDL executes.
--
-- IMPORTANT — MariaDB / MySQL DDL Implicit Commit Behavior:
--   ALTER TABLE statements in MariaDB/MySQL implicitly commit and CANNOT
--   be rolled back via a SQL transaction. Always take a verified backup
--   before running this migration.
--
-- Partial-Failure Recovery Procedure:
--   1. If execution aborts during Steps 1-2 (pre-DDL schema or data guards),
--      NO DDL has been executed and existing constraints/rows remain intact.
--      Fix the reported issue (e.g., reassign NULL/orphaned category_id rows
--      or resolve ambiguous/unexpected foreign keys) and re-run Migration 007.
--   2. If execution is interrupted after Step 4 (old FK dropped) and before
--      Steps 5-6 (NOT NULL + RESTRICT FK added), re-running Migration 007
--      detects the partial state (nullable column / missing FK) and safely
--      completes Steps 5, 6, and 7 (post-DDL verification).
--   3. Full rollback: restore the verified pre-007 SQL backup.
--
-- Safety Guarantees:
--   - Forward-only, idempotent, scoped strictly to DATABASE().
--   - Uses information_schema.KEY_COLUMN_USAGE + REFERENTIAL_CONSTRAINTS
--     via single-table lookups (safe across MariaDB 10.4/11.4/11.8 & MySQL 8+).
--   - Verifies exact child/parent column mapping (complaints.category_id ->
--     categories.category_id), compatible column types, delete/update rules,
--     and rejects composite, duplicate, mis-targeted, or unrelated FKs
--     involving complaints and categories before touching any constraint.
--   - Pure no-op when already compliant (zero unnecessary DDL).
--   - Independently verifies resulting canonical schema after execution.
-- =====================================================================

-- ---------------------------------------------------------------------
-- 1. Pre-DDL Schema & Ambiguity Guards (ZERO DDL executed if any fail)
-- ---------------------------------------------------------------------

-- 1a. Confirm complaints.category_id exists
SET @child_col_type := (
    SELECT DATA_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @child_col_unsigned := (
    SELECT IF(LOCATE('unsigned', LOWER(COLUMN_TYPE)) > 0, 1, 0)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @sql_007_g1 := IF(
    @child_col_type IS NULL,
    'SELECT * FROM `M007_ERR_MISSING_COMPLAINTS_CATEGORY_ID`',
    'SELECT 1'
);
PREPARE stmt_007_g1 FROM @sql_007_g1;
EXECUTE stmt_007_g1;
DEALLOCATE PREPARE stmt_007_g1;

-- 1b. Confirm categories.category_id exists
SET @parent_col_type := (
    SELECT DATA_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categories'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @parent_col_unsigned := (
    SELECT IF(LOCATE('unsigned', LOWER(COLUMN_TYPE)) > 0, 1, 0)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categories'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @sql_007_g2 := IF(
    @parent_col_type IS NULL,
    'SELECT * FROM `M007_ERR_MISSING_CATEGORIES_CATEGORY_ID`',
    'SELECT 1'
);
PREPARE stmt_007_g2 FROM @sql_007_g2;
EXECUTE stmt_007_g2;
DEALLOCATE PREPARE stmt_007_g2;

-- 1c. Confirm categories.category_id is canonical signed INT (not BIGINT/SMALLINT/UNSIGNED)
SET @parent_actual_tag := LEFT(
    CONCAT(LOWER(COALESCE(@parent_col_type, 'unknown')), IF(COALESCE(@parent_col_unsigned, 0) = 1, '_unsigned', '_signed')),
    16
);
SET @sql_007_g3p := IF(
    LOWER(@parent_col_type) NOT IN ('int', 'integer') OR @parent_col_unsigned <> 0,
    CONCAT('SELECT * FROM `m007_categories_category_id_', @parent_actual_tag, '_exp_int_signed`'),
    'SELECT 1'
);
PREPARE stmt_007_g3p FROM @sql_007_g3p;
EXECUTE stmt_007_g3p;
DEALLOCATE PREPARE stmt_007_g3p;

-- 1d. Confirm complaints.category_id is canonical signed INT before any DDL
SET @child_actual_tag := LEFT(
    CONCAT(LOWER(COALESCE(@child_col_type, 'unknown')), IF(COALESCE(@child_col_unsigned, 0) = 1, '_unsigned', '_signed')),
    16
);
SET @sql_007_g3c := IF(
    LOWER(@child_col_type) NOT IN ('int', 'integer') OR @child_col_unsigned <> 0,
    CONCAT('SELECT * FROM `m007_complaints_category_id_', @child_actual_tag, '_exp_int_signed`'),
    'SELECT 1'
);
PREPARE stmt_007_g3c FROM @sql_007_g3c;
EXECUTE stmt_007_g3c;
DEALLOCATE PREPARE stmt_007_g3c;

-- 1d. Detect unsupported composite FKs involving complaints.category_id or categories
SET @composite_cat_fk_count := (
    SELECT COUNT(*)
    FROM (
        SELECT CONSTRAINT_NAME
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'complaints'
          AND REFERENCED_TABLE_NAME IS NOT NULL
        GROUP BY CONSTRAINT_NAME
        HAVING COUNT(*) > 1
           AND SUM(COLUMN_NAME = 'category_id' OR REFERENCED_TABLE_NAME = 'categories') > 0
    ) comp_fks
);
SET @sql_007_g4 := IF(
    @composite_cat_fk_count > 0,
    'SELECT * FROM `M007_ERR_COMPOSITE_CATEGORY_FK`',
    'SELECT 1'
);
PREPARE stmt_007_g4 FROM @sql_007_g4;
EXECUTE stmt_007_g4;
DEALLOCATE PREPARE stmt_007_g4;

-- 1e. Detect FK on complaints.category_id pointing to wrong referenced table or column
SET @wrong_target_fk_count := (
    SELECT COUNT(DISTINCT CONSTRAINT_NAME)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
      AND REFERENCED_TABLE_NAME IS NOT NULL
      AND (REFERENCED_TABLE_NAME <> 'categories' OR REFERENCED_COLUMN_NAME <> 'category_id')
);
SET @sql_007_g5 := IF(
    @wrong_target_fk_count > 0,
    'SELECT * FROM `M007_ERR_WRONG_CATEGORY_FK_TARGET`',
    'SELECT 1'
);
PREPARE stmt_007_g5 FROM @sql_007_g5;
EXECUTE stmt_007_g5;
DEALLOCATE PREPARE stmt_007_g5;

-- 1f. Detect unrelated complaints column referencing categories (never mistake or drop it!)
SET @unrelated_to_cat_fk_count := (
    SELECT COUNT(DISTINCT CONSTRAINT_NAME)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME <> 'category_id'
      AND REFERENCED_TABLE_NAME = 'categories'
);
SET @sql_007_g6 := IF(
    @unrelated_to_cat_fk_count > 0,
    'SELECT * FROM `M007_ERR_UNRELATED_COL_REFS_CATEGORIES`',
    'SELECT 1'
);
PREPARE stmt_007_g6 FROM @sql_007_g6;
EXECUTE stmt_007_g6;
DEALLOCATE PREPARE stmt_007_g6;

-- 1g. Detect multiple/duplicate FKs on complaints.category_id -> categories.category_id
SET @exact_cat_fk_count := (
    SELECT COUNT(DISTINCT CONSTRAINT_NAME)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
      AND REFERENCED_TABLE_NAME = 'categories'
      AND REFERENCED_COLUMN_NAME = 'category_id'
);
SET @sql_007_g7 := IF(
    @exact_cat_fk_count > 1,
    'SELECT * FROM `M007_ERR_MULTIPLE_CATEGORY_FKS`',
    'SELECT 1'
);
PREPARE stmt_007_g7 FROM @sql_007_g7;
EXECUTE stmt_007_g7;
DEALLOCATE PREPARE stmt_007_g7;

-- ---------------------------------------------------------------------
-- 2. Pre-DDL Data Validation (ZERO DDL executed if NULL/orphans exist)
-- ---------------------------------------------------------------------
SET @bad_cat_count := (
    SELECT COUNT(*)
    FROM complaints c
    LEFT JOIN categories cat ON c.category_id = cat.category_id
    WHERE c.category_id IS NULL OR cat.category_id IS NULL
);
SET @sql_007_val := IF(
    @bad_cat_count > 0,
    'SELECT * FROM `M007_ERR_NULL_OR_ORPHANED_CATEGORY_ID`',
    'SELECT 1'
);
PREPARE stmt_007_val FROM @sql_007_val;
EXECUTE stmt_007_val;
DEALLOCATE PREPARE stmt_007_val;

-- ---------------------------------------------------------------------
-- 3. Inspect Exact Column-Mapped FK Metadata & Nullability
-- ---------------------------------------------------------------------
SET @cat_is_nullable := (
    SELECT IS_NULLABLE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);

SET @exact_cat_fk_name := (
    SELECT CONSTRAINT_NAME
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
      AND REFERENCED_TABLE_NAME = 'categories'
      AND REFERENCED_COLUMN_NAME = 'category_id'
    LIMIT 1
);

SET @cat_fk_delete_rule := (
    SELECT DELETE_RULE
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND CONSTRAINT_NAME = @exact_cat_fk_name
    LIMIT 1
);

SET @cat_fk_update_rule := (
    SELECT UPDATE_RULE
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND CONSTRAINT_NAME = @exact_cat_fk_name
    LIMIT 1
);

-- Replace FK only if present with non-canonical DELETE_RULE or UPDATE_RULE
SET @need_drop_cat_fk := (
    @exact_cat_fk_name IS NOT NULL
    AND (
        UPPER(COALESCE(@cat_fk_delete_rule, '')) <> 'RESTRICT'
        OR UPPER(COALESCE(@cat_fk_update_rule, '')) <> 'RESTRICT'
    )
);
-- Add canonical FK if missing or just replaced
SET @need_add_cat_fk := (@exact_cat_fk_name IS NULL OR @need_drop_cat_fk);
-- Enforce NOT NULL if currently nullable
SET @need_not_null := (UPPER(COALESCE(@cat_is_nullable, 'YES')) = 'YES');

-- ---------------------------------------------------------------------
-- 4. Drop Non-Canonical Exact Category FK (if required)
-- ---------------------------------------------------------------------
SET @sql_007_drop := IF(
    @need_drop_cat_fk,
    CONCAT('ALTER TABLE complaints DROP FOREIGN KEY `', REPLACE(@exact_cat_fk_name, '`', '``'), '`'),
    'SELECT 1'
);
PREPARE stmt_007_drop FROM @sql_007_drop;
EXECUTE stmt_007_drop;
DEALLOCATE PREPARE stmt_007_drop;

-- ---------------------------------------------------------------------
-- 5. Enforce complaints.category_id INT NOT NULL (if required)
-- ---------------------------------------------------------------------
SET @sql_007_notnull := IF(
    @need_not_null,
    'ALTER TABLE complaints MODIFY COLUMN category_id INT NOT NULL',
    'SELECT 1'
);
PREPARE stmt_007_notnull FROM @sql_007_notnull;
EXECUTE stmt_007_notnull;
DEALLOCATE PREPARE stmt_007_notnull;

-- ---------------------------------------------------------------------
-- 6. Add Canonical ON DELETE RESTRICT ON UPDATE RESTRICT FK (if required)
-- ---------------------------------------------------------------------
SET @sql_007_add := IF(
    @need_add_cat_fk,
    'ALTER TABLE complaints ADD CONSTRAINT fk_complaints_category_restrict FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'SELECT 1'
);
PREPARE stmt_007_add FROM @sql_007_add;
EXECUTE stmt_007_add;
DEALLOCATE PREPARE stmt_007_add;

-- ---------------------------------------------------------------------
-- 7. Independent Post-DDL Metadata Verification
-- ---------------------------------------------------------------------
SET @post_parent_type := (
    SELECT DATA_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categories'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @post_parent_unsigned := (
    SELECT IF(LOCATE('unsigned', LOWER(COLUMN_TYPE)) > 0, 1, 0)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categories'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @post_child_type := (
    SELECT DATA_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @post_child_unsigned := (
    SELECT IF(LOCATE('unsigned', LOWER(COLUMN_TYPE)) > 0, 1, 0)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);
SET @post_nullable := (
    SELECT IS_NULLABLE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
    LIMIT 1
);

SET @post_exact_fk_count := (
    SELECT COUNT(DISTINCT CONSTRAINT_NAME)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
      AND REFERENCED_TABLE_NAME = 'categories'
      AND REFERENCED_COLUMN_NAME = 'category_id'
);

SET @post_exact_fk_name := (
    SELECT CONSTRAINT_NAME
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME = 'category_id'
      AND REFERENCED_TABLE_NAME = 'categories'
      AND REFERENCED_COLUMN_NAME = 'category_id'
    LIMIT 1
);

SET @post_fk_col_count := (
    SELECT COUNT(*)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND CONSTRAINT_NAME = @post_exact_fk_name
      AND REFERENCED_TABLE_NAME IS NOT NULL
);

SET @post_unexpected_cat_fks := (
    SELECT COUNT(*)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND REFERENCED_TABLE_NAME IS NOT NULL
      AND (COLUMN_NAME = 'category_id' OR REFERENCED_TABLE_NAME = 'categories')
      AND NOT (COLUMN_NAME = 'category_id' AND REFERENCED_TABLE_NAME = 'categories' AND REFERENCED_COLUMN_NAME = 'category_id')
);

SET @post_delete_rule := (
    SELECT DELETE_RULE
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND CONSTRAINT_NAME = @post_exact_fk_name
    LIMIT 1
);

SET @post_update_rule := (
    SELECT UPDATE_RULE
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'complaints'
      AND CONSTRAINT_NAME = @post_exact_fk_name
    LIMIT 1
);

SET @sql_007_postverify := IF(
    LOWER(COALESCE(@post_parent_type, '')) NOT IN ('int', 'integer')
    OR COALESCE(@post_parent_unsigned, 1) <> 0
    OR LOWER(COALESCE(@post_child_type, '')) NOT IN ('int', 'integer')
    OR COALESCE(@post_child_unsigned, 1) <> 0
    OR UPPER(COALESCE(@post_nullable, 'YES')) <> 'NO'
    OR @post_exact_fk_count <> 1
    OR @post_fk_col_count <> 1
    OR @post_unexpected_cat_fks <> 0
    OR UPPER(COALESCE(@post_delete_rule, '')) <> 'RESTRICT'
    OR UPPER(COALESCE(@post_update_rule, '')) <> 'RESTRICT',
    'SELECT * FROM `M007_ERR_POST_VERIFICATION_FAILED`',
    'SELECT 1'
);
PREPARE stmt_007_post FROM @sql_007_postverify;
EXECUTE stmt_007_post;
DEALLOCATE PREPARE stmt_007_post;
