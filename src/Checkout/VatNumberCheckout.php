<?php

namespace SilverShop\VatCompliance\Checkout;

use Locale;
use SilverShop\Checkout\Component\CheckoutComponent;
use SilverShop\Model\Order;
use SilverShop\VatCompliance\Vat\VatNumber;
use SilverShop\VatCompliance\Vat\VatNumberFormat;
use SilverShop\VatCompliance\Vat\ViesStatus;
use SilverShop\VatCompliance\Vat\ViesValidator;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;
use SilverStripe\i18n\i18n;
use SilverStripe\View\Requirements;

/**
 * Optional checkout field for the buyer's EU VAT number. On submit it hands the value to
 * Order::applyVatNumber() (from OrderVatExtension), which validates against VIES and records the
 * reverse-charge decision. Validation blocks only on a malformed number or one VIES actively rejects;
 * a VIES outage (Unavailable) is allowed through (soft-fail — no reverse charge granted).
 */
class VatNumberCheckout extends CheckoutComponent
{
    public function getFormFields(Order $order): FieldList
    {
        Requirements::javascript('silvershop-suite/vat-compliance:client/dist/vat-number.js');

        return FieldList::create(
            TextField::create('VATNumber', _t(self::class . '.VATNumber', 'VAT number (EU businesses)'))
                ->setDescription(_t(
                    self::class . '.Help',
                    'EU businesses: enter your VAT number to have VAT reverse-charged where applicable.'
                ))
                ->setAttribute('data-vat-formats', (string) json_encode(VatNumberFormat::all()))
                ->setAttribute('data-vat-message', $this->malformed('{example}'))
                ->setAttribute('data-vat-example', $this->example($order))
        );
    }

    public function getData(Order $order): array
    {
        return ['VATNumber' => $order->VATNumber];
    }

    public function validateData(Order $order, array $data): bool
    {
        $raw = trim((string) ($data['VATNumber'] ?? ''));
        if ($raw === '') {
            return true; // optional
        }

        $vat = VatNumber::parse($raw);
        if ($vat === null || !VatNumberFormat::matches($vat)) {
            $this->error($this->malformed($this->example($order, $vat)));
        }

        $result = Injector::inst()->get(ViesValidator::class)->validate($raw);
        if ($result->status === ViesStatus::Invalid) {
            $this->error(_t(
                self::class . '.NotRecognised',
                'This VAT number is not in the European VAT register. Not a business? Leave the field empty.'
            ));
        }

        // Valid or Unavailable both pass; Unavailable simply won't grant a reverse charge.
        return true;
    }

    public function setData(Order $order, array $data): Order
    {
        $order->applyVatNumber((string) ($data['VATNumber'] ?? ''));
        $order->write();
        return $order;
    }

    private function malformed(string $example): string
    {
        return _t(
            self::class . '.Malformed',
            'That does not look like a valid VAT number (e.g. {example}).',
            ['example' => $example]
        );
    }

    /**
     * An example the customer recognises: of the country the number starts with, else of the delivery address, the
     * shop or the site's language.
     */
    private function example(Order $order, ?VatNumber $vat = null): string
    {
        $address = $order->ShippingAddress();

        return VatNumberFormat::example(
            $vat?->country(),
            $address && $address->exists() ? (string) $address->Country : null,
            $order->sellerCountry(),
            (string) Locale::getRegion(i18n::get_locale())
        );
    }

    /**
     * @throws ValidationException
     */
    private function error(string $message): void
    {
        $result = ValidationResult::create();
        $result->addFieldError('VATNumber', $message);
        throw ValidationException::create($result);
    }
}
