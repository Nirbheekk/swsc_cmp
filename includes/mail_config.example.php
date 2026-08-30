<?php
// ============================================================
// EMAIL (SMTP) CONFIGURATION - TEMPLATE
// ============================================================
// Steps:
//   1. Copy this file to  includes/mail_config.php  (same folder)
//   2. Fill in your Gmail App Password below
//   3. includes/mail_config.php is git-ignored so your secret
//      is NEVER pushed to the repository.
// ============================================================

// SMTP server details
define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_SMTP_AUTH', true);
define('MAIL_USERNAME', 'your-email@gmail.com');
define('MAIL_PASSWORD', '');              // <-- PUT YOUR GMAIL APP PASSWORD HERE
define('MAIL_SMTP_SECURE', 'tls');        // tls or ssl
define('MAIL_FROM', 'your-email@gmail.com');
define('MAIL_FROM_NAME', 'SWSC Complaint Portal');

// Public base URL used inside email links
// Change this to your live domain when deploying (e.g. https://example.com/swsc_cmp)
define('BASE_URL', 'http://localhost/swsc_cmp');

// Admin email(s) that receive new-complaint notifications
// Separate multiple addresses with commas: 'a@x.com,b@x.com'
define('ADMIN_EMAILS', 'youradmin@swsc.edu.np');