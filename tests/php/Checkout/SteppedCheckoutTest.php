<?php

declare(strict_types=1);

namespace SilverShop\VatCompliance\Tests\Checkout;

use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\ShippingAddress;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPageController;
use SilverShop\VatCompliance\Extension\SteppedCheckoutExtension;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;

/**
 * The business block and VAT number on the stepped checkout's delivery address step.
 */
class SteppedCheckoutTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const ADDRESS = 'SilverShop-Checkout-Component-ShippingAddress_';

    private const BUSINESS = 'SilverShop-VatCompliance-Checkout-BusinessDetailsCheckout_';

    private const VAT = 'SilverShop-VatCompliance-Checkout-VatNumberCheckout_';

    public function testTheAddressStepAsksForTheBusinessAndVatNumberAndTheCompanyOnce(): void
    {
        $form = $this->addressForm(Order::create());
        $names = array_keys($form->Fields()->dataFields());

        $this->assertContains(self::BUSINESS . 'IsBusiness', $names);
        $this->assertContains(self::BUSINESS . 'Company', $names);
        $this->assertContains(self::VAT . 'VATNumber', $names);
        $this->assertNotContains(self::ADDRESS . 'Company', $names, 'the company name is asked once');
        $this->assertContains(self::ADDRESS . 'Address', $names);
    }

    public function testABusinessWithoutCompanyNameIsRefusedOnTheCompanyField(): void
    {
        $form = $this->addressForm(Order::create());

        try {
            $form->getConfig()->validateData([self::BUSINESS . 'IsBusiness' => 1, self::BUSINESS . 'Company' => '']);
            $this->fail('a business needs a company name');
        } catch (ValidationException $exception) {
            $fields = array_column($exception->getResult()->getMessages(), 'fieldName');
            $this->assertContains(self::BUSINESS . 'Company', $fields);
        }
    }

    public function testTheCompanyNameIsSavedOntoTheDeliveryAddress(): void
    {
        $order = Order::create();
        $order->write();
        $form = $this->addressForm($order);

        $form->loadDataFrom([
            self::ADDRESS . 'Address' => 'Damrak 1',
            self::ADDRESS . 'City' => 'Amsterdam',
            self::ADDRESS . 'PostalCode' => '1012 LG',
            self::ADDRESS . 'State' => 'NH',
            self::ADDRESS . 'Country' => 'NL',
            self::BUSINESS . 'IsBusiness' => 1,
            self::BUSINESS . 'Company' => 'Example BV',
            self::VAT . 'VATNumber' => '',
        ]);
        // As core's address step saves: with a config of its own that only knows the address.
        $config = CheckoutComponentConfig::create($order);
        $config->addComponent(ShippingAddress::create());
        $config->setData($form->getData());

        $order = Order::get()->byID($order->ID);
        $this->assertTrue((bool) $order->IsBusiness);
        $this->assertSame('Example BV', (string) $order->ShippingAddress()->Company);
    }

    public function testOffLeavesTheStepAlone(): void
    {
        Config::modify()->set(SteppedCheckoutExtension::class, 'enabled', false);

        $names = array_keys($this->addressForm(Order::create())->Fields()->dataFields());

        $this->assertNotContains(self::BUSINESS . 'IsBusiness', $names);
        $this->assertContains(self::ADDRESS . 'Company', $names);
    }

    private function addressForm(Order $order): CheckoutForm
    {
        $request = new HTTPRequest('GET', '/checkout/shippingaddress');
        $request->setSession(new Session([]));
        $controller = CheckoutPageController::create();
        $controller->setRequest($request);

        $config = CheckoutComponentConfig::create($order);
        $config->addComponent(ShippingAddress::create());
        $form = CheckoutForm::create($controller, 'ShippingAddressForm', $config);
        $controller->extend('updateShippingAddressForm', $form);

        return $form;
    }
}
