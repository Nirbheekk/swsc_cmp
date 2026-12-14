-- =====================================================================
-- SWSC Complaint Portal - Migration 003: Security Remediation & Retention
-- Forward-only, idempotent migration compatible with MariaDB 10.4+ / MySQL 8+.
-- Preserves all existing user, category, complaint, and history records.
--
-- Changes:
--   1. users.session_version (INT UNSIGNED NOT NULL DEFAULT 1) for session invalidation
--   2. users.is_active (TINYINT(1) NOT NULL DEFAULT 1) & users.anonymized_at for safe retention
--   3. teacher_invitations table (hashed single-use admin-issued teacher invites)
--   4. password_reset_requests table (IP & account password-reset throttling)
--   5. tracking_rate_limits table (IP public tracking lookup throttling)
--   6. Ensure complaints.user_id allows NULL to support ON DELETE SET NULL retention.
--
-- Note for databases originally installed from older database.sql with ON DELETE CASCADE
-- on complaints.user_id: inspect SHOW CREATE TABLE complaints; if the user_id foreign key
-- uses ON DELETE CASCADE, drop that constraint and re-add:
--   ALTER TABLE complaints ADD CONSTRAINT fk_complaints_user_set_null
--     FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL;
-- =====================================================================

-- 1. Add session invalidation & safe account retention columns to users
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS session_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER reset_expires,
    ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER session_version,
    ADD COLUMN IF NOT EXISTS anonymized_at DATETIME DEFAULT NULL AFTER is_active;

-- 2. Teacher invitations table (admin-only teacher onboarding)
CREATE TABLE IF NOT EXISTS teacher_invitations (
    invite_id     INT AUTO_INCREMENT PRIMARY KEY,
    full_name     VARCHAR(100) NOT NULL,
    email         VARCHAR(100) NOT NULL,
    phone         VARCHAR(20)  DEFAULT NULL,
    token_hash    VARCHAR(64)  NOT NULL UNIQUE,
    invited_by    INT          DEFAULT NULL,
    expires_at    DATETIME     NOT NULL,
    used_at       DATETIME     DEFAULT NULL,
    created_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    KEY idx_invite_email (email),
    KEY idx_invite_expires (expires_at),
    FOREIGN KEY (invited_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Password reset request throttling table
CREATE TABLE IF NOT EXISTS password_reset_requests (
    request_id    INT AUTO_INCREMENT PRIMARY KEY,
    email         VARCHAR(100) NOT NULL,
    ip_address    VARCHAR(45)  NOT NULL,
    requested_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    KEY idx_prr_email_time (email, requested_at),
    KEY idx_prr_ip_time (ip_address, requested_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Public tracking IP rate-limiting table
CREATE TABLE IF NOT EXISTS tracking_rate_limits (
    attempt_id    INT AUTO_INCREMENT PRIMARY KEY,
    ip_address    VARCHAR(45)  NOT NULL,
    was_valid     TINYINT(1)   NOT NULL DEFAULT 0,
    attempted_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    KEY idx_trl_ip_time (ip_address, attempted_at),
    KEY idx_trl_ip_valid_time (ip_address, was_valid, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Ensure complaints.user_id allows NULL (compatible with ON DELETE SET NULL retention)
ALTER TABLE complaints
    MODIFY COLUMN user_id INT DEFAULT NULL;
