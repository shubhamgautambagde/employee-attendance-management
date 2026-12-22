-- Employee Attendance Management - MySQL 8 / InnoDB / utf8mb4
-- All *_utc columns store UTC 'Y-m-d H:i:s'. Display timezone is a setting (default Asia/Kolkata).
CREATE TABLE IF NOT EXISTS settings (k VARCHAR(80) PRIMARY KEY, v TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS departments (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL UNIQUE, description VARCHAR(255) NULL, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS employees (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, code VARCHAR(40) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
 email VARCHAR(190) NOT NULL UNIQUE, phone VARCHAR(40) NULL, designation VARCHAR(120) NULL,
 department_id INT UNSIGNED NULL, manager_id INT UNSIGNED NULL, join_date DATE NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', created_at DATETIME NOT NULL,
 INDEX idx_emp_dept(department_id), INDEX idx_emp_manager(manager_id), INDEX idx_emp_status(status),
 CONSTRAINT fk_emp_dept FOREIGN KEY(department_id) REFERENCES departments(id) ON DELETE SET NULL,
 CONSTRAINT fk_emp_mgr FOREIGN KEY(manager_id) REFERENCES employees(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS users (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'employee',
 employee_id INT UNSIGNED NULL UNIQUE, is_active TINYINT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL,
 CONSTRAINT fk_user_emp FOREIGN KEY(employee_id) REFERENCES employees(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS shifts (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, start_time TIME NOT NULL, end_time TIME NOT NULL,
 unpaid_break_minutes INT NOT NULL DEFAULT 60, grace_minutes INT NOT NULL DEFAULT 10,
 weekdays VARCHAR(20) NOT NULL DEFAULT '1,2,3,4,5', is_active TINYINT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS shift_assignments (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, employee_id INT UNSIGNED NOT NULL, shift_id INT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL, created_at DATETIME NOT NULL, UNIQUE KEY uq_assign(employee_id,effective_from),
 INDEX idx_assign_emp(employee_id,effective_from),
 CONSTRAINT fk_as_emp FOREIGN KEY(employee_id) REFERENCES employees(id) ON DELETE CASCADE,
 CONSTRAINT fk_as_shift FOREIGN KEY(shift_id) REFERENCES shifts(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS attendance_days (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, employee_id INT UNSIGNED NOT NULL, work_date DATE NOT NULL,
 shift_id INT UNSIGNED NULL, check_in_utc DATETIME NULL, check_out_utc DATETIME NULL,
 corrected_in_utc DATETIME NULL, corrected_out_utc DATETIME NULL,
 break_minutes INT NOT NULL DEFAULT 0, worked_minutes INT NOT NULL DEFAULT 0,
 late_minutes INT NOT NULL DEFAULT 0, overtime_minutes INT NOT NULL DEFAULT 0, early_minutes INT NOT NULL DEFAULT 0,
 status VARCHAR(30) NOT NULL DEFAULT 'open', source VARCHAR(30) NOT NULL DEFAULT 'web',
 created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
 UNIQUE KEY uq_day(employee_id,work_date), INDEX idx_day_date(work_date), INDEX idx_day_status(status),
 CONSTRAINT fk_day_emp FOREIGN KEY(employee_id) REFERENCES employees(id) ON DELETE CASCADE,
 CONSTRAINT fk_day_shift FOREIGN KEY(shift_id) REFERENCES shifts(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS punches (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, attendance_day_id INT UNSIGNED NOT NULL, employee_id INT UNSIGNED NOT NULL,
 type VARCHAR(20) NOT NULL, punched_at_utc DATETIME NOT NULL, latitude DECIMAL(10,7) NULL, longitude DECIMAL(10,7) NULL,
 geofence_status VARCHAR(30) NOT NULL DEFAULT 'not_checked', note VARCHAR(255) NULL, created_at DATETIME NOT NULL,
 INDEX idx_punch_day(attendance_day_id), INDEX idx_punch_emp(employee_id,punched_at_utc),
 CONSTRAINT fk_punch_day FOREIGN KEY(attendance_day_id) REFERENCES attendance_days(id) ON DELETE CASCADE,
 CONSTRAINT fk_punch_emp FOREIGN KEY(employee_id) REFERENCES employees(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS break_entries (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, attendance_day_id INT UNSIGNED NOT NULL, employee_id INT UNSIGNED NOT NULL,
 started_at_utc DATETIME NOT NULL, ended_at_utc DATETIME NULL, minutes INT NULL, created_at DATETIME NOT NULL,
 INDEX idx_break_day(attendance_day_id),
 CONSTRAINT fk_break_day FOREIGN KEY(attendance_day_id) REFERENCES attendance_days(id) ON DELETE CASCADE,
 CONSTRAINT fk_break_emp FOREIGN KEY(employee_id) REFERENCES employees(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS holidays (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, holiday_date DATE NOT NULL UNIQUE, name VARCHAR(160) NOT NULL, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS leave_requests (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, employee_id INT UNSIGNED NOT NULL, leave_type VARCHAR(40) NOT NULL,
 start_date DATE NOT NULL, end_date DATE NOT NULL, reason VARCHAR(500) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'pending',
 decided_by INT UNSIGNED NULL, decided_at_utc DATETIME NULL, decision_note VARCHAR(500) NULL, created_at DATETIME NOT NULL,
 INDEX idx_leave_emp(employee_id,status),
 CONSTRAINT fk_leave_emp FOREIGN KEY(employee_id) REFERENCES employees(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correction_requests (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, attendance_day_id INT UNSIGNED NULL, employee_id INT UNSIGNED NOT NULL,
 work_date DATE NOT NULL, proposed_in_utc DATETIME NOT NULL, proposed_out_utc DATETIME NOT NULL,
 reason VARCHAR(500) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'pending',
 decided_by INT UNSIGNED NULL, decided_at_utc DATETIME NULL, decision_note VARCHAR(500) NULL, created_at DATETIME NOT NULL,
 INDEX idx_corr_emp(employee_id,status),
 CONSTRAINT fk_corr_emp FOREIGN KEY(employee_id) REFERENCES employees(id) ON DELETE CASCADE,
 CONSTRAINT fk_corr_day FOREIGN KEY(attendance_day_id) REFERENCES attendance_days(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS approval_events (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, entity_type VARCHAR(40) NOT NULL, entity_id INT UNSIGNED NOT NULL,
 actor_user_id INT UNSIGNED NULL, action VARCHAR(40) NOT NULL, note VARCHAR(500) NULL, created_at DATETIME NOT NULL,
 INDEX idx_appr(entity_type,entity_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS audit_logs (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, actor_user_id INT UNSIGNED NULL, action VARCHAR(80) NOT NULL,
 entity VARCHAR(80) NULL, entity_id INT UNSIGNED NULL, details VARCHAR(1000) NULL, ip VARCHAR(64) NULL, created_at DATETIME NOT NULL,
 INDEX idx_audit_created(created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS login_attempts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, ip VARCHAR(64) NULL, attempted_at DATETIME NOT NULL, INDEX idx_login(email,attempted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO settings(k,v) VALUES ('timezone','Asia/Kolkata'),('app_name','AttendanceDesk'),('geofence_enabled','0'),('geofence_lat',''),('geofence_lng',''),('geofence_radius_m','300'),('geofence_enforce','0');
