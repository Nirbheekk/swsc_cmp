# Security Audit Report — SWSC Complaint Management Portal

## 1. Executive Summary

A full application security audit was conducted across authentication, authorization, session management, CSRF, XSS, SQL injection, IDOR, file uploads, public tracking privacy, CSV export, HTTP security headers, error disclosure, and Apache access controls. All discovered Critical, High, and Medium vulnerabilities were remediated and empirically verified via automated Playwright security tests and Apache HTTP probes.

> **URGENT CREDENTIAL ROTATION ADVISORY**: A local git-ignored `includes/mail_config.php` file in the workspace contained live Gmail SMTP credentials (16-character App Password). Treat those credentials as compromised: **revoke and rotate the Gmail App Password immediately** via Google Account Security, and move production credentials to `SWSC_MAIL_*` environment variables (`SWSC_MAIL_HOST`, `SWSC_MAIL_PORT`, `SWSC_MAIL_USERNAME`, `SWSC_MAIL_PASSWORD`, `SWSC_MAIL_ENCRYPTION`, `SWSC_MAIL_FROM`, `SWSC_MAIL_FROM_NAME`, `SWSC_MAIL_MODE`) outside the web root. No real credentials were copied into source code, logs, tests, or documentation.
>
> **Git History Audit**: Commit `8586516` (`2026-08-30`) originally committed `includes/mail_config.php` (verified with an empty `MAIL_PASSWORD = ''`, containing local email address metadata), and commit `64874ff` untracked it. Note that deleting a file in a later commit does not remove it from Git history. Git history was intentionally **not** rewritten without explicit approval.

---

## 2. Security Findings & Remediations

| ID | Severity | Vulnerability | Location (Original) | Remediation Applied | Verification |
|---|---|---|---|---|---|
| SEC-01 | Critical | Unconditional `require_once 'mail_config.php'` crashed fresh installs; live SMTP credentials present locally | `includes/db.php:7`, `includes/mail_config.php` | Fixed conditional load fallback; added `SWSC_MAIL_*` env var precedence; redacted secrets from all logs; advised credential rotation | Verified via `php -l`, `admin/mail_test.php`, and env-driven Playwright server |
| SEC-02 | Critical | Missing CSRF validation on user registration POST | `register.php:5` | Added mandatory `csrfCheck()` on POST; hardened `csrfCheck()` to reject non-POST and `$_GET` tokens | Verified by `tests/security/csrf.spec.ts` (HTTP 403 on bad/missing token) |
| SEC-03 | High | GET-based CSRF logout & incomplete session destruction | `logout.php:1-6`, `includes/header.php:28` | Converted logout to POST + `csrfCheck()` forms across all navbars; implemented `destroyUserSession()` clearing `$_SESSION` and expiring session cookie | Verified by `tests/auth/logout.spec.ts` & `tests/security/csrf.spec.ts` |
| SEC-04 | High | Weak session cookie flags, missing idle timeout, missing session regeneration on registration | `includes/db.php:23-25`, `register.php:34` | Enforced `use_strict_mode`, `use_only_cookies`, `HttpOnly`, `SameSite=Lax`, conditional `Secure`, idle timeout (`SWSC_SESSION_TIMEOUT`), and `session_regenerate_id(true)` on login & register | Verified by `tests/auth/login.spec.ts` (cookie flags + real 5s idle expiration test) |
| SEC-05 | High | No login brute-force throttling | `login.php` | Added `login_attempts` DB table and 5-attempt/15-min per email+IP throttling returning HTTP 429 | Verified by `tests/auth/login.spec.ts` |
| SEC-06 | High | Public web exposure of `logs/`, `.git/`, `database.sql`, `migrations/` | Missing root & `logs/` `.htaccess` | Created hardened `.htaccess` in root, `logs/`, `migrations/`, and upgraded `uploads/.htaccess` (PHP engine off, strict image extension allowlist, double-extension block) | Verified against live Apache (`http://localhost/swsc_cmp`) returning HTTP 403 for all 7 sensitive paths |
| SEC-07 | High | CSV formula injection in complaint exports + unauthenticated/GET CSRF risk | `admin/export.php:52` | Added `sanitizeCsvCell()` neutralizing leading `=`, `+`, `-`, `@`, `\t`, `\r`; converted export to POST + `csrfCheck()` | Verified by `tests/admin/csv-export.spec.ts` |
| SEC-08 | High | Silent upload error swallowing, missing image validation, double-extension risk, unsafe unlink path | `includes/db.php:156-180`, `edit_complaint.php:51`, `delete_complaint.php:41` | Built centralized `handleImageUpload()` checking `UPLOAD_ERR_*`, `is_uploaded_file()`, 2 MB cap, double-extension block, `finfo` MIME match, `getimagesize()`, random names, and `realpath()`-contained `deleteStoredUpload()` | Verified by `tests/security/upload-security.spec.ts` (PHP, MIME spoof, double-ext, traversal, oversized all blocked) |
| SEC-09 | High | Public disclosure of DB errors, internal file paths, and missing HTTP security headers | `includes/db.php:20`, `register.php:40`, `student/complaint.php:41,44`, `edit_complaint.php:68` | Added centralized exception handler + `logs/app_errors.log`, removed all `$conn->error` and path leaks, removed `X-Powered-By`, emitted CSP, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, HSTS | Verified by `tests/security/authorization.spec.ts` |
| SEC-10 | High | Plaintext reset token in DB, weak 6-char password policy, account enumeration hints | `forgot_password.php:20`, `register.php:16,23` | Stored SHA-256 hash in `users.reset_token`, enforced 8+ char letter+number password policy, unified generic error/success messaging | Verified by `tests/auth/password-reset.spec.ts` & `tests/auth/registration.spec.ts` |
| SEC-11 | Medium-High | Guessable sequential tracking IDs (`CMP-001`) and public exposure of evidence photos on `track.php` | `includes/db.php:63-82`, `track.php:16,61-63` | Switched new IDs to cryptographically random `CMP-XXXXXXXX` + 32-char `tracking_token` (backward-compatible with legacy `CMP-001`), removed personal fields/description/evidence image from unauthenticated `track.php` | Verified by `tests/public/tracking.spec.ts` |
| SEC-12 | Medium | Unprepared interpolated SQL queries across 7 files | `edit_complaint.php`, `admin/view_complaint.php`, `student/*`, `teacher/*` | Converted 100% of dynamic SQL queries to MySQLi prepared statements | Verified by code audit + `tests/security/xss.spec.ts` (SQLi tests) |
| SEC-13 | Medium | Unescaped HTML output in titles, tracking IDs, flash messages, role links, and email templates | `includes/header.php`, `includes/db.php`, `admin/dashboard.php`, `student/view.php`, `teacher/view.php`, `login.php`, `register.php` | Applied `e()` across all rendered dynamic values and email template fields; validated role against strict whitelist | Verified by `tests/security/xss.spec.ts` (stored + reflected XSS) |
| SEC-14 | Medium | Potential open redirect / unsafe `header('Location: ...')` usage | Redirect helpers across pages | Centralized `safeRedirect()` rejecting scheme-based and protocol-relative URLs (`http:`, `//`) | Verified across auth and role guard flows |

---

## 3. Role-Based Authorization & IDOR Verification

- **Admin**: Confirmed exclusive access to `/admin/*`; blocked from student/teacher submission dashboards; verified non-admins cannot export CSV or view mail settings.
- **Student**: Confirmed isolated access to `/student/*` and own complaints only; direct URL access to `/teacher/*`, `/admin/*`, and other students' complaint IDs on `complaint_detail.php`, `edit_complaint.php`, and `delete_complaint.php` is blocked server-side.
- **Teacher**: Confirmed isolated access to `/teacher/*` and own complaints only; direct URL access to `/student/*` and `/admin/*` is blocked server-side.
- **Role Tampering**: Direct POST to `register.php` with `role=admin` was verified to force `role='student'` server-side.
