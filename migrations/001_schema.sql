-- ============================================
-- Migration: 001_schema
-- @description: Database schema and seed data
-- ============================================

CREATE TABLE areas (
 id TEXT PRIMARY KEY,
 name TEXT NOT NULL UNIQUE,
 color TEXT DEFAULT '#3b82f6'
, updated_at TEXT);

CREATE TABLE employees (
 id TEXT PRIMARY KEY,
 name TEXT NOT NULL,
 weekly_hours REAL NOT NULL,
 can_lead INTEGER DEFAULT 0,
 email TEXT,
 active INTEGER DEFAULT 1,
 work_days TEXT DEFAULT '1,2,3,4,5,6,7',
 work_days_strict INTEGER DEFAULT 1
, works_holidays INTEGER DEFAULT 1, works_holidays_strict INTEGER DEFAULT 0, annual_leave_days REAL DEFAULT 30, updated_at TEXT, birth_date DATE, calendar_feed_allowed INTEGER DEFAULT 1,
 anonymized INTEGER NOT NULL DEFAULT 0);

CREATE TABLE employee_areas (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 employee_id TEXT NOT NULL,
 area_id TEXT NOT NULL,
 UNIQUE (employee_id, area_id),
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
 FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE CASCADE
);
CREATE INDEX idx_employee_areas_area ON employee_areas(area_id);

CREATE TABLE shifts (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 year INTEGER NOT NULL,
 week INTEGER NOT NULL,
 weekday INTEGER NOT NULL CHECK (weekday BETWEEN 1 AND 7),
 area_id TEXT NOT NULL,
 name TEXT NOT NULL,
 start_time TEXT NOT NULL,
 end_time TEXT NOT NULL,
 hours REAL NOT NULL,
 required_staff INTEGER NOT NULL,
 needs_lead INTEGER DEFAULT 0,
 color TEXT DEFAULT '#3b82f6', updated_at TEXT, group_id TEXT DEFAULT NULL, group_name TEXT NULL, qualification_id INTEGER REFERENCES qualifications(id) ON DELETE SET NULL, template_id INTEGER,
 FOREIGN KEY (area_id) REFERENCES areas(id)
);

CREATE TABLE absence_types (
 id TEXT PRIMARY KEY,
 name TEXT NOT NULL UNIQUE,
 color TEXT NOT NULL
, requestable_by_employee INTEGER DEFAULT 0, has_allowance INTEGER DEFAULT 0, half_days_allowed INTEGER DEFAULT 0, lead_time_days INTEGER DEFAULT 0, requires_approval INTEGER DEFAULT 1, requires_substitute INTEGER DEFAULT 0, max_concurrent_per_area INTEGER DEFAULT NULL, max_concurrent_total INTEGER DEFAULT NULL, annual_allowance REAL DEFAULT NULL);

CREATE TABLE user_sessions (
 id TEXT PRIMARY KEY,
 user_id TEXT NOT NULL,
 token TEXT NOT NULL UNIQUE,
 expires_at DATETIME NOT NULL,
 ip_address TEXT,
 user_agent TEXT,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 last_activity DATETIME DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE user_areas (
 user_id TEXT NOT NULL,
 area_id TEXT NOT NULL,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (user_id, area_id),
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE CASCADE
);

CREATE TABLE audit_log (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 user_id TEXT,
 username TEXT NOT NULL,
 action TEXT NOT NULL,
 entity_type TEXT NOT NULL,
 entity_id TEXT,
 entity_name TEXT,
 old_data TEXT,
 new_data TEXT,
 ip_address TEXT,
 user_agent TEXT,
 timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE password_reset_tokens (
 id TEXT PRIMARY KEY,
 user_id TEXT NOT NULL,
 -- Tokens of all tables are stored only as SHA-256 (Auth::tokenHash)
 token TEXT NOT NULL UNIQUE,
 expires_at DATETIME NOT NULL,
 used_at DATETIME,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE area_pools (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 area_id TEXT NOT NULL,
 kind TEXT NOT NULL CHECK (kind IN ('weekend', 'night')),
 employee_id TEXT NOT NULL,
 added_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE CASCADE,
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
 UNIQUE(area_id, kind, employee_id)
);

CREATE TABLE availability_rules (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 employee_id TEXT NOT NULL,
 kind TEXT NOT NULL CHECK (kind IN ('weekday', 'time_window')),
 weekdays TEXT,
 start_time TEXT,
 end_time TEXT,
 strictness TEXT NOT NULL DEFAULT 'hard' CHECK (strictness IN ('hard', 'soft')),
 description TEXT,
 only_available INTEGER DEFAULT 0,
 active INTEGER DEFAULT 1,
 valid_from DATE,
 valid_until DATE,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
);

CREATE TABLE week_templates (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 name TEXT NOT NULL UNIQUE,
 description TEXT,
 is_favorite INTEGER DEFAULT 0,
 source_week INTEGER,
 source_year INTEGER,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE week_template_shifts (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 template_id INTEGER NOT NULL,
 weekday INTEGER NOT NULL CHECK (weekday BETWEEN 1 AND 7),
 name TEXT NOT NULL,
 start_time TEXT NOT NULL,
 end_time TEXT NOT NULL,
 hours REAL NOT NULL,
 required_staff INTEGER DEFAULT 1,
 area_id TEXT NOT NULL,
 needs_lead INTEGER DEFAULT 0, group_id TEXT DEFAULT NULL, color TEXT DEFAULT '#3b82f6', group_name TEXT NULL, qualification_id INTEGER REFERENCES qualifications(id) ON DELETE SET NULL,
 FOREIGN KEY (template_id) REFERENCES week_templates(id) ON DELETE CASCADE,
 FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE CASCADE
);

CREATE TABLE shift_template_runs (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 template_id INTEGER NOT NULL,
 generated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 from_week INTEGER NOT NULL,
 from_year INTEGER NOT NULL,
 to_week INTEGER NOT NULL,
 to_year INTEGER NOT NULL,
 shift_count INTEGER NOT NULL,
 user_id INTEGER,
 FOREIGN KEY (template_id) REFERENCES shift_templates(id) ON DELETE CASCADE,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE public_holidays (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 date TEXT NOT NULL,
 name TEXT NOT NULL,
 recurring INTEGER DEFAULT 0,
 state TEXT,
 half_day INTEGER DEFAULT 0,
 active INTEGER DEFAULT 1,
 source TEXT,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(date, state)
);

CREATE TABLE calendar_tokens (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 employee_id TEXT NOT NULL,
 token TEXT NOT NULL UNIQUE,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 last_access TIMESTAMP,
 active INTEGER DEFAULT 1,
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
);

CREATE TABLE leave_blackouts (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 start_date DATE NOT NULL,
 end_date DATE NOT NULL,
 label TEXT NOT NULL,
 area_id TEXT,
 kind TEXT NOT NULL DEFAULT 'block' CHECK(kind IN ('block', 'warning')),
 created_by TEXT,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE CASCADE
);

CREATE TABLE special_leave_reasons (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 label TEXT NOT NULL,
 days REAL NOT NULL,
 requestable_by_employee INTEGER DEFAULT 1,
 requires_proof INTEGER DEFAULT 0,
 active INTEGER DEFAULT 1
);

CREATE TABLE display_tokens (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 token TEXT NOT NULL UNIQUE,
 name TEXT NOT NULL,
 area_ids TEXT,
 mode TEXT DEFAULT 'in_house',
 theme TEXT DEFAULT 'auto',
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME,
 last_used DATETIME,
 active INTEGER DEFAULT 1
);

CREATE TABLE display_sessions (
 session_token TEXT PRIMARY KEY,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 area_ids TEXT,
 mode TEXT,
 theme TEXT
, display_token_id INTEGER REFERENCES display_tokens(id) ON DELETE CASCADE, user_id TEXT, password_stamp TEXT);

CREATE TABLE shift_breaks (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 shift_id TEXT NOT NULL,
 start_time TEXT NOT NULL,
 end_time TEXT NOT NULL,
 FOREIGN KEY (shift_id) REFERENCES shifts(id) ON DELETE CASCADE
);

CREATE TABLE schedule_changes (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 year INTEGER NOT NULL,
 week INTEGER NOT NULL,
 change_type TEXT NOT NULL,
 employee_id TEXT,
 date TEXT,
 shift_id INTEGER,
 old_value TEXT,
 new_value TEXT,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 changed_by TEXT,
 status TEXT DEFAULT 'pending'
, area_id TEXT);

CREATE TABLE user_backup_codes (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 user_id TEXT NOT NULL,
 code_hash TEXT NOT NULL,
 used INTEGER DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE messages (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 kind TEXT NOT NULL CHECK(kind IN ('announcement', 'day_note', 'week_note', 'event')),
 title TEXT NOT NULL,
 body TEXT,
 category TEXT DEFAULT 'info' CHECK(category IN ('info', 'appointment', 'important', 'warning')),
 color TEXT DEFAULT '#3b82f6',
 date DATE,
 week INTEGER,
 year INTEGER,
 valid_from DATETIME,
 valid_until DATETIME,
 area_id TEXT,
 show_on_display INTEGER DEFAULT 0,
 show_in_portal INTEGER DEFAULT 1,
 show_as_modal INTEGER DEFAULT 1,
 priority INTEGER DEFAULT 0,
 pinned INTEGER DEFAULT 0,
 event_start_time TIME,
 event_end_time TIME,
 event_location TEXT,
 active INTEGER DEFAULT 1,
 created_by TEXT,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME DEFAULT CURRENT_TIMESTAMP, ask_response INTEGER NOT NULL DEFAULT 0,
 FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE SET NULL,
 FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE message_reads (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 message_id INTEGER NOT NULL,
 employee_id TEXT NOT NULL,
 read_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(message_id, employee_id),
 FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
);

CREATE TABLE event_responses (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 message_id INTEGER NOT NULL,
 employee_id TEXT NOT NULL,
 status TEXT DEFAULT 'open' CHECK(status IN ('open', 'accepted', 'declined', 'maybe')),
 comment TEXT,
 updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(message_id, employee_id),
 FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
);

CREATE TABLE version_history (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 version TEXT NOT NULL,
 installed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 changelog TEXT,
 migrations_run TEXT
);

CREATE TABLE "users" (
 id TEXT PRIMARY KEY,
 username TEXT NOT NULL UNIQUE,
 email TEXT UNIQUE,
 password_hash TEXT NOT NULL,
 role TEXT NOT NULL DEFAULT 'employee',
 employee_id TEXT,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 last_login DATETIME,
 active INTEGER DEFAULT 1,
 must_change_password INTEGER DEFAULT 1,
 failed_login_attempts INTEGER DEFAULT 0,
 locked_until DATETIME,
 two_factor_secret TEXT,
 two_factor_enabled INTEGER DEFAULT 0, two_factor_last_step INTEGER,
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL
);

CREATE TABLE export_tokens (
 token TEXT PRIMARY KEY,
 user_id TEXT NOT NULL,
 scope TEXT NOT NULL,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 used_at DATETIME,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE assignments (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 year INTEGER NOT NULL,
 week INTEGER NOT NULL,
 shift_id TEXT NOT NULL,
 date TEXT NOT NULL,
 employee_id TEXT NOT NULL,
 as_lead INTEGER NOT NULL DEFAULT 0 CHECK (as_lead IN (0, 1)),
 updated_at TEXT,
 FOREIGN KEY (employee_id) REFERENCES employees(id),
 UNIQUE(shift_id, date, employee_id, as_lead)
);

CREATE TABLE company_holidays (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 start_date DATE NOT NULL,
 end_date DATE NOT NULL,
 label TEXT NOT NULL,
 deducts_leave INTEGER DEFAULT 1,
 applies_to_all INTEGER DEFAULT 1,
 created_by TEXT,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE company_holiday_employees (
 company_holiday_id INTEGER NOT NULL,
 employee_id TEXT NOT NULL,
 PRIMARY KEY (company_holiday_id, employee_id),
 FOREIGN KEY (company_holiday_id) REFERENCES company_holidays(id) ON DELETE CASCADE,
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
);

CREATE TABLE week_template_breaks (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 template_shift_id INTEGER NOT NULL,
 start_time TEXT NOT NULL,
 end_time TEXT NOT NULL,
 FOREIGN KEY (template_shift_id) REFERENCES week_template_shifts(id) ON DELETE CASCADE
);

CREATE TABLE two_factor_attempts (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 user_id TEXT NOT NULL,
 ip TEXT,
 attempted_at DATETIME DEFAULT (datetime('now')),
 success INTEGER DEFAULT 0
);

CREATE TABLE shift_template_breaks (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 template_id INTEGER NOT NULL,
 start_time TEXT NOT NULL,
 end_time TEXT NOT NULL,
 FOREIGN KEY (template_id) REFERENCES shift_templates(id) ON DELETE CASCADE
);

CREATE TABLE login_attempts (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 ip TEXT NOT NULL,
 attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE week_releases (
 year INTEGER NOT NULL,
 week INTEGER NOT NULL,
 area_id TEXT NOT NULL,
 status TEXT NOT NULL DEFAULT 'released',
 released_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 released_by TEXT,
 PRIMARY KEY (year, week, area_id),
 FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE CASCADE
);

CREATE TABLE qualifications (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 name TEXT NOT NULL UNIQUE COLLATE NOCASE,
 description TEXT,
 required INTEGER NOT NULL DEFAULT 0,
 active INTEGER NOT NULL DEFAULT 1,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE employee_qualifications (
 employee_id TEXT NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
 qualification_id INTEGER NOT NULL REFERENCES qualifications(id) ON DELETE CASCADE,
 valid_until DATE,
 PRIMARY KEY (employee_id, qualification_id)
);

CREATE TABLE settings (
 section TEXT NOT NULL,
 key TEXT NOT NULL,
 value TEXT NOT NULL DEFAULT '',
 updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (section, key)
 );

CREATE TABLE "shift_templates" (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 name TEXT NOT NULL,
 area_id TEXT NOT NULL,
 recurrence TEXT NOT NULL CHECK(recurrence IN ('weekly', 'every_x_weeks', 'monthly')),
 recurrence_interval INTEGER DEFAULT 1,
 weekdays TEXT,
 day_of_month INTEGER CHECK(day_of_month IS NULL OR (day_of_month >= 1 AND day_of_month <= 31)),
 start_time TEXT NOT NULL,
 end_time TEXT NOT NULL,
 required_staff INTEGER DEFAULT 1,
 needs_lead INTEGER DEFAULT 0,
 valid_from DATE NOT NULL,
 valid_until DATE,
 skip_holidays INTEGER DEFAULT 1,
 active INTEGER DEFAULT 1,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 qualification_id INTEGER REFERENCES qualifications(id) ON DELETE SET NULL,
 FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE CASCADE
);

CREATE TABLE "leave_allowances" (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 employee_id TEXT NOT NULL,
 absence_type_id INTEGER NOT NULL,
 year INTEGER NOT NULL,
 entitlement REAL NOT NULL,
 entitlement_manual INTEGER DEFAULT 0,
 carry_over REAL, -- NULL: remaining vacation of the previous year; a value: set by hand or frozen by the data cleanup
 carry_over_frozen INTEGER NOT NULL DEFAULT 0, -- 1: value stored by the data cleanup, not by hand
 carry_over_expires_on DATE, -- NULL: the date from the leave rule of the previous year (unless carry_over_no_expiry)
 carry_over_no_expiry INTEGER NOT NULL DEFAULT 0, -- 1: set by hand, the carry-over never expires, whatever the rules say
 taken_archived REAL NOT NULL DEFAULT 0,
 taken_archived_late REAL NOT NULL DEFAULT 0, -- part of taken_archived after the expiry date of the carry-over (did not use it)
 requires_presence INTEGER NOT NULL DEFAULT 0, -- 1: created by the data cleanup for an employee not there in the year; it leaves remaining vacation only once he is
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
 FOREIGN KEY (absence_type_id) REFERENCES absence_types(id),
 UNIQUE(employee_id, absence_type_id, year)
);

-- Leave rules of closed years (past years stay fixed):
-- the leave settings that shape entitlement, carry-over and expiry, as they
-- applied in the year, stored before they change. A year without an entry
-- follows the next later entry, else the current settings (LeaveRules).
CREATE TABLE leave_rules (
 year INTEGER PRIMARY KEY,
 carry_over_mode TEXT NOT NULL,
 carry_over_expiry_months TEXT NOT NULL,
 default_annual_days TEXT NOT NULL,
 part_time_pro_rata TEXT NOT NULL,
 counted_weekdays TEXT NOT NULL,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE absences (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 employee_id TEXT NOT NULL,
 type_id TEXT NOT NULL,
 start_date TEXT NOT NULL,
 end_date TEXT NOT NULL,
 note TEXT,
 status TEXT DEFAULT 'approved',
 requested_at DATETIME,
 requested_by TEXT,
 decided_by TEXT,
 decided_at DATETIME,
 rejection_reason TEXT,
 substitute_id TEXT,
 days REAL,
 half_day_start INTEGER DEFAULT 0,
 half_day_end INTEGER DEFAULT 0,
 cancellation_reason TEXT,
 updated_at TEXT,
 special_leave_reason_id INTEGER REFERENCES special_leave_reasons(id),
 company_holiday_id INTEGER REFERENCES company_holidays(id) ON DELETE SET NULL,
 FOREIGN KEY (employee_id) REFERENCES employees(id),
 FOREIGN KEY (type_id) REFERENCES absence_types(id)
);

CREATE INDEX idx_sessions_user ON user_sessions(user_id);
CREATE INDEX idx_sessions_expires ON user_sessions(expires_at);
CREATE INDEX idx_audit_user ON audit_log(user_id);
CREATE INDEX idx_audit_entity ON audit_log(entity_type, entity_id);
CREATE INDEX idx_audit_timestamp ON audit_log(timestamp);
CREATE INDEX idx_reset_user ON password_reset_tokens(user_id);
CREATE INDEX idx_area_pools_employee ON area_pools(employee_id);
CREATE INDEX idx_availability_rules_employee ON availability_rules(employee_id);
CREATE INDEX idx_availability_rules_active ON availability_rules(active);
CREATE INDEX idx_availability_rules_kind ON availability_rules(kind);
CREATE INDEX idx_week_templates_favorite ON week_templates(is_favorite);
CREATE INDEX idx_week_template_shifts_template ON week_template_shifts(template_id);
CREATE INDEX idx_week_template_shifts_area ON week_template_shifts(area_id);
CREATE INDEX idx_shift_template_runs_template ON shift_template_runs(template_id);
CREATE INDEX idx_shift_template_runs_period ON shift_template_runs(from_year, from_week, to_year, to_week);
CREATE INDEX idx_public_holidays_active ON public_holidays(active);
CREATE INDEX idx_public_holidays_year ON public_holidays(substr(date, 1, 4));
CREATE INDEX idx_public_holidays_state ON public_holidays(state);
CREATE INDEX idx_calendar_tokens_employee ON calendar_tokens(employee_id, active);
CREATE INDEX idx_leave_blackouts_date ON leave_blackouts(start_date, end_date);
CREATE INDEX idx_display_tokens_active ON display_tokens(active);
CREATE INDEX idx_display_sessions_expires ON display_sessions(expires_at);
CREATE INDEX idx_shift_breaks_shift ON shift_breaks(shift_id);
CREATE INDEX idx_schedule_changes_week ON schedule_changes(year, week);
CREATE INDEX idx_schedule_changes_employee ON schedule_changes(employee_id);
CREATE INDEX idx_schedule_changes_status ON schedule_changes(status);
CREATE INDEX idx_backup_codes_user ON user_backup_codes(user_id, used);
CREATE INDEX idx_messages_kind ON messages(kind);
CREATE INDEX idx_messages_date ON messages(date);
CREATE INDEX idx_messages_week ON messages(week, year);
CREATE INDEX idx_messages_valid ON messages(valid_from, valid_until);
CREATE INDEX idx_messages_active ON messages(active);
CREATE INDEX idx_messages_area ON messages(area_id);
CREATE INDEX idx_message_reads_employee ON message_reads(employee_id);
CREATE INDEX idx_event_responses_employee ON event_responses(employee_id);
CREATE INDEX idx_version_history_installed ON version_history(installed_at DESC);
CREATE INDEX idx_export_tokens_expires ON export_tokens(expires_at);
CREATE INDEX idx_export_tokens_user ON export_tokens(user_id);
CREATE INDEX idx_shifts_group ON shifts(group_id);
CREATE INDEX idx_company_holidays_date ON company_holidays(start_date, end_date);
CREATE INDEX idx_week_template_breaks_shift ON week_template_breaks(template_shift_id);
CREATE INDEX idx_users_employee ON users(employee_id);
CREATE INDEX idx_two_factor_attempts_user ON two_factor_attempts(user_id, attempted_at);
CREATE INDEX idx_shift_template_breaks_template ON shift_template_breaks(template_id);
CREATE INDEX idx_login_attempts_ip ON login_attempts(ip, attempted_at);
CREATE INDEX idx_employee_qualifications_q ON employee_qualifications(qualification_id);
CREATE INDEX idx_shift_templates_active ON shift_templates(active);
CREATE INDEX idx_shift_templates_area ON shift_templates(area_id);
CREATE INDEX idx_shift_templates_valid ON shift_templates(valid_from, valid_until);
CREATE INDEX idx_leave_allowances_employee ON leave_allowances(employee_id, year);
CREATE INDEX idx_leave_allowances_type ON leave_allowances(absence_type_id, year);
CREATE INDEX idx_absences_requested ON absences(requested_by);
CREATE INDEX idx_absences_decided_by ON absences(decided_by);
CREATE INDEX idx_absences_status_date ON absences(status, start_date);
CREATE INDEX idx_absences_special_leave_reason ON absences(special_leave_reason_id);
CREATE INDEX idx_shifts_year_week ON shifts(year, week);
CREATE INDEX idx_absences_employee_start ON absences(employee_id, start_date);

CREATE INDEX idx_assignments_date ON assignments(date);
CREATE INDEX idx_assignments_employee_date ON assignments(employee_id, date);
CREATE INDEX idx_assignments_year_week ON assignments(year, week);

-- Absence types
INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, lead_time_days, requires_approval, requires_substitute, max_concurrent_per_area, max_concurrent_total, annual_allowance) VALUES ('vacation', 'Urlaub', '#3b82f6', 1, 1, 1, 7, 1, 0, NULL, NULL, NULL);
INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, lead_time_days, requires_approval, requires_substitute, max_concurrent_per_area, max_concurrent_total, annual_allowance) VALUES ('sick', 'Abwesend', '#ef4444', 0, 0, 0, 0, 1, 0, NULL, NULL, NULL);
INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, lead_time_days, requires_approval, requires_substitute, max_concurrent_per_area, max_concurrent_total, annual_allowance) VALUES ('parental_leave', 'Elternzeit', '#8b5cf6', 0, 0, 0, 0, 1, 0, NULL, NULL, NULL);
INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, lead_time_days, requires_approval, requires_substitute, max_concurrent_per_area, max_concurrent_total, annual_allowance) VALUES ('training', 'Fortbildung', '#10b981', 0, 0, 0, 0, 1, 0, NULL, NULL, NULL);
INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, lead_time_days, requires_approval, requires_substitute, max_concurrent_per_area, max_concurrent_total, annual_allowance) VALUES ('other', 'Sonstiges', '#64748b', 0, 0, 0, 0, 1, 0, NULL, NULL, NULL);
INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, lead_time_days, requires_approval, requires_substitute, max_concurrent_per_area, max_concurrent_total, annual_allowance) VALUES ('special_leave', 'Sonderurlaub', '#9333ea', 1, 0, 0, 1, 1, 0, NULL, NULL, NULL);
INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, lead_time_days, requires_approval, requires_substitute, max_concurrent_per_area, max_concurrent_total, annual_allowance) VALUES ('overtime', 'Überstundenabbau', '#06b6d4', 1, 0, 1, 1, 1, 0, NULL, NULL, NULL);
INSERT INTO absence_types (id, name, color, requestable_by_employee, has_allowance, half_days_allowed, lead_time_days, requires_approval, requires_substitute, max_concurrent_per_area, max_concurrent_total, annual_allowance) VALUES ('company_holiday', 'Betriebsferien', '#f97316', 0, 0, 0, 0, 1, 0, NULL, NULL, NULL);

-- Reasons for special leave
INSERT INTO special_leave_reasons (id, label, days, requestable_by_employee, requires_proof, active) VALUES (1, 'Eigene Hochzeit', 2.0, 1, 0, 1);
INSERT INTO special_leave_reasons (id, label, days, requestable_by_employee, requires_proof, active) VALUES (2, 'Geburt eines Kindes', 1.0, 1, 0, 1);
INSERT INTO special_leave_reasons (id, label, days, requestable_by_employee, requires_proof, active) VALUES (3, 'Tod naher Angehöriger', 2.0, 1, 0, 1);
INSERT INTO special_leave_reasons (id, label, days, requestable_by_employee, requires_proof, active) VALUES (4, 'Umzug', 1.0, 1, 0, 1);

-- Public holidays: fixed recurring ones, nationwide movable ones 2025 to 2035, Corpus Christi 2025
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (1, '2025-01-01', 'Neujahr', 1, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (12, '2025-01-06', 'Heilige Drei Könige', 1, 'BY,BW,ST', 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (2, '2025-04-18', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (3, '2025-04-20', 'Ostersonntag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (4, '2025-04-21', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (5, '2025-05-01', 'Tag der Arbeit', 1, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (6, '2025-05-29', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (7, '2025-06-08', 'Pfingstsonntag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (8, '2025-06-09', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (13, '2025-06-19', 'Fronleichnam', 0, 'BW,BY,HE,NW,RP,SL', 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (14, '2025-08-15', 'Mariä Himmelfahrt', 1, 'BY,SL', 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (9, '2025-10-03', 'Tag der Deutschen Einheit', 1, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (15, '2025-10-31', 'Reformationstag', 1, 'BB,HB,HH,MV,NI,SN,ST,SH,TH', 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (16, '2025-11-01', 'Allerheiligen', 1, 'BW,BY,NW,RP,SL', 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (17, '2025-12-24', 'Heiligabend', 1, NULL, 1, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (10, '2025-12-25', '1. Weihnachtstag', 1, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (11, '2025-12-26', '2. Weihnachtstag', 1, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (18, '2025-12-31', 'Silvester', 1, NULL, 1, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (19, '2026-04-03', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (20, '2026-04-06', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (21, '2026-05-14', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (22, '2026-05-25', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (23, '2027-03-26', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (24, '2027-03-29', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (25, '2027-05-06', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (26, '2027-05-17', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (27, '2028-04-14', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (28, '2028-04-17', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (29, '2028-05-25', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (30, '2028-06-05', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (31, '2029-03-30', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (32, '2029-04-02', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (33, '2029-05-10', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (34, '2029-05-21', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (35, '2030-04-19', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (36, '2030-04-22', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (37, '2030-05-30', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (38, '2030-06-10', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (39, '2031-04-11', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (40, '2031-04-14', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (41, '2031-05-22', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (42, '2031-06-02', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (43, '2032-03-26', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (44, '2032-03-29', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (45, '2032-05-06', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (46, '2032-05-17', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (47, '2033-04-15', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (48, '2033-04-18', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (49, '2033-05-26', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (50, '2033-06-06', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (51, '2034-04-07', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (52, '2034-04-10', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (53, '2034-05-18', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (54, '2034-05-29', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (55, '2035-03-23', 'Karfreitag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (56, '2035-03-26', 'Ostermontag', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (57, '2035-05-03', 'Christi Himmelfahrt', 0, NULL, 0, 1, 'seed');
INSERT INTO public_holidays (id, date, name, recurring, state, half_day, active, source) VALUES (58, '2035-05-14', 'Pfingstmontag', 0, NULL, 0, 1, 'seed');
