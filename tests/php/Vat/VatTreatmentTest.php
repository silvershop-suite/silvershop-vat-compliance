<?php

namespace SilverShop\VatCompliance\Tests\Vat;

use SilverShop\VatCompliance\Vat\VatNumber;
use SilverShop\VatCompliance\Vat\VatTreatment;
use SilverStripe\Dev\SapphireTest;

/**
 * Gap 3 of the invoicing plan: goods to a business in another member state are an intra-Community supply only when they
 * are sent there (article 138(1) of Directive 2006/112/EC); a service to such a business is reverse-charged wherever it
 * is delivered (articles 44 and 196); goods sent outside the EU are an export (article 146).
 */
class VatTreatmentTest extends SapphireTest
{
    private const IC = VatTreatment::INTRA_COMMUNITY;

    private const RC = VatTreatment::REVERSE_CHARGE;

    private const HOME = VatTreatment::DOMESTIC;

    public function testGoods(): void
    {
        $german = VatNumber::parse('DE123456789');

        $this->assertSame(self::IC, VatTreatment::decide('NL', 'BE', $german, false), 'another member state');
        $this->assertSame(self::IC, VatTreatment::decide('NL', 'DE', $german, false));
        $this->assertSame(self::HOME, VatTreatment::decide('NL', 'NL', $german, false), 'delivered in the Netherlands');
        $this->assertSame(self::HOME, VatTreatment::decide('NL', null, $german, false), 'nothing is sent');
        $this->assertSame(
            self::HOME,
            VatTreatment::decide('NL', 'BE', VatNumber::parse('NL801234567B01'), false),
            'a VAT number of the country the goods leave from'
        );
        $this->assertSame(self::HOME, VatTreatment::decide('NL', 'BE', null, false), 'a consumer: a distance sale');
    }

    public function testServices(): void
    {
        $german = VatNumber::parse('DE123456789');

        $this->assertSame(self::RC, VatTreatment::decide('NL', 'NL', $german, true));
        $this->assertSame(self::RC, VatTreatment::decide('NL', null, $german, true));
        $this->assertSame(self::HOME, VatTreatment::decide('NL', 'DE', VatNumber::parse('NL801234567B01'), true));
        $this->assertSame(self::HOME, VatTreatment::decide('NL', 'DE', null, true));
    }

    public function testExport(): void
    {
        $this->assertSame(VatTreatment::EXPORT, VatTreatment::decide('NL', 'CH', null, false));
        $german = VatNumber::parse('DE123456789');
        $this->assertSame(VatTreatment::EXPORT, VatTreatment::decide('NL', 'US', $german, false));
        $this->assertSame(self::HOME, VatTreatment::decide('NL', 'CH', null, true), 'services: not decided here');

        VatTreatment::config()->set('zero_rate_exports', false);
        $this->assertSame(self::HOME, VatTreatment::decide('NL', 'CH', null, false));
    }

    /**
     * Greece is GR as a country and EL in a VAT number. A seller outside the EU has none of these rules.
     */
    public function testCountryCodes(): void
    {
        $greek = VatNumber::parse('EL123456789');
        $this->assertSame(self::HOME, VatTreatment::decide('GR', 'DE', $greek, false));
        $this->assertSame(self::IC, VatTreatment::decide('NL', 'GR', $greek, false));
        $this->assertSame(self::HOME, VatTreatment::decide('US', 'DE', VatNumber::parse('DE123456789'), false));
        $this->assertTrue(VatTreatment::isReversed(VatTreatment::INTRA_COMMUNITY));
        $this->assertTrue(VatTreatment::isReversed(VatTreatment::REVERSE_CHARGE));
        $this->assertFalse(VatTreatment::isReversed(VatTreatment::EXPORT));
    }
}
