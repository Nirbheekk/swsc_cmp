<?php
// ============================================================
// EMAIL (SMTP) CONFIGURATION - SWSC Complaint Portal
// ============================================================
// Default: Gmail SMTP with an App Password.
// To use Gmail:
//   1. Enable 2-Step Verification on your Google account.
//   2. Create an App Password: https://myaccount.google.com/apppasswords
//   3. Put your Gmail address in MAIL_USERNAME / MAIL_FROM and the
//      16-character app password in MAIL_PASSWORD.
// ============================================================

// SMTP server details
define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_SMTP_AUTH', true);
define('MAIL_USERNAME', 'nirbheekkhanal100@gmail.com');
define('MAIL_PASSWORD', '');              // <-- PUT YOUR GMAIL APP PASSWORD HERE
define('MAIL_SMTP_SECURE', 'tls');        // tls or ssl
define('MAIL_FROM', 'nirbheekkhanal100@gmail.com');
define('MAIL_FROM_NAME', 'SWSC Complaint Portal');

// Public base URL used inside email links
// Change this to your live domain when deploying (e.g. https://example.com/swsc_cmp)
define('BASE_URL', 'http://localhost/swsc_cmp');

// Admin email(s) that receive new-complaint notifications
// Separate multiple addresses with commas: 'a@x.com,b@x.com'
define('ADMIN_EMAILS', 'admin@swsc.edu.np');