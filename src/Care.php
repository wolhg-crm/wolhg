<?php

declare(strict_types=1);

/**
 * Care radar, group health stats, and meeting attendance helpers.
 * Shared by HTML pages and the MCP tool surface.
 */

/**
 * Open pastoral tasks assigned to $user, newest due first, capped for the dashboard list.
 *
 * @return list<array<string, mixed>>
 */
function open_leader_tasks_for_user(array $user, int $limit = 8): array
{
    $limit = max(1, min(100, $limit));
    $churchId = function_exists('effective_scope_church_id') ? effective_scope_church_id($user) : null;
    if ($churchId !== null && $churchId > 0) {
        return fetch_all(
            'SELECT t.*, p.full_name
             FROM tasks t
             LEFT JOIN people p ON p.id = t.person_id
             LEFT JOIN home_groups g_task ON g_task.id = t.group_id
             LEFT JOIN home_groups g_person ON g_person.id = p.group_id
             WHERE t.assigned_to = ?
               AND t.status = "open"
               AND COALESCE(g_task.church_id, g_person.church_id) = ?
             ORDER BY t.due_date, t.id
             LIMIT ' . $limit,
            [(int) $user['id'], (int) $churchId]
        );
    }

    return fetch_all(
        'SELECT t.*, p.full_name
         FROM tasks t
         LEFT JOIN people p ON p.id = t.person_id
         WHERE t.assigned_to = ? AND t.status = "open"
         ORDER BY t.due_date, t.id
         LIMIT ' . $limit,
        [(int) $user['id']]
    );
}

/**
 * Total open tasks for the dashboard badge (not capped by the preview LIMIT).
 */
function open_leader_tasks_count_for_user(array $user): int
{
    $churchId = function_exists('effective_scope_church_id') ? effective_scope_church_id($user) : null;
    if ($churchId !== null && $churchId > 0) {
        $row = fetch_one(
            'SELECT COUNT(*) AS c
             FROM tasks t
             LEFT JOIN people p ON p.id = t.person_id
             LEFT JOIN home_groups g_task ON g_task.id = t.group_id
             LEFT JOIN home_groups g_person ON g_person.id = p.group_id
             WHERE t.assigned_to = ?
               AND t.status = "open"
               AND COALESCE(g_task.church_id, g_person.church_id) = ?',
            [(int) $user['id'], (int) $churchId]
        );
    } else {
        $row = fetch_one(
            'SELECT COUNT(*) AS c FROM tasks t WHERE t.assigned_to = ? AND t.status = "open"',
            [(int) $user['id']]
        );
    }

    return (int) ($row['c'] ?? 0);
}

/**
 * People visible to $user with care_status enrichment.
 *
 * @return list<array<string, mixed>>
 */
function care_people(array $user, ?int $groupId = null, string $sort = 'risk'): array
{
    [$personSql, $params] = accessible_person_sql($user);
    $extra = '';
    if ($groupId) {
        if (person_group_memberships_ready()) {
            $extra = ' AND (p.group_id = ? OR EXISTS (SELECT 1 FROM person_group_memberships pgm WHERE pgm.person_id = p.id AND pgm.group_id = ?))';
            $params[] = $groupId;
            $params[] = $groupId;
        } else {
            $extra = ' AND p.group_id = ?';
            $params[] = $groupId;
        }
    }
    $meetingJoin = person_group_memberships_ready()
        ? "LEFT JOIN meetings m ON (
                m.group_id = p.group_id
                OR EXISTS (
                    SELECT 1 FROM person_group_memberships pgm_m
                    WHERE pgm_m.person_id = p.id AND pgm_m.group_id = m.group_id
                )
           )"
        : 'LEFT JOIN meetings m ON m.group_id = p.group_id';
    $rows = fetch_all("SELECT p.*, g.name AS group_name,
            MAX(CASE WHEN a.status IN ('present','new') THEN m.meeting_date END) AS last_attendance,
            MAX(cl.contact_date) AS last_contact,
            SUM(CASE WHEN a.status IN ('present','new') THEN 1 ELSE 0 END) AS visits
        FROM people p
        JOIN home_groups g ON g.id = p.group_id
        $meetingJoin
        LEFT JOIN attendance a ON a.meeting_id = m.id AND a.person_id = p.id
        LEFT JOIN contact_logs cl ON cl.person_id = p.id
        WHERE $personSql AND g.is_active = 1 $extra
        GROUP BY p.id
        ORDER BY visits DESC, last_attendance DESC, p.full_name", $params);

    foreach ($rows as &$row) {
        $firstVisit = isset($row['first_visit_date']) ? (string) $row['first_visit_date'] : null;
        $lastAttendance = ChurchCare\effective_last_attendance(
            isset($row['last_attendance']) ? (string) $row['last_attendance'] : null,
            $firstVisit
        );
        $lastContact = ChurchCare\effective_last_contact(
            isset($row['last_contact']) ? (string) $row['last_contact'] : null,
            $firstVisit
        );
        $row['last_attendance'] = $lastAttendance;
        $row['last_contact'] = $lastContact;
        [$level, $label, $attendanceDays, $contactDays] = care_status($lastAttendance, $lastContact);
        $row['care_level'] = $level;
        $row['care_label'] = $label;
        $row['attendance_days'] = $attendanceDays;
        $row['contact_days'] = $contactDays;
    }
    unset($row);

    if ($sort === 'risk') {
        usort($rows, static function ($a, $b) {
            $rank = ['red' => 0, 'orange' => 1, 'yellow' => 2, 'green' => 3];
            return ($rank[$a['care_level']] <=> $rank[$b['care_level']]) ?: strcmp((string) $a['full_name'], (string) $b['full_name']);
        });
    } elseif ($sort === 'name') {
        usort($rows, static function ($a, $b) {
            return strcmp((string) $a['full_name'], (string) $b['full_name']);
        });
    }

    return $rows;
}

/**
 * People who have not attended recently (care_level !== green).
 *
 * @return list<array<string, mixed>>
 */
function care_inactive_people(array $user, ?int $groupId = null, ?string $minLevel = null): array
{
    $rank = ['yellow' => 1, 'orange' => 2, 'red' => 3];
    $minRank = $rank[$minLevel ?? 'yellow'] ?? 1;
    $out = [];
    foreach (care_people($user, $groupId, 'risk') as $person) {
        $level = (string) ($person['care_level'] ?? 'green');
        if ($level === 'green') {
            continue;
        }
        if (($rank[$level] ?? 0) < $minRank) {
            continue;
        }
        $out[] = $person;
    }
    return $out;
}

/**
 * Home-group health rows for accessible groups (90-day window).
 *
 * @return list<array<string, mixed>>
 */
function group_health_stats(array $user, ?int $groupId = null): array
{
    [$groupSql, $params] = accessible_group_sql($user, 'g');
    $extra = '';
    if ($groupId !== null) {
        $extra = ' AND g.id = ?';
        $params[] = $groupId;
    }
    $rows = fetch_all("SELECT g.id, g.name,
            (SELECT COUNT(*) FROM people p WHERE p.group_id = g.id AND p.deleted_at IS NULL) AS people_count,
            (SELECT COUNT(*) FROM people p WHERE p.group_id = g.id AND p.deleted_at IS NULL AND p.first_visit_date >= CURDATE() - INTERVAL 30 DAY) AS newcomers,
            (SELECT COUNT(*) FROM people p WHERE p.group_id = g.id AND p.deleted_at IS NULL AND p.ministry IS NOT NULL AND p.ministry <> '') AS serving,
            (SELECT COUNT(*) FROM people p WHERE p.group_id = g.id AND p.deleted_at IS NULL AND p.is_potential_leader = 1) AS future_leaders,
            (SELECT COUNT(*) FROM prayer_requests pr WHERE pr.group_id = g.id) AS prayer_count,
            (SELECT COUNT(*) FROM prayer_requests pr WHERE pr.group_id = g.id AND pr.status IN ('testimony','closed')) AS closed_prayers,
            (SELECT COUNT(*) FROM meetings m
                WHERE m.group_id = g.id
                  AND m.meeting_date >= CURDATE() - INTERVAL 90 DAY
                  AND m.meeting_date <= CURDATE()
                  AND EXISTS (SELECT 1 FROM attendance a WHERE a.meeting_id = m.id)
            ) AS meetings_count,
            (SELECT COUNT(*) FROM attendance a
                JOIN meetings m ON m.id = a.meeting_id
                WHERE m.group_id = g.id
                  AND m.meeting_date >= CURDATE() - INTERVAL 90 DAY
                  AND m.meeting_date <= CURDATE()
                  AND a.status IN ('present','new')
            ) AS attendance_marks
        FROM home_groups g
        WHERE $groupSql AND g.is_active = 1 $extra
        ORDER BY g.name", $params);

    foreach ($rows as &$row) {
        $health = ChurchCare\health_metrics(
            (int) $row['people_count'],
            (int) $row['meetings_count'],
            (int) $row['attendance_marks'],
            (int) $row['newcomers'],
            (int) $row['serving'],
            (int) $row['future_leaders']
        );
        $row['average_attendance'] = $health['average_attendance'];
        $row['health_score'] = $health['score'];
    }
    unset($row);

    return $rows;
}

/**
 * Church-level analytics for roles with view_church_analytics.
 *
 * @return array<string, int|string>
 */
function church_analytics_stats(array $user): array
{
    if (!can_action($user, 'view_church_analytics')) {
        throw new RuntimeException('Недостаточно прав для церковной аналитики');
    }
    [$groupSql, $params] = accessible_group_sql($user, 'g');
    $stats = fetch_one(
        "SELECT
            COUNT(DISTINCT CASE WHEN g.is_active = 1 THEN g.id END) AS active_groups,
            COUNT(DISTINCT CASE WHEN g.opened_at >= CURDATE() - INTERVAL 1 YEAR THEN g.id END) AS opened_year,
            COUNT(DISTINCT CASE WHEN g.closed_at >= CURDATE() - INTERVAL 1 YEAR THEN g.id END) AS closed_year,
            COUNT(DISTINCT CASE WHEN p.baptism_date >= CURDATE() - INTERVAL 1 YEAR THEN p.id END) AS baptisms_year,
            COUNT(DISTINCT CASE WHEN p.first_visit_date >= CURDATE() - INTERVAL 90 DAY THEN p.id END) AS newcomers_quarter
         FROM home_groups g
         LEFT JOIN people p ON p.group_id = g.id AND p.deleted_at IS NULL
         WHERE $groupSql",
        $params
    ) ?: [];

    return [
        'active_groups' => (int) ($stats['active_groups'] ?? 0),
        'opened_year' => (int) ($stats['opened_year'] ?? 0),
        'closed_year' => (int) ($stats['closed_year'] ?? 0),
        'baptisms_year' => (int) ($stats['baptisms_year'] ?? 0),
        'newcomers_quarter' => (int) ($stats['newcomers_quarter'] ?? 0),
    ];
}

/**
 * Create a meeting in an accessible group.
 *
 * @return array{id: int, group_id: int, meeting_date: string, topic: string}
 */
function meeting_create_for_user(array $user, int $groupId, string $meetingDate, string $topic = ''): array
{
    if (!can_mark_attendance($user)) {
        throw new RuntimeException('Недостаточно прав для создания встречи');
    }
    $group = scoped_group($user, $groupId);
    if (!$group) {
        throw new InvalidArgumentException('Группа не найдена или недоступна');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $meetingDate)) {
        throw new InvalidArgumentException('Некорректная дата встречи (ожидается YYYY-MM-DD)');
    }
    $topic = trim($topic);
    $stmt = db()->prepare('INSERT INTO meetings (group_id, meeting_date, topic, created_by) VALUES (?, ?, ?, ?)');
    $stmt->execute([(int) $group['id'], $meetingDate, $topic !== '' ? $topic : null, (int) $user['id']]);
    $id = (int) db()->lastInsertId();
    audit('meeting_create', 'meeting', $id);

    return [
        'id' => $id,
        'group_id' => (int) $group['id'],
        'meeting_date' => $meetingDate,
        'topic' => $topic,
    ];
}

/**
 * Replace attendance for a meeting. presentPersonIds are marked present; others in the group absent.
 *
 * @param list<int> $presentPersonIds
 * @return array{meeting_id: int, present: int, absent: int}
 */
function meeting_save_attendance_for_user(
    array $user,
    int $meetingId,
    array $presentPersonIds,
    ?string $atmosphere = null,
    bool $hadConflicts = false,
    bool $pastorHelpNeeded = false,
    string $notes = ''
): array {
    if (!can_mark_attendance($user)) {
        throw new RuntimeException('Недостаточно прав для отметки посещаемости');
    }
    $meeting = scoped_meeting($user, $meetingId);
    if (!$meeting) {
        throw new InvalidArgumentException('Встреча не найдена или недоступна');
    }
    $groupId = (int) $meeting['group_id'];
    $peopleSql = 'SELECT DISTINCT p.id FROM people p WHERE p.deleted_at IS NULL AND ' . people_in_group_sql('p');
    $peopleParams = person_group_memberships_ready() ? [$groupId, $groupId] : [$groupId];
    $people = fetch_all($peopleSql, $peopleParams);
    $present = array_values(array_unique(array_map('intval', $presentPersonIds)));

    db()->beginTransaction();
    try {
        db()->prepare('DELETE FROM attendance WHERE meeting_id = ?')->execute([$meetingId]);
        $insert = db()->prepare('INSERT INTO attendance (meeting_id, person_id, status) VALUES (?, ?, ?)');
        $presentCount = 0;
        $absentCount = 0;
        foreach ($people as $person) {
            $isPresent = in_array((int) $person['id'], $present, true);
            $insert->execute([$meetingId, (int) $person['id'], $isPresent ? 'present' : 'absent']);
            if ($isPresent) {
                $presentCount++;
            } else {
                $absentCount++;
            }
        }
        db()->prepare('UPDATE meetings SET atmosphere = ?, had_conflicts = ?, pastor_help_needed = ?, notes = ? WHERE id = ?')
            ->execute([
                $atmosphere !== null && $atmosphere !== '' ? $atmosphere : null,
                $hadConflicts ? 1 : 0,
                $pastorHelpNeeded ? 1 : 0,
                trim($notes) !== '' ? trim($notes) : null,
                $meetingId,
            ]);
        if ($pastorHelpNeeded) {
            queue_regional_help_notice(
                (int) $meeting['group_id'],
                'Группа просит помощи пастора',
                'Встреча отмечена как требующая помощи пастора. Персональные детали доступны только в CRM.',
                '/meeting?id=' . $meetingId
            );
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }

    audit('meeting_save', 'meeting', $meetingId, ['present' => $presentCount, 'absent' => $absentCount]);

    return [
        'meeting_id' => $meetingId,
        'present' => $presentCount,
        'absent' => $absentCount,
    ];
}

/**
 * Upsert one person's attendance without rewriting the rest of the meeting.
 *
 * @return array{meeting_id: int, person_id: int, status: string}
 */
function meeting_mark_person_attendance_for_user(array $user, int $meetingId, int $personId, string $status): array
{
    if (!can_mark_attendance($user)) {
        throw new RuntimeException('Недостаточно прав для отметки посещаемости');
    }
    $status = strtolower(trim($status));
    if (!in_array($status, ['present', 'absent', 'unmarked'], true)) {
        throw new InvalidArgumentException('Статус посещения должен быть present, absent или unmarked');
    }
    $meeting = scoped_meeting($user, $meetingId);
    if (!$meeting) {
        throw new InvalidArgumentException('Встреча не найдена или недоступна');
    }
    $person = scoped_person($user, $personId);
    if (!$person) {
        throw new InvalidArgumentException('Карточка не найдена или недоступна');
    }

    $groupId = (int) $meeting['group_id'];
    $membershipParams = person_group_memberships_ready()
        ? [$personId, $groupId, $groupId]
        : [$personId, $groupId];
    $inGroup = fetch_one(
        'SELECT p.id FROM people p WHERE p.id = ? AND p.deleted_at IS NULL AND ' . people_in_group_sql('p') . ' LIMIT 1',
        $membershipParams
    );
    if (!$inGroup) {
        throw new InvalidArgumentException('Человек не состоит в группе этой встречи');
    }

    if ($status === 'unmarked') {
        db()->prepare('DELETE FROM attendance WHERE meeting_id = ? AND person_id = ?')->execute([$meetingId, $personId]);
    } else {
        db()->prepare(
            'INSERT INTO attendance (meeting_id, person_id, status) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status)'
        )->execute([$meetingId, $personId, $status]);
    }

    audit('meeting_attendance_mark', 'meeting', $meetingId, [
        'person_id' => $personId,
        'status' => $status,
    ]);

    return [
        'meeting_id' => $meetingId,
        'person_id' => $personId,
        'status' => $status,
    ];
}

/**
 * Map a swipe direction to an attendance status.
 */
function attendance_swipe_status_from_direction(string $direction): ?string
{
    $direction = strtolower(trim($direction));
    return match ($direction) {
        'right', 'present' => 'present',
        'left', 'absent' => 'absent',
        'undo', 'unmarked', 'clear' => 'unmarked',
        default => null,
    };
}

function person_initials(string $fullName): string
{
    $fullName = trim(preg_replace('/\s+/u', ' ', $fullName) ?? '');
    if ($fullName === '') {
        return '?';
    }

    $parts = preg_split('/\s+/u', $fullName) ?: [];
    $letters = [];
    foreach ($parts as $part) {
        $char = mb_substr($part, 0, 1);
        if ($char !== '') {
            $letters[] = mb_strtoupper($char);
        }
        if (count($letters) === 2) {
            break;
        }
    }

    return $letters === [] ? '?' : implode('', $letters);
}

function person_initials_avatar_html(string $fullName): string
{
    $initials = htmlspecialchars(person_initials($fullName), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<div class="person-avatar person-avatar--deck" aria-hidden="true">' . $initials . '</div>';
}

/**
 * Strip encrypted/sensitive fields before exposing a person row to MCP/AI clients.
 *
 * @param array<string, mixed> $person
 * @return array<string, mixed>
 */
function care_strip_sensitive_person_fields(array $person): array
{
    $allowed = [
        'id', 'full_name', 'group_id', 'group_name', 'phone', 'email', 'telegram',
        'birth_date', 'address', 'marital_status', 'first_visit_date', 'repentance_date',
        'baptism_date', 'membership_date', 'ministry', 'training_stage', 'is_leader',
        'is_potential_leader', 'last_attendance', 'last_contact', 'visits',
        'care_level', 'care_label', 'attendance_days', 'contact_days', 'user_id',
        'notes',
    ];
    $out = [];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $person)) {
            $out[$key] = $person[$key];
        }
    }
    return $out;
}

/**
 * @param array<string, mixed> $person
 * @return array<string, mixed>
 */
function care_public_person_row(array $person, array $user): array
{
    $out = care_strip_sensitive_person_fields($person);

    if (function_exists('can_view_person_field')) {
        if (!can_view_person_field($user, 'notes')) {
            unset($out['notes']);
        }
        if (!can_view_person_field($user, 'phone')) {
            unset($out['phone']);
        }
        if (!can_view_person_field($user, 'telegram')) {
            unset($out['telegram']);
        }
        if (!can_view_person_field($user, 'email')) {
            unset($out['email']);
        }
        if (!can_view_person_field($user, 'address')) {
            unset($out['address']);
        }
    }

    return $out;
}

function people_care_followup_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = function_exists('db_column_exists')
        && db_column_exists('people', 'care_followup_paused')
        && db_column_exists('people', 'care_followup_paused_until');

    return $ready;
}

/**
 * @return array<string, string>
 */
function contact_log_type_labels(): array
{
    return [
        'call' => 'Звонок',
        'telegram' => 'Telegram',
        'meeting' => 'Встреча',
        'note' => 'Заметка',
        'visit' => 'Визит',
    ];
}

function contact_log_type_label(?string $type): string
{
    $labels = contact_log_type_labels();
    $key = (string) $type;

    return $labels[$key] ?? $key;
}

/**
 * Close open absence tasks after a pastoral contact is recorded.
 */
function complete_open_absence_tasks_for_person(int $personId): void
{
    db()->prepare(
        'UPDATE tasks
         SET status = "done", completed_at = NOW()
         WHERE person_id = ? AND type = "absence" AND status = "open"'
    )->execute([$personId]);
}

/**
 * Cancel leftover open absence tasks for one assignee.
 */
function cancel_open_absence_tasks_for_assignee(int $personId, int $assignedTo): void
{
    db()->prepare(
        'UPDATE tasks
         SET status = "cancelled"
         WHERE person_id = ? AND assigned_to = ? AND type = "absence" AND status = "open"'
    )->execute([$personId, $assignedTo]);
}

/**
 * Keep at most one open absence task. A done task for today blocks recreation
 * after «Готово» without a logged contact.
 *
 * @param array<string, mixed>|null $gapTask
 */
function sync_absence_leader_task(?array $gapTask, int $personId, int $groupId, int $assignedTo, string $today): void
{
    if ($gapTask === null) {
        cancel_open_absence_tasks_for_assignee($personId, $assignedTo);
        return;
    }

    $doneToday = fetch_one(
        'SELECT id FROM tasks
         WHERE person_id <=> ? AND assigned_to <=> ? AND type = "absence"
           AND due_date = ? AND status = "done"
         LIMIT 1',
        [$personId, $assignedTo, $today]
    );
    $open = fetch_all(
        'SELECT id, due_date FROM tasks
         WHERE person_id = ? AND assigned_to = ? AND type = "absence" AND status = "open"
         ORDER BY id DESC',
        [$personId, $assignedTo]
    );

    if ($doneToday) {
        foreach ($open as $row) {
            db()->prepare('UPDATE tasks SET status = "cancelled" WHERE id = ? AND status = "open"')
                ->execute([(int) $row['id']]);
        }
        return;
    }

    if ($open !== []) {
        $keepId = (int) $open[0]['id'];
        foreach ($open as $row) {
            if ((string) $row['due_date'] === $today) {
                $keepId = (int) $row['id'];
                break;
            }
        }
        foreach ($open as $row) {
            if ((int) $row['id'] === $keepId) {
                continue;
            }
            db()->prepare('UPDATE tasks SET status = "cancelled" WHERE id = ? AND status = "open"')
                ->execute([(int) $row['id']]);
        }
        db()->prepare(
            'UPDATE tasks SET title = ?, due_date = ?, group_id = ? WHERE id = ? AND status = "open"'
        )->execute([
            (string) $gapTask['title'],
            $today,
            $groupId,
            $keepId,
        ]);
        return;
    }

    db()->prepare(
        'INSERT IGNORE INTO tasks (person_id, group_id, assigned_to, title, due_date, type, status)
         VALUES (?, ?, ?, ?, ?, "absence", "open")'
    )->execute([
        $personId,
        $groupId,
        $assignedTo,
        (string) $gapTask['title'],
        $today,
    ]);
}

/**
 * Record a pastoral contact and close open absence tasks for that person.
 *
 * @return array{id: int, person_id: int}
 */
function record_person_contact(
    array $user,
    int $personId,
    string $type,
    string $summary,
    ?string $absenceReason = null,
    ?string $nextContactAt = null,
    bool $requireEditPermission = true
): array {
    if ($requireEditPermission && !can_edit_group_data($user)) {
        throw new RuntimeException('Недостаточно прав для записи контакта');
    }
    $person = scoped_person($user, $personId);
    if (!$person) {
        throw new InvalidArgumentException('Карточка не найдена или недоступна');
    }
    $actorId = isset($user['provider'], $user['user_id'])
        ? (int) $user['user_id']
        : (int) ($user['id'] ?? 0);

    $type = trim($type);
    if (!isset(contact_log_type_labels()[$type])) {
        throw new InvalidArgumentException('Некорректный тип контакта');
    }
    $summary = trim($summary);
    if ($summary === '') {
        throw new InvalidArgumentException('Укажите итог контакта');
    }
    $summary = mb_substr($summary, 0, 255);
    $absenceReason = trim((string) $absenceReason);
    $absenceReason = $absenceReason !== '' ? mb_substr($absenceReason, 0, 190) : null;

    $nextRaw = trim((string) $nextContactAt);
    $next = null;
    if ($nextRaw !== '') {
        $next = ChurchCare\normalize_care_calendar_date($nextRaw);
        if ($next === null) {
            throw new InvalidArgumentException('Следующий контакт: дата в формате ГГГГ-ММ-ДД');
        }
    }

    db()->prepare(
        'INSERT INTO contact_logs (person_id, user_id, contact_date, type, summary, absence_reason, next_contact_at)
         VALUES (?, ?, CURDATE(), ?, ?, ?, ?)'
    )->execute([
        (int) $person['id'],
        $actorId > 0 ? $actorId : null,
        $type,
        $summary,
        $absenceReason,
        $next,
    ]);
    $id = (int) db()->lastInsertId();
    complete_open_absence_tasks_for_person((int) $person['id']);
    audit('contact_add', 'person', (int) $person['id'], ['contact_id' => $id]);

    return ['id' => $id, 'person_id' => (int) $person['id']];
}

/**
 * Save pause / long-term accompaniment flags on a person card.
 */
function save_person_care_followup_pause(array $user, int $personId, bool $paused, ?string $pausedUntil): void
{
    if (!can_edit_group_data($user)) {
        throw new RuntimeException('Недостаточно прав для изменения карточки');
    }
    if (!people_care_followup_ready()) {
        throw new RuntimeException('Пауза сопровождения ещё не доступна: примените миграции');
    }
    $person = scoped_person($user, $personId);
    if (!$person) {
        throw new InvalidArgumentException('Карточка не найдена или недоступна');
    }

    $untilRaw = trim((string) $pausedUntil);
    $until = null;
    if ($paused && $untilRaw !== '') {
        $until = ChurchCare\normalize_care_calendar_date($untilRaw);
        if ($until === null) {
            throw new InvalidArgumentException('Дата окончания паузы: формат ГГГГ-ММ-ДД');
        }
    }
    if (!$paused) {
        $until = null;
    }

    $old = [
        'care_followup_paused' => (string) ((int) ($person['care_followup_paused'] ?? 0)),
        'care_followup_paused_until' => (string) ($person['care_followup_paused_until'] ?? ''),
    ];
    $new = [
        'care_followup_paused' => $paused ? '1' : '0',
        'care_followup_paused_until' => (string) ($until ?? ''),
    ];

    db()->prepare(
        'UPDATE people SET care_followup_paused = ?, care_followup_paused_until = ? WHERE id = ?'
    )->execute([(int) $new['care_followup_paused'], $until, (int) $person['id']]);

    if (function_exists('log_person_changes')) {
        log_person_changes((int) $person['id'], (int) $user['id'], $old, $new);
    }
    if ($paused) {
        db()->prepare(
            'UPDATE tasks SET status = "cancelled" WHERE person_id = ? AND type = "absence" AND status = "open"'
        )->execute([(int) $person['id']]);
    }
    audit('person_care_pause', 'person', (int) $person['id'], [
        'paused' => $paused ? 1 : 0,
        'until' => $until,
    ]);
}

/**
 * Human-readable follow-up deferral for the person card.
 *
 * @param array<string, mixed> $person
 */
function person_care_followup_status_label(array $person, ?string $lastLoggedContact, ?string $nextContactAt, string $today = 'today'): ?string
{
    $paused = (int) ($person['care_followup_paused'] ?? 0) === 1;
    $until = isset($person['care_followup_paused_until']) ? (string) $person['care_followup_paused_until'] : null;
    if (ChurchCare\care_followup_pause_is_active($paused, $until, $today)) {
        $untilNorm = ChurchCare\normalize_care_calendar_date($until);
        return $untilNorm !== null
            ? 'Пауза сопровождения до ' . $untilNorm
            : 'Пауза / долгосрочное сопровождение';
    }
    if (!ChurchCare\care_followup_is_deferred($lastLoggedContact, $nextContactAt, $paused, $until, $today)) {
        return null;
    }
    $next = ChurchCare\normalize_care_calendar_date($nextContactAt);
    if ($next !== null) {
        return 'Следующий контакт ' . $next . ': задача «Связаться» отложена';
    }

    return 'Контакт записан: задача «Связаться» отложена на 30 дней';
}
