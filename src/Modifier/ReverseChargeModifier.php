<?php

namespace SilverShop\VatCompliance\Modifier;

use SilverShop\Model\Modifiers\OrderModifier;
use SilverShop\Model\Order;
use SilverShop\VatCompliance\Extension\TaxLineExtension;
use SilverShop\VatCompliance\Vat\SupplyKind;
use SilverShop\VatCompliance\Vat\VatTreatment;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Removes the VAT embedded in the reverse-charged lines of an order so the buyer pays them without VAT.
 *
 * The shop prices VAT-inclusive, so a B2B buyer whose lines are reverse-charged must be billed ex-VAT. Since 1.5 that
 * is per line ({@see \SilverShop\VatCompliance\Extension\OrderVatExtension::vatTreatment()}): goods only when they are
 * sent to another member state (an intra-Community supply), services to a business in another member state wherever
 * they are delivered. A German VAT number with delivery in the Netherlands pays Dutch VAT on goods.
 *
 * This Deductable modifier subtracts the VAT contained in those lines (per their product tax rate, after their share of
 * an order discount) plus the VAT in the shipping charge that goes with them: shipping follows the goods (the policy of
 * silvershop-suite/invoicing's country profile, `ancillary_vat`), or the shipping tax class of this module. It deducts
 * nothing unless the order is flagged ReverseCharge (set by OrderVatExtension).
 *
 * Must run after the shipping modifier so the shipping charge is known — register it last in
 * Order.modifiers (this module appends it; a shop with a custom shipping modifier should keep it last).
 */
class ReverseChargeModifier extends OrderModifier
{
    private static string $table_name = 'SilverShop_ReverseChargeModifier';

    private static string $singular_name = 'VAT reverse charge';

    private static string $plural_name = 'VAT reverse charges';

    private static array $defaults = [
        'Type' => 'Deductable',
    ];

    /** silvershop-suite/invoicing, when installed: its policy for shipping VAT. */
    private const ANCILLARY = 'SilverShop\\Invoicing\\Tax\\AncillaryCosts';

    public function value($incoming): int|float
    {
        $order = $this->Order();
        if (!$order || !$order->exists() || !$order->ReverseCharge) {
            return 0;
        }

        $precision = (int) Order::config()->get('rounding_precision');

        // Apportion any order-level discount across items by value, matching how silvershop-suite/invoicing's
        // snapshotTaxSummary() computes the per-rate VAT — so the VAT removed equals the VAT the invoice drops.
        $items = $order->Items();
        $itemGross = 0.0;
        foreach ($items as $item) {
            $itemGross += (float) (string) $item->Total();
        }
        $discount = $this->orderDiscount($order);

        $vat = 0.0;
        // The goods after their share of the discount, per rate, and whether they are reverse-charged: for the
        // shipping.
        $goods = [];
        foreach ($items as $item) {
            $buyable = $item->hasMethod('Buyable') ? $item->Buyable() : null;
            $buyable = $buyable instanceof DataObject ? $buyable : null;
            $rate = $this->itemRate($item);
            $gross = (float) (string) $item->Total();
            $taxable = $itemGross > 0 ? $gross - ($gross / $itemGross) * $discount : $gross;
            $isReversed = VatTreatment::isReversed($this->treatment($order, $buyable));
            if (!SupplyKind::isService($buyable)) {
                $goods[] = [$rate, $taxable, $isReversed];
            }
            if ($rate <= 0 || !$isReversed) {
                continue;
            }
            $vat += $taxable - round($taxable / (1 + $rate), $precision);
        }

        $vat += $this->shippingVat($order, $precision, $goods);

        return round($vat, $precision);
    }

    private function treatment(Order $order, ?DataObject $buyable): string
    {
        return $order->hasMethod('vatTreatment')
            ? (string) $order->vatTreatment($buyable)
            : VatTreatment::REVERSE_CHARGE;
    }

    /**
     * Sum of order-level discounts (Deductable modifiers other than this one), already calculated this
     * run because the reverse-charge modifier is registered last.
     */
    private function orderDiscount(Order $order): float
    {
        $discount = 0.0;
        foreach ($order->Modifiers() as $modifier) {
            if ($modifier->Type === 'Deductable' && !($modifier instanceof self)) {
                $discount += (float) $modifier->Amount;
            }
        }
        return $discount;
    }

    private function itemRate(DataObject $item): float
    {
        $buyable = $item->hasMethod('Buyable') ? $item->Buyable() : null;
        if ($buyable instanceof DataObject && $buyable->hasMethod('getTaxRate') && $buyable->getTaxRate() !== null) {
            return max(0.0, (float) $buyable->getTaxRate());
        }
        return 0.0;
    }

    /**
     * The VAT in the shipping charge that belongs to the reverse-charged goods.
     *
     * @param list<array{float, float, bool}> $goods rate, amount after the discount, whether it is reverse-charged
     */
    private function shippingVat(Order $order, int $precision, array $goods): float
    {
        $policy = $this->shippingPolicy();
        $all = array_sum(array_map(static fn (array $each): float => $each[1], $goods));
        if ($policy === 'none' || $all <= 0) {
            return 0.0;
        }

        $perRate = [];
        foreach ($order->Modifiers() as $modifier) {
            $gross = (float) $modifier->Amount;
            if ($modifier instanceof self || $gross <= 0 || !$this->isShipping($modifier)) {
                continue;
            }
            // Each part of the shipping takes the rate of its goods, in proportion to their amounts.
            $parts = match ($policy) {
                'follow_goods' => array_map(
                    static fn (array $each): array => [$each[0], $gross * $each[1] / $all, $each[2]],
                    $goods
                ),
                'highest' => $this->highest($goods, $gross),
                default => array_map(
                    fn (array $each): array => [$this->fixedRate(), $gross * $each[1] / $all, $each[2]],
                    $goods
                ),
            };
            foreach ($parts as [$rate, $part, $isReversed]) {
                if ($isReversed && $rate > 0) {
                    $key = number_format($rate, 4, '.', '');
                    $perRate[$key] = ($perRate[$key] ?? 0.0) + $part;
                }
            }
        }

        // Rounded once per rate.
        $vat = 0.0;
        foreach ($perRate as $rate => $part) {
            $vat += $part - round($part / (1 + (float) $rate), $precision);
        }

        return $vat;
    }

    /**
     * @param list<array{float, float, bool}> $goods
     * @return list<array{float, float, bool}>
     */
    private function highest(array $goods, float $gross): array
    {
        usort($goods, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return $goods ? [[$goods[0][0], $gross, $goods[0][2]]] : [];
    }

    /**
     * follow_goods, highest, fixed or none: of silvershop-suite/invoicing's country profile when installed, else fixed
     * with a shipping tax class.
     */
    private function shippingPolicy(): string
    {
        $class = self::ANCILLARY;
        if (class_exists($class)) {
            return (string) $class::policy();
        }

        return $this->fixedRate() > 0 ? 'fixed' : 'none';
    }

    private function fixedRate(): float
    {
        $class = self::ANCILLARY;
        if (class_exists($class)) {
            return (float) $class::fixedRate();
        }
        $config = SiteConfig::current_site_config();
        $rate = $config->hasMethod('getShippingTaxRate') ? $config->getShippingTaxRate() : null;

        return $rate && $rate > 0 ? (float) $rate : 0.0;
    }

    private function isShipping(DataObject $modifier): bool
    {
        $class = self::ANCILLARY;
        if (class_exists($class)) {
            return (bool) $class::isAncillary($modifier);
        }
        foreach ((array) Config::inst()->get(TaxLineExtension::class, 'shipping_modifier_classes') as $shipping) {
            if ($shipping !== '' && $modifier instanceof $shipping) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the line says: "VAT reverse-charged" for services; for goods sent to another member state that is not
     * reverse charge but an intra-Community supply, so it says that.
     */
    public function getTableTitle(): string
    {
        $order = $this->OrderID ? $this->Order() : null;
        $goods = false;
        $services = false;
        foreach ($order && $order->exists() && $order->hasMethod('vatTreatment') ? $order->Items() : [] as $item) {
            $buyable = $item->hasMethod('Buyable') ? $item->Buyable() : null;
            $treatment = (string) $order->vatTreatment($buyable instanceof DataObject ? $buyable : null);
            $goods = $goods || $treatment === VatTreatment::INTRA_COMMUNITY;
            $services = $services || $treatment === VatTreatment::REVERSE_CHARGE;
        }

        return match (true) {
            $goods && $services => _t(
                self::class . '.TableTitleBoth',
                'VAT not charged: intra-Community supply and reverse charge'
            ),
            $goods => _t(self::class . '.TableTitleGoods', 'VAT not charged: intra-Community supply'),
            default => _t(self::class . '.TableTitle', 'VAT reverse-charged'),
        };
    }

    public function ShowInTable(): bool
    {
        return (float) $this->Amount > 0;
    }

    public function canRemove(): bool
    {
        return false;
    }
}
