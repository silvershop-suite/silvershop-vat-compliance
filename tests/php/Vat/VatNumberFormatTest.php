<?php

namespace SilverShop\VatCompliance\Tests\Vat;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SilverShop\VatCompliance\Vat\Eu;
use SilverShop\VatCompliance\Vat\VatNumber;
use SilverShop\VatCompliance\Vat\VatNumberFormat;

class VatNumberFormatTest extends TestCase
{
    public function testEveryEuCountryHasAFormatThatItsExampleMatches(): void
    {
        $formats = VatNumberFormat::all();
        $this->assertEqualsCanonicalizing(Eu::MEMBER_STATES, array_keys($formats));

        foreach ($formats as $prefix => $format) {
            $vat = VatNumber::parse($format['example']);
            $this->assertNotNull($vat);
            $this->assertSame($prefix, $vat->country());
            $this->assertTrue(VatNumberFormat::matches($vat), $format['example']);
        }
    }

    #[DataProvider('numbers')]
    public function testMatches(string $raw, bool $expected): void
    {
        $vat = VatNumber::parse($raw);
        $this->assertNotNull($vat);
        $this->assertSame($expected, VatNumberFormat::matches($vat));
    }

    public static function numbers(): array
    {
        return [
            'nl with separators' => ['nl 8012.34.567.b01', true],
            'nl without the B part' => ['NL801234567', false],
            'nl too long' => ['NL801234567B012', false],
            'be' => ['BE 0403.019.261', true],
            'be old, 9 digits' => ['BE403019261', false],
            'de' => ['DE 136695976', true],
            'fr with letters' => ['FRXX999999999', true],
            'at without the U' => ['AT12345678', false],
            'es' => ['ESB12345678', true],
            'ie old style' => ['IE1X23456L', true],
            'lt short' => ['LT123456789', true],
            'lt in between' => ['LT1234567890', false],
            'greece with the country code' => ['GR123456789', true],
            'outside the eu' => ['CH123456789', false],
        ];
    }

    public function testExampleOfTheFirstEuCountry(): void
    {
        $this->assertSame('BE0123456789', VatNumberFormat::example(null, 'CH', 'be', 'DE'));
        $this->assertSame('EL123456789', VatNumberFormat::example('GR'));
        $this->assertSame('NL123456789B01', VatNumberFormat::example('', 'US'));
    }
}
