<?php

declare(strict_types=1);

/**
 * Private member photos for pastoral cards and meeting attendance.
 *
 * Files live under storage/person-photos and are served only through
 * an authenticated, tenant-scoped endpoint. Uploads are re-encoded when GD
 * is available so EXIF/GPS metadata is not kept.
 */

function people_photo_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = function_exists('db_column_exists') && db_column_exists('people', 'photo_path');

    return $ready;
}

function person_photo_storage_root(): string
{
    return dirname(__DIR__) . '/storage/person-photos';
}

function person_photo_max_upload_bytes(): int
{
    return 8 * 1024 * 1024;
}

function person_photo_max_edge(): int
{
    return 960;
}

function person_photo_max_pixels(): int
{
    return 20_000_000;
}

/**
 * @return array<string, string> mime => extension
 */
function person_photo_allowed_mimes(): array
{
    return [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
}

function person_photo_is_safe_relative_path(?string $path): bool
{
    $path = trim((string) $path);
    if ($path === '' || str_contains($path, '..') || str_contains($path, '\\')) {
        return false;
    }

    return (bool) preg_match('#^[1-9][0-9]{0,9}/[1-9][0-9]{0,9}/[a-f0-9]{32}\.(jpg|jpeg|png|gif|webp)$#', $path);
}

function person_photo_absolute_path(?string $relativePath): ?string
{
    if (!person_photo_is_safe_relative_path($relativePath)) {
        return null;
    }

    $root = person_photo_storage_root();
    $absolute = $root . '/' . $relativePath;
    $realRoot = realpath($root);
    $realFile = realpath($absolute);
    if ($realRoot === false || $realFile === false) {
        return is_file($absolute) ? $absolute : null;
    }
    if (!str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $realFile;
}

function person_photo_initials(string $fullName): string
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

function person_photo_src(int $personId, ?string $photoPath): ?string
{
    if ($personId <= 0 || !person_photo_is_safe_relative_path($photoPath)) {
        return null;
    }

    $url = '/person-photo?id=' . $personId . '&v=' . substr(sha1((string) $photoPath), 0, 12);

    return function_exists('app_path') ? app_path($url) : $url;
}

/**
 * @param array<string, mixed> $person
 */
function person_photo_avatar_html(array $person, string $size = 'md'): string
{
    $size = in_array($size, ['sm', 'md', 'lg', 'deck'], true) ? $size : 'md';
    $name = (string) ($person['full_name'] ?? '');
    $src = person_photo_src((int) ($person['id'] ?? 0), isset($person['photo_path']) ? (string) $person['photo_path'] : null);
    $initials = person_photo_initials($name);
    $class = 'person-avatar person-avatar--' . $size;

    if ($src !== null) {
        return '<span class="' . $class . '"><img src="' . e($src) . '" alt="' . e($name) . '" loading="lazy" decoding="async"></span>';
    }

    return '<span class="' . $class . ' person-avatar--fallback" aria-hidden="true">' . e($initials) . '</span>';
}

/**
 * @param array<string, mixed> $user
 * @param array<string, mixed> $person
 */
function person_can_edit_photo(array $user, array $person): bool
{
    if (!people_photo_ready()) {
        return false;
    }
    if (function_exists('can_edit_group_data') && can_edit_group_data($user)) {
        return true;
    }

    return (int) ($person['user_id'] ?? 0) > 0 && (int) ($person['user_id'] ?? 0) === (int) ($user['id'] ?? 0);
}

/**
 * @param array<string, mixed> $person
 */
function person_photo_field_html(array $person, bool $canEdit): string
{
    if (!people_photo_ready()) {
        return '';
    }

    $personId = (int) ($person['id'] ?? 0);
    $html = '<div class="person-photo-block">';
    if ($canEdit) {
        $html .= '<form method="post" action="' . e(app_path('/person-photo-save')) . '" enctype="multipart/form-data" class="stack compact person-photo-form">';
        $html .= csrf_field();
        $html .= '<input type="hidden" name="person_id" value="' . $personId . '">';
        $html .= '<label>Фотография<input type="file" name="photo" accept="image/jpeg,image/png,image/webp,image/gif" required></label>';
        $html .= '<p class="muted">JPG, PNG, WebP или GIF до 8 МБ. Файл хранится закрыто и виден только служителям этой церкви.</p>';
        $html .= '<div class="quick-actions"><button class="primary" type="submit">Сохранить фото</button>';
        if (person_photo_is_safe_relative_path(isset($person['photo_path']) ? (string) $person['photo_path'] : null)) {
            $html .= '<button class="ghost" type="submit" name="remove_photo" value="1" formnovalidate data-confirm="Удалить фотографию с карточки?">Удалить фото</button>';
        }
        $html .= '</div></form>';
    } else {
        $html .= '<p class="muted">Фотография помогает узнать человека на встрече. Изменить её может лидер или сам человек, если карточка связана с учётной записью.</p>';
    }
    $html .= '</div>';

    return $html;
}

function person_photo_ensure_dir(string $absoluteDir): void
{
    if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0750, true) && !is_dir($absoluteDir)) {
        throw new RuntimeException('Не удалось создать каталог для фотографий.');
    }
}

function person_photo_detect_mime(string $absolutePath): ?string
{
    if (!is_readable($absolutePath)) {
        return null;
    }
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($absolutePath);
        if (is_string($mime) && $mime !== '') {
            return strtolower($mime);
        }
    }
    $info = @getimagesize($absolutePath);
    if (is_array($info) && isset($info['mime']) && is_string($info['mime']) && $info['mime'] !== '') {
        return strtolower($info['mime']);
    }

    return null;
}

/**
 * @return array{ok:true,mime:string,width:int,height:int}|array{ok:false,error:string}
 */
function person_photo_inspect_file(string $absolutePath, int $size): array
{
    if ($size <= 0 || $size > person_photo_max_upload_bytes()) {
        return ['ok' => false, 'error' => 'Размер фотографии не должен превышать 8 МБ'];
    }

    $imageInfo = @getimagesize($absolutePath);
    if (!is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
        return ['ok' => false, 'error' => 'Файл не является изображением'];
    }

    $width = (int) $imageInfo[0];
    $height = (int) $imageInfo[1];
    if ($width > 8000 || $height > 8000 || ($width * $height) > person_photo_max_pixels()) {
        return ['ok' => false, 'error' => 'Изображение слишком большое по разрешению'];
    }

    $mime = person_photo_detect_mime($absolutePath);
    $allowed = person_photo_allowed_mimes();
    if ($mime === null || !isset($allowed[$mime])) {
        return ['ok' => false, 'error' => 'Допустимы только JPG, PNG, GIF и WebP'];
    }

    return ['ok' => true, 'mime' => $mime, 'width' => $width, 'height' => $height];
}

function person_photo_apply_orientation($image, string $sourcePath, string $mime)
{
    if ($mime !== 'image/jpeg' || !function_exists('exif_read_data') || !function_exists('imagerotate')) {
        return $image;
    }

    $exif = @exif_read_data($sourcePath);
    $orientation = (int) ($exif['Orientation'] ?? 1);
    $rotated = match ($orientation) {
        3 => imagerotate($image, 180, 0),
        6 => imagerotate($image, -90, 0),
        8 => imagerotate($image, 90, 0),
        default => $image,
    };

    if ($rotated !== false && $rotated !== $image) {
        imagedestroy($image);
        return $rotated;
    }

    return $image;
}

/**
 * @return array{ok:true,extension:string}|array{ok:false,error:string}
 */
function person_photo_write_processed(string $sourcePath, string $destinationWithoutExt, string $mime): array
{
    if (extension_loaded('gd') && function_exists('imagecreatetruecolor')) {
        $raw = @file_get_contents($sourcePath);
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Не удалось прочитать изображение'];
        }
        $image = @imagecreatefromstring($raw);
        if ($image === false) {
            return ['ok' => false, 'error' => 'Не удалось обработать изображение'];
        }
        $image = person_photo_apply_orientation($image, $sourcePath, $mime);
        $width = imagesx($image);
        $height = imagesy($image);
        $maxEdge = person_photo_max_edge();
        $scale = min(1, $maxEdge / max($width, $height));
        $targetW = max(1, (int) round($width * $scale));
        $targetH = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($targetW, $targetH);
        if ($canvas === false) {
            imagedestroy($image);
            return ['ok' => false, 'error' => 'Не удалось подготовить изображение'];
        }
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $targetW, $targetH, $white);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetW, $targetH, $width, $height);
        imagedestroy($image);

        $destination = $destinationWithoutExt . '.jpg';
        $saved = imagejpeg($canvas, $destination, 84);
        imagedestroy($canvas);
        if (!$saved) {
            return ['ok' => false, 'error' => 'Не удалось сохранить фотографию'];
        }
        @chmod($destination, 0640);

        return ['ok' => true, 'extension' => 'jpg'];
    }

    $ext = person_photo_allowed_mimes()[$mime] ?? 'jpg';
    $destination = $destinationWithoutExt . '.' . $ext;
    if (!copy($sourcePath, $destination)) {
        return ['ok' => false, 'error' => 'Не удалось сохранить фотографию'];
    }
    @chmod($destination, 0640);

    return ['ok' => true, 'extension' => $ext];
}

/**
 * @return array{ok:true,path:string}|array{ok:false,error:string}
 */
function person_photo_store_from_path(string $sourcePath, int $churchId, int $personId): array
{
    if ($churchId <= 0 || $personId <= 0) {
        return ['ok' => false, 'error' => 'Некорректная карточка для фотографии'];
    }
    if (!is_readable($sourcePath)) {
        return ['ok' => false, 'error' => 'Файл недоступен'];
    }

    $inspected = person_photo_inspect_file($sourcePath, (int) filesize($sourcePath));
    if (!$inspected['ok']) {
        return $inspected;
    }

    $dir = person_photo_storage_root() . '/' . $churchId . '/' . $personId;
    try {
        person_photo_ensure_dir($dir);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }

    $token = bin2hex(random_bytes(16));
    $written = person_photo_write_processed($sourcePath, $dir . '/' . $token, $inspected['mime']);
    if (!$written['ok']) {
        return $written;
    }

    $relative = $churchId . '/' . $personId . '/' . $token . '.' . $written['extension'];
    if (!person_photo_is_safe_relative_path($relative)) {
        @unlink($dir . '/' . $token . '.' . $written['extension']);
        return ['ok' => false, 'error' => 'Внутренняя ошибка пути фотографии'];
    }

    return ['ok' => true, 'path' => $relative];
}

/**
 * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $file
 * @return array{ok:true,path:string}|array{ok:false,error:string}
 */
function person_photo_store_uploaded(array $file, int $churchId, int $personId): array
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Файл не выбран'];
    }
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'error' => 'Файл слишком большой'];
    }
    if ($error !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Не удалось загрузить файл'];
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'Некорректный файл загрузки'];
    }

    $originalExt = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if ($originalExt === 'jpeg') {
        $originalExt = 'jpg';
    }
    if ($originalExt !== '' && !in_array($originalExt, ['jpg', 'png', 'gif', 'webp'], true)) {
        return ['ok' => false, 'error' => 'Недопустимое расширение файла'];
    }

    return person_photo_store_from_path($tmp, $churchId, $personId);
}

function person_photo_delete_relative(?string $relativePath): void
{
    $absolute = person_photo_absolute_path($relativePath);
    if ($absolute !== null && is_file($absolute)) {
        @unlink($absolute);
    }
}

/**
 * @param array<string, mixed> $person
 */
function person_photo_purge_person(array $person): void
{
    $relative = isset($person['photo_path']) ? (string) $person['photo_path'] : '';
    person_photo_delete_relative($relative);

    $personId = (int) ($person['id'] ?? 0);
    $churchId = person_photo_church_id_for_person($person);
    if ($personId <= 0 || $churchId <= 0) {
        return;
    }
    $dir = person_photo_storage_root() . '/' . $churchId . '/' . $personId;
    if (!is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    @rmdir($dir);
}

/**
 * @param array<string, mixed> $person
 */
function person_photo_church_id_for_person(array $person): int
{
    if (isset($person['church_id']) && (int) $person['church_id'] > 0) {
        return (int) $person['church_id'];
    }
    $groupId = (int) ($person['group_id'] ?? 0);
    if ($groupId <= 0 || !function_exists('fetch_one')) {
        return 0;
    }
    $row = fetch_one('SELECT church_id FROM home_groups WHERE id = ? LIMIT 1', [$groupId]);

    return (int) ($row['church_id'] ?? 0);
}

function person_photo_replace_for_person(array $person, string $newRelativePath): void
{
    $old = isset($person['photo_path']) ? (string) $person['photo_path'] : '';
    db()->prepare('UPDATE people SET photo_path = ? WHERE id = ?')->execute([$newRelativePath, (int) $person['id']]);
    if ($old !== '' && $old !== $newRelativePath) {
        person_photo_delete_relative($old);
    }
}

function person_photo_clear_for_person(array $person): void
{
    db()->prepare('UPDATE people SET photo_path = NULL WHERE id = ?')->execute([(int) $person['id']]);
    person_photo_purge_person($person);
}

function person_photo_send_response(array $user): never
{
    $personId = (int) ($_GET['id'] ?? 0);
    $person = function_exists('scoped_person') ? scoped_person($user, $personId) : null;
    if (!$person || !people_photo_ready()) {
        http_response_code(404);
        exit('Not found');
    }

    $relative = isset($person['photo_path']) ? (string) $person['photo_path'] : '';
    $absolute = person_photo_absolute_path($relative);
    if ($absolute === null || !is_file($absolute)) {
        http_response_code(404);
        exit('Not found');
    }

    $mime = person_photo_detect_mime($absolute) ?? 'image/jpeg';
    if (!isset(person_photo_allowed_mimes()[$mime])) {
        http_response_code(404);
        exit('Not found');
    }

    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="person-' . $personId . '"');
    header('Cache-Control: private, max-age=86400');
    header('Content-Length: ' . (string) filesize($absolute));
    readfile($absolute);
    exit;
}

function person_photo_handle_post(array $user): void
{
    verify_csrf();
    if (!people_photo_ready()) {
        ajax_redirect('/', 'Сначала примените миграцию фотографий');
    }

    $person = scoped_person($user, (int) ($_POST['person_id'] ?? 0));
    if (!$person) {
        ajax_redirect('/users', 'Карточка не найдена или недоступна');
    }
    if (!person_can_edit_photo($user, $person)) {
        ajax_redirect('/person?id=' . (int) $person['id'], 'Недостаточно прав для изменения фотографии');
    }

    $personId = (int) $person['id'];
    if (!empty($_POST['remove_photo'])) {
        person_photo_clear_for_person($person);
        audit('person_photo_remove', 'person', $personId);
        ajax_redirect('/person?id=' . $personId, 'Фотография удалена');
    }

    $file = $_FILES['photo'] ?? null;
    if (!is_array($file)) {
        ajax_redirect('/person?id=' . $personId, 'Файл не выбран');
    }

    $churchId = person_photo_church_id_for_person($person);
    $stored = person_photo_store_uploaded($file, $churchId, $personId);
    if (!$stored['ok']) {
        ajax_redirect('/person?id=' . $personId, $stored['error']);
    }

    person_photo_replace_for_person($person, $stored['path']);
    audit('person_photo_save', 'person', $personId);
    ajax_redirect('/person?id=' . $personId, 'Фотография сохранена');
}

/**
 * Attach an optional photo after a new pastoral card is created.
 *
 * @param array<string, mixed> $user
 */
function person_photo_attach_after_create(array $user, int $personId): void
{
    if (!people_photo_ready() || $personId <= 0) {
        return;
    }
    $file = $_FILES['photo'] ?? null;
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return;
    }
    $person = scoped_person($user, $personId);
    if (!$person || !person_can_edit_photo($user, $person)) {
        return;
    }
    $stored = person_photo_store_uploaded($file, person_photo_church_id_for_person($person), $personId);
    if ($stored['ok']) {
        person_photo_replace_for_person($person, $stored['path']);
        audit('person_photo_save', 'person', $personId);
    }
}
