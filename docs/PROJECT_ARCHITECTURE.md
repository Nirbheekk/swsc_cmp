# Project Architecture Report — SWSC Complaint Management Portal

## 1. System Overview

The SWSC Complaint Management Portal is a server-rendered PHP 8 + MySQL/MariaDB (MySQLi) web application styled with Bootstrap 5 and Bootstrap Icons, using PHPMailer 6.9 for transactional SMTP emails. All core configuration, database connectivity, security primitives, upload validation, query filter builders, and mailers are centralized in `includes/db.php`.

---

## 2. Application Entry Points

| Layer | File | Access Level | Responsibility |
|---|---|---|---|
| Public | `index.php` | Public / Auth-aware | Landing page, feature overview, auth-aware navigation |
| Public | `track.php` | Public | Public complaint tracking strictly by POST + CSRF + 128-bit `tracking_token` (privacy-filtered, IP-throttled) |
| Auth | `login.php` | Public | Email/password login, rate limiting, MD5-to-bcrypt auto-migration |
| Auth | `register.php` | Public | Student-only self-registration (explicitly rejects teacher/admin roles) |
| Auth | `accept_invite.php` | Public (Token-gated) | Single-use, 24-hour teacher account activation via admin-issued invite token |
| Auth | `logout.php` | Authenticated (POST) | CSRF-validated session destruction and cookie expiration |
| Auth | `forgot_password.php` | Public | Rate-limited reset token issuance (SHA-256 hashed in DB, 1-hour expiry, IP/account throttling) |
| Auth | `reset_password.php` | Public (Token-gated) | Password reset form with token validation, password policy, and `session_version` invalidation |
| Shared Owner | `attachment.php` | Authenticated (Owner / Admin) | Authorized binary attachment streamer reading from private storage outside web root (`SWSC_UPLOAD_STORAGE_DIR`) |
| Shared Owner | `complaint_detail.php` | Student / Teacher (Owner) | Full complaint detail, private tracking token, authorized attachment preview, public resolution updates only (excludes internal remarks) |
| Shared Owner | `edit_complaint.php` | Student / Teacher (Owner) | Edit `Pending` complaints and safely replace attached images |
| Shared Owner | `delete_complaint.php` | Student / Teacher (Owner, POST) | Delete `Pending` complaints and clean up stored uploads |
| Student | `student/dashboard.php` | Student | Aggregated student complaint metrics and quick links |
| Student | `student/complaint.php` | Student | Submit new complaint (PRG pattern, reference ID + private tracking token, image upload, email alerts) |
| Student | `student/view.php` | Student | Paginated list of student's own complaints |
| Teacher | `teacher/dashboard.php` | Teacher | Aggregated teacher complaint metrics and quick links |
| Teacher | `teacher/complaint.php` | Teacher | Submit new teacher complaint (PRG pattern, reference ID + private tracking token, image upload, email alerts) |
| Teacher | `teacher/view.php` | Teacher | Paginated list of teacher's own complaints |
| Admin | `admin/dashboard.php` | Admin | Institution-wide KPIs and 10 most recent complaints |
| Admin | `admin/users.php` | Admin | Invite teachers (single-use hashed token), admin password reset + session revocation, safe user anonymization |
| Admin | `admin/complaints.php` | Admin | Paginated, filterable complaint management console |
| Admin | `admin/view_complaint.php` | Admin | Full complaint review, transactional status updates, remarks, and history |
| Admin | `admin/export.php` | Admin (POST) | CSRF-protected, formula-sanitized CSV report export |
| Admin | `admin/mail_test.php` | Admin | Masked SMTP configuration inspection, live test send, and error log viewer |
| CLI Ops | `scripts/preflight.php`, `includes/db_privilege_policy.php`, `scripts/migrate_uploads_to_private.php` | CLI Only (HTTP 403) | Read-only production preflight with MySQL/MariaDB `SHOW GRANTS` runtime/migration least-privilege verification & opt-in staging SMTP tester; SHA-256 verified non-destructive upload migrator |
| Assets | `js/app.js`, `css/style.css` | Public | External CSP-compliant delete/action confirmations, copy-to-clipboard, and responsive styling |

---

## 3. Core Workflows

### 3.1 Authentication Flow
1. `includes/db.php` initializes strict cookie parameters (`HttpOnly`, `SameSite=Lax`, conditional `Secure`), starts session, and enforces idle expiration (`SWSC_SESSION_TIMEOUT`, default 1800s).
2. `login.php` validates CSRF, checks `isLoginRateLimited()` against `login_attempts`, queries `users` via prepared statement, verifies password with `verifyPassword()` (transparently upgrading legacy MD5 hashes to bcrypt), clears failed attempts, calls `session_regenerate_id(true)`, rotates the CSRF token, and redirects by role.
3. `register.php` validates CSRF, enforces strict `student`/`teacher` role allowlist, validates name/email/phone/password strength, inserts user, dispatches welcome email, regenerates session ID, and logs the user in.
4. `logout.php` accepts only POST + valid CSRF token, invokes `destroyUserSession()`, and redirects to `login.php`.

### 3.2 Role Authorization Flow
- Every role-scoped page calls `checkRole('<role>')`.
- Unauthenticated sessions redirect to `login.php`.
- Authenticated users visiting another role's URL receive HTTP 403 / redirect to their own role's dashboard.
- Shared owner endpoints (`complaint_detail.php`, `edit_complaint.php`, `delete_complaint.php`) enforce `WHERE complaint_id = ? AND user_id = ?` on every query.

### 3.3 Database Connection Flow
- `includes/db.php` resolves `SWSC_DB_*` environment variables (defaulting to local XAMPP settings), enables `MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT`, opens a UTF-8 (`utf8mb4`) connection inside `try/catch`, logs connection errors to `logs/app_errors.log`, and returns a generic HTTP 500 response on failure without exposing credentials or stack traces.

### 3.4 Complaint Creation Workflow
- `student/complaint.php` / `teacher/complaint.php` validates CSRF, category existence (`validateCategoryExists`), title/description bounds, priority enum, and optional image (`handleImageUpload`).
- Calls `createComplaintRecord()` to atomically insert the complaint with a cryptographically random `tracking_id` (`CMP-XXXXXXXX`) and `tracking_token` plus an initial `Pending` entry in `complaint_status_history` (retrying on unique-key collision).
- Cleans up newly uploaded image if the DB transaction fails.
- Sends confirmation email to non-anonymous submitters and alert email to `ADMIN_EMAILS`.
- Uses Post-Redirect-Get (PRG) to prevent duplicate submissions on refresh.

### 3.5 Complaint Editing Workflow
- `edit_complaint.php` verifies ownership and `status = 'Pending'`, validates CSRF and form fields, processes optional replacement upload, and executes `UPDATE ... WHERE complaint_id = ? AND user_id = ? AND status = 'Pending'`.
- Preserves old image if upload validation or DB update fails; deletes old image only after DB commit succeeds.

### 3.6 Complaint Deletion Workflow
- `delete_complaint.php` requires POST + CSRF + ownership + `status = 'Pending'`.
- Deletes DB row first (`DELETE ... WHERE complaint_id = ? AND user_id = ? AND status = 'Pending'`), then safely removes the image inside `uploads/` via `deleteStoredUpload()`.

### 3.7 Complaint Tracking Workflow
- `track.php` accepts only POST + valid CSRF token + 32-character 128-bit `tracking_token` (short `CMP-XXXXXXXX` Reference IDs cannot look up complaints publicly; GET `?token=` does not execute lookups).
- Enforces fail-closed IP rate limiting (`tracking_rate_limits`), emits `Cache-Control: no-store` and `Referrer-Policy: no-referrer`, and queries only public-safe columns (`tracking_id`, `title`, `priority`, `status`, `is_anonymous`, `public_resolution_message`, timestamps, `category_name`). Never exposes internal `resolution_remarks`, submitter identity, contact info, private description, or uploaded attachments.

### 3.8 Admin Complaint Management Workflow
- `admin/complaints.php` filters by status, priority, role, date range, and search term via `buildComplaintFilters()` with pagination.
- `admin/view_complaint.php` runs a DB transaction that updates `status`, internal `resolution_remarks`, optional `public_resolution_message`, sets `resolved_at = NOW()` when `Resolved` or `resolved_at = NULL` when reopened/non-resolved, appends an audit record to `complaint_status_history` (preserving internal vs public messages separately), and sends a status-change email containing only the optional public message for non-anonymous complaints.

### 3.9 Email Notification Workflow
- `sendEmail()` supports `SWSC_MAIL_MODE=smtp` (PHPMailer 6.9 over TLS/SSL with 10s timeout), `log` (JSONL capture for automated tests), and `fail` (simulated failure).
- Covers all 8 events: welcome, complaint received (with private tracking token), admin new-complaint alert, complaint updated, status change (public message only), password reset, teacher invitation, and admin/preflight test email.
- Logs failures to `logs/mail_errors.log` after stripping secrets.

### 3.10 Password Reset Workflow
- Both `forgot_password.php` and `admin/users.php` delegate to `issuePasswordResetWithDeliveryState()` (`includes/db.php`), backed by `users.reset_delivery_state` (`none`/`pending`/`sent`/`failed`) and `users.reset_requested_at`.
- A short single-statement conditional `UPDATE` atomically claims delivery (`'pending'`) without holding a DB transaction open during SMTP network I/O, refusing to overwrite ANY unexpired `'sent'` or `'pending'` (in-flight or uncertain) token regardless of age — only expired tokens (`reset_expires <= NOW()`), `'none'`, or definite `'failed'` states may be replaced automatically.
- `sendEmailDetailed()` + `classifySmtpFailure()` conservatively distinguish confirmed pre-acceptance rejections (`'definite_failure'` -> token cleared, state `'failed'`, retryable) from uncertain timeouts, socket drops, or post-transmission interruptions (`'uncertain'` -> token & `'pending'` state preserved until expiration or explicit audited `adminForceInvalidateUncertainReset()`).
- Post-SMTP state recording (`finalizePasswordResetDeliveryState()`) checks both `execute()` and `affected_rows === 1`, returning `'sent'`, `'mail_failed'`, `'delivery_uncertain'`, or `'sent_state_unconfirmed'` (preserving token & `'pending'` state without falsely claiming `'sent'`). Note that SMTP acceptance confirms only that the mail server accepted the message for processing, not final inbox delivery.
- `reset_password.php` performs an atomic transactional conditional `UPDATE ... WHERE user_id = ? AND reset_token = ? AND reset_expires > NOW() AND is_active = 1` checking `affected_rows === 1`, clearing token/delivery state and incrementing `session_version` in one statement to invalidate all active sessions immediately (failed validation never clears an active token).

### 3.11 File Upload & Retrieval Workflow
- `handleImageUpload()` distinguishes `UPLOAD_ERR_NO_FILE` from actual upload errors, blocks oversized (>2 MB) files, double-extension executable names, MIME spoofing (`finfo`), and non-images (`getimagesize()`), saves into `SWSC_UPLOAD_STORAGE_DIR` strictly outside the public web root (`0640` permissions), and returns canonical `private/<random>.<ext>`.
- Direct HTTP access to legacy `uploads/` is blocked (`uploads/.htaccess` → `Require all denied`). All attachments are served exclusively via `attachment.php?id=<complaint_id>` after authentication, owner/admin authorization, on-disk MIME/`getimagesize()` revalidation, `X-Content-Type-Options: nosniff`, and `Cache-Control: private, no-store`.

### 3.12 CSV Export Workflow
- `admin/export.php` enforces `checkRole('admin')` + `csrfCheck()`, applies `buildComplaintFilters($_POST)` to match `admin/complaints.php` 1:1, streams UTF-8 BOM CSV with `sanitizeCsvCell()` formula neutralization, and masks anonymous submitter identities.

---

## 4. Dependency Map

```text
includes/db.php  <── loaded by EVERY PHP page
  ├── includes/mail_config.php (optional, git-ignored) OR includes/mail_config.example.php
  ├── mailer/PHPMailer.php, SMTP.php, Exception.php (lazy-loaded in sendEmail())
  ├── Exports:
  │     ├── Config & Logging: getAppConfig, logAppError, sanitizeSecretFromLog, sendSecurityHeaders
  │     ├── Auth & Session:   hashPassword, verifyPassword, validatePasswordStrength, hashResetToken,
  │     │                     destroyUserSession, isLoginRateLimited, recordFailedLogin, clearFailedLogins,
  │     │                     checkPasswordResetRateLimit, recordPasswordResetRequest,
  │     │                     issuePasswordResetWithDeliveryState, finalizePasswordResetDeliveryState,
  │     │                     isTrackingRateLimited, recordTrackingAttempt
  │     ├── Routing & Roles:  isValidRole, dashboardPathForRole, safeRedirect, redirectByRole, checkRole
  │     ├── Security & Output:e, csrfToken, csrfField, csrfCheck, sanitizeCsvCell, sendNoStoreHeaders
  │     ├── Complaints:       generateTrackingId, generateTrackingToken, validateCategoryExists,
  │     │                     createComplaintRecord, buildComplaintFilters, getStatusBadge, getPriorityBadge
  │     ├── Uploads:          getPrivateUploadDir, normalizeAttachmentFilename, handleImageUpload,
  │     │                     saveUploadedImage, normalizeUploadPath, resolveStoredAttachmentPath,
  │     │                     attachmentEndpointUrl, deleteStoredUpload
  │     └── Email:            emailTemplate, sendEmail, logMailFailure, lastMailErrors,
  │                           sendWelcomeEmail, notifyUserNewComplaint, notifyUserComplaintUpdated,
  │                           notifyAdminNewComplaint, notifyUserStatusChange, notifyPasswordReset,
  │                           notifyTeacherInvitation

includes/header.php  <── used by student/*, teacher/*, admin/*, complaint_detail.php, edit_complaint.php
  └── depends on: includes/db.php (e, isValidRole, dashboardPathForRole, csrfField)

includes/footer.php  <── paired with includes/header.php
css/style.css        <── loaded by all rendered pages
```
