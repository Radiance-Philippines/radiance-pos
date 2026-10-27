<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/chat/lib/Chat_files (#49): only known safe files are kept, checked by name AND content; pictures are written
 * again (no metadata, upright, at most 1920 px, a 480 px copy); Office files must be real and macro-free; zip and every
 * other archive, programs, scripts, html / svg, macro-enabled and old binary Office files are refused.
 */
require_once __DIR__ . '/../modules/chat/lib/Chat_files.php';

final class ChatFilesTest extends TestCase
{
    private string $dir;
    private string $in;
    private Chat_files $files;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-chatfiles-' . bin2hex(random_bytes(4));
        $this->in = $this->dir . '-in';
        mkdir($this->dir, 0700, true);
        mkdir($this->in, 0700, true);
        $this->files = new Chat_files($this->dir);
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir, $this->in] as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir((string) $f) : unlink((string) $f);
            }
            rmdir($root);
        }
    }

    private function file(string $name, string $bytes): string
    {
        $path = $this->in . '/' . bin2hex(random_bytes(4));
        file_put_contents($path, $bytes);

        return $path;
    }

    private function keep(string $name, string $bytes): array|string
    {
        $tmp = $this->file($name, $bytes);

        return $this->files->keep($tmp, $name, strlen($bytes), UPLOAD_ERR_OK, '2026-10-24 09:00:00');
    }

    private static function jpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 200, 30, 30));
        ob_start();
        imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    private function office(string $name, array $parts): string
    {
        $path = $this->in . '/' . $name;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($parts as $part => $content) {
            $zip->addFromString($part, $content);
        }
        $zip->close();

        return (string) file_get_contents($path);
    }

    public function testAPhotoIsWrittenAgainSmallerWithAPreview(): void
    {
        $kept = $this->keep('Resibo ng supplier.JPG', self::jpeg(4000, 3000) . 'hidden payload after the image');
        $this->assertIsArray($kept);
        $this->assertSame(['image', 'image/jpeg', 1920, 1440, 'Resibo ng supplier.JPG'], [$kept['kind'], $kept['mime'], $kept['width'], $kept['height'], $kept['name']]);
        $full = (string) file_get_contents($this->dir . '/' . $kept['path']);
        $this->assertStringNotContainsString('hidden payload', $full, 'only the picture is kept');
        $this->assertSame([480, 360], array_slice(getimagesize($this->dir . '/' . $kept['thumb']), 0, 2));
        $this->assertStringStartsWith('2026/10/', $kept['path']);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir . '/' . $kept['path'])), -4));
        $this->assertNotNull($this->files->absolute($kept['path']));
        $this->assertNull($this->files->absolute('../' . basename($this->in) . '/x'), 'nothing outside the folder');
        $this->files->remove([$kept]);
        $this->assertFileDoesNotExist($this->dir . '/' . $kept['path']);
        $this->assertFileDoesNotExist($this->dir . '/' . $kept['thumb']);
    }

    public function testWhatIsRefused(): void
    {
        $zip = $this->office('x.zip', ['a.txt' => 'x', 'b.txt' => 'y']);
        $this->assertSame('rpos_chat_file_type', $this->keep('backup.zip', $zip), 'zip');
        $this->assertSame('rpos_chat_file_type', $this->keep('photo.jpg', $zip), 'a zip named as a picture');
        $this->assertSame('rpos_chat_file_type', $this->keep('list.xlsx', $zip), 'a zip that is not a workbook');
        $this->assertSame('rpos_chat_file_type', $this->keep('setup.exe', "MZ\x90\x00"));
        $this->assertSame('rpos_chat_file_type', $this->keep('invoice.pdf', "MZ\x90\x00 not a pdf"), 'a program named as a PDF');
        $this->assertSame('rpos_chat_file_type', $this->keep('page.html', '<html><script>alert(1)</script></html>'));
        $this->assertSame('rpos_chat_file_type', $this->keep('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));
        $this->assertSame('rpos_chat_file_type', $this->keep('notes.txt', "a\0b"), 'binary named as text');
        $this->assertSame('rpos_chat_file_type', $this->keep('old.xls', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"), 'old binary Office');
        $this->assertSame('rpos_chat_file_type', $this->keep('noext', 'hello'));
        $macros = $this->office('m.xlsx', ['[Content_Types].xml' => '<Types><Override ContentType="application/vnd.ms-excel.sheet.macroEnabled.main+xml"/></Types>', 'xl/workbook.xml' => '<workbook/>', 'xl/vbaProject.bin' => 'VBA']);
        $this->assertSame('rpos_chat_file_type', $this->keep('prices.xlsx', $macros), 'macros inside');
        $ns = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
        $xlsm = $this->office('m2.xlsx', ['[Content_Types].xml' => $ns . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.ms-excel.sheet.macroEnabled.main+xml"/></Types>', 'xl/workbook.xml' => '<workbook/>']);
        $this->assertSame('rpos_chat_file_type', $this->keep('renamed.xlsx', $xlsm), 'a macro-enabled workbook renamed .xlsx (no VBA part in it)');
        $bin = $this->office('m3.xlsx', ['[Content_Types].xml' => $ns . '<Default Extension="bin" ContentType="application/vnd.ms-excel.sheet.binary.macroEnabled.main"/></Types>', 'xl/workbook.xml' => '<workbook/>', 'xl/code.bin' => 'x']);
        $this->assertSame('rpos_chat_file_type', $this->keep('bin.xlsx', $bin), 'a part of the macro type by its extension');
        $this->assertSame('rpos_chat_file_type', $this->keep('broken.xlsx', $this->office('m4.xlsx', ['[Content_Types].xml' => '<Types', 'xl/workbook.xml' => '<workbook/>'])), 'unreadable content types');
        $this->assertSame('rpos_chat_file_too_big', $this->files->keep($this->file('big.pdf', '%PDF-1.4'), 'big.pdf', 1, UPLOAD_ERR_INI_SIZE, '2026-10-24 09:00:00'));
        $this->assertSame('rpos_chat_file_too_big', $this->keep('huge.pdf', '%PDF-1.4' . str_repeat('x', Chat_files::MAX_BYTES)));
        $this->assertSame([], glob($this->dir . '/*/*/*') ?: [], 'nothing refused is kept');
    }

    public function testDocumentsThatAreAllowed(): void
    {
        $pdf = $this->keep('Price list.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
        $this->assertSame(['document', 'application/pdf', null], [$pdf['kind'], $pdf['mime'], $pdf['thumb']]);
        $xlsx = $this->keep('Order sheet.xlsx', $this->office('o.xlsx', ['[Content_Types].xml' => '<Types><Default Extension="xml" ContentType="application/xml"/></Types>', 'xl/workbook.xml' => '<workbook/>', '_rels/.rels' => '<Relationships/>']));
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $xlsx['mime']);
        // as SheetJS writes every workbook (#125): the .xlsb type listed for "bin", and no .bin part
        $sheetjs = $this->keep('Order sheet.xlsx', $this->office('s.xlsx', ['[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Default Extension="bin" ContentType="application/vnd.ms-excel.sheet.binary.macroEnabled.main"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>', 'xl/workbook.xml' => '<workbook/>', '_rels/.rels' => '<Relationships/>']));
        $this->assertIsArray($sheetjs, 'a SheetJS workbook is sent');
        $docx = $this->keep('Memo.docx', $this->office('d.docx', ['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<document/>', '_rels/.rels' => '<Relationships/>']));
        $this->assertSame('document', $docx['kind']);
        $this->assertSame('text/csv', $this->keep('stock.csv', "item,qty\nBiogesic,12\n")['mime']);
        $this->assertSame('text/plain', $this->keep('note.txt', "Paki-check po\n")['mime']);
        $md = $this->keep('Paalala.md', "# Paalala\n\n- **Biogesic**: 12\n");
        $this->assertSame(['document', 'text/markdown'], [$md['kind'], $md['mime']], 'Markdown (#125)');
        $this->assertSame('rpos_chat_file_type', $this->keep('notes.md', "a\0b"), 'binary named as Markdown');
        $this->assertSame('rpos_chat_file_type', $this->keep('page.md', "<html><body><img src=x onerror=alert(1)><script>alert(2)</script></body></html>"), 'a web page named as Markdown');
    }

    public function testWhichFilesHaveAPreviewInTheChat(): void
    {
        // #125: every document kept has its preview and the libraries it needs are here; a picture has its viewer
        $documents = array_unique(array_map(static fn (array $t): string => $t[1], array_filter(Chat_files::TYPES, static fn (array $t): bool => $t[0] === 'document')));
        foreach ($documents as $mime) {
            $preview = Chat_files::preview(['kind' => 'document', 'mime' => $mime]);
            $this->assertNotNull($preview, $mime);
            foreach ($preview[1] as $lib) {
                $this->assertFileExists(dirname(__DIR__) . '/public/js/lib/preview/' . $lib, $mime);
            }
        }
        $this->assertSame(['docx', ['jszip.min.js', 'docx-preview.min.js']], Chat_files::preview(['kind' => 'document', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']));
        $this->assertSame(['txt', []], Chat_files::preview(['kind' => 'document', 'mime' => 'text/plain']));
        $this->assertNull(Chat_files::preview(['kind' => 'image', 'mime' => 'image/png']));
        $this->assertNull(Chat_files::preview(['kind' => 'document', 'mime' => 'application/zip']));
    }

    public function testNamesAndSizes(): void
    {
        $this->assertSame('passwd', Chat_files::display_name('../../etc/passwd'));
        $this->assertSame('ab.pdf', Chat_files::display_name("a\x00b<>.pdf"));
        $long = Chat_files::display_name(str_repeat('a', 200) . '.xlsx');
        $this->assertLessThanOrEqual(120, mb_strlen($long));
        $this->assertStringEndsWith('.xlsx', $long);
        $this->assertSame('2.4 MB', Chat_files::size_label(2516582));
        $this->assertSame('12 KB', Chat_files::size_label(12288));
        $this->assertStringContainsString('.xlsx', Chat_files::accept_attribute());
        $this->assertStringNotContainsString('zip', Chat_files::accept_attribute());
    }
}
