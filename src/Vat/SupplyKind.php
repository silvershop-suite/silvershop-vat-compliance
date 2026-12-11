<?php

namespace SilverShop\VatCompliance\Vat;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\ORM\DataObject;

/**
 * Whether a product is goods or a service. The EU rules differ: goods to a business in another member state are an
 * intra-Community supply when they are sent there (article 138), a service to such a business is reverse-charged
 * wherever it is delivered (articles 44 and 196).
 *
 * A product is a service when its tax class says so (Settings → Shop → Tax: "Goods or services"), or when its class is
 * in `service_buyable_classes` (a download, a course). Everything else is goods.
 *
 * ```yaml
 * SilverShop\VatCompliance\Vat\SupplyKind:
 *   service_buyable_classes:
 *     - App\Model\DownloadProduct
 * ```
 */
final class SupplyKind
{
    use Configurable;

    public const GOODS = 'goods';

    public const SERVICES = 'services';

    /**
     * Buyable classes (subclasses too) that are services.
     */
    private static array $service_buyable_classes = [];

    public static function isService(?DataObject $buyable): bool
    {
        if (!$buyable) {
            return false;
        }
        foreach ((array) self::config()->get('service_buyable_classes') as $class) {
            if ($class && is_a($buyable, (string) $class)) {
                return true;
            }
        }
        $class = self::taxClassOf($buyable);

        return $class && (string) $class->getField('SupplyKind') === self::SERVICES;
    }

    /**
     * The tax class of a product, or of the product of a variation.
     */
    private static function taxClassOf(DataObject $buyable): ?DataObject
    {
        if (!$buyable->hasMethod('TaxClass') && $buyable->hasMethod('Product')) {
            $buyable = $buyable->Product();
        }
        $class = $buyable && $buyable->hasMethod('TaxClass') ? $buyable->TaxClass() : null;

        return $class instanceof DataObject && $class->exists() ? $class : null;
    }
}
