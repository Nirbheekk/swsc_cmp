<?php
require_once __DIR__ . '/includes/db.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    safeRedirect('index.php');
}

csrfCheck();
destroyUserSession();
safeRedirect('login.php');
