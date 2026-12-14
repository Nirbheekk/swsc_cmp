-- =====================================================================
-- SWSC Complaint Portal - Migration 002: Enforce NOT NULL tracking_token
-- Forward-only, idempotent migration. Preserves all existing complaints.
-- =====================================================================

-- 1. Defensively backfill any NULL or empty tracking_token before tightening constraint
UPDATE complaints
SET tracking_token = LOWER(SUBSTRING(SHA2(CONCAT(complaint_id, '-', tracking_id, '-', UUID(), '-', RAND()), 256), 1, 32))
WHERE tracking_token IS NULL OR tracking_token = '';

-- 2. Enforce NOT NULL while preserving existing UNIQUE index
ALTER TABLE complaints
    MODIFY COLUMN tracking_token VARCHAR(32) NOT NULL;
