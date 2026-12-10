<?php

namespace SilverShop\VatCompliance\Checkout;

use SilverShop\Checkout\Component\CheckoutComponent;
use SilverShop\Model\Order;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\TextField;

/**
 * The "ordering as a business?" block for the single-page checkout. A single checkbox gates a self-contained
 * business section: when ticked it reveals the Company name (required) and the VAT number (optional, kept in
 * {@see VatNumberCheckout} so its VIES / reverse-charge wiring is untouched); when unticked the form is a clean
 * B2C one. The Company collected here is written back onto the order's address(es) Company on save, so the data
 * model stays correct (Address.Company remains the source of truth) — the field has simply moved out of the
 * address sections into step 1. The reveal + "required when business" is applied client-side by the small script
 * below (keyed on the field names) and enforced server-side in {@see self::validateData()}.
 */
class BusinessDetailsCheckout extends CheckoutComponent
{
    public function getFormFields(Order $order): FieldList
    {
        return FieldList::create(
            CheckboxField::create('IsBusiness', _t(self::class . '.IsBusiness', 'Ordering as a business?'))
                ->addExtraClass('business-toggle'),
            TextField::create('Company', _t(self::class . '.Company', 'Company name'))
                ->addExtraClass('business-detail'),
            LiteralField::create('BusinessDetailsScript', $this->toggleScript())
        );
    }

    public function getData(Order $order): array
    {
        $address = $order->ShippingAddress();
        $company = ($address && $address->exists()) ? (string) $address->Company : '';

        return [
            'IsBusiness' => (bool) $order->IsBusiness,
            'Company' => $company,
        ];
    }

    public function validateData(Order $order, array $data): bool
    {
        // Company is required only when ordering as a business (the field is hidden otherwise).
        if (!empty($data['IsBusiness']) && trim((string) ($data['Company'] ?? '')) === '') {
            $result = ValidationResult::create();
            $result->addFieldError(
                'Company',
                _t(self::class . '.CompanyRequired', 'Please enter your company name.')
            );
            throw ValidationException::create($result);
        }

        return true;
    }

    public function setData(Order $order, array $data): Order
    {
        $isBusiness = !empty($data['IsBusiness']);
        $order->IsBusiness = $isBusiness;

        // Flow the business Company back onto the order's address(es) (billing + shipping, de-duplicated when
        // billing is the same record as shipping). Blank it out when not a business order. This runs after the
        // address components' setData, so the addresses already exist.
        $company = $isBusiness ? trim((string) ($data['Company'] ?? '')) : '';
        $addresses = [];
        foreach ([$order->ShippingAddress(), $order->BillingAddress()] as $address) {
            if ($address && $address->exists()) {
                $addresses[$address->ID] = $address;
            }
        }
        foreach ($addresses as $address) {
            if ((string) $address->Company !== $company) {
                $address->Company = $company;
                $address->write();
            }
        }

        $order->write();

        return $order;
    }

    /**
     * Inline reveal script: show/hide the Company + VAT fields from the checkbox, clear them when hidden (so a
     * stale value never posts for a consumer), and mark Company required when business. Keyed on the field name
     * suffixes so it is independent of the component namespace; the Company match excludes the address Company.
     */
    private function toggleScript(): string
    {
        return <<<'HTML'
<script>
(function () {
    if (window.__shopBusinessToggle) { return; }
    window.__shopBusinessToggle = true;

    function holder(el) { return el.closest('.field') || el.parentElement; }

    function wire(checkbox) {
        var form = checkbox.form || checkbox.closest('form');
        if (!form) { return; }
        var company = form.querySelector('[name$="_Company"]:not([name*="Address"])');
        var vat = form.querySelector('[name$="_VATNumber"]');

        function sync() {
            var on = !!checkbox.checked;
            [company, vat].forEach(function (field) {
                if (!field) { return; }
                var box = holder(field);
                if (box) { box.style.display = on ? '' : 'none'; }
                if (!on && field.value) {
                    field.value = '';
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                }
            });
            if (company) {
                company.required = on;
                var box = holder(company);
                if (box) { box.classList.toggle('required', on); }
                if (on) { company.setAttribute('aria-required', 'true'); }
                else { company.removeAttribute('aria-required'); }
            }
        }

        checkbox.addEventListener('change', sync);
        sync();
    }

    function init() {
        document.querySelectorAll('[name$="_IsBusiness"]').forEach(wire);
    }

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); }
    else { init(); }
})();
</script>
HTML;
    }
}
