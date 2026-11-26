/**
 * OwnShift – demo data for a supermarket
 *
 * USAGE
 *   1. Set up a fresh instance (fresh install + setup.php), sign in as admin.
 *   2. Open the browser console (F12 → Console).
 *   3. Paste the whole content of this file, Enter. (Chrome may ask for
 *      "allow pasting" on the first paste.)
 *   4. Reload the page when done.
 *
 * Creates: branding, public holidays, 5 areas, ~30 employees (2 with logins),
 * shift templates for 6 weeks (previous week to +4), leave and absences and
 * assignments for the first 4 weeks. The last 2 weeks stay empty, so planning
 * can be shown live in the demo.
 *
 * All names are made up.
 *
 * ONLY FOR EMPTY DEMO INSTANCES – do not run on installations with real data.
 */
(async () => {
    // ===== CONFIGURATION =====
    const STORE_NAME = 'Demo-Markt';         // at most 50 characters, shown as app name
    const PRIMARY_COLOR = '#1d4f91';
    const STATE = 'NI';                      // public holidays: BW BY BE BB HB HH HE MV NI NW RP SL SN ST SH TH
    // Random password for the two demo logins, printed at the end
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    const pwRandom = crypto.getRandomValues(new Uint32Array(14));
    const DEMO_PASSWORD = 'Demo-' + Array.from(pwRandom, z => chars[z % chars.length]).join('') + '!1';
    const WEEKS_TOTAL = 6;                   // from the previous week
    const WEEKS_PLANNED = 4;                 // of these with assignments
    const MAX_OVERTIME = 0;                  // tolerance above contract hours per week
    const MIN_REST = 11 * 60;                // German working hours act § 5

    // ===== HELPERS =====
    const token = localStorage.getItem('auth_token') || sessionStorage.getItem('auth_token') || window.auth?.token;
    if (!token) { console.error('Nicht eingeloggt – bitte zuerst als Admin anmelden.'); return; }

    async function api(method, path, body) {
        const r = await fetch('api.php/' + path, {
            method,
            headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token },
            body: body ? JSON.stringify(body) : undefined
        });
        const text = await r.text();
        let json; try { json = JSON.parse(text); } catch { json = text; }
        if (!r.ok) throw new Error(`${method} ${path} → ${r.status}: ${json?.error?.message || text}`);
        // Success: { data: … }
        return json && typeof json === 'object' && 'data' in json ? json.data : json;
    }
    // Like generateId() in core/utils.js; crypto.randomUUID() needs HTTPS
    const newId = () => 'id_' + Date.now() + '_' + Math.random().toString(36).slice(2, 11);
    const pad = n => String(n).padStart(2, '0');
    const isoDate = d => `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}`;
    const plusDays = (d, n) => { const x = new Date(d); x.setUTCDate(x.getUTCDate() + n); return x; };
    function isoWeek(d) {
        const t = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate()));
        const day = t.getUTCDay() || 7;
        t.setUTCDate(t.getUTCDate() + 4 - day);
        const year = t.getUTCFullYear();
        return { year, week: Math.ceil(((t - Date.UTC(year, 0, 1)) / 864e5 + 1) / 7) };
    }
    const minutes = hhmm => { const [h, m] = hhmm.split(':').map(Number); return h * 60 + m; };
    // Deterministic randomness → the same data on every run
    let seed = 42;
    const random = () => (seed = (seed * 16807) % 2147483647) / 2147483647;

    // Weekdays as ISO numbers: 1 = Monday … 7 = Sunday
    const MON_SAT = [1, 2, 3, 4, 5, 6];
    const MON_FRI = [1, 2, 3, 4, 5];

    // Weeks: previous week to +WEEKS_TOTAL-2
    const today = new Date();
    const todayUtc = new Date(Date.UTC(today.getFullYear(), today.getMonth(), today.getDate()));
    const currentMonday = plusDays(todayUtc, -((todayUtc.getUTCDay() || 7) - 1));
    const weeks = [];
    for (let i = 0; i < WEEKS_TOTAL; i++) {
        const monday = plusDays(currentMonday, (i - 1) * 7);
        weeks.push({ monday, ...isoWeek(monday) });
    }
    const firstWeek = weeks[0], lastWeek = weeks[weeks.length - 1];

    // ===== SAFETY CHECK =====
    const existingAreas = await api('GET', 'areas');
    if (Array.isArray(existingAreas) && existingAreas.length > 0) {
        if (!confirm(`Es existieren bereits ${existingAreas.length} Bereiche. Demo-Daten trotzdem zusätzlich anlegen?`)) {
            console.warn('Abgebrochen.'); return;
        }
    }
    console.log(`Lege Demo-Daten an: KW ${firstWeek.week}/${firstWeek.year} bis KW ${lastWeek.week}/${lastWeek.year}`);

    // ===== 1. BRANDING =====
    try {
        await api('PUT', 'settings/branding', { app_name: STORE_NAME, primary_color: PRIMARY_COLOR });
        console.log('Branding gesetzt');
    } catch (e) { console.warn('Branding:', e.message); }

    // ===== 2. PUBLIC HOLIDAYS =====
    for (const year of new Set(weeks.map(w => w.monday.getUTCFullYear()).concat(lastWeek.year))) {
        try {
            await api('POST', 'public-holidays/import', { year, state: STATE });
            console.log(`Feiertage ${year} (${STATE}) importiert`);
        } catch (e) { console.warn(`Feiertage ${year}: ${e.message} – ggf. später unter Einstellungen importieren`); }
    }

    // ===== 3. AREAS =====
    const AREAS = {
        kasse:   { name: 'Kasse',               color: '#2563eb' },
        obst:    { name: 'Obst & Gemüse',       color: '#16a34a' },
        frische: { name: 'Frische-Theke',       color: '#dc2626' },
        waren:   { name: 'Warenverräumung',     color: '#d97706' },
        back:    { name: 'Backshop',            color: '#9333ea' }
    };
    for (const a of Object.values(AREAS)) {
        a.id = newId();
        await api('POST', 'areas', { id: a.id, name: a.name, color: a.color });
    }
    console.log(`${Object.keys(AREAS).length} Bereiche angelegt`);

    // ===== 4. EMPLOYEES =====
    // [name, areas, weekly hours, work days, annual leave, login?] – mini job ≈ 10 h/week
    const EMPLOYEES = [
        ['Sabine Krüger',     ['kasse', 'obst', 'frische', 'waren', 'back'], 40, MON_SAT, 30, { username: 'marktleitung', role: 'planner' }],
        ['Petra Hoffmann',    ['kasse'],            38.5, MON_SAT, 30],
        ['Mehmet Yıldız',     ['kasse', 'waren'],   38.5, MON_SAT, 30],
        ['Julia Neumann',     ['kasse'],            38.5, MON_SAT, 30, { username: 'julia.neumann', role: 'employee' }],
        ['Monika Schäfer',    ['kasse'],            25,   MON_FRI, 28],
        ['Anja Becker',       ['kasse', 'back'],    25,   MON_SAT, 28],
        ['Katrin Wolf',       ['kasse'],            25,   [1, 3, 5, 6], 28],
        ['Lena Schröder',     ['kasse'],            20,   MON_FRI, 26],
        ['Tim Braun',         ['kasse'],            10,   [5, 6], 20],
        ['Emily Zimmermann',  ['kasse'],            10,   [6, 4], 20],
        ['Lukas Hartmann',    ['kasse', 'waren'],   10,   [6, 3], 20],
        ['Svetlana Popović',  ['kasse'],            10,   MON_SAT, 20],
        ['Jessica Roth',      ['kasse'],            30,   MON_SAT, 28],
        ['Oliver Franke',     ['kasse', 'waren'],   25,   MON_SAT, 28],
        ['Nina Albrecht',     ['kasse', 'frische'], 25,   MON_SAT, 28],
        ['Thomas Richter',    ['obst'],             38.5, MON_SAT, 30],
        ['Ayşe Demir',        ['obst', 'waren'],    30,   MON_SAT, 28],
        ['Jonas Klein',       ['obst'],             10,   [5, 6], 20],
        ['Michael Lange',     ['frische'],          38.5, MON_SAT, 30],
        ['Birgit Koch',       ['frische'],          38.5, MON_SAT, 30],
        ['Sandra Weber',      ['frische'],          30,   MON_SAT, 28],
        ['Nicole Fischer',    ['frische', 'back'],  20,   MON_FRI, 26],
        ['Ralf Peters',       ['frische'],          25,   MON_SAT, 28],
        ['Andreas Schulz',    ['waren'],            38.5, MON_SAT, 30],
        ['Dennis Krause',     ['waren'],            25,   MON_SAT, 28],
        ['Marco Vogel',       ['waren'],            25,   MON_FRI, 28],
        ['Paul Werner',       ['waren'],            10,   [1, 2, 6], 20],
        ['Kevin Meyer',       ['waren'],            10,   [4, 5], 20],
        ['Claudia Schmitt',   ['back'],             38.5, MON_SAT, 30],
        ['Heike Lorenz',      ['back'],             30,   MON_SAT, 28],
        ['Marie Günther',     ['back'],             10,   [6, 5], 20]
    ];
    const employees = [];
    for (const [name, areaKeys, hours, work_days, annualLeave, login] of EMPLOYEES) {
        const employee = { id: newId(), name, areaIds: areaKeys.map(k => AREAS[k].id), hours, work_days };
        const payload = {
            id: employee.id, name, area_ids: employee.areaIds, weekly_hours: hours, work_days,
            annual_leave_days: annualLeave, active: 1, confirm_duplicate_name: true
        };
        if (login) {
            Object.assign(payload, {
                username: login.username, password: DEMO_PASSWORD, role: login.role,
                must_change_password: 0, send_invitation_email: false
            });
        }
        const res = await api('POST', 'employees', payload);
        if (res?.warning) console.warn(`${name}: ${res.warning}`);
        employees.push(employee);
    }
    console.log(`${employees.length} Mitarbeiter angelegt`);

    // ===== 5. SHIFT TEMPLATES + GENERATION =====
    // [area, name, start, end, required staff] – all Monday to Saturday, closed on Sunday
    const SHIFTS = [
        ['kasse',   'Kasse Früh',         '06:45', '14:00', 3],
        ['kasse',   'Kasse Spät',         '14:00', '21:15', 3],
        ['obst',    'O&G Früh',           '06:00', '13:00', 2],
        ['frische', 'Theke Früh',         '07:30', '14:30', 2],
        ['frische', 'Theke Spät',         '14:00', '20:30', 1],
        ['waren',   'Verräumung Früh',    '05:00', '11:00', 3],
        ['back',    'Backshop Früh',      '06:00', '13:00', 1],
        ['back',    'Backshop Spät',      '13:00', '20:00', 1]
    ];
    let generated = 0;
    for (const [area, name, start, end, required] of SHIFTS) {
        const res = await api('POST', 'shift-templates', {
            name, area_id: AREAS[area].id,
            recurrence: 'weekly', recurrence_interval: 1, weekdays: '1,2,3,4,5,6',
            start_time: start, end_time: end, required_staff: required, needs_lead: 0,
            valid_from: isoDate(firstWeek.monday), skip_holidays: 1,
            generate: true, skip_existing: true,
            generate_from_year: firstWeek.year, generate_from_week: firstWeek.week,
            generate_to_year: lastWeek.year, generate_to_week: lastWeek.week
        });
        generated += res?.generated_count || 0;
    }
    console.log(`${SHIFTS.length} Schichtvorlagen angelegt, ${generated} Schichten generiert`);

    // ===== 6. ABSENCES =====
    const employeeNamed = n => employees.find(m => m.name === n);
    const day = (weekIdx, weekdayIdx) => isoDate(plusDays(weeks[weekIdx].monday, weekdayIdx));
    const ABSENCES = [
        ['Petra Hoffmann',  'vacation',      0, 0, 0, 5, 'Herbsturlaub'],
        ['Thomas Richter',  'vacation',      1, 0, 1, 5, null],
        ['Birgit Koch',     'vacation',      2, 0, 3, 5, 'Familienurlaub'],
        ['Dennis Krause',   'vacation',      2, 2, 2, 5, null],
        ['Mehmet Yıldız',   'sick',       1, 1, 1, 3, null],
        ['Sandra Weber',    'training', 2, 2, 2, 2, 'HACCP-Schulung'],
        ['Claudia Schmitt', 'vacation',      4, 0, 4, 5, null]
    ];
    const absent = []; // {employeeId, from, to}
    for (const [name, type, weekFrom, dayFrom, weekTo, dayTo, note] of ABSENCES) {
        const employee = employeeNamed(name);
        const from = day(weekFrom, dayFrom), to = day(weekTo, dayTo);
        try {
            await api('POST', 'absences', { employee_id: employee.id, type_id: type, start_date: from, end_date: to, note });
            absent.push({ employeeId: employee.id, from, to });
        } catch (e) { console.warn(`Abwesenheit ${name}: ${e.message}`); }
    }
    console.log(`${absent.length} Abwesenheiten angelegt`);

    // ===== 7. ASSIGNMENTS =====
    const isAbsent = (employeeId, date) => absent.some(a => a.employeeId === employeeId && a.from <= date && a.to >= date);
    const shiftsPerEmployee = new Map(employees.map(m => [m.id, []])); // [{start, end}] in absolute minutes
    let assigned = 0, open = 0;

    for (let w = 0; w < WEEKS_PLANNED; w++) {
        const { year, week, monday } = weeks[w];
        const list = await api('GET', `shifts/${year}/${week}`);
        const shifts = (Array.isArray(list) ? list : list?.data || [])
            .map(s => {
                const wd = s.weekday - 1;
                const date = plusDays(monday, wd);
                const base = Math.round(date.getTime() / 60000);
                const start = base + minutes(s.start_time);
                let end = base + minutes(s.end_time);
                if (end <= start) end += 1440;
                return { ...s, wd, date: isoDate(date), start, end, h: (end - start) / 60 };
            })
            .sort((a, b) => a.start - b.start);
        const weekHours = new Map(employees.map(m => [m.id, 0]));

        for (const s of shifts) {
            for (let slot = 0; slot < Number(s.required_staff || 1); slot++) {
                const candidates = employees.filter(m => {
                    if (!m.areaIds.includes(s.area_id)) return false;
                    if (!m.work_days.includes(s.weekday)) return false;
                    if (isAbsent(m.id, s.date)) return false;
                    if (weekHours.get(m.id) + s.h > m.hours + MAX_OVERTIME) return false;
                    return shiftsPerEmployee.get(m.id).every(x =>
                        x.end + MIN_REST <= s.start || s.end + MIN_REST <= x.start);
                });
                if (!candidates.length) { open++; continue; }
                candidates.sort((a, b) =>
                    (weekHours.get(a.id) / a.hours) - (weekHours.get(b.id) / b.hours) + (random() - 0.5) * 0.15);
                const employee = candidates[0];
                try {
                    await api('POST', 'assignments', { year, week, employee_id: employee.id, shift_id: s.id, date: s.date });
                    weekHours.set(employee.id, weekHours.get(employee.id) + s.h);
                    shiftsPerEmployee.get(employee.id).push({ start: s.start, end: s.end });
                    assigned++;
                } catch (e) { console.warn(`${employee.name} → ${s.name} ${s.date}: ${e.message}`); open++; }
            }
        }
        console.log(`   KW ${week}/${year} geplant`);
    }
    console.log(`${assigned} Zuweisungen angelegt, ${open} Plätze offen (zeigt Unterbesetzung in der Demo)`);

    // ===== 8. RELEASE (employee portal) =====
    for (let w = 0; w < Math.min(3, WEEKS_PLANNED); w++) {
        try {
            await api('POST', 'week-releases', { year: weeks[w].year, week: weeks[w].week, send_email: false });
        } catch (e) { console.warn(`Freigabe KW ${weeks[w].week}: ${e.message}`); }
    }
    console.log('Vorwoche, aktuelle und nächste Woche freigegeben');

    console.log(`\nFertig. Seite neu laden (F5).\n   Logins: marktleitung / julia.neumann – Passwort: ${DEMO_PASSWORD}`);
})();
