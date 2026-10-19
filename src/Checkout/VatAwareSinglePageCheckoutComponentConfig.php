<?php

namespace SilverShop\VatCompliance\Checkout;

use SilverShop\Checkout\Component\CheckoutComponentNamespaced;
use SilverShop\Checkout\Component\Notes;
use SilverShop\Checkout\SinglePageCheckoutComponentConfig;
use SilverShop\Model\Order;
use SilverStripe\Model\List\ArrayList;

/**
 * The default single-page checkout plus the "ordering as a business?" block (checkbox + Company) and the
 * VAT-number field, inserted just before the Notes field — business block first, then VAT. Wired in via an
 * Injector override of SinglePageCheckoutComponentConfig (see _config/vat-compliance.yml), so shops get it out
 * of the box; remove that override (or re-point it) to opt out. Both display in step 1 (the storefront maps them
 * to the Contact section); placing them this late means their setData runs after the address components, so the
 * business block can write its Company back onto the order's address(es).
 *
 * insertBefore() in the parent matches on the concrete class, but single-page checkout wraps every
 * component in CheckoutComponentNamespaced, so the ordering is done here by unwrapping the proxy.
 */
class VatAwareSinglePageCheckoutComponentConfig extends SinglePageCheckoutComponentConfig
{
    public function __construct(Order $order)
    {
        parent::__construct($order);

        $business = BusinessDetailsCheckout::create();
        $vat = VatNumberCheckout::create();
        if ($this->namespaced) {
            $business = CheckoutComponentNamespaced::create($business);
            $vat = CheckoutComponentNamespaced::create($vat);
        }

        $reordered = ArrayList::create();
        $inserted = false;
        foreach ($this->getComponents() as $component) {
            if (!$inserted && $this->isNotes($component)) {
                $reordered->push($business);
                $reordered->push($vat);
                $inserted = true;
            }
            $reordered->push($component);
        }
        if (!$inserted) {
            $reordered->push($business);
            $reordered->push($vat);
        }

        $this->components = $reordered;
    }

    private function isNotes(object $component): bool
    {
        if ($component instanceof CheckoutComponentNamespaced) {
            return $component->Proxy() instanceof Notes;
        }
        return $component instanceof Notes;
    }
}
