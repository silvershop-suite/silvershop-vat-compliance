<?php

namespace SilverShop\VatCompliance\Vat;

/**
 * The EU decisions for a business customer, from its VAT number as VIES confirmed it. An unconfirmed (Unavailable) or
 * invalid number never qualifies.
 *
 * - {@see applies()}: reverse charge for a service (articles 44 and 196): the buyer's VAT number is of another member
 *   state than the seller's. Where the service is delivered doesn't matter.
 * - {@see isIntraCommunitySupply()}: goods (article 138(1)): they are also sent to another member state. Since 1.5 the
 *   checkout and the documents use this for goods, see {@see VatTreatment}: a German VAT number with delivery in the
 *   Netherlands pays Dutch VAT.
 *
 * Pure decision logic — the caller supplies the seller country (e.g. from silvershop-suite/store-profile) and the
 * already-validated buyer number.
 */
final class ReverseChargeRule
{
    /**
     * Reverse charge for a service: the rule for the customer's VAT number only.
     */
    public function applies(VatNumber $buyer, ViesResult $result, string $sellerCountry): bool
    {
        if (!$result->isValid()) {
            return false;
        }

        $sellerCountry = strtoupper(trim($sellerCountry));

        return $buyer->isEu()
            && Eu::isMember($sellerCountry)
            && $buyer->country() !== $sellerCountry;
    }

    /**
     * An intra-Community supply of goods: the goods are sent from the seller's member state to another one, to a
     * customer with a valid VAT number of a member state other than the seller's.
     *
     * @param string $deliveryCountry ISO code (or VAT prefix) of where the goods are sent
     */
    public function isIntraCommunitySupply(
        VatNumber $buyer,
        ViesResult $result,
        string $sellerCountry,
        string $deliveryCountry
    ): bool {
        return $result->isValid()
            && VatTreatment::decide($sellerCountry, $deliveryCountry, $buyer, false) === VatTreatment::INTRA_COMMUNITY;
    }
}
