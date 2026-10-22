<?php
use PHPUnit\Framework\TestCase;

/*
 * Persons::nameize (str_name_case, tamtamchik/namecase 1.0.6): the port in modules/people/lib/People_namecase.php
 * gives what RadOSPOS's own library gives. Each expected value below was produced by RadOSPOS's vendor/ copy run on
 * PHP 7.4 (the shops' PHP).
 */
require_once __DIR__ . '/../modules/people/lib/People_namecase.php';

final class PeopleNamecaseTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function names(): array
    {
        $cases = [];
        foreach ([
            'juan dela cruz' => 'Juan Dela Cruz',
            'JUAN DELA CRUZ' => 'Juan Dela Cruz',
            'Juan dela Cruz' => 'Juan dela Cruz',
            'maría de los santos' => 'María de Los Santos',
            'john o\'grady-smith' => 'John O\'Grady-Smith',
            'MACDONALD' => 'MacDonald',
            'mcdonald' => 'McDonald',
            'macedo' => 'Macedo',
            'van der berg' => 'van der Berg',
            'ben ali' => 'ben Ali',
            'al gore' => 'al Gore',
            'louis xiv' => 'Louis XIV',
            'henry viii' => 'Henry VIII',
            'jose y ortega' => 'Jose y Ortega',
            'ñoño' => 'Ñoño',
            'ÑOÑO' => 'Ñoño',
            'ma. luisa' => 'Ma. Luisa',
            'sto. niño' => 'Sto. Niño',
            'bassan jr.' => 'Bassan Jr.',
            'rosemarie' => 'Rosemarie',
            'del pilar' => 'del Pilar',
            'de la paz' => 'de la Paz',
            'le blanc' => 'le Blanc',
            'dos santos' => 'dos Santos',
            'da silva' => 'da Silva',
            'von trapp' => 'von Trapp',
            'ter horst' => 'ter Horst',
            'bin laden' => 'bin Laden',
            'el greco' => 'el Greco',
            'la salle' => 'la Salle',
            'ap rhys' => 'ap Rhys',
            'della robbia' => 'della Robbia',
            'zz test' => 'Zz Test',
            'p3rel1366' => 'P3rel1366',
            '' => '',
            ' leading' => ' Leading',
            'trailing ' => 'Trailing ',
            'iii' => 'III',
            'mixed CASE' => 'Mixed Case',
            'mIXED' => 'Mixed',
            'd\'angelo' => 'D\'Angelo',
            'mary-jane' => 'Mary-Jane',
            'o\'neil' => 'O\'Neil',
            'machado' => 'Machado',
            'mackie' => 'Mackie',
            'macmurdo' => 'MacMurdo',
            'ian' => 'Ian',
            'vi' => 'VI',
            'xavier' => 'Xavier',
            'liv' => 'LIV',
            'dj' => 'Dj',
            'ivan' => 'Ivan',
            'e' => 'e',
            'y' => 'y',
            'jean-luc picard' => 'Jean-Luc Picard',
            'SR.' => 'Sr.',
            'reyes, jr.' => 'Reyes, Jr.',
            '123 abc' => '123 Abc',
            'ángel' => 'Ángel',
            'élise' => 'Élise',
            'çelik' => 'Çelik',
            'ŞAHİN' => 'Şahi̇n',
            'ştefan' => 'Ştefan',
        ] as $in => $out) {
            $cases['"' . $in . '"'] = [(string) $in, $out];
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('names')]
    public function testNameCaseAsRadOspos(string $in, string $out): void
    {
        $this->assertSame($out, People_namecase::name_case($in));
    }

    public function testBrokenUtf8IsLeftAlone(): void
    {
        $this->assertSame("ab\xC3", People_namecase::name_case("ab\xC3"));
    }
}
