<?php
use PHPUnit\Framework\TestCase;
use Radiance\PhPhone;

/* A Philippine phone number as shops type it (owner, 2026-10-25: "make the contact number not required.", "inputs are not strict???") */
final class PhPhoneTest extends TestCase
{
    public function test_philippine_numbers_as_shops_type_them(): void
    {
        foreach (['09667638737', '0917 123 4567', '0917-123-4567', '+63 917 123 4567', '+639171234567', '639171234567', '(02) 8123 4567', '02-8123-4567',
            '(032) 234 5678', '(046) 123-4567 loc. 12', '0917 123 4567 / (02) 8123 4567', '09171234567, 09181234567', '0917 123 4567 or 0918 765 4321'] as $ok) {
            $this->assertTrue(PhPhone::valid($ok), $ok);
        }
    }

    public function test_anything_else_is_refused(): void
    {
        foreach (['ewrwerew', '1234', '0917 123 456', '0917 123 45678', '+1 415 555 0100', '(02) 812 345', 'call me', '0917 123 4567 /', '', '9171234567x'] as $bad) {
            $this->assertFalse(PhPhone::valid($bad), $bad);
        }
    }
}
