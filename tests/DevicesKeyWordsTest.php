<?php
use PHPUnit\Framework\TestCase;

/*
 * Office > Devices words what each device says its key is kept in (core/Sync/Devices::KEY_STORES): a PC's TPM, an
 * Android phone's StrongBox chip or its TEE (secure hardware), else software. The Android session found a tablet's TEE
 * key shown as "software key (no security chip)" (2026-11-08).
 */
final class DevicesKeyWordsTest extends TestCase
{
    public function test_every_key_store_has_its_own_words(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__) . '/modules/devices/views/list.php');
        foreach (['tpm', 'strongbox', 'tee'] as $store) {
            $this->assertStringContainsString("'$store' => 'rpos_devices_key_$store'", $view, $store);
        }
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include dirname(__DIR__) . '/language/' . $code . '/rpos_devices_lang.php';
            foreach (['tpm', 'strongbox', 'tee', 'software'] as $store) {
                $this->assertNotSame('', $lang['rpos_devices_key_' . $store] ?? '', "$code $store");
            }
            $this->assertStringContainsString('TEE', $lang['rpos_devices_key_tee']);
            $this->assertStringContainsString('StrongBox', $lang['rpos_devices_key_strongbox']);
        }
    }
}
