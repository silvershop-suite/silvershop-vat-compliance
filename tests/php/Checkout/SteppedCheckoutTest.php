<?php

declare(strict_types=1);

namespace SilverShop\VatCompliance\Tests\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\ShippingAddress;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPageController;
use SilverShop\VatCompliance\Extension\OrderVatExtension;
use SilverShop\VatCompliance\Extension\SteppedCheckoutExtension;
use SilverShop\VatCompliance\Vat\ViesLookup;
use SilverShop\VatCompliance\Vat\ViesValidator;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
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
        // As core's address step saves (6.4+): with the form's own config.
        $form->getConfig()->setData($form->getData());

        $order = Order::get()->byID($order->ID);
        $this->assertTrue((bool) $order->IsBusiness);
        $this->assertSame('Example BV', (string) $order->ShippingAddress()->Company);
    }

    #[DataProvider('wrongNumbers')]
    public function testAWrongFormatIsRefusedOnTheFieldWithAnExample(string $number, string $example): void
    {
        $vies = $this->vies(true);
        $form = $this->addressForm(Order::create());

        try {
            $form->getConfig()->validateData([self::VAT . 'VATNumber' => $number]);
            $this->fail($number . ' has no valid format');
        } catch (ValidationException $exception) {
            $message = $exception->getResult()->getMessages()[0];
            $this->assertSame(self::VAT . 'VATNumber', $message['fieldName']);
            $this->assertStringContainsString($example, $message['message']);
        }
        $this->assertSame(0, $vies->calls, 'VIES is not asked');
    }

    public static function wrongNumbers(): array
    {
        return [
            'no country' => ['123456', 'DE123456789'],
            'too short' => ['NL1', 'NL123456789B01'],
            'another country' => ['BE12', 'BE0123456789'],
            'outside the EU' => ['CH123456789', 'DE123456789'],
        ];
    }

    public function testARightFormatGoesToVies(): void
    {
        $vies = $this->vies(true);
        $config = $this->addressForm(Order::create())->getConfig();

        $this->assertTrue($config->validateData([self::VAT . 'VATNumber' => 'nl 1234.56.789 b01']));
        $this->assertSame(1, $vies->calls);
    }

    public function testTheFieldCarriesTheFormatsForTheBrowser(): void
    {
        $field = $this->addressForm(Order::create())->Fields()->dataFieldByName(self::VAT . 'VATNumber');
        $formats = json_decode((string) $field->getAttribute('data-vat-formats'), true);

        $this->assertSame('NL123456789B01', $formats['NL']['example']);
        $this->assertStringContainsString('{example}', (string) $field->getAttribute('data-vat-message'));
        $this->assertSame('DE123456789', $field->getAttribute('data-vat-example'), 'the shop is in Germany');
    }

    public function testOffLeavesTheStepAlone(): void
    {
        Config::modify()->set(SteppedCheckoutExtension::class, 'enabled', false);

        $names = array_keys($this->addressForm(Order::create())->Fields()->dataFields());

        $this->assertNotContains(self::BUSINESS . 'IsBusiness', $names);
        $this->assertContains(self::ADDRESS . 'Company', $names);
    }

    /**
     * A stand-in for VIES that counts how often it is asked.
     */
    private function vies(bool $valid): ViesLookup
    {
        $lookup = new class ($valid) implements ViesLookup {
            public int $calls = 0;

            public function __construct(private readonly bool $valid)
            {
            }

            public function check(string $countryCode, string $vatNumber): array
            {
                $this->calls++;

                return ['valid' => $this->valid, 'name' => null, 'address' => null, 'requestIdentifier' => null];
            }
        };
        Injector::inst()->registerService(new ViesValidator($lookup), ViesValidator::class);

        return $lookup;
    }

    private function addressForm(Order $order): CheckoutForm
    {
        Config::modify()->set(OrderVatExtension::class, 'seller_country', 'DE');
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
