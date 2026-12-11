<?php
class Language extends Trongate {

    /**
     * Default language fallback
     * * @var string
     */
    private string $default_language = 'en';

    /**
     * Cookie name
     * * @var string
     */
    private string $cookie_name = 'app_lang';

    /**
     * Cookie lifetime (30 days)
     * * @var int
     */
    private int $cookie_lifetime = 2592000;

    /**
     * The phrases of each language file read in this request, by its real path
     * @var array<string, array<string, string>>
     */
    private static array $read = [];

    /**
     * Set the current language
     * * @param string $lang
     * @return void
     */
    public function set_language(string $lang): void {
        $lang = self::safe_code($lang) ?? $this->default_language;
        $_SESSION['app_lang'] = $lang;
        setcookie($this->cookie_name, $lang, $this->cookie_options(time() + $this->cookie_lifetime));
    }

    /**
     * Get the current language
     * Priority: Session > Cookie > Constant > Default
     * * @return string
     */
    public function get_language(): string {
        $from_session = self::safe_code($_SESSION['app_lang'] ?? null);
        if ($from_session !== null) {
            return $from_session;
        }

        $from_cookie = self::safe_code($_COOKIE[$this->cookie_name] ?? null);
        if ($from_cookie !== null) {
            return $from_cookie;
        }

        if (defined('APP_LANG') && self::safe_code(APP_LANG) !== null) {
            return APP_LANG;
        }

        return $this->default_language;
    }

    /**
     * Reset language to default
     * * @return void
     */
    public function reset_language(): void {
        if (isset($_SESSION['app_lang'])) {
            unset($_SESSION['app_lang']);
        }

        if (isset($_COOKIE[$this->cookie_name])) {
            setcookie($this->cookie_name, '', $this->cookie_options(time() - 3600));
            unset($_COOKIE[$this->cookie_name]);
        }
    }

    /**
     * Load a language file
     * * Example:
     * modules/validation/language/{lang}/validation_errors.php
     * * @param string $path
     * @return array
     */
    public function load(string $path): array {
        $lang = self::safe_code($this->get_language()) ?? $this->default_language;
        $wanted = APPPATH . str_replace('{lang}', $lang, $path);
        // the file required is one the folder lists, never a path made from the cookie (SonarCloud S5335)
        $full_path = null;
        foreach (glob(APPPATH . str_replace('{lang}', '*', $path)) ?: [] as $file) {
            if ($file === $wanted) {
                $full_path = $file;
                break;
            }
        }
        $base = realpath(APPPATH);
        $real = $full_path !== null ? realpath($full_path) : false;

        if ($base === false || $real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
            return [];
        }

        return self::$read[$real] ??= self::phrases_of($real);
    }

    /**
     * A language file's $phrases, read once a request (load() keeps them by file)
     * @return array<string, string>
     */
    private static function phrases_of(string $file): array {
        require_once $file;

        return $phrases ?? [];
    }

    /**
     * A language code as the language folders name them ("en", "fr", "en_US", "tl-PH"), or null. The code goes into
     * a path that is required, so a cookie or session value such as "../../x" must never reach it.
     * * @param mixed $lang
     * @return string|null
     */
    public static function safe_code(mixed $lang): ?string {
        return is_string($lang) && preg_match('/^[a-z]{2,3}(?:[_-][A-Za-z]{2,4})?$/D', $lang) === 1 ? $lang : null;
    }

    /**
     * The language cookie's options: HttpOnly (no script reads it), SameSite Lax, and Secure over HTTPS
     * * @param int $expires
     * @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string}
     */
    private function cookie_options(int $expires): array {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

        return ['expires' => $expires, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax'];
    }
}
