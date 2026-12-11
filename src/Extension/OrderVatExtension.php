<?php

namespace SilverShop\VatCompliance\Extension;

use SilverShop\VatCompliance\Vat\SupplyKind;
use SilverShop\VatCompliance\Vat\VatNumber;
use SilverShop\VatCompliance\Vat\VatTreatment;
use SilverShop\VatCompliance\Vat\ViesStatus;
use SilverShop\VatCompliance\Vat\ViesValidator;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Stores the buyer's VAT number and its VIES result on the order, as an audit snapshot, and records whether the order
 * qualifies for EU reverse charge: whether any of its lines does, see {@see vatTreatment()}. Since 1.5 per line: goods
 * only when they are sent to another member state (intra-Community supply), services wherever they are delivered. While
 * the order is a cart the flag follows its items and delivery address.
 *
 * @extends Extension<\SilverShop\Model\Order>
 * @property string $VATNumber
 * @property string $VATNumberStatus
 * @property string $VATNumberName
 * @property string $VATNumberRequestIdentifier
 * @property bool $ReverseCharge
 * @property bool $IsBusiness
 */
class OrderVatExtension extends Extension
{
    /** Optional explicit seller country (VAT prefix). Falls back to store-profile's StoreCountryCode. */
    private static ?string $seller_country = null;

    private static array $db = [
        'VATNumber' => 'Varchar(20)',
        'VATNumberStatus' => 'Varchar(12)',
        'VATNumberName' => 'Varchar(255)',
        'VATNumberRequestIdentifier' => 'Varchar(255)',
        'VATNumberCheckedAt' => 'Datetime',
        'ReverseCharge' => 'Boolean',
        // Whether the buyer is ordering as a business — gates the checkout Company + VAT block.
        'IsBusiness' => 'Boolean',
    ];

    /**
     * Validate a VAT number against VIES and store the result + reverse-charge decision on the order.
     * Empty input clears the stored VAT data. Does not write() — the caller persists the order.
     */
    public function applyVatNumber(string $raw): void
    {
        $owner = $this->getOwner();
        $raw = trim($raw);

        if ($raw === '') {
            $owner->VATNumber = '';
            $owner->VATNumberStatus = '';
            $owner->VATNumberName = '';
            $owner->VATNumberRequestIdentifier = '';
            $owner->VATNumberCheckedAt = null;
            $owner->ReverseCharge = false;
            return;
        }

        $validator = Injector::inst()->get(ViesValidator::class);
        $result = $validator->validate($raw);
        $vat = VatNumber::parse($raw);

        $owner->VATNumber = $vat ? $vat->full() : strtoupper($raw);
        $owner->VATNumberStatus = $result->status->value;
        $owner->VATNumberName = $result->name ?? '';
        $owner->VATNumberRequestIdentifier = $result->requestIdentifier ?? '';
        $owner->VATNumberCheckedAt = $result->checkedAt?->format('Y-m-d H:i:s');

        $owner->ReverseCharge = $vat !== null && $this->sellerCountry() !== null && $result->isValid()
            && $this->hasReverseCharge();
    }

    /**
     * How the VAT of a line works, see {@see VatTreatment}: domestic, intra_community, reverse_charge or export. From
     * the VAT number as VIES confirmed it, the delivery address and whether the product is a service.
     *
     * An order that is reverse-charged without a VAT number (set by code before version 1.5) is reverse-charged on
     * every line.
     */
    public function vatTreatment(?DataObject $buyable = null): string
    {
        $owner = $this->getOwner();
        $number = trim((string) $owner->VATNumber);
        if ($number === '' && $owner->ReverseCharge) {
            return VatTreatment::REVERSE_CHARGE;
        }
        $vat = $number !== '' ? VatNumber::parse($number) : null;
        $isValid = $vat !== null && $owner->VATNumberStatus === ViesStatus::Valid->value;

        return VatTreatment::decide(
            $this->sellerCountry(),
            $this->deliveryCountry(),
            $isValid ? $vat : null,
            SupplyKind::isService($buyable)
        );
    }

    /**
     * Whether a line of the order is an intra-Community supply or reverse-charged.
     */
    public function hasReverseCharge(): bool
    {
        foreach ($this->getOwner()->Items() as $item) {
            $buyable = $item->hasMethod('Buyable') ? $item->Buyable() : null;
            if (VatTreatment::isReversed($this->vatTreatment($buyable instanceof DataObject ? $buyable : null))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where the goods are sent: the country of the delivery address (ISO code), or null.
     */
    public function deliveryCountry(): ?string
    {
        $address = $this->getOwner()->ShippingAddress();
        $country = $address && $address->exists() ? strtoupper(trim((string) $address->Country)) : '';

        return $country !== '' ? $country : null;
    }

    /**
     * A cart follows its items and delivery address: a German VAT number with delivery in the Netherlands pays Dutch
     * VAT on goods. A placed order keeps what it was placed with.
     */
    protected function onBeforeWrite(): void
    {
        $owner = $this->getOwner();
        if ($owner->Status !== 'Cart' || trim((string) $owner->VATNumber) === '' || !$owner->isInDB()) {
            return;
        }
        $owner->ReverseCharge = $owner->VATNumberStatus === ViesStatus::Valid->value && $this->hasReverseCharge();
    }

    /**
     * The seller's country (VAT prefix): the module's seller_country override, else store-profile's
     * StoreCountryCode on SiteConfig, else null (reverse charge can't be decided without it).
     */
    public function sellerCountry(): ?string
    {
        $override = (string) Config::inst()->get(static::class, 'seller_country');
        if ($override !== '') {
            return strtoupper($override);
        }

        $config = SiteConfig::current_site_config();
        foreach (['StoreCountryCode', 'InvoiceSellerCountry'] as $field) {
            $code = $config->hasField($field) ? trim((string) $config->getField($field)) : '';
            if ($code !== '') {
                return strtoupper($code);
            }
        }

        return null;
    }

    protected function updateCMSFields(FieldList $fields): void
    {
        $owner = $this->getOwner();
        $fields->removeByName([
            'VATNumber',
            'VATNumberStatus',
            'VATNumberName',
            'VATNumberRequestIdentifier',
            'VATNumberCheckedAt',
            'ReverseCharge',
        ]);

        if (!$owner->VATNumber) {
            return; // nothing captured — don't clutter the order admin
        }

        $fields->addFieldsToTab('Root.VAT', [
            ReadonlyField::create('VATNumber', _t(self::class . '.VATNumber', 'VAT number')),
            ReadonlyField::create('VATNumberStatus', _t(self::class . '.Status', 'VIES status')),
            ReadonlyField::create('VATNumberName', _t(self::class . '.Name', 'VIES-registered name')),
            ReadonlyField::create(
                'ReverseChargeNice',
                _t(self::class . '.ReverseCharge', 'Reverse charge'),
                $owner->ReverseCharge ? 'Yes' : 'No'
            ),
            ReadonlyField::create('VATNumberCheckedAt', _t(self::class . '.CheckedAt', 'Checked at')),
            ReadonlyField::create('VATNumberRequestIdentifier', _t(self::class . '.RequestId', 'VIES request ID')),
        ]);
    }
}
