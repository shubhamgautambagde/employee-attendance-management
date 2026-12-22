<div align="center">

# 🕘 AttendanceDesk

### Every punch, shift, and leave — clear at a glance.

**Employee attendance management for small teams** — web check-in/out with breaks, shifts (including overnight), corrections with manager approval, leave, holidays, exceptions, and monthly reports with CSV export.

[![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL 8](https://img.shields.io/badge/MySQL-8-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![No framework](https://img.shields.io/badge/Framework-None-success)](#-tech-stack)
[![Live Demo](https://img.shields.io/badge/Live%20Demo-Try%20it%20now-brightgreen)](https://shubhamgautambagde.github.io/employee-attendance-management/demo/)

</div>

---

## 🚀 Live Demo

### 👉 [**Try the AttendanceDesk live demo**](https://shubhamgautambagde.github.io/employee-attendance-management/demo/)

A **working interactive demo — try the tools in your browser**: mark check-in/out and breaks, add employees, apply for leave, submit a correction, and add holidays with sample data. No sign-up and no install needed.

> The demo is a static page (`demo/index.html`) that runs in your browser only and saves sample data in `localStorage` on your device. The full PHP/MySQL application does not run on GitHub Pages — it needs your own PHP hosting (see [Installation](#-installation)).

---

## ✨ Features

### 👥 People & access
- **Role-based access** — admin / manager / employee. Employees see only their own records (enforced in SQL scope and per-record checks); managers see themselves plus direct reports; admins see everyone.
- **Employee roster** — search, filter, and pagination, with departments and optional employee logins.
- **User & role management**, app settings (name, timezone, optional geofence), and an **audit log**.

### ⏱ Attendance, shifts & breaks
- **Check-in / check-out with break tracking** — one attendance day per employee per work date; a second open shift is prevented, and checkout during a break is prevented.
- **Shifts, including overnight shifts**, with effective-dated shift assignments and holidays.
- **Optional, consented browser geolocation** per punch, with site-geofence flagging and optional blocking (see honest limits below).
- **Correct time math** — all timestamps are stored in **UTC**; display, work-date, and shift windows use the configured timezone (default `Asia/Kolkata`). Elapsed minutes use real timestamps, so overnight shifts and DST transitions are correct (tested).
  - `late = max(0, check-in − shift start − grace)`
  - `worked = out − in − recorded breaks`
  - `scheduled net = shift length − unpaid break allowance`
  - `overtime = max(0, worked − scheduled net)`
  - `early = shift end − check-out`

### 📝 Corrections & leave
- **Corrections with a paper trail** — an employee proposes corrected in/out times with a reason; their manager (direct reports only) or an admin approves or rejects with a note. Approval writes `corrected_*` fields and recomputes totals — **original punches are never modified** and stay visible on the day detail page, with an `approval_events` and audit trail.
- **Leave** — apply / approve / cancel, with overlap checks.
- **Nobody can approve their own** correction or leave.

### 📊 Exceptions & reports
- **Dashboard metrics** from real attendance data.
- **Exceptions, spotted early** — late arrivals, missing check-outs, early departures, and outside-geofence punches.
- **Monthly report + CSV export** (summary and raw), ready to hand to payroll.
- **Login rate-limiting, CSRF tokens, session hardening, and output escaping** throughout.

---

## 🛠 Tech Stack

| Layer | Technology |
|---|---|
| Backend | Core PHP 8.3 — no framework, no Composer |
| Database | MySQL 8 via PDO prepared statements in production; labeled SQLite fallback for the local demo |
| Frontend | Vanilla CSS and JavaScript |
| Hosting | Any PHP hosting — cPanel / shared hosting works |
| Demo | Static HTML page on GitHub Pages (`demo/index.html`) |

---

## 💰 Pricing

| Plan | Price | Suggested inclusions |
|---|---|---|
| **Free** | **₹0/month** | Self-hosted demo / small-team trial on your own hosting — full source code, SQLite demo mode with sample data, check-in/out, shifts, leave, and reports |
| **Starter** | **₹999/month** | Hosted setup for a small team — everything in Free, installed for you, with MySQL production setup + HTTPS, departments/shifts/holidays configured, and a monthly CSV report walkthrough |
| **Business** | **₹2,499/month** | Hosted setup for a larger team — everything in Starter, priority setup and configuration support, role and manager-structure setup, and backup/update guidance |

> ⚠️ These are **suggested selling plans** for whoever hosts or offers the app. **The app itself has no built-in billing or plan enforcement** — confirm inclusions before selling, and collect payment your own way.

---

## 📦 Installation

### Quick local demo (SQLite fallback, sample data)

No config needed — without `config/config.php`, the app runs in a clearly labeled **DEMO MODE** on SQLite (`storage/demo.sqlite`) with fictional sample employees and attendance:

```bash
php -S localhost:8080 -t public
# open http://localhost:8080
```

Demo logins (sample only — never use in production):

| Role | Email | Password |
|---|---|---|
| Admin | `admin@demo.local` | `Admin@123` |
| Manager | `manager@demo.local` | `Manager@123` |
| Employee | `employee@demo.local` | `Employee@123` |

Delete `storage/demo.sqlite` to reset the demo.

### Production install (MySQL, cPanel / shared hosting)

1. In cPanel, select **PHP 8.3+**, enable `pdo_mysql`, and create a MySQL database and user with least privileges (SELECT / INSERT / UPDATE / DELETE / CREATE / ALTER / INDEX on that database only).
2. Upload the project. Point the domain/subdomain **document root at `public/`** if your host allows; otherwise keep the included `.htaccess` files (the root forwards to `public/`, and `app/`, `config/`, `storage/`, and `database/` deny web access — verify after upload).
3. Visit `install.php`, enter the database details and **your chosen** admin password (minimum 10 characters). It imports `database/schema.sql`, creates the admin, writes `config/config.php`, and locks itself. It refuses to run over an existing install/database. Then **delete `public/install.php`**.
   - Manual alternative: import `database/schema.sql`, copy `config/config.example.php` to `config/config.php`, and insert your admin user with a `password_hash()` value.
4. Enable HTTPS. Log in as admin → Settings (app name, timezone, optional geofence) → Departments → Employees (optionally create logins) → Shifts → assign shifts → Holidays.
5. Optional cron (flags stale open shifts in the audit log; it never fabricates check-outs):
   ```bash
   30 23 * * * php /home/USER/app/scripts/cron.php >> /home/USER/app/storage/cron.log 2>&1
   ```

### Tests

```bash
php tests/run.php        # 40 assertions: hours/late/overtime/overnight/DST, state machine,
                         # correction history preservation, ownership, leave rules, geofence
find . -name '*.php' -exec php -l {} \;
```

---

## 🧪 Demo vs. Full App — Honest Limits

Nothing here is faked; the UI labels these limits plainly.

| Area | Browser demo | Full app |
|---|---|---|
| Data | Sample data in your browser (`localStorage`) only — never sent anywhere | Real records in your MySQL database |
| Punches | Simulated in the browser | Timestamped web check-in/out records with breaks, shifts, and approvals |
| Biometric / RFID / face | **Not connected** | **Not connected** — punches are web-only; there is no device sync |
| GPS / geofence | Browser-reported point only | One-off, consented, *browser-reported* point per punch — it can be inaccurate or spoofed, so flags are a signal, not proof. No continuous tracking |
| Notifications | **Email/SMS not connected** | **Email/SMS not connected** (no provider configured) |
| Payroll | Not connected | **Payroll payout / payroll API not connected** — use the CSV export |

- Absent figures in the monthly report are labeled estimates (Mon–Fri − holidays − present − approved leave).
- Privacy/Terms pages are placeholders for owner/legal review.

---

## 📁 Project Structure

```text
employee-attendance-management/
├── public/
│   ├── index.php          # Front controller + views
│   ├── install.php        # One-time installer (delete after use)
│   └── assets/            # css/app.css, js/app.js
├── app/
│   ├── bootstrap.php      # Config, session, demo seed
│   ├── service.php        # Attendance workflows
│   └── math.php           # Pure attendance math
├── config/
│   └── config.example.php # Live config.php is git-ignored / never shipped
├── database/
│   ├── schema.sql         # MySQL schema
│   └── schema_sqlite.sql  # SQLite demo fallback schema
├── demo/
│   └── index.html         # Static interactive demo for GitHub Pages
├── scripts/
│   └── cron.php           # Flags stale open shifts (CLI)
├── tests/
│   └── run.php            # Test suite
└── storage/               # demo.sqlite + logs (web-denied)
```

**Backups:** dump MySQL (`mysqldump`) and keep `config/config.php` safe; restore = import the dump and restore the config. Retention of punches/audit records is an owner policy decision — nothing auto-deletes.

---

## 🔐 Security Notes

- PDO **prepared statements**; output escaping throughout.
- **CSRF tokens**, session hardening, and **login rate-limiting**.
- **Ownership scoping** — employees see only their own records; managers see direct reports; nobody approves their own correction or leave.
- **Immutable original punches** — corrections are stored separately with a full approval and audit trail.
- `.htaccess` rules deny web access to `app/`, `config/`, `storage/`, and `database/` (verify after upload, or point the document root at `public/`).
- The installer refuses to run over an existing install — and should be deleted after setup.

---

## 🗺 Roadmap & Owner Setup Checklist

**Before selling or going live, the owner should:**

- [ ] Decide your real plan inclusions and how you will collect payment (no billing is built in).
- [ ] Connect an email/SMS provider if you want notifications.
- [ ] Decide whether you need biometric/RFID hardware — it is not connected; punches are web-only.
- [ ] Review and replace the Privacy/Terms placeholders, and set a data-retention policy.
- [ ] Delete `public/install.php` after setup, enable HTTPS, and schedule regular MySQL backups.

**Known limitations / future steps:**

- No biometric/RFID/face-recognition device sync.
- Geofence flags rely on browser-reported location and are a signal, not proof.
- No payroll payout or payroll API — CSV export is the hand-off.

---

<div align="center">

**AttendanceDesk** — built by **Shubham Bagde** · [github.com/shubhamgautambagde](https://github.com/shubhamgautambagde)

Core PHP 8.3 + MySQL 8 · Vanilla CSS/JS · No framework, no Composer

</div>
