<?php
namespace RposConfig;

use Radiance\Lang;

/**
 * The company logo (Settings > Impormasyon), as Config::_handle_logo_upload takes it: a GIF, JPEG or PNG of at most
 * 1024 KB and 800 x 680 px, saved in the shop's uploads folder as company_logo.<ext> (company_logo1.<ext>, 2, ... when
 * that name is taken: CodeIgniter's upload never overwrites), and app_config company_logo holds the file name.
 *
 * The shop's uploads folder: RPOS_UPLOADS_DIR when defined; on the host the "uploads" folder beside the shop's own
 * index.php in public_html (deploy/tenant.sh creates or links it; sign-in shows uploads/<logo> from there); otherwise
 * (a local run, tests) uploads/ in the shop's settings folder.
 */
final class Logo
{
    public const MAX_KB = 1024;
    public const MAX_WIDTH = 800;
    public const MAX_HEIGHT = 680;
    /** IMAGETYPE => extension (upload's allowed_types gif|jpg|png) */
    private const TYPES = [IMAGETYPE_GIF => 'gif', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png'];

    public static function dir(): string
    {
        if (defined('RPOS_UPLOADS_DIR')) {
            return rtrim((string) RPOS_UPLOADS_DIR, '/');
        }
        $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
        $public = defined('APPPATH') ? realpath(APPPATH . 'public') : false;
        if (basename($script) === 'index.php' && is_dir(dirname($script) . '/uploads') && realpath(dirname($script)) !== $public) {
            return dirname($script) . '/uploads';
        }

        return (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : sys_get_temp_dir()) . '/uploads';
    }

    /**
     * Take an uploaded file ($_FILES entry). No file chosen: [null, null]. Otherwise [file name, null] or
     * [null, message].
     * @return array{0: string|null, 1: string|null}
     */
    public static function store(array $file, string $dir, bool $from_upload = true): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE || (string) ($file['name'] ?? '') === '') {
            return [null, null];
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return [null, Lang::line('rpos_config_upload_too_big')];
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $tmp === '' || ($from_upload && !is_uploaded_file($tmp))) {
            return [null, Lang::line('rpos_config_upload_failed')];
        }
        if (filesize($tmp) > self::MAX_KB * 1024) {
            return [null, Lang::line('rpos_config_upload_too_big')];
        }
        $info = @getimagesize($tmp);
        if ($info === false || !isset(self::TYPES[$info[2]])) {
            return [null, Lang::line('rpos_config_upload_bad_type')];
        }
        if ($info[0] > self::MAX_WIDTH || $info[1] > self::MAX_HEIGHT) {
            return [null, Lang::line('rpos_config_upload_too_large', (string) self::MAX_WIDTH, (string) self::MAX_HEIGHT)];
        }
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return [null, Lang::line('rpos_config_upload_failed')];
        }
        $ext = self::TYPES[$info[2]];
        $name = 'company_logo.' . $ext;
        for ($n = 1; file_exists($dir . '/' . $name); $n++) {
            $name = 'company_logo' . $n . '.' . $ext;
        }
        $moved = $from_upload ? @move_uploaded_file($tmp, $dir . '/' . $name) : @copy($tmp, $dir . '/' . $name);
        if (!$moved) {
            return [null, Lang::line('rpos_config_upload_failed')];
        }
        @chmod($dir . '/' . $name, 0644);

        return [$name, null];
    }

    /** The stored logo's path when it is a GIF / JPEG / PNG in the uploads folder, else null */
    public static function path(string $name, string $dir): ?string
    {
        if ($name === '' || $name !== basename($name) || $name[0] === '.') {
            return null;
        }
        $path = $dir . '/' . $name;
        if (!is_file($path)) {
            return null;
        }
        $info = @getimagesize($path);

        return $info !== false && isset(self::TYPES[$info[2]]) ? $path : null;
    }
}
