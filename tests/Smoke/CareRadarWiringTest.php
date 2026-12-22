<?php

declare(strict_types=1);

/**
 * Guards call-site wiring so first_visit_date cannot be dropped from care radar again.
 */
return [
    'care_people enriches status via effective first-visit anchors' => function (TestCase $test): void {
        $care = file_get_contents(__DIR__ . '/../../src/Care.php');

        $test->assertStringContains('effective_last_attendance', $care);
        $test->assertStringContains('effective_last_contact', $care);
        $test->assertStringContains('first_visit_date', $care);
        $test->assertStringContains('care_status($lastAttendance, $lastContact)', $care);
    },

    'person card uses the same first-visit anchors as group lists' => function (TestCase $test): void {
        $index = file_get_contents(__DIR__ . '/../../public/index.php');

        $test->assertStringContains('ChurchCare\\effective_last_attendance', $index);
        $test->assertStringContains('ChurchCare\\effective_last_contact', $index);
        $test->assertStringContains('care_status($lastAttendance, $lastContact)', $index);
    },

    'ensure_automations reuses domain planners instead of duplicating thresholds' => function (TestCase $test): void {
        $bootstrap = file_get_contents(__DIR__ . '/../../src/bootstrap.php');

        $test->assertStringContains('ChurchCare\\newcomer_followup_tasks', $bootstrap);
        $test->assertStringContains('ChurchCare\\care_gap_task', $bootstrap);
        $test->assertStringContains('ChurchCare\\needs_radar_notification', $bootstrap);
        $test->assertStringContains('ChurchCare\\effective_last_attendance', $bootstrap);
        $test->assertStringContains('ChurchCare\\effective_last_contact', $bootstrap);
        $test->assertStringContains('ChurchCare\\care_followup_is_deferred', $bootstrap);
        $test->assertStringContains('last_logged_contact', $bootstrap);
        $test->assertStringContains('next_contact_at', $bootstrap);
        $test->assertStringContains('care_followup_paused', $bootstrap);
        $test->assertStringContains('sync_absence_leader_task', $bootstrap);
        $test->assertStringContains('person_group_memberships', $bootstrap);
        $test->assertStringNotContains('attendanceDays > 42', $bootstrap);
        $test->assertStringNotContains('attendanceDays > 21', $bootstrap);
    },

    'contact writes go through the shared recorder and close absence tasks' => function (TestCase $test): void {
        $index = (string) file_get_contents(__DIR__ . '/../../public/index.php');
        $care = (string) file_get_contents(__DIR__ . '/../../src/Care.php');
        $mcp = (string) file_get_contents(__DIR__ . '/../../src/McpTools.php');
        $bots = (string) file_get_contents(__DIR__ . '/../../src/Bots.php');

        $test->assertStringContains('record_person_contact', $index);
        $test->assertStringContains('/person-care-pause', $index);
        $test->assertStringContains('next_contact_at', $index);
        $test->assertStringContains('Пауза / долгосрочное сопровождение', $index);
        $test->assertStringContains('function record_person_contact', $care);
        $test->assertStringContains('complete_open_absence_tasks_for_person', $care);
        $test->assertStringContains('record_person_contact', $mcp);
        $test->assertStringContains('record_person_contact', $bots);
        $test->assertStringNotContains('INSERT INTO contact_logs (person_id, user_id, contact_date, type, summary, absence_reason, next_contact_at)', $index);
    },
];
