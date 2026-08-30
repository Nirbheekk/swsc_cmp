-- ============================================
-- SWSC Complaint Portal - Database Schema
-- Engine: MySQL (XAMPP / phpMyAdmin)
-- ============================================

CREATE DATABASE IF NOT EXISTS swsc_cmp_db;
USE swsc_cmp_db;

-- ---------- USERS ----------
CREATE TABLE IF NOT EXISTS users (
    user_id        INT AUTO_INCREMENT PRIMARY KEY,
    full_name      VARCHAR(100)  NOT NULL,
    email          VARCHAR(100)  NOT NULL UNIQUE,
    password       VARCHAR(255)  NOT NULL,               -- bcrypt hash
    phone          VARCHAR(20)   DEFAULT NULL,
    role           ENUM('admin','student','teacher') NOT NULL DEFAULT 'student',
    reset_token    VARCHAR(64)   DEFAULT NULL,
    reset_expires  DATETIME      DEFAULT NULL,
    created_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- CATEGORIES ----------
CREATE TABLE IF NOT EXISTS categories (
    category_id   INT AUTO_INCREMENT PRIMARY KEY,
    category_name VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- COMPLAINTS ----------
CREATE TABLE IF NOT EXISTS complaints (
    complaint_id        INT AUTO_INCREMENT PRIMARY KEY,
    tracking_id         VARCHAR(20)   NOT NULL UNIQUE,
    user_id             INT           NOT NULL,
    category_id         INT           NOT NULL,
    title               VARCHAR(200)  NOT NULL,
    description         TEXT          NOT NULL,
    image_path          VARCHAR(255)  DEFAULT NULL,
    priority            ENUM('Low','Medium','High') NOT NULL DEFAULT 'Medium',
    is_anonymous        TINYINT(1)    NOT NULL DEFAULT 0,
    status              ENUM('Pending','Under Review','In Progress','Resolved','Rejected') NOT NULL DEFAULT 'Pending',
    resolution_remarks  TEXT          DEFAULT NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    resolved_at         DATETIME      DEFAULT NULL,
    FOREIGN KEY (user_id)     REFERENCES users(user_id)     ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================
-- SEED DATA
-- ============================================

INSERT INTO categories (category_name) VALUES
('Classroom Issue'),
('Wi-Fi / Internet'),
('Faculty / Staff'),
('Examination'),
('Infrastructure / Maintenance'),
('Other');

-- Default admin (email: admin@swsc.edu.np, password: admin123)
-- This is a bcrypt hash of 'admin123'. You can login and change it,
-- or use the register page for student/teacher accounts.
INSERT INTO users (full_name, email, password, phone, role) VALUES
('System Administrator', 'admin@swsc.edu.np', '$2y$10$59lE5cGzWHKMvqs0HRQnWOF1atErdtBnLPeiKZQJUpztjDTXFYpuy', '01-5551234', 'admin');