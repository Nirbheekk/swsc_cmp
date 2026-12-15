# Playwright Automated Test Report — SWSC Complaint Management Portal

## 1. Execution Summary

- **Test Framework**: Playwright Test (`@playwright/test`) with TypeScript
- **Browser Engine**: Chromium (Headless)
- **Test Isolation**: Dedicated `swsc_cmp_test_db` database seeded in `globalSetup`, local PHP 8.0.30 server (`http://127.0.0.1:8089`, `SWSC_MAIL_MODE=log`), plus live Apache `.htaccess` verification against `http://localhost/swsc_cmp`
- **Production Data Impact**: Zero (real `swsc_cmp_db` untouched during Playwright runs; test uploads automatically cleaned in `globalTeardown`)

| Metric | Count |
|---|---|
| **PHP Syntax Lint (`php -l`)** | **31 / 31 PASS (0 errors)** |
| **PHP Security Unit Tests (`tests/unit/security_unit_tests.php`)** | **28 / 28 PASS (0 failed; includes parallel OS-process reset & invite races + private storage webroot guard)** |
| **TypeScript Check (`tsc --noEmit`)** | **0 errors** |
| **Total Playwright E2E Tests** | **53** |
| **Playwright Passed** | **53** |
| **Playwright Failed** | **0** |
| **Playwright Skipped / Flaky** | **0** |
| **Browser CSP Violations & Console Errors** | **0** |
| **Live External Gmail SMTP Test** | **NOT TESTED / BLOCKED** (pending App Password rotation & approved test mailbox) |

---

## 2. Suite Coverage Breakdown

| Category | Spec Files | Verified Scenarios | Result |
|---|---|---|---|
| **Authentication** | `tests/auth/registration.spec.ts`, `login.spec.ts`, `logout.spec.ts`, `password-reset.spec.ts` | Homepage load, valid student/teacher registration + welcome email, duplicate email block, invalid email & weak password rejection, tampered admin role rejection, valid login + HttpOnly/SameSite cookie flags, brute-force rate limiting, user-enumeration defense, legacy MD5-to-bcrypt auto-upgrade, unauthenticated route redirects, real 5s idle session expiration, POST-only CSRF logout, end-to-end forgot/reset password with SHA-256 token verification, invalid & expired reset token rejection | PASS |
| **Student** | `tests/student/student-dashboard.spec.ts`, `complaint-create.spec.ts`, `complaint-edit.spec.ts`, `complaint-delete.spec.ts`, `complaint-view.spec.ts` | Dashboard stats, standard complaint + user/admin emails, complaint with PNG image + image load verification, anonymous complaint (no student email), missing fields & oversized (>2 MB) upload rejection, My Complaints listing, detail view, Pending edit + attachment update, blocking edits on another student's or non-Pending complaint, Pending delete + filesystem cleanup, blocking deletes of another student's complaint | PASS |
| **Teacher** | `tests/teacher/teacher-dashboard.spec.ts`, `teacher-complaint.spec.ts`, `teacher-access.spec.ts` | Teacher dashboard, full create/view/edit/delete lifecycle with image upload, direct URL isolation blocking `/student/*` and `/admin/*` | PASS |
| **Admin** | `tests/admin/admin-dashboard.spec.ts`, `complaint-management.spec.ts`, `complaint-status.spec.ts`, `csv-export.spec.ts`, `email-settings.spec.ts` | Dashboard KPIs matching live SQL counts, combined status/priority/role filtering, full status transitions (`Pending -> Under Review -> In Progress -> Resolved -> In Progress`), `resolved_at` set on resolve and cleared on reopen with audit history & email verification, filtered CSV download with formula-injection neutralization and anonymous privacy, non-admin export block, masked SMTP settings + test email send | PASS |
| **Public Tracking** | `tests/public/tracking.spec.ts` | Non-sequential `CMP-XXXXXXXX` tracking ID verification, valid standard & anonymous lookups hiding submitter name/email/phone/description/image, invalid ID handling, sequential guessing (`CMP-001`..`003`) blocked, unauthenticated `complaint_detail.php` redirected | PASS |
| **Security** | `tests/security/authorization.spec.ts`, `csrf.spec.ts`, `idor.spec.ts`, `xss.spec.ts`, `upload-security.spec.ts` | Cross-role access isolation, Apache `.htaccess` HTTP 403 verification on `includes/db.php`, `includes/mail_config.php`, `includes/mail_config.example.php`, `logs/mail_errors.log`, `.git/HEAD`, `database.sql`, `migrations/001_audit_hardening.sql`, HTTP security headers verification, missing/invalid CSRF 403 on login/register/create/delete/logout, cross-user IDOR view/edit/delete block, stored & reflected XSS defense, SQLi payload defense, PHP/MIME-spoofed/double-extension/traversal/oversized upload rejections | PASS |
| **Responsive** | `tests/responsive/mobile.spec.ts`, `tablet.spec.ts`, `desktop.spec.ts` | Zero horizontal overflow, zero JS page errors, and zero failed local requests across **360px**, **390px**, **768px**, **1024px**, **1366px**, and **1920px** viewports; mobile navbar collapse toggle verified | PASS |

---

## 3. Defects Caught & Fixed During Automated Verification

1. **Critical PHP/MySQL Timezone Skew (`forgot_password.php` / `reset_password.php`)**: First test run failed on `password-reset.spec.ts` because XAMPP PHP defaulted to `Europe/Berlin` while MySQL `NOW()` used `Asia/Kathmandu` (+05:45), causing every reset token to appear already expired. Fixed by setting `Asia/Kathmandu` timezone and using MySQL `NOW()` / `DATE_ADD()` / `DATE_SUB()` consistently; test passed immediately on re-run.
2. **Mobile Table Column Squishing (`css/style.css`)**: Visual review of `docs/screenshots/mobile-admin-complaints.png` revealed `word-break: break-word` on table headers compressed columns into single-character strips at 390px. Fixed by enforcing `white-space: nowrap` on `th` and `min-width: 760px` inside `.table-responsive`, verified with regenerated screenshot.

---

## 4. Visual Verification Screenshots

Captured during automated responsive runs:
- `docs/screenshots/desktop-home.png` (1366×768)
- `docs/screenshots/desktop-admin-dashboard.png` (1366×768)
- `docs/screenshots/tablet-teacher-view.png` (768×1024)
- `docs/screenshots/mobile-admin-complaints.png` (390×844)

Interactive HTML report generated at `playwright-report/index.html` (`npm.cmd run test:report`).
