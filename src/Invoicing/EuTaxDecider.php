<?php

namespace SilverShop\VatCompliance\Invoicing;

use SilverShop\Invoicing\Tax\ProductTaxClassDecider;
use SilverShop\Invoicing\Tax\TaxDecider;
use SilverShop\Invoicing\Tax\TaxDecision;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\VatCompliance\Vat\SupplyKind;
use SilverShop\VatCompliance\Vat\VatNumber;
use SilverShop\VatCompliance\Vat\VatTreatment;
use SilverStripe\ORM\DataObject;

/**
 * The VAT of a line on an invoice of silvershop-suite/invoicing, with the EU rules of {@see VatTreatment}: the
 * product's tax class, then
 *
 * - goods sent to a business in another member state: K, intra-Community supply (article 138(1));
 * - a service to a business in another member state: AE, reverse charge (article 196);
 * - goods sent outside the EU: G, export (article 146).
 *
 * The rate stays that of the tax class: a shop with prices with VAT takes that VAT out for K and AE (the reverse-charge
 * line of the checkout). Exempt lines and the margin scheme keep their own category. Registered for invoicing's
 * TaxDecider when invoicing is installed (_config/vat-compliance.yml).
 *
 * This folder has a _manifest_exclude: Silverstripe's class manifest would load this class without invoicing and fail
 * on its interface. Composer loads it when invoicing asks for it.
 */
class EuTaxDecider implements TaxDecider
{
    public function decide(OrderItem $item, Order $order): TaxDecision
    {
        $buyable = $item->hasMethod('Buyable') ? $item->Buyable() : null;
        $buyable = $buyable instanceof DataObject ? $buyable : null;
        $decision = (new ProductTaxClassDecider())->decide($item, $order)
            ->with(['isService' => SupplyKind::isService($buyable)]);
        $hasOwnCategory = in_array($decision->category, [VatCategory::EXEMPT, VatCategory::MARGIN], true);
        if (!$order->hasMethod('vatTreatment') || $hasOwnCategory) {
            return $decision;
        }
        $treatment = (string) $order->vatTreatment($buyable);
        if (VatTreatment::isReversed($treatment) && trim((string) $order->VATNumber) === '') {
            // Reverse charge set by code without a VAT number, before 1.5: the document works as it did then.
            return $decision;
        }

        $buyer = VatNumber::parse((string) $order->VATNumber);
        // The country of the customer, who accounts for the VAT: ISO code (Greece's VAT numbers start with EL).
        $country = $buyer ? ($buyer->country() === 'EL' ? 'GR' : $buyer->country()) : null;

        return match ($treatment) {
            VatTreatment::INTRA_COMMUNITY => $decision->with([
                'category' => VatCategory::INTRA_COMMUNITY,
                'exemptionCode' => VatCategory::EXEMPTION_CODES[VatCategory::INTRA_COMMUNITY],
                'exemptionText' => null,
                'taxCountry' => $country,
            ]),
            VatTreatment::REVERSE_CHARGE => $decision->with([
                'category' => VatCategory::REVERSE_CHARGE,
                'exemptionCode' => VatCategory::EXEMPTION_CODES[VatCategory::REVERSE_CHARGE],
                'exemptionText' => null,
                'taxCountry' => $country,
            ]),
            VatTreatment::EXPORT => $decision->with([
                'category' => VatCategory::EXPORT,
                'exemptionCode' => VatCategory::EXEMPTION_CODES[VatCategory::EXPORT],
                'exemptionText' => null,
                'taxCountry' => null,
            ]),
            default => $decision,
        };
    }
}
