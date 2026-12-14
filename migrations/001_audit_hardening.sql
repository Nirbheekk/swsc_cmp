-- =====================================================================
-- SWSC Complaint Portal - Migration 001: Audit Hardening & Data Integrity
-- Compatible with MariaDB 10.4+ (XAMPP) and existing production databases.
-- Safe to run on an existing database without dropping user/complaint data.
-- =====================================================================

-- 1. Add missing columns to complaints (idempotent)
ALTER TABLE complaints
    ADD COLUMN IF NOT EXISTS tracking_token VARCHAR(32) DEFAULT NULL AFTER tracking_id,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at;

-- 2. Add unique index on tracking_token and query performance indexes
ALTER TABLE complaints
    ADD UNIQUE INDEX IF NOT EXISTS uq_complaints_tracking_token (tracking_token),
    ADD INDEX IF NOT EXISTS idx_complaints_user_status (user_id, status),
    ADD INDEX IF NOT EXISTS idx_complaints_status (status),
    ADD INDEX IF NOT EXISTS idx_complaints_priority (priority),
    ADD INDEX IF NOT EXISTS idx_complaints_created_at (created_at);

-- 3. Add helpful indexes on users
ALTER TABLE users
    ADD INDEX IF NOT EXISTS idx_users_role (role),
    ADD INDEX IF NOT EXISTS idx_users_reset_token (reset_token);

-- 4. Ensure categories has description column and prevent future duplicates
ALTER TABLE categories
    ADD COLUMN IF NOT EXISTS description TEXT DEFAULT NULL;

-- Safely remap any duplicate category names to the lowest category_id before adding UNIQUE constraint
UPDATE complaints c
JOIN categories dup ON c.category_id = dup.category_id
JOIN (
    SELECT category_name, MIN(category_id) AS keep_id
    FROM categories
    GROUP BY category_name
    HAVING COUNT(*) > 1
) keepers ON dup.category_name = keepers.category_name AND dup.category_id <> keepers.keep_id
SET c.category_id = keepers.keep_id;

DELETE dup FROM categories dup
JOIN (
    SELECT category_name, MIN(category_id) AS keep_id
    FROM categories
    GROUP BY category_name
    HAVING COUNT(*) > 1
) keepers ON dup.category_name = keepers.category_name AND dup.category_id <> keepers.keep_id;

ALTER TABLE categories
    ADD UNIQUE INDEX IF NOT EXISTS uq_category_name (category_name);

-- 5. Create complaint_status_history table for auditability & reopened complaint history
CREATE TABLE IF NOT EXISTS complaint_status_history (
    history_id    INT AUTO_INCREMENT PRIMARY KEY,
    complaint_id  INT NOT NULL,
    old_status    ENUM('Pending','Under Review','In Progress','Resolved','Rejected') DEFAULT NULL,
    new_status    ENUM('Pending','Under Review','In Progress','Resolved','Rejected') NOT NULL,
    changed_by    INT DEFAULT NULL,
    remarks       TEXT DEFAULT NULL,
    changed_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_history_complaint (complaint_id),
    KEY idx_history_changed_at (changed_at),
    FOREIGN KEY (complaint_id) REFERENCES complaints(complaint_id) ON DELETE CASCADE,
    FOREIGN KEY (changed_by)   REFERENCES users(user_id)           ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Create login_attempts table for brute-force rate limiting
CREATE TABLE IF NOT EXISTS login_attempts (
    attempt_id    INT AUTO_INCREMENT PRIMARY KEY,
    email         VARCHAR(100) NOT NULL,
    ip_address    VARCHAR(45)  NOT NULL,
    attempted_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    KEY idx_attempts_email_ip (email, ip_address, attempted_at),
    KEY idx_attempts_ip (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Preserve stale resolved_at timestamps in status history before clearing non-resolved rows
INSERT INTO complaint_status_history (complaint_id, old_status, new_status, changed_by, remarks, changed_at)
SELECT c.complaint_id, 'Resolved', c.status, NULL,
       CONCAT('Migrated historical resolution timestamp (was resolved at ', c.resolved_at, ')'),
       c.resolved_at
FROM complaints c
LEFT JOIN complaint_status_history h
       ON h.complaint_id = c.complaint_id AND h.remarks LIKE 'Migrated historical resolution timestamp%'
WHERE c.status <> 'Resolved'
  AND c.resolved_at IS NOT NULL
  AND h.history_id IS NULL;

UPDATE complaints
SET resolved_at = NULL
WHERE status <> 'Resolved' AND resolved_at IS NOT NULL;

-- 8. Normalize legacy relative image paths ('../uploads/...' -> 'uploads/...')
UPDATE complaints
SET image_path = SUBSTRING(image_path, 4)
WHERE image_path LIKE '../uploads/%';

-- 9. Backfill cryptographically random tracking tokens for existing rows
UPDATE complaints
SET tracking_token = LOWER(SUBSTRING(SHA2(CONCAT(complaint_id, '-', tracking_id, '-', UUID(), '-', RAND()), 256), 1, 32))
WHERE tracking_token IS NULL OR tracking_token = '';
