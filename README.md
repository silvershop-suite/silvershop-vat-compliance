# silvershop-suite/vat-compliance

A VAT compliance layer for [SilverShop](https://github.com/silvershop/silvershop-core).

SilverShop core already does **per-product tax** — a `TaxClass` (title + rate) on each product, applied
per line by `FlatTax` and summarised per rate by [silvershop-suite/invoicing](https://github.com/silvershop-suite/silvershop-invoicing).
This module adds the **compliance** features that sit on top of that: things a real shop needs to charge
and document VAT correctly.

What it does: VAT numbers of business customers checked with VIES, the EU rules per line (intra-Community supply of goods,
reverse charge for services, exports), shipping VAT, and the VAT return and the ICP list from the documents of
[silvershop-suite/invoicing](https://github.com/silvershop-suite/silvershop-invoicing). OSS (VAT of the customer's country) is
not there yet: see the roadmap.

## Requirements

- PHP 8.3+
- silverstripe/framework ^6
- silvershop/core ^6.4
- silvershop-suite/invoicing *(optional, 1.4 or newer)* — when installed, its invoices and credit memos get the EU category of
  each line, the texts and the buyer's VAT number, and the reports read its documents. Without it, the checkout works the same.

## Installation

```bash
composer require silvershop-suite/vat-compliance
```

Then run `dev/build?flush=1`.

### After the update to 1.6

Nothing to do. With invoicing 1.5, **Reports → VAT by rate** has the boxes of the returns of Belgium, Germany, France, Luxembourg and
Austria too. In Belgium and France credit notes have boxes of their own: there the report gives them as positive amounts in those
boxes, instead of subtracting them. See [VAT return and ICP list](#vat-return-and-icp-list).

### After the update to 1.5

Run `dev/build`. **The checkout changes in one case**: a customer with a VAT number of another EU country whose goods are
delivered in the shop's own country now pays the shop's VAT on those goods. Before, the VAT was taken off because of the VAT
number alone. That was wrong: an intra-Community supply needs the goods to leave the country (article 138(1) of Directive
2006/112/EC). Services (downloads, courses) to such a customer are still reverse-charged, wherever they are delivered. Mark them
in the tax class: **Goods or services**.

The note on invoices is split: "Intra-Community supply, 0% VAT (article 138(1))" for goods, "VAT reverse-charged (article 196)"
for services. The line at the checkout says which. The report **VAT by rate** now reads the lines of the documents.

## v1 — Taxing shipping

Out of the box, SilverShop leaves **shipping untaxed** (both `FlatTax` and invoicing's VAT summary tax
item lines only). Many jurisdictions require delivery charges to carry VAT at a given rate.

Go to **Settings → Main → VAT → Shipping tax class** and pick one of your core tax classes. From then on:

- the shipping charge is taxed at that class's rate;
- on invoices and credit memos the shipping amount joins the matching rate in the per-rate VAT
  breakdown (via silvershop-suite/invoicing).

Leave the dropdown empty to keep shipping untaxed (the default). A 0% class also means no shipping VAT. With
silvershop-suite/invoicing 1.4 and a shop in the EU, shipping follows the goods instead (the law in the Netherlands and Germany);
this class is then only used with its profile setting `ancillary_vat: fixed`.

Prices are treated as **VAT-inclusive** (the SilverShop/EU B2C convention): the shipping line's gross
amount is unchanged and the VAT contained in it is reported in the breakdown.

### Custom shipping modifiers

By default the shipping tax class is applied to `SilverShop\Shipping\ShippingFrameworkModifier`. If your
shop uses a different shipping `OrderModifier`, add its class:

```yaml
SilverShop\VatCompliance\Extension\TaxLineExtension:
  shipping_modifier_classes:
    - 'My\Shop\MyShippingModifier'
```

Subclasses of a listed class match too.

## Business customers in the EU, per line

For a shop in an EU member state, each line of an order is one of these (`VatTreatment`):

| Line | When | Checkout (prices with VAT) | On the invoice |
| --- | --- | --- | --- |
| Goods, intra-Community supply | Sent to another member state, to a customer with a VAT number that VIES confirmed, of a member state other than the shop's | VAT taken off | K, "Intra-Community supply, article 138(1)" |
| Service, reverse charge | A customer with a confirmed VAT number of another member state, wherever it is delivered | VAT taken off | AE, "Reverse charge" (art. 196) |
| Goods, export | Sent outside the EU (`zero_rate_exports`, on by default) | Unchanged | G, "Export, 0% (article 146)" |
| Everything else | Also a German VAT number with delivery in the Netherlands, for goods | Unchanged | The shop's VAT |

An order can have both K and AE lines. Shipping costs go with the goods: the reverse-charge line also takes the VAT off the part
of the shipping that belongs to goods sent abroad, by the policy of invoicing's country profile (`ancillary_vat`) or, without
invoicing, by the shipping tax class. While the order is a cart its flag `ReverseCharge` follows its items and delivery address; a
placed order keeps it.

A product is a **service** when its tax class says so (**Goods or services**), or when its class is listed:

```yaml
SilverShop\VatCompliance\Vat\SupplyKind:
  service_buyable_classes:
    - App\Model\DownloadProduct
```

An export at 0% needs proof that the goods left the EU (the carrier's papers). To keep the shop's VAT on goods sent outside the
EU: `SilverShop\VatCompliance\Vat\VatTreatment.zero_rate_exports: false`. The checkout total doesn't change for exports either
way. The delivery address is taken as where the goods go: an order that is picked up in the shop (click-and-collect) with a
foreign address is not decided right yet. Check such orders by hand.

With invoicing 1.4, invoices and credit memos record the buyer's VAT number and the VIES request identifier and date (evidence for
the 0%), on every document of a customer with a VAT number.

## At checkout: business block and VAT number

"Ordering as a business?" reveals a company name (required when ticked) and an optional VAT number. The VAT
number is checked with VIES; a valid business number from another EU country reverse-charges the order.

The number's format is checked first, per EU country (`VatNumberFormat`, e.g. `NL123456789B01`): in the browser when
the customer leaves the field, and again on the server. So a typing error gets an example at once, and isn't accepted
when VIES is unavailable. Spaces, dots and lower case are fine.

- **One-page checkout:** in the form, through `VatAwareSinglePageCheckoutComponentConfig`.
- **Stepped checkout:** on the delivery address step (`SteppedCheckoutExtension`), saved together with the
  address. The address form's own Company field is left out there, so the company name is asked once and written
  onto the address. To leave the stepped checkout alone:

```yaml
SilverShop\VatCompliance\Extension\SteppedCheckoutExtension:
  enabled: false
```

## How it works (shipping)

- `SiteConfigVatExtension` adds the `ShippingTaxClass` has_one + the CMS dropdown, and exposes
  `SiteConfig::getShippingTaxRate(): ?float`.
- invoicing 1.4 gives shipping its VAT itself, by its country profile (`ancillary_vat`): in the EU the shipping follows the
  goods, split over their rates. The shipping tax class of this module is its `fixed` policy, and the policy of a country without
  one. `TaxLineExtension` only tags lines for an older invoicing.

## VAT return and ICP list

With invoicing, **Reports → VAT by rate** gives, per month or quarter, per VAT category and rate, the amount without VAT and the VAT
of the issued invoices **minus** the issued credit memos, by date of issue, with the box of the return from invoicing's country
profile (Netherlands: 1a high rate, 1b low rate, 1e zero rate and not taxed here, 3a exports, 3b supplies and services to other EU
countries). Exempt supplies are not in the return, and for the margin scheme the bookkeeper adds the VAT on the margin to 1a: the
note says so. **Reports → Intra-Community supplies (ICP)** lists per customer VAT number the goods (K) and services (AE) without
VAT, for the recapitulative statement. Both have a CSV export.

Since 1.6 a box of the profile can be for invoices or credit memos only (`documents: { invoice: true }` or
`{ credit_memo: true }`), and can name the box for its VAT (`vat_box`). A box for credit memos only gets them as positive amounts;
other boxes subtract them. When a box names a box for its VAT, the report has a column **Box for the VAT**. With invoicing 1.5:

| Country | Return | Boxes |
| --- | --- | --- |
| Belgium | Periodic VAT return | 00 (0%, exempt), 01/02/03 (6/12/21%, VAT in 54), 44 (services to EU businesses), 46 (intra-Community supplies), 47 (exports); credit notes in 48 (on 44/46) and 49 (the others, VAT in 64) |
| Germany | Umsatzsteuer-Voranmeldung | 81 (19%), 86 (7%), 35 (other rates, VAT in 36), 41, 43, 48, 21, 45; credit memos subtracted |
| France | CA3 | 08 (20%), 9B (10%), 09 (5.5%), T6 (2.1%), F2, E1, E2; credit memos in B5 (VAT in line 21) and F8; lines 08-T6 add up to A1 |
| Luxembourg | Déclaration TVA (eCDF) | 701/703/705/031 (17/14/8/3%, VAT in 702/704/706/040), 457, 014, 016, 423, 019; credit memos subtracted |
| Austria | UVA (U30) | 022 (20%), 029 (10%), 006 (13%), 124 (4.9%), 017, 011, 020; every row also in KZ 000; services to EU businesses are not in the UVA |

A row without a box has a note. The margin scheme has no box anywhere: the bookkeeper works out the VAT on the margin.

Without invoicing both reports are hidden and empty.

## Roadmap

- **v2 — EU B2B:** done (1.1 to 1.6): VAT number, VIES, reverse charge and intra-Community supply per line, exports, reports,
  the VAT return boxes of NL, BE, DE, FR, LU and AT.
- **v3 — EU destination / OSS:** destination-based B2C rates with OSS thresholds, per-country rate
  tables, seller + buyer VAT numbers on the invoice.
- **Region architecture:** pluggable region rulesets (EU first; UK/CH/… added as rulesets, not forks).

## License

BSD-3-Clause

## Credits

Built and maintained by **Remy Vaartjes** (<remy@xd.nl>) — part of the **SilverShop-Suite**.
