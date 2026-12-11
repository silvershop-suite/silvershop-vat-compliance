<?php

declare(strict_types=1);

namespace SilverShop\VatCompliance\Report;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverStripe\Forms\DateField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Reports\Report;

/**
 * For the recapitulative statement (in the Netherlands the "opgaaf intracommunautaire prestaties", ICP): per month or
 * quarter and per VAT number of the customer, the amount without VAT of the intra-Community supplies of goods and of
 * the services that were reverse-charged, invoices minus credit memos by date of issue. From the documents of
 * silvershop-suite/invoicing, the same rows as {@see VatByRateReport}.
 *
 * Documents from before the categories (invoicing 1.4 with vat-compliance 1.5) don't say goods or services: their
 * amount is in its own column. Without invoicing the report returns nothing and is hidden.
 */
class IntraCommunitySuppliesReport extends Report
{
    public function title()
    {
        return _t(__CLASS__ . '.TITLE', 'Intra-Community supplies (ICP)');
    }

    public function description()
    {
        return _t(
            __CLASS__ . '.DESC',
            'Per customer VAT number, the goods sent to businesses in other EU countries and the services that were '
            . 'reverse-charged, without VAT, invoices minus credit memos, per month or quarter.'
        );
    }

    public function group()
    {
        return _t('SilverShop\\Reports.GROUP', 'Shop');
    }

    public function sort()
    {
        return 332;
    }

    public function parameterFields()
    {
        return FieldList::create(
            DateField::create('StartDate', _t(VatByRateReport::class . '.Start', 'From (invoice date)')),
            DateField::create('EndDate', _t(VatByRateReport::class . '.End', 'To (invoice date)')),
            DropdownField::create('Period', _t(VatByRateReport::class . '.Period', 'Per'), [
                'quarter' => _t(VatByRateReport::class . '.Quarter', 'Quarter'),
                'month' => _t(VatByRateReport::class . '.Month', 'Month'),
            ])
        );
    }

    public function sourceRecords($params = null)
    {
        if (!class_exists(ShopInvoiceLine::class) || !class_exists(CountryProfile::class)) {
            return ArrayList::create();
        }

        $params = (array) $params;
        $sums = [];
        foreach (VatByRateReport::documents($params) as [$document, $sign]) {
            $number = strtoupper(trim((string) $document->BuyerVat()));
            $lines = $document->Lines()->toArray();
            $isCategorised = (bool) array_filter($lines, static fn ($line): bool => (string) $line->TaxCategory !== '');
            $period = VatByRateReport::period((string) $document->Issued, (string) ($params['Period'] ?? 'quarter'));
            foreach (VatByRateReport::rowsOf($document) as [$category, , $net]) {
                $column = match (true) {
                    $category === VatCategory::INTRA_COMMUNITY => 'Goods',
                    $category === VatCategory::REVERSE_CHARGE && $isCategorised => 'Services',
                    $category === VatCategory::REVERSE_CHARGE => 'Unknown',
                    default => null,
                };
                if ($column === null || $number === '') {
                    continue;
                }
                $key = $period . '|' . $number;
                $sums[$key] ??= ['Period' => $period, 'Country' => substr($number, 0, 2), 'VATNumber' => $number,
                    'Customer' => (string) $document->Order()->Name, 'Goods' => 0, 'Services' => 0, 'Unknown' => 0];
                $sums[$key][$column] += $sign * $net;
            }
        }
        ksort($sums);

        $list = ArrayList::create();
        foreach ($sums as $row) {
            foreach (['Goods', 'Services', 'Unknown'] as $column) {
                $row[$column] = number_format($row[$column] / 100, 2, '.', '');
            }
            $list->push(ArrayData::create($row));
        }

        return $list;
    }

    public function columns()
    {
        return [
            'Period' => _t(VatByRateReport::class . '.ColPeriod', 'Period'),
            'Country' => _t(__CLASS__ . '.ColCountry', 'Country'),
            'VATNumber' => _t(__CLASS__ . '.ColVatNumber', 'VAT number'),
            'Customer' => _t(__CLASS__ . '.ColCustomer', 'Customer'),
            'Goods' => _t(__CLASS__ . '.ColGoods', 'Goods'),
            'Services' => _t(__CLASS__ . '.ColServices', 'Services'),
            'Unknown' => _t(__CLASS__ . '.ColUnknown', 'Goods or services (before 1.5)'),
        ];
    }
}
