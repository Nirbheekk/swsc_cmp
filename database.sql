-- ============================================
-- SWSC Complaint Portal - Database Schema
-- Engine: MySQL / MariaDB (InnoDB, utf8mb4)
-- ============================================

CREATE DATABASE IF NOT EXISTS swsc_cmp_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE swsc_cmp_db;

-- ---------- USERS ----------
CREATE TABLE IF NOT EXISTS users (
    user_id          INT AUTO_INCREMENT PRIMARY KEY,
    full_name        VARCHAR(100)  NOT NULL,
    email            VARCHAR(100)  NOT NULL UNIQUE,
    password         VARCHAR(255)  NOT NULL,               -- bcrypt hash
    phone            VARCHAR(20)   DEFAULT NULL,
    role             ENUM('admin','student','teacher') NOT NULL DEFAULT 'student',
    reset_token      VARCHAR(64)   DEFAULT NULL,           -- SHA-256 hash of reset token
    reset_expires    DATETIME      DEFAULT NULL,
    reset_email_sent     TINYINT(1)    NOT NULL DEFAULT 0, -- 1 once reset email delivery succeeded
    reset_delivery_state ENUM('none','pending','sent','failed') NOT NULL DEFAULT 'none',
    reset_requested_at   DATETIME      DEFAULT NULL,
    session_version      INT UNSIGNED  NOT NULL DEFAULT 1, -- incremented on password reset / revoke
    is_active        TINYINT(1)    NOT NULL DEFAULT 1,
    anonymized_at    DATETIME      DEFAULT NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    KEY idx_users_role (role),
    KEY idx_users_reset_token (reset_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- CATEGORIES ----------
CREATE TABLE IF NOT EXISTS categories (
    category_id   INT AUTO_INCREMENT PRIMARY KEY,
    category_name VARCHAR(100) NOT NULL,
    description   TEXT         DEFAULT NULL,
    UNIQUE KEY uq_category_name (category_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- COMPLAINTS ----------
CREATE TABLE IF NOT EXISTS complaints (
    complaint_id        INT AUTO_INCREMENT PRIMARY KEY,
    tracking_id         VARCHAR(20)   NOT NULL UNIQUE,
    tracking_token      VARCHAR(32)   NOT NULL UNIQUE,
    user_id             INT           DEFAULT NULL,
    category_id         INT           NOT NULL,
    title               VARCHAR(200)  NOT NULL,
    description         TEXT          NOT NULL,
    image_path          VARCHAR(255)  DEFAULT NULL,
    priority            ENUM('Low','Medium','High') NOT NULL DEFAULT 'Medium',
    is_anonymous        TINYINT(1)    NOT NULL DEFAULT 0,
    status              ENUM('Pending','Under Review','In Progress','Resolved','Rejected') NOT NULL DEFAULT 'Pending',
    resolution_remarks         TEXT DEFAULT NULL,          -- Internal staff-only admin remarks
    public_resolution_message  TEXT DEFAULT NULL,          -- Optional public/submitter update
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    resolved_at         DATETIME      DEFAULT NULL,
    KEY idx_complaints_user_status (user_id, status),
    KEY idx_complaints_status (status),
    KEY idx_complaints_priority (priority),
    KEY idx_complaints_created_at (created_at),
    KEY idx_complaints_category (category_id),
    FOREIGN KEY (user_id)     REFERENCES users(user_id)          ON DELETE SET NULL,
    FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- COMPLAINT STATUS HISTORY ----------
CREATE TABLE IF NOT EXISTS complaint_status_history (
    history_id    INT AUTO_INCREMENT PRIMARY KEY,
    complaint_id  INT NOT NULL,
    old_status    ENUM('Pending','Under Review','In Progress','Resolved','Rejected') DEFAULT NULL,
    new_status    ENUM('Pending','Under Review','In Progress','Resolved','Rejected') NOT NULL,
    changed_by     INT DEFAULT NULL,
    remarks        TEXT DEFAULT NULL,                      -- Internal staff-only remarks
    public_message TEXT DEFAULT NULL,                      -- Optional public/submitter message
    changed_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_history_complaint (complaint_id),
    KEY idx_history_changed_at (changed_at),
    FOREIGN KEY (complaint_id) REFERENCES complaints(complaint_id) ON DELETE CASCADE,
    FOREIGN KEY (changed_by)   REFERENCES users(user_id)           ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- LOGIN ATTEMPTS (RATE LIMITING) ----------
CREATE TABLE IF NOT EXISTS login_attempts (
    attempt_id    INT AUTO_INCREMENT PRIMARY KEY,
    email         VARCHAR(100) NOT NULL,
    ip_address    VARCHAR(45)  NOT NULL,
    attempted_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    KEY idx_attempts_email_ip (email, ip_address, attempted_at),
    KEY idx_attempts_ip (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- TEACHER INVITATIONS (ADMIN-CONTROLLED) ----------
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

-- ---------- PASSWORD RESET REQUESTS (RATE LIMITING) ----------
CREATE TABLE IF NOT EXISTS password_reset_requests (
    request_id    INT AUTO_INCREMENT PRIMARY KEY,
    email         VARCHAR(100) NOT NULL,
    ip_address    VARCHAR(45)  NOT NULL,
    requested_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    KEY idx_prr_email_time (email, requested_at),
    KEY idx_prr_ip_time (ip_address, requested_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- PUBLIC TRACKING RATE LIMITS ----------
CREATE TABLE IF NOT EXISTS tracking_rate_limits (
    attempt_id    INT AUTO_INCREMENT PRIMARY KEY,
    ip_address    VARCHAR(45)  NOT NULL,
    was_valid     TINYINT(1)   NOT NULL DEFAULT 0,
    attempted_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    KEY idx_trl_ip_time (ip_address, attempted_at),
    KEY idx_trl_ip_valid_time (ip_address, was_valid, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================
-- IDEMPOTENT SEED DATA
-- ============================================

INSERT IGNORE INTO categories (category_name) VALUES
('Classroom Issue'),
('Wi-Fi / Internet'),
('Faculty / Staff'),
('Examination'),
('Infrastructure / Maintenance'),
('Other');

-- Default admin (email: admin@swsc.edu.np, password: admin123)
-- Change this password immediately after first login.
INSERT IGNORE INTO users (full_name, email, password, phone, role) VALUES
('System Administrator', 'admin@swsc.edu.np', '$2y$10$59lE5cGzWHKMvqs0HRQnWOF1atErdtBnLPeiKZQJUpztjDTXFYpuy', '01-5551234', 'admin');
