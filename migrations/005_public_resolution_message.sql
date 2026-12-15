-- =====================================================================
-- SWSC Complaint Portal - Migration 005: Separate Public Resolution
-- Messages & Track Reset Email Delivery State
--
-- Forward-only, idempotent migration compatible with MariaDB 10.4+ / MySQL 8+.
-- Preserves all existing users, categories, complaints, internal remarks,
-- attachments, foreign keys, and status-history records.
-- Does NOT copy existing internal resolution_remarks into public_resolution_message.
--
-- Backup before applying:
--   mysqldump -u root swsc_cmp_db > swsc_cmp_pre005_backup.sql
--
-- Rollback:
--   1. Preferred: restore swsc_cmp_pre005_backup.sql
--   2. Targeted DDL rollback (discards any newly entered public messages):
--      ALTER TABLE complaints DROP COLUMN IF EXISTS public_resolution_message;
--      ALTER TABLE complaint_status_history DROP COLUMN IF EXISTS public_message;
--      ALTER TABLE users DROP COLUMN IF EXISTS reset_email_sent;
-- =====================================================================

-- 1. Add separate optional public resolution message column on complaints
--    (existing resolution_remarks remains internal staff-only and untouched)
ALTER TABLE complaints
    ADD COLUMN IF NOT EXISTS public_resolution_message TEXT DEFAULT NULL AFTER resolution_remarks;

-- 2. Add separate optional public message column on complaint_status_history
ALTER TABLE complaint_status_history
    ADD COLUMN IF NOT EXISTS public_message TEXT DEFAULT NULL AFTER remarks;

-- 3. Track whether an active password-reset token email was delivered
--    so delivery retries do not accidentally invalidate a delivered reset link
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS reset_email_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reset_expires;
