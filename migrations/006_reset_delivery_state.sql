-- =====================================================================
-- SWSC Complaint Portal - Migration 006: Password-Reset Delivery State
--
-- Forward-only, idempotent migration compatible with MariaDB 10.4+ / MySQL 8+.
-- Preserves all existing users, categories, complaints, internal remarks,
-- public resolution messages, attachments, foreign keys, and status history.
--
-- Purpose:
--   Adds an explicit delivery state machine ('none','pending','sent','failed')
--   and claim timestamp (reset_requested_at) on users so concurrent or
--   repeated password-reset requests never overwrite an in-flight or
--   already-delivered unexpired reset link, while keeping SMTP network I/O
--   outside database transactions.
--
-- Backup before applying:
--   mysqldump -u root swsc_cmp_db > swsc_cmp_pre006_backup.sql
--
-- Rollback:
--   1. Preferred: restore swsc_cmp_pre006_backup.sql
--   2. Targeted DDL rollback (removes delivery-state tracking columns only;
--      does not affect existing user passwords, complaints, or history):
--      ALTER TABLE users DROP COLUMN IF EXISTS reset_requested_at;
--      ALTER TABLE users DROP COLUMN IF EXISTS reset_delivery_state;
-- =====================================================================

-- 1. Add delivery state column (keeps legacy reset_email_sent for compatibility)
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS reset_delivery_state
        ENUM('none','pending','sent','failed') NOT NULL DEFAULT 'none'
        AFTER reset_email_sent;

-- 2. Add claim timestamp so stale 'pending' claims (e.g. process crash mid-SMTP)
--    recover automatically after a short window
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS reset_requested_at
        DATETIME DEFAULT NULL
        AFTER reset_delivery_state;

-- 3. Backfill active delivered reset tokens cleanly (idempotent)
UPDATE users
SET reset_delivery_state = 'sent'
WHERE reset_delivery_state = 'none'
  AND reset_email_sent = 1
  AND reset_token IS NOT NULL
  AND reset_expires > NOW();
