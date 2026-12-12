<?php

declare(strict_types=1);

namespace SilverShop\VatCompliance\Report;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\DocumentVat;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverStripe\Forms\DateField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Reports\Report;

/**
 * The amounts for a VAT return, from the documents of silvershop-suite/invoicing: per month or quarter, per VAT
 * category and rate, the amount without VAT and the VAT, of the issued invoices minus the issued credit memos, by date
 * of issue.
 *
 * The rows are those of the VAT table of each document (DocumentVat::table()), so a document and the report agree to
 * the cent. Each row has the box of the return it belongs to, from the shop's country profile (`vat_return_boxes`;
 * Netherlands: 1a, 1b, 1c, 1e, 3a, 3b). Exempt supplies and the margin scheme have no box of their own: the note says
 * what to do. The CSV export of the report is the list for the bookkeeper.
 *
 * Since 1.6 a box can take only invoices or only credit memos (`documents`), as in Belgium and France, where credit
 * notes have boxes of their own: such a box gets the credit memos as positive amounts. A box can name the box of its
 * VAT (`vat_box`); the report then has a column for it.
 *
 * Invoicing-guarded: without silvershop-suite/invoicing the report returns nothing (and _config.php hides it from the
 * report list), so vat-compliance stays installable standalone.
 */
class VatByRateReport extends Report
{
    private const INVOICE = 'invoice';

    private const CREDIT_MEMO = 'credit_memo';

    public function title()
    {
        return _t(__CLASS__ . '.TITLE', 'VAT by rate');
    }

    public function description()
    {
        return _t(
            __CLASS__ . '.DESC',
            'For the VAT return: the amount without VAT and the VAT per category and rate, of the invoices minus the '
            . 'credit memos, per month or quarter, by date of issue, with the box of the return.'
        );
    }

    public function group()
    {
        return _t('SilverShop\\Reports.GROUP', 'Shop');
    }

    public function sort()
    {
        return 330;
    }

    public function parameterFields()
    {
        return FieldList::create(
            DateField::create('StartDate', _t(__CLASS__ . '.Start', 'From (invoice date)')),
            DateField::create('EndDate', _t(__CLASS__ . '.End', 'To (invoice date)')),
            DropdownField::create('Period', _t(__CLASS__ . '.Period', 'Per'), [
                'quarter' => _t(__CLASS__ . '.Quarter', 'Quarter'),
                'month' => _t(__CLASS__ . '.Month', 'Month'),
            ])
        );
    }

    public function sourceRecords($params = null)
    {
        // Invoicing owns the documents; without it there is nothing to report.
        if (!class_exists(ShopInvoiceLine::class) || !class_exists(CountryProfile::class)) {
            return ArrayList::create();
        }

        $params = (array) $params;
        $profile = CountryProfile::current();
        $sums = [];
        $boxes = (array) $profile->get('vat_return_boxes', []);
        foreach (self::documents($params) as [$document, $sign]) {
            $period = self::period((string) $document->Issued, (string) ($params['Period'] ?? 'quarter'));
            $kind = $sign > 0 ? self::INVOICE : self::CREDIT_MEMO;
            foreach (self::rowsOf($document) as [$category, $rate, $net, $vat]) {
                $box = self::box($category, $rate, $boxes, $kind);
                // A box of its own for credit memos takes them as they are; other boxes subtract them.
                $factor = $box !== '' && self::isOnlyFor($boxes[$box] ?? []) ? 1 : $sign;
                $key = $period . '|' . $box . '|' . $category . '|' . number_format($rate, 4, '.', '');
                $sums[$key] ??= [$period, $box, $category, $rate, 0, 0];
                $sums[$key][4] += $factor * $net;
                $sums[$key][5] += $factor * $vat;
            }
        }

        $order = array_flip(array_map('strval', array_keys($boxes)));
        $rows = [];
        foreach ($sums as [$period, $box, $category, $rate, $net, $vat]) {
            if ($net === 0 && $vat === 0) {
                continue;
            }
            $rows[] = [
                'sort' => [$period, $box === '' ? PHP_INT_MAX : ($order[$box] ?? PHP_INT_MAX - 1), $category, $rate],
                'Period' => $period,
                'Box' => $box,
                'What' => self::what($category, $rate, $profile),
                'Net' => number_format($net / 100, 2, '.', ''),
                'Vat' => number_format($vat / 100, 2, '.', ''),
                'VatBox' => $box !== '' ? (string) ($boxes[$box]['vat_box'] ?? '') : '',
                'Note' => $box === '' ? self::note($category) : '',
            ];
        }
        usort($rows, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        $list = ArrayList::create();
        foreach ($rows as $row) {
            unset($row['sort']);
            $list->push(ArrayData::create($row));
        }

        return $list;
    }

    public function columns()
    {
        $columns = [
            'Period' => _t(__CLASS__ . '.ColPeriod', 'Period'),
            'Box' => _t(__CLASS__ . '.ColBox', 'Box'),
            'What' => _t(__CLASS__ . '.ColRate', 'Rate'),
            'Net' => _t(__CLASS__ . '.ColNet', 'Net'),
            'Vat' => _t(__CLASS__ . '.ColVat', 'VAT'),
            'VatBox' => _t(__CLASS__ . '.ColVatBox', 'Box for the VAT'),
            'Note' => _t(__CLASS__ . '.ColNote', 'Note'),
        ];
        if (!self::hasVatBoxes()) {
            unset($columns['VatBox']);
        }

        return $columns;
    }

    /**
     * Whether a box of the shop's country names the box for its VAT.
     */
    private static function hasVatBoxes(): bool
    {
        if (!class_exists(CountryProfile::class)) {
            return false;
        }
        foreach ((array) CountryProfile::current()->get('vat_return_boxes', []) as $rule) {
            if (trim((string) (((array) $rule)['vat_box'] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The issued invoices (+1) and credit memos (-1) of the period.
     *
     * @param array<string, mixed> $params
     * @return iterable<array{ShopInvoice|ShopCreditMemo, int}>
     */
    public static function documents(array $params): iterable
    {
        foreach ([ShopInvoice::class => 1, ShopCreditMemo::class => -1] as $class => $sign) {
            $list = $class::get()->filter('Status', 'Issued')->sort(['Issued' => 'ASC', 'ID' => 'ASC']);
            if (!empty($params['StartDate'])) {
                $list = $list->filter('Issued:GreaterThanOrEqual', $params['StartDate'] . ' 00:00:00');
            }
            if (!empty($params['EndDate'])) {
                $list = $list->filter('Issued:LessThanOrEqual', $params['EndDate'] . ' 23:59:59');
            }
            foreach ($list as $document) {
                yield [$document, $sign];
            }
        }
    }

    /**
     * The rows of the VAT table of a document: category ('S' for a rate, '' for no VAT), rate, and the amounts without
     * VAT and the VAT in cents. A document from before the categories that is reverse-charged counts as reverse charge.
     *
     * @return list<array{string, float, int, int}>
     */
    public static function rowsOf(ShopInvoice|ShopCreditMemo $document): array
    {
        $lines = $document->Lines()->toArray();
        $isReverseCharge = $document->isReverseCharged();
        $isWholeReversed = $isReverseCharge && !DocumentVat::hasReversedCategory($lines);
        $rows = [];
        foreach (DocumentVat::table($lines, $isReverseCharge) as $key => [$net, $vat]) {
            [$category, $rate] = DocumentVat::parseKey($key);
            if ($category === null) {
                $category = match (true) {
                    $isWholeReversed => VatCategory::REVERSE_CHARGE,
                    $rate > 0 => VatCategory::STANDARD,
                    default => '',
                };
            }
            if ($category !== VatCategory::STANDARD) {
                // Without VAT the rate the prices were made with doesn't matter.
                $rate = 0.0;
            }
            $rows[] = [$category, $rate, (int) round($net * 100), (int) round($vat * 100)];
        }

        return $rows;
    }

    /**
     * "2026-Q4" or "2026-12".
     */
    public static function period(string $date, string $per): string
    {
        $time = strtotime($date) ?: 0;

        return $per === 'month' ? date('Y-m', $time) : date('Y', $time) . '-Q' . (int) ceil((int) date('n', $time) / 3);
    }

    /**
     * The box of the return for a row: the first that lists the category and the rate, then the first that lists only
     * the category. A box that lists documents is only for those (`invoice`, `credit_memo`). Empty when none fits.
     *
     * @param array<string, array<string, mixed>> $boxes
     * @param string $document invoice or credit_memo; empty for any
     */
    public static function box(string $category, float $rate, array $boxes, string $document = ''): string
    {
        $rateKey = rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');
        foreach ([true, false] as $withRates) {
            foreach ($boxes as $box => $rule) {
                $documents = array_keys(array_filter((array) ($rule['documents'] ?? [])));
                if ($document !== '' && $documents && !in_array($document, $documents, true)) {
                    continue;
                }
                $categories = array_keys(array_filter((array) ($rule['categories'] ?? [])));
                $rates = array_map(
                    static fn ($each): string => rtrim(rtrim(number_format((float) $each, 4, '.', ''), '0'), '.'),
                    array_keys(array_filter((array) ($rule['rates'] ?? [])))
                );
                if (!in_array($category, $categories, true) || (bool) $rates !== $withRates) {
                    continue;
                }
                if (!$withRates || in_array($rateKey, $rates, true)) {
                    return (string) $box;
                }
            }
        }

        return '';
    }

    /**
     * Whether a box takes only credit memos (or only invoices): then it gets their amounts as they are.
     *
     * @param array<string, mixed> $rule
     */
    private static function isOnlyFor(array $rule): bool
    {
        return (bool) array_filter((array) ($rule['documents'] ?? []));
    }

    private static function what(string $category, float $rate, CountryProfile $profile): string
    {
        return match ($category) {
            VatCategory::STANDARD => DocumentVat::percentage($rate),
            '' => _t('SilverShop\\Invoicing\\VatTable.NONE', 'No VAT'),
            default => VatCategory::text($category, $profile),
        };
    }

    private static function note(string $category): string
    {
        return match ($category) {
            VatCategory::EXEMPT => _t(__CLASS__ . '.NoteExempt', 'Exempt: not in the return.'),
            VatCategory::MARGIN => _t(
                __CLASS__ . '.NoteMargin',
                'Margin scheme: work out the VAT on the margin and add it to the VAT of the standard rate.'
            ),
            '' => _t(
                __CLASS__ . '.NoteNone',
                'No VAT category: check these documents (shipping before invoicing 1.4).'
            ),
            default => _t(__CLASS__ . '.NoteNoBox', 'No box in the country profile.'),
        };
    }
}
