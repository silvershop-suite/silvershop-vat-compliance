<?php

declare(strict_types=1);

namespace SilverShop\VatCompliance\Extension;

use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Model\Order;
use SilverShop\VatCompliance\Checkout\BusinessDetailsCheckout;
use SilverShop\VatCompliance\Checkout\VatNumberCheckout;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\Form;

/**
 * The "ordering as a business" block and the VAT number in core's stepped checkout, on the delivery address step.
 * The one-page checkout gets them from
 * {@see \SilverShop\VatCompliance\Checkout\VatAwareSinglePageCheckoutComponentConfig}.
 *
 * The two components join the form's component config, so core validates them with the address. Core's address step
 * saves with a config of its own, so they are saved here, when core has written the address
 * ({@see OrderVatExtension::onSetShippingAddress()}): the company name then flows onto the address. The address
 * form's own Company field goes, so the company name is asked once.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class SteppedCheckoutExtension extends Extension
{
    use Configurable;

    /**
     * Show the business block and VAT number on the delivery address step. Off: the stepped checkout doesn't ask.
     */
    private static bool $enabled = true;

    /**
     * The address step forms built in this request whose business block still has to be saved, by order ID.
     *
     * @var array<int, CheckoutForm>
     */
    protected static array $pending = [];

    public function updateShippingAddressForm(Form $form): void
    {
        if (!static::config()->get('enabled') || !$form instanceof CheckoutForm) {
            return;
        }
        $config = $form->getConfig();
        if ($config->getComponentByType(BusinessDetailsCheckout::class) !== null) {
            return;
        }

        $order = $config->getOrder();
        $known = $config->getComponents()->count();
        $config->addComponent(BusinessDetailsCheckout::create());
        $config->addComponent(VatNumberCheckout::create());

        $fields = $form->Fields();
        foreach ($fields->dataFields() as $field) {
            $name = (string) $field->getName();
            if (str_ends_with($name, '_Company') && str_contains($name, 'Address')) {
                $fields->removeByName($name);
            }
        }

        $data = [];
        foreach (array_slice($config->getComponents()->toArray(), $known) as $component) {
            foreach ($component->getFormFields($order) as $field) {
                $fields->push($field);
            }
            $data += $component->getData($order);
        }
        $form->loadDataFrom($data, Form::MERGE_IGNORE_FALSEISH);
        self::$pending[(int) $order->ID] = $form;

        // After a refused submit core restores the posted values while building the form, before these fields
        // existed: restore them for these fields too.
        $request = $form->getController()?->getRequest();
        $posted = $request?->getSession()->get(sprintf('FormInfo.%s.data', $form->FormName()));
        if (is_array($posted)) {
            $form->loadDataFrom(array_intersect_key($posted, $data), Form::MERGE_IGNORE_FALSEISH);
        }
    }

    /**
     * Save the business block of the address step that was just submitted (it passed validation with the address).
     * Runs once per form; nothing to do for an order without one.
     */
    public static function saveWithAddress(Order $order): void
    {
        $form = self::$pending[(int) $order->ID] ?? null;
        if ($form === null) {
            return;
        }
        unset(self::$pending[(int) $order->ID]);

        $config = CheckoutComponentConfig::create($order);
        $config->addComponent(BusinessDetailsCheckout::create());
        $config->addComponent(VatNumberCheckout::create());
        $config->setData($form->getData());
    }
}
