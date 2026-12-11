<?php

namespace SilverShop\VatCompliance\Vat;

use SilverStripe\Core\Config\Configurable;

/**
 * How the VAT of one line of an order works under the EU rules, for a seller in an EU member state:
 *
 * - intra-Community supply (article 138(1) of Directive 2006/112/EC): goods sent to another member state, to a customer
 *   with a valid VAT number of a member state other than the one the goods leave from. 0%, the customer accounts for
 *   the VAT.
 * - reverse charge (articles 44 and 196): a service to a customer with a valid VAT number of another member state.
 * - export (article 146): goods sent outside the EU. 0%. Off with `zero_rate_exports: false`.
 * - domestic: everything else, with the VAT of the seller's country. A German VAT number with delivery in the
 *   Netherlands is domestic for goods.
 *
 * Only decides; the checkout ({@link \SilverShop\VatCompliance\Modifier\ReverseChargeModifier}) and the documents of
 * silvershop-suite/invoicing act on it.
 */
final class VatTreatment
{
    use Configurable;

    public const DOMESTIC = 'domestic';

    public const INTRA_COMMUNITY = 'intra_community';

    public const REVERSE_CHARGE = 'reverse_charge';

    public const EXPORT = 'export';

    /**
     * Whether goods sent outside the EU are exports at 0% on documents. The checkout total doesn't change.
     */
    private static bool $zero_rate_exports = true;

    /**
     * @param ?string $sellerCountry ISO code or VAT prefix of the member state the goods leave from
     * @param ?string $deliveryCountry ISO code of where the goods are sent; null when nothing is sent
     * @param ?VatNumber $buyer the customer's VAT number, only when VIES confirmed it
     */
    public static function decide(
        ?string $sellerCountry,
        ?string $deliveryCountry,
        ?VatNumber $buyer,
        bool $isService
    ): string {
        $seller = $sellerCountry ? VatNumber::prefix($sellerCountry) : '';
        if (!Eu::isMember($seller)) {
            return self::DOMESTIC;
        }
        $isForeignBusiness = $buyer !== null && $buyer->isEu() && $buyer->country() !== $seller;
        if ($isService) {
            return $isForeignBusiness ? self::REVERSE_CHARGE : self::DOMESTIC;
        }

        $delivery = $deliveryCountry ? VatNumber::prefix($deliveryCountry) : '';
        if ($delivery === '' || $delivery === $seller) {
            return self::DOMESTIC;
        }
        if (!Eu::isMember($delivery)) {
            return self::config()->get('zero_rate_exports') ? self::EXPORT : self::DOMESTIC;
        }

        return $isForeignBusiness ? self::INTRA_COMMUNITY : self::DOMESTIC;
    }

    /**
     * Whether the customer accounts for the VAT, so a shop with prices with VAT takes it out.
     */
    public static function isReversed(string $treatment): bool
    {
        return $treatment === self::INTRA_COMMUNITY || $treatment === self::REVERSE_CHARGE;
    }
}
