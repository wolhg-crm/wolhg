<?php

declare(strict_types=1);

use function ChurchCare\care_followup_is_deferred;
use function ChurchCare\care_followup_pause_is_active;
use function ChurchCare\care_gap_task;
use function ChurchCare\effective_last_attendance;
use function ChurchCare\effective_last_contact;
use function ChurchCare\needs_radar_notification;
use function ChurchCare\newcomer_followup_tasks;
use function ChurchCare\normalize_care_calendar_date;

return [
    'newcomer flow creates due contacts within the planning horizon' => function (TestCase $test): void {
        $tasks = newcomer_followup_tasks(5, 1, 2, 'Ольга Соколова', '2026-07-01', '2026-07-03');

        $test->assertSame(2, count($tasks));
        $test->assertSame('Позвонить новичку Ольга Соколова', $tasks[0]['title']);
        $test->assertSame('2026-07-03', $tasks[0]['due_date']);
        $test->assertSame('Пригласить новичка снова: Ольга Соколова', $tasks[1]['title']);
        $test->assertSame('newcomer', $tasks[1]['type']);
    },
    'care gap task is not created for active contacted person' => function (TestCase $test): void {
        $task = care_gap_task('2026-07-10', '2026-07-12', 3, 1, 2, 'Иван Кузнецов', '2026-07-15');

        $test->assertNull($task);
    },
    'care gap task is created when contact is stale even if attendance is recent' => function (TestCase $test): void {
        $task = care_gap_task('2026-07-12', '2026-06-01', 3, 1, 2, 'Иван Кузнецов', '2026-07-15');

        $test->assertSame('absence', $task['type']);
        $test->assertSame('Связаться: Иван Кузнецов выпадает из общения', $task['title']);
        $test->assertSame('2026-07-15', $task['due_date']);
    },
    'ensure_automations equivalent: recent first visit without meetings skips absence and radar' => function (TestCase $test): void {
        // Mirrors ensure_automations() after wiring effective_* helpers.
        $firstVisit = '2026-10-18';
        $today = '2026-10-19';
        $lastAttendance = effective_last_attendance(null, $firstVisit);
        $lastContact = effective_last_contact(null, $firstVisit);

        $test->assertNull(care_gap_task($lastAttendance, $lastContact, 7, 2, 3, 'Максим Садаков', $today));
        $test->assertFalse(needs_radar_notification($lastAttendance, $today));

        $newcomerTasks = newcomer_followup_tasks(7, 2, 3, 'Максим Садаков', $firstVisit, $today);
        $test->assertSame(2, count($newcomerTasks));
        $test->assertSame('2026-10-20', $newcomerTasks[0]['due_date']);
        $test->assertSame('2026-10-25', $newcomerTasks[1]['due_date']);
    },

    'TC-L1: red radar without contact logs still opens an absence task' => function (TestCase $test): void {
        $today = '2026-10-19';
        $lastAttendance = effective_last_attendance(null, '2026-09-01');
        $lastContact = effective_last_contact(null, '2026-09-01');
        $task = care_gap_task($lastAttendance, $lastContact, 10, 3, 4, 'Иван Раевский', $today, null, null);

        $test->assertNotNull($task);
        $test->assertSame('absence', $task['type']);
        $test->assertSame('Связаться: Иван Раевский выпадает из общения', $task['title']);
        $test->assertTrue(needs_radar_notification($lastAttendance, $today));
    },
    'TC-L2: logged contact with next_contact_at in 14 days suppresses the absence task' => function (TestCase $test): void {
        $today = '2026-10-19';
        $task = care_gap_task(
            '2026-08-01',
            '2026-10-18',
            10,
            3,
            4,
            'Иван Раевский',
            $today,
            '2026-10-18',
            '2026-11-02'
        );

        $test->assertNull($task);
        $test->assertTrue(care_followup_is_deferred('2026-10-18', '2026-11-02', false, null, $today));
        $test->assertTrue(needs_radar_notification('2026-08-01', $today));
    },
    'TC-L3: next_contact_at today recreates the task when the care gap remains' => function (TestCase $test): void {
        $today = '2026-10-19';
        $task = care_gap_task(
            '2026-08-01',
            '2026-10-05',
            10,
            3,
            4,
            'Иван Раевский',
            $today,
            '2026-10-05',
            '2026-10-19'
        );

        $test->assertNotNull($task);
        $test->assertSame('2026-10-19', $task['due_date']);
        $test->assertFalse(care_followup_is_deferred('2026-10-05', '2026-10-19', false, null, $today));
    },
    'TC-L4: overdue next_contact_at recreates the task while the person is still absent' => function (TestCase $test): void {
        $task = care_gap_task(
            '2026-08-01',
            '2026-10-01',
            10,
            3,
            4,
            'Иван Раевский',
            '2026-10-19',
            '2026-10-01',
            '2026-10-18'
        );

        $test->assertNotNull($task);
        $test->assertSame('absence', $task['type']);
    },
    'TC-L5: logged contact yesterday without next date suppresses daily absence tasks for 30 days' => function (TestCase $test): void {
        $task = care_gap_task(
            '2026-08-01',
            '2026-10-18',
            10,
            3,
            4,
            'Иван Раевский',
            '2026-10-19',
            '2026-10-18',
            null
        );

        $test->assertNull($task);
        $test->assertTrue(care_followup_is_deferred('2026-10-18', null, false, null, '2026-10-19'));
    },
    'TC-L6: logged contact 31 days ago recreates the absence task when the gap remains' => function (TestCase $test): void {
        $task = care_gap_task(
            '2026-08-01',
            '2026-09-18',
            10,
            3,
            4,
            'Иван Раевский',
            '2026-10-19',
            '2026-09-18',
            null
        );

        $test->assertNotNull($task);
        $test->assertFalse(care_followup_is_deferred('2026-09-18', null, false, null, '2026-10-19'));
    },
    'TC-L7: stale contact still opens a task when attendance is recent' => function (TestCase $test): void {
        $task = care_gap_task(
            '2026-10-18',
            '2026-09-01',
            10,
            3,
            4,
            'Иван Раевский',
            '2026-10-19',
            '2026-09-01',
            null
        );

        $test->assertNotNull($task);
        $test->assertSame('absence', $task['type']);
    },
    'TC-L8: first visit 25 days ago without contact logs still opens a task' => function (TestCase $test): void {
        $firstVisit = '2026-09-24';
        $today = '2026-10-19';
        $lastAttendance = effective_last_attendance(null, $firstVisit);
        $lastContact = effective_last_contact(null, $firstVisit);
        $task = care_gap_task($lastAttendance, $lastContact, 10, 3, 4, 'Иван Раевский', $today, null, null);

        $test->assertNotNull($task);
        $test->assertSame('absence', $task['type']);
    },
    'TC-L9: pause without an end date or with a future end date suppresses the task' => function (TestCase $test): void {
        $today = '2026-10-19';
        $openEnded = care_gap_task('2026-08-01', '2026-08-01', 10, 3, 4, 'Иван Раевский', $today, null, null, true, null);
        $untilFuture = care_gap_task('2026-08-01', '2026-08-01', 10, 3, 4, 'Иван Раевский', $today, null, null, true, '2026-11-01');
        $untilToday = care_gap_task('2026-08-01', '2026-08-01', 10, 3, 4, 'Иван Раевский', $today, null, null, true, '2026-10-19');

        $test->assertNull($openEnded);
        $test->assertNull($untilFuture);
        $test->assertNull($untilToday);
        $test->assertTrue(care_followup_pause_is_active(true, null, $today));
        $test->assertTrue(care_followup_pause_is_active(true, '2026-11-01', $today));
        $test->assertTrue(needs_radar_notification('2026-08-01', $today));
    },
    'TC-L10: expired pause allows the absence task again when the gap remains' => function (TestCase $test): void {
        $task = care_gap_task(
            '2026-08-01',
            '2026-08-01',
            10,
            3,
            4,
            'Иван Раевский',
            '2026-10-19',
            null,
            null,
            true,
            '2026-10-18'
        );

        $test->assertNotNull($task);
        $test->assertFalse(care_followup_pause_is_active(true, '2026-10-18', '2026-10-19'));
    },
    'TC-L11: fresh first visit without meetings still skips absence and radar' => function (TestCase $test): void {
        $firstVisit = '2026-10-18';
        $today = '2026-10-19';
        $lastAttendance = effective_last_attendance(null, $firstVisit);
        $lastContact = effective_last_contact(null, $firstVisit);

        $test->assertNull(care_gap_task($lastAttendance, $lastContact, 7, 2, 3, 'Максим Садаков', $today, null, null));
        $test->assertFalse(needs_radar_notification($lastAttendance, $today));
    },
    'TC-L12: invalid next-contact or pause dates do not crash and do not defer the task' => function (TestCase $test): void {
        $today = '2026-10-19';
        $test->assertNull(normalize_care_calendar_date('19.10.2026'));
        $test->assertNull(normalize_care_calendar_date('2026-13-40'));
        $test->assertNull(normalize_care_calendar_date('next week'));

        $invalidNext = care_gap_task(
            '2026-08-01',
            '2026-08-01',
            10,
            3,
            4,
            'Иван Раевский',
            $today,
            null,
            'not-a-date'
        );
        $invalidPause = care_gap_task(
            '2026-08-01',
            '2026-08-01',
            10,
            3,
            4,
            'Иван Раевский',
            $today,
            null,
            null,
            true,
            'soon'
        );

        $test->assertNotNull($invalidNext);
        $test->assertNotNull($invalidPause);
        $test->assertFalse(care_followup_is_deferred(null, 'not-a-date', false, null, $today));
        $test->assertFalse(care_followup_pause_is_active(true, 'soon', $today));
    },
    'TC-L13: closing a task without logging contact does not defer next-day follow-up' => function (TestCase $test): void {
        // "Готово" is a task-row action. The planner still sees no logged contact,
        // so the next calendar day recreates the absence task while the gap remains.
        $task = care_gap_task(
            '2026-08-01',
            '2026-08-01',
            10,
            3,
            4,
            'Иван Раевский',
            '2026-10-20',
            null,
            null
        );

        $test->assertNotNull($task);
        $test->assertSame('2026-10-20', $task['due_date']);
        $test->assertFalse(care_followup_is_deferred(null, null, false, null, '2026-10-20'));
    },
];
