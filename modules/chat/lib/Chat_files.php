<?php
/**
 * Pictures and files in staff chat (owner, 2026-10-24: "allow images / files. except zip. only known safe files for
 * pos operations"; #49). A file is kept only when BOTH its name's extension and its content say it is one of TYPES:
 *
 * - pictures (JPG, PNG, WebP): decoded and written again (GD), so nothing but the picture is kept (no metadata such
 *   as a phone's GPS position, nothing hidden after the image data), turned upright (EXIF orientation), at most
 *   IMAGE_EDGE px on the long side, with a THUMB_EDGE px copy for the bubble; over MAX_PIXELS is refused unread;
 * - PDF: starts as a PDF and the content type says so;
 * - Excel XLSX and Word DOCX: really that Office format (its parts are there), without macros (no vbaProject.bin, not
 *   macro-enabled), and not a zip bomb (entries and unpacked size limited); never unpacked here;
 * - CSV, TXT and Markdown (MD, #125): text (no NUL bytes).
 * Everything else is refused: zip / rar / 7z and every other archive, programs and scripts, html / svg / xml, the
 * macro-enabled and the old binary Office files (.xls, .doc: their macros cannot be checked), any other type.
 *
 * Files are kept in the shop's chat_files folder (outside the website) under a random name; the name as sent is only
 * shown. Every document but a picture has a preview in the chat (PREVIEWS, #125). Unit-tested: tests/ChatFilesTest.php.
 */
final class Chat_files
{
    public const MAX_BYTES = 10485760;
    public const MAX_FILES = 5;
    public const MAX_PIXELS = 50000000;
    public const IMAGE_EDGE = 1920;
    public const THUMB_EDGE = 480;
    private const OOXML_MAX_ENTRIES = 5000;
    private const OOXML_MAX_UNPACKED = 209715200;

    /** extension => [kind, the content type served, the content types the content may be detected as] */
    public const TYPES = [
        'jpg' => ['image', 'image/jpeg', ['image/jpeg']],
        'jpeg' => ['image', 'image/jpeg', ['image/jpeg']],
        'png' => ['image', 'image/png', ['image/png']],
        'webp' => ['image', 'image/webp', ['image/webp']],
        'pdf' => ['document', 'application/pdf', ['application/pdf']],
        'xlsx' => ['document', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']],
        'docx' => ['document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream']],
        'csv' => ['document', 'text/csv', ['text/csv', 'text/plain', 'application/csv']],
        'txt' => ['document', 'text/plain', ['text/plain']],
        'md' => ['document', 'text/markdown', ['text/plain', 'text/markdown', 'text/x-markdown']],
    ];

    /**
     * The preview each document gets in the chat (owner, 2026-10-27: "this is download only no preview", dialog: a
     * browser library, Word / Excel / CSV "+ pdf, md, any other helpful file formats"; #125): served type => [what
     * ts/rpos-chat-preview.ts draws, the libraries in public/js/lib/preview it needs (VENDOR.md)]. Pictures
     * have their own viewer.
     */
    public const PREVIEWS = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx', ['jszip.min.js', 'docx-preview.min.js']],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx', ['xlsx.mini.min.js']],
        'text/csv' => ['csv', ['xlsx.mini.min.js']],
        'application/pdf' => ['pdf', ['pdf.min.js', 'pdf.worker.min.js']],
        'text/markdown' => ['md', ['marked.umd.js', 'purify.min.js']],
        'text/plain' => ['txt', []],
    ];

    /**
     * A kept file's preview: [kind, libraries], or null (a picture, or a type without one)
     * @param array{kind: string, mime: string} $file
     * @return array{0: string, 1: list<string>}|null
     */
    public static function preview(array $file): ?array
    {
        return $file['kind'] === 'image' ? null : (self::PREVIEWS[$file['mime']] ?? null);
    }

    /** the browser's file picker: the same list */
    public static function accept_attribute(): string
    {
        return implode(',', array_map(static fn (string $ext): string => '.' . $ext, array_keys(self::TYPES)));
    }

    public function __construct(private string $dir)
    {
    }

    /**
     * One uploaded file checked and kept: a picture written again (and its small copy), any other file moved as it is
     * @return array{kind: string, name: string, path: string, thumb: ?string, mime: string, size: int, width: ?int, height: ?int}|string
     *   the kept file, or why not (a language key): rpos_chat_file_type, rpos_chat_file_too_big, rpos_chat_file_failed
     */
    public function keep(string $tmp, string $name, int $size, int $error, string $now): array|string
    {
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return 'rpos_chat_file_too_big';
        }
        if ($error !== UPLOAD_ERR_OK || !is_file($tmp)) {
            return 'rpos_chat_file_failed';
        }
        $bytes = (int) filesize($tmp); // the file itself, not the size the browser said
        if ($bytes <= 0) {
            return 'rpos_chat_file_failed';
        }
        if ($bytes > self::MAX_BYTES) {
            return 'rpos_chat_file_too_big';
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = self::TYPES[$ext] ?? null;
        if ($type === null) {
            return 'rpos_chat_file_type';
        }
        $detected = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($detected, $type[2], true)) {
            return 'rpos_chat_file_type';
        }
        $ok = match ($ext) {
            'pdf' => str_contains((string) file_get_contents($tmp, false, null, 0, 1024), '%PDF-'),
            'xlsx' => self::ooxml($tmp, 'xl/workbook.xml'),
            'docx' => self::ooxml($tmp, 'word/document.xml'),
            'csv', 'txt', 'md' => !str_contains((string) file_get_contents($tmp, false, null, 0, 65536), "\0"),
            default => true,
        };
        if (!$ok) {
            return 'rpos_chat_file_type';
        }
        $folder = date('Y/m', strtotime($now) ?: time());
        $base = $folder . '/' . bin2hex(random_bytes(16));
        if (!is_dir($this->dir . '/' . $folder) && !@mkdir($this->dir . '/' . $folder, 0700, true) && !is_dir($this->dir . '/' . $folder)) {
            return 'rpos_chat_file_failed';
        }
        $kept = ['kind' => $type[0], 'name' => self::display_name($name), 'thumb' => null, 'mime' => $type[1], 'width' => null, 'height' => null];
        if ($type[0] === 'image') {
            $image = $this->picture($tmp, $type[1], $base . '.' . ($ext === 'jpeg' ? 'jpg' : $ext));
            if (is_string($image)) {
                return $image;
            }

            return array_merge($kept, $image);
        }
        $path = $base . '.' . $ext;
        if (!@copy($tmp, $this->dir . '/' . $path)) {
            return 'rpos_chat_file_failed';
        }
        @chmod($this->dir . '/' . $path, 0600);

        return array_merge($kept, ['path' => $path, 'size' => $bytes]);
    }

    /**
     * A picture decoded and written again, upright, at most IMAGE_EDGE px, with its THUMB_EDGE px copy
     * @return array{path: string, thumb: string, size: int, width: int, height: int}|string
     */
    private function picture(string $tmp, string $mime, string $path): array|string
    {
        $info = @getimagesize($tmp);
        if (!is_array($info) || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1) {
            return 'rpos_chat_file_type';
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            return 'rpos_chat_file_too_big';
        }
        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmp),
            'image/png' => @imagecreatefrompng($tmp),
            'image/webp' => @imagecreatefromwebp($tmp),
            default => false,
        };
        if ($src === false) {
            return 'rpos_chat_file_type';
        }
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($tmp)['Orientation'] ?? 1);
            $turned = match ($orientation) {
                3 => imagerotate($src, 180, 0),
                6 => imagerotate($src, -90, 0),
                8 => imagerotate($src, 90, 0),
                default => null,
            };
            if ($turned instanceof GdImage) {
                $src = $turned;
            }
        }
        $full = self::scaled($src, self::IMAGE_EDGE);
        $thumb = self::scaled($src, self::THUMB_EDGE);
        $thumb_path = substr($path, 0, (int) strrpos($path, '.')) . '_t' . substr($path, (int) strrpos($path, '.'));
        $written = self::write($full, $mime, $this->dir . '/' . $path) && self::write($thumb, $mime, $this->dir . '/' . $thumb_path);
        if (!$written) {
            @unlink($this->dir . '/' . $path);
            @unlink($this->dir . '/' . $thumb_path);

            return 'rpos_chat_file_failed';
        }
        @chmod($this->dir . '/' . $path, 0600);
        @chmod($this->dir . '/' . $thumb_path, 0600);

        return ['path' => $path, 'thumb' => $thumb_path, 'size' => (int) filesize($this->dir . '/' . $path), 'width' => imagesx($full), 'height' => imagesy($full)];
    }

    /** The picture at most $edge px on its long side (a smaller one as it is), transparency kept */
    private static function scaled(GdImage $src, int $edge): GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $edge / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $out;
    }

    private static function write(GdImage $image, string $mime, string $file): bool
    {
        return match ($mime) {
            'image/jpeg' => imagejpeg($image, $file, 82),
            'image/png' => imagepng($image, $file, 6),
            'image/webp' => imagewebp($image, $file, 80),
            default => false,
        };
    }

    /** An Office file that is really one: its parts there, no macros, not a zip bomb (never unpacked) */
    /**
     * No part of the package is of a macro type: no Override says so (a macro-enabled workbook or document, its VBA
     * project), and no Default does for an extension a part has. A Default alone names no part: SheetJS, which many
     * programs export with, lists the .xlsb type for "bin" in every workbook it writes, with no .bin in it (#125).
     */
    private static function no_macro_types(string $types, ZipArchive $zip): bool
    {
        $xml = $types !== '' ? @simplexml_load_string($types, SimpleXMLElement::class, LIBXML_NONET) : false;
        if ($xml === false) {
            return false;
        }
        $macro = static fn (string $type): bool => str_contains(strtolower($type), 'macroenabled') || str_contains(strtolower($type), 'vbaproject');
        $extensions = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $extensions[strtolower(pathinfo((string) ($zip->statIndex($i)['name'] ?? ''), PATHINFO_EXTENSION))] = true;
        }
        foreach ($xml->children() as $entry) {
            $type = (string) ($entry['ContentType'] ?? '');
            if (!$macro($type)) {
                continue;
            }
            if ($entry->getName() !== 'Default' || isset($extensions[strtolower((string) ($entry['Extension'] ?? ''))])) {
                return false;
            }
        }

        return true;
    }

    private static function ooxml(string $file, string $part): bool
    {
        if (!class_exists('ZipArchive')) {
            return false;
        }
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            if ($zip->numFiles < 2 || $zip->numFiles > self::OOXML_MAX_ENTRIES || $zip->locateName('[Content_Types].xml') === false || $zip->locateName($part) === false) {
                return false;
            }
            $unpacked = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $entry = strtolower((string) ($stat['name'] ?? ''));
                if (str_ends_with($entry, 'vbaproject.bin') || str_ends_with($entry, 'vbadata.xml') || str_contains($entry, 'activex')) {
                    return false;
                }
                $unpacked += (int) ($stat['size'] ?? 0);
                if ($unpacked > self::OOXML_MAX_UNPACKED) {
                    return false;
                }
            }
            return self::no_macro_types((string) $zip->getFromName('[Content_Types].xml', 1048576), $zip);
        } finally {
            $zip->close();
        }
    }

    /** The name as shown and given back: no folders, no control characters, at most 120 characters, extension kept */
    public static function display_name(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x{0000}-\x{001F}\x{007F}"<>|:*?\/]/u', '', $name));
        if (mb_strlen($name) > 120) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $name = rtrim(mb_substr($name, 0, 115 - mb_strlen($ext))) . '….' . $ext;
        }

        return $name !== '' ? $name : 'file';
    }

    /** A kept file's full path, only when it is inside the folder and there */
    public function absolute(string $path): ?string
    {
        $root = realpath($this->dir);
        $file = realpath($this->dir . '/' . $path);

        return $root !== false && $file !== false && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file) ? $file : null;
    }

    /** @param list<array{path: string, thumb: ?string}> $files removed from the folder (a send that failed, the retention) */
    public function remove(array $files): void
    {
        foreach ($files as $f) {
            foreach ([$f['path'] ?? null, $f['thumb'] ?? null] as $p) {
                if (is_string($p) && $p !== '' && ($abs = $this->absolute($p)) !== null) {
                    @unlink($abs);
                }
            }
        }
    }

    /** "2.4 MB" */
    public static function size_label(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }

        return max(1, (int) round($bytes / 1024)) . ' KB';
    }
}
