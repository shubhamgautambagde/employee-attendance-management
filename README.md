# AttendanceDesk — Employee Attendance Management

Core PHP 8.3 + MySQL 8 (PDO prepared statements, no framework, no Composer, vanilla CSS/JS).
Employee check-in/out with breaks, shifts (incl. overnight), corrections with manager approval
and immutable original punches, leave, holidays, exceptions, monthly reports + CSV export,
role-based access (admin / manager / employee) and an audit log.

## Quick demo (SQLite fallback, sample data)
No config needed — without `config/config.php` the app runs in a clearly-labeled **DEMO MODE**
on SQLite (`storage/demo.sqlite`) with fictional sample employees/attendance:

```bash
php -S localhost:8080 -t public
# open http://localhost:8080
```
Demo logins (sample only — never use in production):
| Role | Email | Password |
|---|---|---|
| Admin | admin@demo.local | Admin@123 |
| Manager | manager@demo.local | Manager@123 |
| Employee | employee@demo.local | Employee@123 |

Delete `storage/demo.sqlite` to reset the demo.

## Production install (MySQL, cPanel/shared hosting)
1. In cPanel: select PHP 8.3+, enable `pdo_mysql`, create a MySQL database + user (least
   privileges: SELECT/INSERT/UPDATE/DELETE/CREATE/ALTER/INDEX on that DB only).
2. Upload the project. Point the domain/subdomain **document root at `public/`** if your host
   allows; otherwise keep the included `.htaccess` files (root forwards to `public/`, and
   `app/`, `config/`, `storage/`, `database/` deny web access — verify after upload).
3. Visit `install.php`, enter DB details and **your chosen** admin password (min 10 chars).
   It imports `database/schema.sql`, creates the admin, writes `config/config.php` and locks
   itself. It refuses to run over an existing install/database. **Delete `public/install.php`.**
   Manual alternative: import `database/schema.sql`, copy `config/config.example.php` to
   `config/config.php`, insert your admin user with a `password_hash()` value.
4. Enable HTTPS. Login as admin → Settings (app name, timezone, optional geofence),
   Departments → Employees (optionally create logins) → Shifts → assign shifts → Holidays.
5. Cron (optional, flags stale open shifts in the audit log; never fabricates check-outs):
   `30 23 * * * php /home/USER/app/scripts/cron.php >> /home/USER/app/storage/cron.log 2>&1`

## How attendance math works
- All timestamps stored in **UTC**; display, work-date and shift windows use the configured
  timezone (Settings, default `Asia/Kolkata`). Elapsed minutes use real timestamps, so
  overnight shifts and DST transitions are correct (tested).
- Work date = local date of check-in. One attendance day per employee per work date;
  a second open shift is prevented; checkout during a break is prevented.
- `late = max(0, check-in − shift start − grace)`; `worked = out − in − recorded breaks`;
  `scheduled net = shift length − unpaid break allowance`;
  `overtime = max(0, worked − scheduled net)`; `early = shift end − check-out`.
- Corrections: employee proposes corrected in/out + reason; manager (direct reports only) or
  admin approves/rejects with a note. Approval writes `corrected_*` fields and recomputes
  totals — **original punches are never modified** and stay visible on the day detail page,
  with an `approval_events` + audit trail. Nobody can approve their own correction/leave.
- Employees see only their own records (enforced in SQL scope and per-record checks);
  managers see themselves + direct reports; admins see all.

## Features
Dashboard metrics · check-in/out + break tracking · optional consented browser geolocation
with site geofence flagging (optional blocking) · employee roster (search/filter/pagination) ·
departments · shifts & effective-dated assignments · holidays · leave apply/approve/cancel
(overlap-checked) · correction workflow · exceptions (late / missing check-out / early /
outside geofence) · monthly report + CSV (summary and raw) · user/role management ·
settings · audit log · login rate-limiting, CSRF tokens, session hardening, output escaping.

## Not connected (honest labelling — nothing is faked)
- **Biometric/RFID devices: not connected.** Punches are web-only; there is no device sync.
- **GPS/geofence:** only a one-off, consented, *browser-reported* point per punch. It can be
  inaccurate or spoofed; flags are a signal, not proof. No continuous tracking.
- **Email/SMS notifications: not connected** (no provider configured).
- **Payroll payout / payroll API: not connected** — use the CSV export; absent figures in the
  monthly report are labeled estimates (Mon–Fri − holidays − present − approved leave).
- Privacy/Terms pages are placeholders for owner/legal review.

## Tests
```bash
php tests/run.php        # 40 assertions: hours/late/overtime/overnight/DST, state machine,
                         # correction history preservation, ownership, leave rules, geofence
find . -name '*.php' -exec php -l {} \;
```

## Structure
```
public/     index.php (front controller + views), install.php, assets/
app/        bootstrap.php (config/session/demo seed), service.php (workflows), math.php (pure math)
config/     config.example.php (live config.php is git-ignored / never shipped)
database/   schema.sql (MySQL), schema_sqlite.sql (demo fallback)
scripts/    cron.php
tests/      run.php
storage/    demo.sqlite + logs (web-denied)
```
Backup: dump MySQL (`mysqldump`) + keep `config/config.php` safe; restore = import dump,
restore config. Retention of punches/audit is an owner policy decision — nothing auto-deletes.

## Pricing (suggested plans, INR)
The app itself has no built-in billing or plan enforcement — these are suggested
selling plans for whoever hosts/offers it, in Indian Rupees:
- **Free — ₹0/month:** self-hosted demo / small-team trial on your own hosting.
- **Starter — ₹999/month:** hosted setup for a small team (attendance, shifts, leave, reports).
- **Business — ₹2,499/month:** hosted setup for a larger team with priority setup support.
Confirm inclusions before selling; payment collection is not built into the app.

## Demo
A static product demo page lives in `demo/index.html`. It is a preview only — the full
PHP + MySQL app needs its own hosting and does not run on GitHub Pages.
Repository: https://github.com/shubhamgautambagde/employee-attendance-management
