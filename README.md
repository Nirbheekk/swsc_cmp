# SWSC Complaint Management Portal

A web-based complaint management system for **Southwestern State College, Kathmandu**. Students and teachers can register complaints, upload evidence, track status via a Tracking ID, and get email notifications at every step. Admins review, filter, update status, and export reports.

Built with **PHP 8**, **MySQL (MariaDB)**, and **Bootstrap 5**. Email is sent via **PHPMailer** over Gmail SMTP.

---

## Features

- Role-based accounts: **Admin**, **Student**, **Teacher**
- Submit complaints with category, priority, image attachment, and anonymous option
- Auto-generated **Tracking ID** (e.g. `CMP-001`) to track complaints without logging in
- Edit/delete complaints while status is still `Pending`
- Admin dashboard with stats and filters (status / priority / role) + **CSV export**
- Email notifications:
  - Welcome email on registration
  - Complaint received (with Tracking ID) on submission
  - Admin alerted when a new complaint arrives
  - Status change updates (Pending / Under Review / In Progress / Resolved / Rejected)
  - Complaint edited confirmation
  - Password reset link
- Security: bcrypt password hashing (auto-upgrades old MD5), prepared statements, CSRF protection, XSS output escaping, validated image uploads, protected includes/uploads folders

---

## Requirements

- XAMPP (or any Apache + PHP 8 + MySQL stack)
- A Gmail account with an **App Password** for sending emails

---

## Setup

1. **Copy the project** into `C:\xampp\htdocs\swsc_cmp` (or your web root).

2. **Start Apache and MySQL** from the XAMPP Control Panel.

3. **Create the database**:
   - Open phpMyAdmin: <http://localhost/phpmyadmin>
   - Import `database.sql` (creates `swsc_cmp_db` plus seed data).

4. **Set your email credentials** in `includes/mail_config.php`:
   - `MAIL_USERNAME` and `MAIL_FROM` → your Gmail address
   - `MAIL_PASSWORD` → your 16-character Gmail App Password
     (Google Account → Security → 2-Step Verification → App passwords)
   - `ADMIN_EMAILS` → the address where new-complaint notifications go
   - `BASE_URL` → change to your live domain when deploying

5. **Open the portal**: <http://localhost/swsc_cmp>

> **No emails? Don't guess — check:**
> 1. Open the portal as **Admin → Admin Dashboard → Email Settings** and hit **Send Test Email**. It shows the SMTP result immediately.
> 2. Failed sends are logged in `logs/mail_errors.log` with the real reason (e.g. `SMTP Error: Could not authenticate.`).
> 3. Likely cause: `MAIL_PASSWORD` is empty in `includes/mail_config.php`, or the complaint was submitted **anonymously** (anonymous complaints intentionally send no emails).

---

## Default Admin Account

| Role  | Email                          | Password   |
|-------|--------------------------------|------------|
| Admin | `admin@swsc.edu.np`            | `admin123` |

> **Change this password after first login.** Students and teachers register themselves through the portal.

---

## User Guide

### Student / Teacher
1. Register (or login).
2. Click **New Complaint** → fill category, title, description, priority, optional image, optional anonymous.
3. Note your **Tracking ID** (also emailed to you).
4. Manage complaints in **My Complaints** (edit/delete while Pending, view details anytime).
5. Or track any complaint publicly at **Track Complaint** using its Tracking ID.

### Admin
1. Login with the admin account.
2. **Admin Dashboard** → overview stats and recent complaints.
3. **Manage All Complaints** → filter by status / priority / role.
4. Open a complaint → **View** to change status and add resolution remarks *(submitter is emailed automatically)*.
5. **Export CSV** to download the filtered list as a report.

---

## Important: One-Time Password Migration

Existing accounts created with the old system use MD5 hashes. They keep working — on their next successful login the password is **automatically upgraded to a secure bcrypt hash**. No data is lost.

---

## Project Structure

```
swsc_cmp/
├── index.php              # Landing page
├── login.php / register.php / logout.php
├── forgot_password.php / reset_password.php
├── track.php              # Public tracking by ID
├── complaint_detail.php   # Logged-in user complaint details
├── edit_complaint.php / delete_complaint.php
├── admin/                 # Admin dashboard, list, view, CSV export
├── student/               # Student dashboard, submit, list
├── teacher/               # Teacher dashboard, submit, list
├── includes/              # db.php (core), header/footer, mail_config.php
├── mailer/                # PHPMailer library
├── uploads/               # Evidence images (script execution blocked)
├── css/style.css
└── database.sql           # Schema + seed data
```

---

## Tech Notes

- **Email**: PHPMailer 6.9 with Gmail SMTP (`smtp.gmail.com:587`, TLS).
- **Passwords**: `password_hash()` (bcrypt); legacy MD5 auto-migration.
- **DB access**: PDO-style `mysqli` prepared statements throughout.
- **Uploads**: only JPEG/PNG/GIF/WebP up to 2 MB; stored with random names under `uploads/`.