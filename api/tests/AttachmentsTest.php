<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/Http.php';
require dirname(__DIR__) . '/src/Attachments.php';

function ok(bool $passed, string $name, mixed $detail = null): void { if (!$passed) throw new RuntimeException("$name failed: " . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); echo "✓ $name\n"; }
function refused(callable $work, string $class = InvalidArgumentException::class): ?string { try { $work(); } catch (Throwable $e) { return $e instanceof $class ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage(); } return null; }

$base = sys_get_temp_dir() . '/fluent-attachments-test-' . bin2hex(random_bytes(4));
mkdir("$base/site", 0700, true); mkdir("$base/scratch", 0700, true);
register_shutdown_function(function () use ($base) { exec('rm -rf ' . escapeshellarg($base)); });

// What a file is comes from its first bytes, never its name.
ok(Attachments::sniff("\xFF\xD8\xFF\xE0\x00\x10JFIF") === 'image/jpeg', 'a JPEG is known by its first bytes');
ok(Attachments::sniff("\x89PNG\r\n\x1A\n....") === 'image/png' && Attachments::sniff('GIF89a....') === 'image/gif', 'so are PNG and GIF');
ok(Attachments::sniff("RIFF\x10\x00\x00\x00WEBPVP8 ") === 'image/webp', 'and WebP');
ok(Attachments::sniff("\x00\x00\x00\x18ftypheic\x00\x00") === 'image/heic' && Attachments::sniff("\x00\x00\x00\x18ftypmif1") === 'image/heif', 'and an iPhone’s HEIC and HEIF photos');
ok(Attachments::sniff("%PDF-1.7\n%âãÏÓ") === 'application/pdf' && Attachments::sniff("\r\n%PDF-1.4") === 'application/pdf', 'and a PDF, even with a little before its header');
ok(Attachments::sniff('<svg xmlns="http://www.w3.org/2000/svg"></svg>') === null && Attachments::sniff('<html><script>') === null && Attachments::sniff("\x00\x00\x00\x18ftypisom") === null, 'pictures that can carry scripts, web pages and videos are refused');

// The folder
$dir = Attachments::dir("$base/files", "$base/site");
ok($dir === realpath("$base/files") && is_dir($dir) && (fileperms($dir) & 0777) === 0700, 'the folder is made on first use, readable only by the server', decoct(fileperms($dir) & 0777));
ok(str_contains((string)file_get_contents("$dir/.htaccess"), 'Require all denied'), 'and it tells the web server to never serve it');
ok(Attachments::dir('', "$base/site") === realpath($base) . '/fluent-files', 'without FILES_DIR, it sits beside the website’s folder');
ok(str_contains((string)refused(fn() => Attachments::dir("$base/site/uploads", "$base/site"), RuntimeException::class), 'inside your public website'), 'a folder inside the public website is refused');
ok(refused(fn() => Attachments::dir("$base/site", "$base/site"), RuntimeException::class) !== null, 'and so is the website’s folder itself');
ok(str_contains((string)refused(fn() => Attachments::dir('', ''), RuntimeException::class), 'Set FILES_DIR'), 'with no folder to work from, it asks for FILES_DIR');

// Saving
$jpeg = "$base/scratch/receipt.jpg"; file_put_contents($jpeg, "\xFF\xD8\xFF\xE0" . str_repeat('x', 2000));
$saved = Attachments::store($dir, 7, $jpeg, false); $sha = hash_file('sha256', $jpeg);
ok($saved === ['sha256' => $sha, 'size_bytes' => 2004, 'mime_type' => 'image/jpeg'], 'a saved file reports its hash, size and type', $saved);
$path = Attachments::path($dir, 7, $sha);
ok($path === "$dir/u7/" . substr($sha, 0, 2) . "/$sha" && is_file($path) && (fileperms($path) & 0777) === 0600, 'it’s kept under the person and its hash, readable only by the server');
ok(Attachments::store($dir, 7, $jpeg, false) === $saved && count(glob("$dir/u7/*/*")) === 1, 'saving the same file again keeps one copy');
Attachments::store($dir, 8, $jpeg, false);
ok(is_file(Attachments::path($dir, 8, $sha)), 'another person’s copy is kept apart from the first person’s');
$svg = "$base/scratch/receipt.jpg.svg"; file_put_contents($svg, '<svg onload="alert(1)"/>');
ok(str_contains((string)refused(fn() => Attachments::store($dir, 7, $svg, false)), 'photos and PDFs'), 'a file that isn’t a photo or a PDF is refused');
$empty = "$base/scratch/empty.pdf"; touch($empty);
ok(refused(fn() => Attachments::store($dir, 7, $empty, false)) === 'That file is empty.', 'so is an empty one');
$big = "$base/scratch/big.pdf"; $handle = fopen($big, 'wb'); fwrite($handle, '%PDF-1.4'); ftruncate($handle, Attachments::MAX_BYTES + 1); fclose($handle);
ok(str_contains((string)refused(fn() => Attachments::store($dir, 7, $big, false)), 'at most 10 MB'), 'and one over 10 MB');
ok(refused(fn() => Attachments::path($dir, 7, '../../etc/passwd')) !== null, 'a stored file is only ever found by a hash');

// Names
ok(Attachments::name('../../Santander 2024-01 Enero.pdf', 'application/pdf') === 'Santander 2024-01 Enero.pdf', 'a name keeps no folders');
ok(Attachments::name("C:\\Scans\\IMG_0001.jpg", 'image/jpeg') === 'IMG_0001.jpg', 'not even Windows ones');
ok(Attachments::name("rec\x00eipt\n.jpg", 'image/jpeg') === 'receipt.jpg' && Attachments::name('', 'image/png') === 'file.png' && Attachments::name(null, 'application/pdf') === 'file.pdf', 'control characters go, and a missing name gets a plain one');
ok(mb_strlen(Attachments::name(str_repeat('é', 300) . '.jpg', 'image/jpeg')) === 255, 'and a name is at most 255 characters');

// Previews: made only when PHP can draw, and only when the original is big.
if (function_exists('imagecreatetruecolor')) {
    $photo = "$base/scratch/photo.jpg"; $image = imagecreatetruecolor(1600, 900); imagefilledrectangle($image, 0, 0, 800, 900, imagecolorallocate($image, 200, 30, 30)); imagejpeg($image, $photo, 95);
    $kept = Attachments::store($dir, 7, $photo, false); $original = Attachments::path($dir, 7, $kept['sha256']);
    $preview = Attachments::preview($original, 'image/jpeg');
    $size = $preview ? getimagesize($preview) : null;
    ok($preview === "$original.preview.jpg" && $size[0] === 480 && $size[1] === 270, 'a large photo gets a 480-pixel preview', $size);
    ok(Attachments::preview($original, 'image/jpeg') === $preview, 'made once and kept');
    $tiny = "$base/scratch/tiny.png"; $image = imagecreatetruecolor(40, 40); imagepng($image, $tiny);
    $small = Attachments::store($dir, 7, $tiny, false);
    ok(Attachments::preview(Attachments::path($dir, 7, $small['sha256']), 'image/png') === null, 'a small picture is its own preview');
} else echo "– previews skipped: this PHP can’t draw images\n";
ok(Attachments::preview($path, 'application/pdf') === null, 'a PDF has no preview');

// Deleting what no attachment uses
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE attachments (id INTEGER PRIMARY KEY, user_id INTEGER, sha256 TEXT)');
$db->prepare('INSERT INTO attachments (user_id, sha256) VALUES (7, ?)')->execute([$sha]);
ok(Attachments::sweep($db, $dir, 7, [$sha]) === 0 && is_file($path), 'a file an attachment still uses stays');
$db->exec('DELETE FROM attachments');
if (isset($original)) $db->prepare('INSERT INTO attachments (user_id, sha256) VALUES (7, ?)')->execute([$kept['sha256']]);
ok(Attachments::sweep($db, $dir, 7, [$sha, $sha, 'not-a-hash']) === 1 && !is_file($path), 'once none does, it’s deleted, once');
ok(is_file(Attachments::path($dir, 8, $sha)), 'the other person’s copy stays');
if (isset($original)) {
    $db->exec('DELETE FROM attachments');
    ok(Attachments::sweep($db, $dir, 7, [$kept['sha256']]) === 2 && !is_file($original) && !is_file("$original.preview.jpg"), 'a deleted photo takes its preview with it');
}
echo "All attachment storage tests passed.\n";
