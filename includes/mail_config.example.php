<?php
// ============================================================
// EMAIL (SMTP) CONFIGURATION - TEMPLATE (PLACEHOLDERS ONLY)
// ============================================================
// Preferred for production: set environment variables outside the web root:
//   SWSC_MAIL_HOST
//   SWSC_MAIL_PORT
//   SWSC_MAIL_USERNAME
//   SWSC_MAIL_PASSWORD
//   SWSC_MAIL_ENCRYPTION   (tls or ssl; also supports SWSC_MAIL_SMTP_SECURE)
//   SWSC_MAIL_FROM
//   SWSC_MAIL_FROM_NAME
//   SWSC_MAIL_MODE         (smtp | log | fail)
//   SWSC_BASE_URL
//   SWSC_ADMIN_EMAILS
//
// For local XAMPP development only:
//   1. Copy this file to includes/mail_config.php
//   2. Fill in your local SMTP credentials below
//   3. includes/mail_config.php is git-ignored and blocked by .htaccess
// ============================================================

define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_SMTP_AUTH', true);
define('MAIL_USERNAME', 'your-email@example.com');
define('MAIL_PASSWORD', '');              // Set via SWSC_MAIL_PASSWORD env var or local App Password
define('MAIL_SMTP_SECURE', 'tls');        // tls or ssl (overridden by SWSC_MAIL_ENCRYPTION)
define('MAIL_FROM', 'your-email@example.com');
define('MAIL_FROM_NAME', 'SWSC Complaint Portal');

// Public base URL used inside email links
define('BASE_URL', 'http://localhost/swsc_cmp');

// Admin email(s) that receive new-complaint notifications (comma-separated)
define('ADMIN_EMAILS', 'admin@swsc.edu.np');
