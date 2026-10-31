<?php
namespace RposConfig;

use Radiance\Lang;

/**
 * Settings > Setup & Conf > License: first the
 * application (app_config application_name + application_version) with license/LICENSE (Radiance POS V3's own notice;
 * #184), then every <name>.version (the title) + <name>.license (the text)
 * pair in public/license, then radiance-pos's own list of third-party code, VENDOR.md.
 *
 * The texts are shown whole (never cut at 2000 bytes, mid-sentence), and the pairs come in name order (never in the
 * order the file system lists them). There are no composer.LICENSES or bower.LICENSES: radiance-pos ships no
 * Composer or Bower libraries.
 */
final class Licenses
{
    /** @return list<array{title: string, text: string}> */
    public static function all(string $dir, string $application, ?string $vendor_file): array
    {
        $licenses = [[
            'title' => $application,
            'text' => is_file($dir . '/LICENSE') ? (string) file_get_contents($dir . '/LICENSE') : Lang::line('rpos_license_required'),
        ]];
        $names = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $file) {
            if (str_ends_with($file, '.version') && is_file($dir . '/' . $file)) {
                $names[] = substr($file, 0, -strlen('.version'));
            }
        }
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $text_file = $dir . '/' . $name . '.license';
            $licenses[] = [
                'title' => trim((string) file_get_contents($dir . '/' . $name . '.version', false, null, 0, 100)),
                'text' => is_file($text_file) ? (string) file_get_contents($text_file) : Lang::line('rpos_license_missing', 'license/' . $name . '.license'),
            ];
        }
        if ($vendor_file !== null && is_file($vendor_file)) {
            $licenses[] = ['title' => Lang::line('rpos_license_vendor'), 'text' => (string) file_get_contents($vendor_file)];
        }

        return $licenses;
    }
}
