<?php

namespace SilverShop\VatCompliance\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Freezes the VAT facts of the customer onto an invoice or credit memo at creation, for a compliant, immutable
 * document: the reverse-charge flag, the buyer's VAT number (from the order, whenever it has one), the VIES request
 * identifier and date (evidence for a 0% supply), and the seller's VAT number (from store-profile). invoicing's
 * templates print the buyer's VAT number and the note.
 *
 * Applied to silvershop-suite/invoicing's ShopInvoice and ShopCreditMemo only when invoicing is installed (see
 * _config.php).
 *
 * @extends Extension<\SilverShop\Invoicing\ShopInvoice|\SilverShop\Invoicing\ShopCreditMemo>
 * @property bool $ReverseCharge
 * @property string $BuyerVatNumber
 * @property string $SellerVatNumber
 * @property string $ViesRequestIdentifier
 * @property ?string $ViesCheckedAt
 */
class InvoiceVatExtension extends Extension
{
    private static array $db = [
        'ReverseCharge' => 'Boolean',
        'BuyerVatNumber' => 'Varchar(20)',
        'SellerVatNumber' => 'Varchar(50)',
        // Since 1.5: what VIES said about the buyer's number, as on the order when the document was made.
        'ViesRequestIdentifier' => 'Varchar(255)',
        'ViesCheckedAt' => 'Datetime',
    ];

    /** The VAT categories of silvershop-suite/invoicing 1.4: intra-Community supply and reverse charge. */
    private const INTRA_COMMUNITY = 'K';

    private const REVERSE_CHARGE = 'AE';

    /**
     * invoicing fires this on the document (with its order) just before it is written.
     *
     * @param object $order the source order
     * @param object|null $payment the payment, if any (unused)
     */
    public function updateDocumentFromOrder($order, $payment = null): void
    {
        if (!is_object($order) || trim((string) $order->VATNumber) === '') {
            return;
        }

        $owner = $this->getOwner();
        $owner->ReverseCharge = (bool) $order->ReverseCharge;
        $owner->BuyerVatNumber = (string) $order->VATNumber;
        $owner->ViesRequestIdentifier = (string) $order->VATNumberRequestIdentifier;
        $owner->ViesCheckedAt = $order->VATNumberCheckedAt ?: null;

        $config = SiteConfig::current_site_config();
        $owner->SellerVatNumber = $config && $config->hasField('VatNumber') ? (string) $config->VatNumber : '';
    }

    /**
     * The legal note under a document whose customer pays the VAT (empty otherwise). Template: $ReverseChargeNote.
     *
     * Since 1.5 the two texts of its lines: goods to a business in another member state are an intra-Community supply
     * (article 138), a service is reverse-charged (article 196). A document of a mixed order has both.
     */
    public function getReverseChargeNote(): string
    {
        $owner = $this->getOwner();
        $isGoods = $this->hasCategory(self::INTRA_COMMUNITY);
        $isServices = $this->hasCategory(self::REVERSE_CHARGE);
        if (!$owner->ReverseCharge && !$isGoods && !$isServices) {
            return '';
        }
        // Before the categories: the text for services, as then.
        $isServices = $isServices || !$isGoods;
        $notes = [$isGoods ? $this->getIntraCommunityNote() : '', $isServices ? $this->getServicesNote() : ''];

        return trim(implode(' ', $notes));
    }

    /**
     * For goods sent to a business in another member state.
     */
    public function getIntraCommunityNote(): string
    {
        return _t(
            self::class . '.NoteGoods',
            'Intra-Community supply, 0% VAT (article 138(1) Directive 2006/112/EC). The customer accounts for the VAT.'
        );
    }

    /**
     * For services to a business in another member state.
     */
    public function getServicesNote(): string
    {
        return _t(
            self::class . '.NoteServices',
            'VAT reverse-charged: the customer accounts for the VAT (article 196 Directive 2006/112/EC).'
        );
    }

    private function hasCategory(string $category): bool
    {
        $owner = $this->getOwner();

        return $owner->isInDB() && $owner->Lines()->filter('TaxCategory', $category)->exists();
    }
}
