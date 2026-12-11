<?php

use SilverShop\VatCompliance\Extension\InvoiceVatExtension;
use SilverShop\VatCompliance\Extension\TaxLineExtension;
use SilverShop\VatCompliance\Report\IntraCommunitySuppliesReport;
use SilverShop\VatCompliance\Report\VatByRateReport;
use SilverStripe\Core\Config\Config;
use SilverStripe\Reports\Report;

/**
 * The invoicing integrations only apply when silvershop-suite/invoicing is installed (it owns the
 * ShopInvoiceLine / ShopCreditMemoLine / ShopInvoice classes). Guarding with class_exists() keeps
 * silvershop-suite/vat-compliance installable without invoicing — the SiteConfig "Shipping tax class" setting
 * and the reverse-charge modifier still work; only the document integration is skipped.
 */
$lineClasses = [
    \SilverShop\Invoicing\ShopInvoiceLine::class,
    \SilverShop\Invoicing\ShopCreditMemoLine::class,
];

foreach ($lineClasses as $lineClass) {
    if (class_exists($lineClass)) {
        $lineClass::add_extension(TaxLineExtension::class);
    }
}

foreach ([\SilverShop\Invoicing\ShopInvoice::class, \SilverShop\Invoicing\ShopCreditMemo::class] as $documentClass) {
    if (class_exists($documentClass)) {
        $documentClass::add_extension(InvoiceVatExtension::class);
    }
}

// VatByRateReport and IntraCommunitySuppliesReport read silvershop-suite/invoicing's documents. Without invoicing there
// is no such data, so hide the reports from the CMS report list — they also return an empty list from sourceRecords().
// Keeps vat-compliance installable standalone.
if (!class_exists(\SilverShop\Invoicing\ShopInvoiceLine::class)) {
    Config::modify()->merge(
        Report::class,
        'excluded_reports',
        [VatByRateReport::class, IntraCommunitySuppliesReport::class]
    );
}
