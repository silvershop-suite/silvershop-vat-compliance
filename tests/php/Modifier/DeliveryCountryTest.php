<?php

namespace SilverShop\VatCompliance\Tests\Modifier;

use SilverShop\Model\Address;
use SilverShop\Model\Modifiers\OrderModifier;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Model\TaxClass;
use SilverShop\VatCompliance\Extension\OrderVatExtension;
use SilverShop\VatCompliance\Extension\TaxLineExtension;
use SilverShop\VatCompliance\Modifier\ReverseChargeModifier;
use SilverShop\VatCompliance\Vat\SupplyKind;
use SilverShop\VatCompliance\Vat\VatTreatment;
use SilverShop\VatCompliance\Vat\ViesLookup;
use SilverShop\VatCompliance\Vat\ViesValidator;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Gap 3 of the invoicing plan, at the checkout: the reverse-charge line takes the VAT out of the lines of which the
 * customer pays it, per line. Goods only when they are sent to another member state; services wherever they are
 * delivered. This changes the total in one case: a foreign VAT number with delivery in the shop's own country pays its
 * VAT on goods.
 */
class DeliveryCountryTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        DeliveryTestBuyable::class,
        DeliveryTestService::class,
        DeliveryTestOrderItem::class,
        DeliveryTestShipping::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(OrderVatExtension::class, 'seller_country', 'NL');
        Config::modify()->set(SupplyKind::class, 'service_buyable_classes', [DeliveryTestService::class]);
    }

    public function testGoodsSentToAnotherMemberState(): void
    {
        $order = $this->order('DE', ['goods' => 121.00]);

        $this->assertSame(21.0, $this->removed($order));
        $this->assertTrue((bool) $order->ReverseCharge);
        $this->assertSame(VatTreatment::INTRA_COMMUNITY, $order->vatTreatment($order->Items()->first()->Buyable()));
    }

    /**
     * The case that changes: before 1.5 the VAT was taken off because of the German number.
     */
    public function testGoodsDeliveredInTheShopsCountry(): void
    {
        $order = $this->order('NL', ['goods' => 121.00]);

        $this->assertSame(0.0, $this->removed($order));
        $this->assertFalse((bool) $order->ReverseCharge);
        $this->assertSame(VatTreatment::DOMESTIC, $order->vatTreatment($order->Items()->first()->Buyable()));
    }

    /**
     * Goods delivered in the Netherlands and a download: only the download is reverse-charged (12.10 with 21% has
     * 2.10).
     */
    public function testMixedOrder(): void
    {
        $order = $this->order('NL', ['goods' => 121.00, 'service' => 12.10]);

        $this->assertTrue((bool) $order->ReverseCharge);
        $this->assertSame(2.1, $this->removed($order));
    }

    /**
     * The shipping goes with the goods: with the shipping tax class (12.10 with 21%), sent to Germany, its VAT goes
     * too; with the goods delivered in the Netherlands it stays.
     */
    public function testShipping(): void
    {
        $class = TaxClass::create(['Title' => 'Shipping', 'Rate' => 0.21]);
        $class->write();
        $config = SiteConfig::current_site_config();
        $config->ShippingTaxClassID = $class->ID;
        $config->write();
        Config::modify()->set(TaxLineExtension::class, 'shipping_modifier_classes', [DeliveryTestShipping::class]);

        $order = $this->order('DE', ['goods' => 121.00], 12.10);
        $this->assertSame(23.1, $this->removed($order));

        $order = $this->order('NL', ['goods' => 121.00, 'service' => 12.10], 12.10);
        $this->assertSame(2.1, $this->removed($order), 'only the download');
    }

    /**
     * A placed order keeps what it was placed with.
     */
    public function testPlacedOrderKeepsItsFlag(): void
    {
        $order = $this->order('DE', ['goods' => 121.00]);
        $order->Status = 'Unpaid';
        $order->write();
        $address = $order->ShippingAddress();
        $address->Country = 'NL';
        $address->write();
        $order->write();

        $this->assertTrue((bool) Order::get()->byID($order->ID)->ReverseCharge);
    }

    /**
     * A cart with a German VAT number that VIES confirmed, and items with a price with 21% VAT.
     *
     * @param array<string, float> $items kind => price
     */
    private function order(string $country, array $items, float $shipping = 0.0): Order
    {
        $address = Address::create([
            'Address' => 'Street 1',
            'City' => 'Town',
            'PostalCode' => '1234',
            'Country' => $country,
            'State' => 'State',
        ]);
        $address->write();
        $order = Order::create(['ShippingAddressID' => $address->ID, 'BillingAddressID' => $address->ID]);
        $order->write();
        foreach ($items as $kind => $price) {
            $buyable = $kind === 'service' ? DeliveryTestService::create() : DeliveryTestBuyable::create();
            $buyable->update(['Price' => $price, 'Rate' => 0.21]);
            $buyable->write();
            DeliveryTestOrderItem::create(['Quantity' => 1, 'StubID' => $buyable->ID, 'OrderID' => $order->ID])
                ->write();
        }
        if ($shipping > 0) {
            DeliveryTestShipping::create(['OrderID' => $order->ID, 'Amount' => $shipping, 'Type' => 'Chargable'])
                ->write();
        }
        // As the checkout does it (VatNumberCheckout::setData()), with VIES confirming the number.
        Injector::inst()->registerService(new ViesValidator(new DeliveryTestVies()), ViesValidator::class);
        $order = Order::get()->byID($order->ID);
        $order->applyVatNumber('DE123456789');
        $order->write();

        return Order::get()->byID($order->ID);
    }

    private function removed(Order $order): float
    {
        return round((float) ReverseChargeModifier::create(['OrderID' => $order->ID])->value(0), 2);
    }
}

/**
 * Goods with a price with VAT and its rate, without a published Product.
 */
class DeliveryTestBuyable extends DataObject implements TestOnly
{
    private static string $table_name = 'SilverShop_DeliveryTestBuyable';

    private static array $db = [
        'Price' => 'Currency',
        'Rate' => 'Decimal(6,4)',
    ];

    public function sellingPrice(): float
    {
        return (float) $this->Price;
    }

    public function getTaxRate(): ?float
    {
        return (float) $this->Rate;
    }
}

/**
 * A download: a service.
 */
class DeliveryTestService extends DeliveryTestBuyable implements TestOnly
{
    private static string $table_name = 'SilverShop_DeliveryTestService';
}

class DeliveryTestOrderItem extends OrderItem implements TestOnly
{
    private static string $table_name = 'SilverShop_DeliveryTestOrderItem';

    private static array $has_one = [
        'Stub' => DeliveryTestBuyable::class,
    ];

    private static string $buyable_relationship = 'Stub';
}

class DeliveryTestShipping extends OrderModifier implements TestOnly
{
    private static string $table_name = 'SilverShop_DeliveryTestShipping';
}

/**
 * VIES says every number is valid.
 */
class DeliveryTestVies implements ViesLookup, TestOnly
{
    public function check(string $countryCode, string $number): array
    {
        return ['valid' => true, 'name' => 'Kunde GmbH', 'requestIdentifier' => 'WAPIAAAAZD4kmcrL'];
    }
}
