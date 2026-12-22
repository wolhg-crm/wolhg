<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Care.php';

return [
    'swipe directions map to attendance statuses' => function (TestCase $test): void {
        $test->assertSame('present', attendance_swipe_status_from_direction('right'));
        $test->assertSame('present', attendance_swipe_status_from_direction('present'));
        $test->assertSame('absent', attendance_swipe_status_from_direction('left'));
        $test->assertSame('absent', attendance_swipe_status_from_direction('ABSENT'));
        $test->assertSame('unmarked', attendance_swipe_status_from_direction('undo'));
        $test->assertSame('unmarked', attendance_swipe_status_from_direction('unmarked'));
        $test->assertSame(null, attendance_swipe_status_from_direction('up'));
        $test->assertSame(null, attendance_swipe_status_from_direction(''));
    },

    'meeting page keeps list fallback and tinder deck markup' => function (TestCase $test): void {
        $index = (string) file_get_contents(__DIR__ . '/../../public/index.php');
        $js = (string) file_get_contents(__DIR__ . '/../../public/assets/app.js');
        $css = (string) file_get_contents(__DIR__ . '/../../public/assets/app.css');
        $care = (string) file_get_contents(__DIR__ . '/../../src/Care.php');

        $test->assertStringContains('data-attendance-deck', $index);
        $test->assertStringContains('data-attendance-mode="deck"', $index);
        $test->assertStringContains('data-attendance-mode="list"', $index);
        $test->assertStringContains('Взмах вправо — был на встрече, влево — не был', $index);
        $test->assertStringContains('id="attendance-list"', $index);
        $test->assertStringContains('name="present[]"', $index);
        $test->assertStringContains('/meeting-attendance-mark', $index);
        $test->assertStringContains('function meeting_mark_person_attendance_for_user', $care);
        $test->assertStringContains('ON DUPLICATE KEY UPDATE status = VALUES(status)', $care);
        $test->assertStringContains('function attendanceSwipeDecision', $js);
        $test->assertStringContains('function initAttendanceDeck', $js);
        $test->assertStringContains('persistAttendanceMark', $js);
        $test->assertStringContains('.attendance-card', $css);
        $test->assertStringContains('.meeting-attendance.is-deck-mode #attendance-list', $css);
        $test->assertStringContains('person_initials_avatar_html', $index);
        $test->assertStringNotContains('person_photo_avatar_html', $index);
        $test->assertStringNotContains('/person-photo', $index);
    },

    'initials use the first letters of the first two name parts' => function (TestCase $test): void {
        $test->assertSame('ИС', person_initials('Иван Сергеев'));
        $test->assertSame('А', person_initials('Анна'));
        $test->assertSame('?', person_initials('   '));
        $test->assertSame('МП', person_initials('  мария   петрова  сидорова '));
    },

    'swipe card avatar shows initials without photo markup' => function (TestCase $test): void {
        $html = person_initials_avatar_html('Ольга Соколова');
        $test->assertStringContains('person-avatar--deck', $html);
        $test->assertStringContains('ОС', $html);
        $test->assertStringNotContains('<img ', $html);
        $test->assertStringNotContains('/person-photo', $html);

        $escaped = person_initials_avatar_html('<script>');
        $test->assertStringNotContains('<script>', $escaped);
    },
];
