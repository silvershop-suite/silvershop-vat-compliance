<?php

namespace SilverShop\VatCompliance\Extension;

use SilverShop\VatCompliance\Vat\SupplyKind;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;

/**
 * Whether the products of a tax class are goods or services, for the EU rules of {@link
 * \SilverShop\VatCompliance\Vat\VatTreatment}. Goods unless set.
 *
 * @extends Extension<\SilverShop\Model\TaxClass>
 * @property string $SupplyKind
 */
class TaxClassSupplyKindExtension extends Extension
{
    private static array $db = [
        'SupplyKind' => "Enum('goods,services','goods')",
    ];

    protected function updateFieldLabels(&$labels): void
    {
        $labels['SupplyKind'] = _t(self::class . '.SupplyKind', 'Goods or services');
    }

    protected function updateCMSFields(FieldList $fields): void
    {
        $field = $fields->dataFieldByName('SupplyKind');
        if ($field instanceof DropdownField) {
            $field->setSource([
                SupplyKind::GOODS => _t(self::class . '.Goods', 'Goods'),
                SupplyKind::SERVICES => _t(self::class . '.Services', 'Services (downloads, courses)'),
            ])->setDescription(_t(
                self::class . '.SupplyKindDesc',
                'For EU business customers: goods sent to another EU country are an intra-Community supply, '
                . 'services are reverse-charged.'
            ));
        }
    }
}
