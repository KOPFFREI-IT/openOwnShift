<?php
/**
 * Team link: a secret address shows the released schedule of a week without
 * login (names shortened, no absences). Planners create, renew or switch off
 * the link; a new link invalidates the old one. Only the hash of the token
 * is stored, so the link is shown once when it is created.
 */
class TeamLinkController extends BaseController {

    /** GET /team-link: whether a link is active (the token itself is not stored) */
    public function getLink($params = []): ApiResponse {
        $this->requireRole($this->requireAuth(), self::PLANNER_ROLES);
        return $this->ok(['active' => Settings::get($this->db, 'general', 'team_link_token') !== '']);
    }

    /** POST /team-link: new link, the previous one stops working */
    public function renewLink($params = []): ApiResponse {
        $this->requireRole($this->requireAuth(), self::PLANNER_ROLES);
        $token = bin2hex(random_bytes(24));
        Settings::save($this->db, 'general', ['team_link_token' => Auth::tokenHash($token)]);
        $this->auditLog('team_link_create', 'settings', 'team_link_token', t('audit.team_link'));
        return $this->ok(['token' => $token]);
    }

    /** DELETE /team-link */
    public function deleteLink($params = []): ApiResponse {
        $this->requireRole($this->requireAuth(), self::PLANNER_ROLES);
        Settings::save($this->db, 'general', ['team_link_token' => '']);
        $this->auditLog('team_link_delete', 'settings', 'team_link_token', t('audit.team_link'));
        return $this->ok();
    }

    /**
     * POST /team-link/view {token, year?, week?} (without login; without a week
     * the current one, a week that does not exist gives 400). The token travels
     * in the body so it does not end up in web server logs.
     * Released shifts of the week; invalid calls are counted per address,
     * separately from the login
     */
    public function publicWeek($params = []): ApiResponse {
        if ($this->auth->isThrottled(counter: 'team_link')) {
            $this->fail(t('team_link.too_many_attempts'), 429);
        }
        $body = $this->body();
        $stored = Settings::get($this->db, 'general', 'team_link_token');
        $token = $body->string('token');
        if ($stored === '' || $token === '' || !hash_equals($stored, Auth::tokenHash($token))) {
            $this->auth->recordFailedAttempt('team_link');
            $this->fail(t('team_link.invalid'), 404);
        }

        [$year, $week] = $this->week($body->raw('year'), $body->raw('week'));

        $system = Settings::all($this->db, 'general');
        $days = [];
        foreach ((new DisplayDataService($this->db))->getWeekShifts(null, $week, $year) as $day) {
            $shifts = [];
            foreach ($day['areas'] as $area) {
                foreach ($area['shifts'] as $s) {
                    $people = array_column($s['employees'], 'short_name');
                    if ($s['lead']) {
                        array_unshift($people, $s['lead']['short_name']);
                    }
                    $shifts[] = [
                        'name' => $s['name'],
                        'area_name' => $area['name'],
                        'color' => $area['color'],
                        'start_time' => substr($s['start_time'], 0, 5),
                        'end_time' => substr($s['end_time'], 0, 5),
                        'employees' => $people,
                    ];
                }
            }
            $days[] = ['date' => $day['date'], 'weekday' => $day['weekday'], 'weekday_name' => $day['weekday_name'], 'shifts' => $shifts];
        }

        return $this->ok([
            'company' => $system['app_name'],
            'color' => $system['primary_color'],
            'year' => $year,
            'week' => $week,
            'days' => $days,
        ]);
    }
}
