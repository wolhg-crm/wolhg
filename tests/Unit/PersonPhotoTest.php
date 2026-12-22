<?php

declare(strict_types=1);

if (!function_exists('e')) {
    function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

require_once __DIR__ . '/../../src/PersonPhoto.php';

function person_photo_test_png(): string
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    if ($png === false) {
        throw new RuntimeException('Failed to decode test PNG');
    }
    $path = sys_get_temp_dir() . '/wolhg-person-photo-' . bin2hex(random_bytes(8)) . '.png';
    if (file_put_contents($path, $png) === false) {
        throw new RuntimeException('Failed to write test PNG');
    }

    return $path;
}

return [
    'safe photo paths accept only church/person/hash filenames' => function (TestCase $test): void {
        $hash = str_repeat('ab', 16);
        $test->assertTrue(person_photo_is_safe_relative_path('12/34/' . $hash . '.jpg'));
        $test->assertTrue(person_photo_is_safe_relative_path('1/2/' . $hash . '.png'));
        $test->assertFalse(person_photo_is_safe_relative_path('../12/34/' . $hash . '.jpg'));
        $test->assertFalse(person_photo_is_safe_relative_path('12/34/../' . $hash . '.jpg'));
        $test->assertFalse(person_photo_is_safe_relative_path('12/34/' . $hash . '.php'));
        $test->assertFalse(person_photo_is_safe_relative_path('/uploads/knowledge/' . $hash . '.jpg'));
        $test->assertFalse(person_photo_is_safe_relative_path('12/' . $hash . '.jpg'));
        $test->assertFalse(person_photo_is_safe_relative_path(null));
        $test->assertFalse(person_photo_is_safe_relative_path(''));
    },

    'initials use the first letters of the first two name parts' => function (TestCase $test): void {
        $test->assertSame('ИС', person_photo_initials('Иван Сергеев'));
        $test->assertSame('А', person_photo_initials('Анна'));
        $test->assertSame('?', person_photo_initials('   '));
        $test->assertSame('МП', person_photo_initials('  мария   петрова  сидорова '));
    },

    'avatar markup falls back to initials and never prints unsafe paths' => function (TestCase $test): void {
        $fallback = person_photo_avatar_html(['id' => 7, 'full_name' => 'Ольга Соколова', 'photo_path' => '../secret.jpg'], 'sm');
        $test->assertStringContains('person-avatar--sm', $fallback);
        $test->assertStringContains('ОС', $fallback);
        $test->assertStringNotContains('<img ', $fallback);

        $hash = str_repeat('cd', 16);
        $withPhoto = person_photo_avatar_html([
            'id' => 7,
            'full_name' => 'Ольга Соколова',
            'photo_path' => '3/7/' . $hash . '.jpg',
        ], 'deck');
        $test->assertStringContains('/person-photo?id=7', $withPhoto);
        $test->assertStringContains('alt="Ольга Соколова"', $withPhoto);
        $test->assertStringContains('person-avatar--deck', $withPhoto);
    },

    'inspect rejects non-images oversized payloads and unknown mime' => function (TestCase $test): void {
        $text = sys_get_temp_dir() . '/wolhg-person-photo-' . bin2hex(random_bytes(8)) . '.txt';
        file_put_contents($text, 'not-an-image');
        try {
            $rejected = person_photo_inspect_file($text, (int) filesize($text));
            $test->assertFalse($rejected['ok']);
            $test->assertStringContains('изображением', $rejected['error']);
        } finally {
            @unlink($text);
        }

        $png = person_photo_test_png();
        try {
            $tooBig = person_photo_inspect_file($png, person_photo_max_upload_bytes() + 1);
            $test->assertFalse($tooBig['ok']);
            $ok = person_photo_inspect_file($png, (int) filesize($png));
            $test->assertTrue($ok['ok']);
            $test->assertSame('image/png', $ok['mime']);
        } finally {
            @unlink($png);
        }
    },

    'store from path writes a private file under church and person ids' => function (TestCase $test): void {
        $png = person_photo_test_png();
        $storedPath = null;
        try {
            $stored = person_photo_store_from_path($png, 9, 15);
            $test->assertTrue($stored['ok'], $stored['error'] ?? 'store failed');
            $storedPath = $stored['path'];
            $test->assertTrue(person_photo_is_safe_relative_path($storedPath));
            $test->assertTrue(str_starts_with($storedPath, '9/15/'));
            $absolute = person_photo_absolute_path($storedPath);
            $test->assertTrue(is_string($absolute) && is_file($absolute));
            $test->assertTrue(str_contains((string) $absolute, '/storage/person-photos/9/15/'));
        } finally {
            @unlink($png);
            if (is_string($storedPath)) {
                person_photo_delete_relative($storedPath);
                $absolute = person_photo_storage_root() . '/' . $storedPath;
                $test->assertFalse(is_file($absolute));
            }
        }
    },

    'store rejects invalid church or person ids' => function (TestCase $test): void {
        $png = person_photo_test_png();
        try {
            $result = person_photo_store_from_path($png, 0, 15);
            $test->assertFalse($result['ok']);
        } finally {
            @unlink($png);
        }
    },

    'limits stay conservative for shared hosting' => function (TestCase $test): void {
        $mimes = person_photo_allowed_mimes();
        $test->assertTrue(isset($mimes['image/jpeg']));
        $test->assertTrue(isset($mimes['image/webp']));
        $test->assertFalse(isset($mimes['image/svg+xml']));
        $test->assertSame(8 * 1024 * 1024, person_photo_max_upload_bytes());
        $test->assertSame(960, person_photo_max_edge());
    },
];
