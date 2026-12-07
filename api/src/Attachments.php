<?php
declare(strict_types=1);

// Where files are kept and how they're served. A file is saved once per person under its SHA-256, in a folder outside the
// public website: FILES_DIR in api/.env, or else a "fluent-files" folder beside the website's own folder. Only the API
// reads it, and only for the person the file belongs to.
final class Attachments {
    public const MAX_BYTES = 10485760; // 10 MB
    public const TYPES = ['image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/webp' => 'WebP', 'image/gif' => 'GIF', 'image/heic' => 'HEIC', 'image/heif' => 'HEIF', 'application/pdf' => 'PDF'];
    public const KINDS = ['receipt', 'statement', 'photo', 'invoice', 'other'];
    public const OWNERS = ['purchase_id', 'item_id', 'transaction_id', 'statement_id'];
    // What a file is when nobody says: an item's file is its photo, a statement's is the statement itself.
    public const DEFAULT_KINDS = ['purchase_id' => 'receipt', 'item_id' => 'photo', 'transaction_id' => 'receipt', 'statement_id' => 'statement'];
    private const PREVIEW = 480; // pixels on a preview's longest side: sharp at twice the size the pages show it
    private const PREVIEW_PIXELS = 30000000; // larger images would need more memory than PHP usually has to shrink them
    private const DRAWABLE = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    // The folder, made on first use. Inside the public website anyone could download what's in it, so that's refused.
    public static function dir(?string $configured = null, ?string $webRoot = null): string {
        $configured ??= trim((string)($_ENV['FILES_DIR'] ?? ''));
        $webRoot ??= (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        $root = $webRoot !== '' ? realpath($webRoot) : false;
        $dir = $configured !== '' ? $configured : ($root !== false ? dirname($root) . '/fluent-files' : '');
        if ($dir === '') throw new RuntimeException('Set FILES_DIR in api/.env to a folder outside your public website.');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Fluent couldn’t create its files folder. Check FILES_DIR in api/.env.');
        $real = realpath($dir);
        if ($real === false || !is_writable($real)) throw new RuntimeException('Fluent can’t save files in its files folder. Check FILES_DIR in api/.env and that folder’s permissions.');
        if ($root !== false && str_starts_with($real . '/', rtrim($root, '/') . '/')) throw new RuntimeException('FILES_DIR is inside your public website, where anyone could download the files. Choose a folder outside it.');
        // In case the host serves the folder anyway.
        if (!is_file("$real/.htaccess")) @file_put_contents("$real/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        return $real;
    }

    public static function path(string $dir, int $userId, string $sha): string {
        if (!preg_match('/^[0-9a-f]{64}$/', $sha)) throw new InvalidArgumentException('That isn’t a file Fluent stored.');
        return "$dir/u$userId/" . substr($sha, 0, 2) . "/$sha";
    }

    // What a file is, from its first bytes rather than from its name.
    public static function sniff(string $head): ?string {
        if (str_starts_with($head, "\xFF\xD8\xFF")) return 'image/jpeg';
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) return 'image/png';
        if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) return 'image/gif';
        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') return 'image/webp';
        if (substr($head, 4, 4) === 'ftyp') {
            $brand = substr($head, 8, 4);
            if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis'], true)) return 'image/heic';
            if (in_array($brand, ['mif1', 'msf1'], true)) return 'image/heif';
        }
        if (str_contains(substr($head, 0, 1024), '%PDF-')) return 'application/pdf'; // readers allow a little before the header
        return null;
    }

    // Checks a file and saves it under its hash, unless that same file is already saved. $uploaded is false only for files
    // that didn't come from a form, like the tests'.
    public static function store(string $dir, int $userId, string $source, bool $uploaded = true): array {
        $size = @filesize($source);
        if (!$size) throw new InvalidArgumentException('That file is empty.');
        if ($size > self::MAX_BYTES) throw new InvalidArgumentException('Files can be at most ' . (self::MAX_BYTES >> 20) . ' MB.');
        $handle = @fopen($source, 'rb'); $head = $handle ? (string)fread($handle, 1024) : ''; if ($handle) fclose($handle);
        $mime = self::sniff($head);
        if ($mime === null) throw new InvalidArgumentException('Fluent keeps photos and PDFs: JPEG, PNG, WebP, GIF, HEIC or PDF files.');
        $sha = hash_file('sha256', $source);
        $target = self::path($dir, $userId, $sha);
        if (!is_file($target)) {
            $folder = dirname($target);
            if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) throw new RuntimeException('Fluent couldn’t save the file.');
            // A copy under another name first, so a reader never finds half a file.
            $partial = "$target.part" . bin2hex(random_bytes(4));
            if (!($uploaded ? move_uploaded_file($source, $partial) : copy($source, $partial)) || !rename($partial, $target)) { @unlink($partial); throw new RuntimeException('Fluent couldn’t save the file.'); }
            @chmod($target, 0600);
        }
        return ['sha256' => $sha, 'size_bytes' => (int)$size, 'mime_type' => $mime];
    }

    // Deletes the saved files of these hashes that none of the person's attachments use any more, previews included.
    public static function sweep(PDO $pdo, string $dir, int $userId, array $hashes): int {
        $used = $pdo->prepare('SELECT 1 FROM attachments WHERE user_id=? AND sha256=? LIMIT 1'); $removed = 0;
        foreach (array_unique($hashes) as $sha) {
            if (!is_string($sha) || !preg_match('/^[0-9a-f]{64}$/', $sha)) continue;
            $used->execute([$userId, $sha]); if ($used->fetchColumn()) continue;
            foreach (glob(self::path($dir, $userId, $sha) . '*') ?: [] as $file) if (@unlink($file)) $removed++;
        }
        return $removed;
    }

    // A file name that's safe to keep and to send back in a header: no folders, no control characters, at most 255 characters.
    public static function name(mixed $name, string $mime): string {
        $name = is_string($name) ? $name : '';
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', basename(str_replace('\\', '/', $name))) ?? '';
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..') $name = 'file.' . strtolower(self::TYPES[$mime] ?? 'bin');
        return mb_substr($name, 0, 255);
    }

    // Sends a saved file to the person it belongs to. A preview is a small JPEG of a photo, made the first time it's asked
    // for when PHP can draw images; otherwise the file itself is the preview.
    public static function send(string $dir, array $attachment, bool $download = false, bool $preview = false): never {
        $path = self::path($dir, (int)$attachment['user_id'], $attachment['sha256']);
        if (!is_file($path)) Http::fail('That file is missing from the server.', 404);
        $mime = $attachment['mime_type']; $tag = $attachment['sha256'];
        if ($preview && !$download && ($small = self::preview($path, $mime)) !== null) { $path = $small; $mime = 'image/jpeg'; $tag .= '-preview'; }
        // A saved file never changes, because its name is its content's hash.
        header_remove('Pragma'); header_remove('Expires');
        header('Cache-Control: private, max-age=604800'); header("ETag: \"$tag\""); header('X-Content-Type-Options: nosniff');
        if (in_array("\"$tag\"", array_map('trim', explode(',', (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))), true)) { http_response_code(304); exit; }
        $name = $attachment['file_name']; $plain = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name);
        header("Content-Type: $mime"); header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . "; filename=\"$plain\"; filename*=UTF-8''" . rawurlencode($name));
        readfile($path); exit;
    }

    public static function preview(string $path, string $mime): ?string {
        $small = "$path.preview.jpg";
        if (is_file($small)) return $small;
        if (!in_array($mime, self::DRAWABLE, true) || !function_exists('imagecreatefromstring')) return null;
        $size = @getimagesize($path); if (!$size || !$size[0] || !$size[1]) return null;
        [$width, $height] = $size;
        if ($width * $height > self::PREVIEW_PIXELS) return null;
        if (filesize($path) <= 150000 && max($width, $height) <= 2 * self::PREVIEW) return null; // small enough already, like a store's product photo
        $image = @imagecreatefromstring((string)file_get_contents($path)); if (!$image) return null;
        // Phones save some photos sideways with a note saying which way is up.
        $exif = $mime === 'image/jpeg' && function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $turn = [3 => 180, 6 => -90, 8 => 90][is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1] ?? 0;
        if ($turn) { $turned = imagerotate($image, $turn, 0); if ($turned) $image = $turned; }
        $width = imagesx($image); $height = imagesy($image); $scale = min(1, self::PREVIEW / max($width, $height));
        $w = max(1, (int)round($width * $scale)); $h = max(1, (int)round($height * $scale));
        $canvas = imagecreatetruecolor($w, $h); imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255)); // see-through parts turn white, as on the page
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $width, $height); unset($image); // frees a large photo's memory now
        $partial = "$small.part" . bin2hex(random_bytes(4));
        $saved = imagejpeg($canvas, $partial, 82); unset($canvas);
        if (!$saved || !rename($partial, $small)) { @unlink($partial); return null; }
        @chmod($small, 0600);
        return $small;
    }
}
