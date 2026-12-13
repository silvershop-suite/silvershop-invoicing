# SilverShop Invoicing

Immutable financial **documents** (invoices, and later credit memos) for
[SilverShop](https://github.com/silvershop/silvershop-core), with **overridable templates**.

When a payment is captured, an immutable `ShopInvoice` is issued for what isn't invoiced yet: a numbered snapshot of the order's
item lines **and** its adjustment lines (discount / tax / shipping / any modifier module — read via the
generic `OrderModifier` interface, so no coupling to those modules). The lines reconcile to the order
total by construction.

Builds on [`silvershop-suite/ledger`](https://github.com/silvershop-suite/silvershop-ledger) (the append-only posting
trail); this module adds the line-item documents on top.

## Overriding the invoice template

The module ships `templates/SilverShop/Invoicing/Invoice.ss`. Override it by placing a file at the **same
path** in your project or theme — no code change:

```
app/templates/SilverShop/Invoicing/Invoice.ss
themes/<your-theme>/templates/SilverShop/Invoicing/Invoice.ss
```

The most specific template wins, also for an invoice that is issued in the CMS. The PDF is made of the same page. A change in a
template is only for documents that are issued after it: see the next part.

## An issued document doesn't change

When an invoice or credit memo is issued, the module records the **page** in the database: the details of the shop and the
customer, the logo, the texts in the language of the document, the style and the paper size. From then on everybody gets that.
Another address, logo, translation or template is for new documents only, and a deleted customer or order stays on the invoice.

The **PDF** is made of that page when it is needed for the first time (an email, somebody who opens it, or the task below) and
then kept as a protected file, with its SHA-256 checksum in the database. The email, the customer, a guest and the CMS all get
this one file. Making a PDF can fail or take a while, and an invoice is often issued during a payment, so it never has to happen
there unless the shop emails invoices automatically. If it fails then, the payment, the order and the number are fine; the error
is in the log, and the PDF is made the next time.

| What goes wrong | What happens |
| --- | --- |
| The PDF can't be saved (full disk, no write access) | It is made from the page each time, and saved when that works again. |
| The file is gone or damaged | It is never given to anybody. It is made again from the page. With the same version of dompdf that is the same file, byte for byte, and it is saved again. With another version it can be a different file with the same content: the CMS says so, with the path and checksum of the file to put back from a backup. |
| The page can't be made when the document is issued | The document is issued. The page is recorded when it is opened. |

In the CMS each document says since when it is recorded, and whether its file is there.

**Backups and moving a site:** take the database and the protected files (`public/assets/.protected`, or
`SS_PROTECTED_ASSETS_PATH`), folder `invoicing`. With only the database every PDF can still be made. A document takes about
10 kB in the database and 10 to 20 kB as a file; the logo is in the database once.

**Server:** the files are only given by this module, which checks who asks. On Apache the protected folder is closed by
Silverstripe's `.htaccess`. On nginx close it yourself, as in Silverstripe's documentation, or put it outside the web folder with
`SS_PROTECTED_ASSETS_PATH`. As an extra, each file is in a folder with a random name.

**Privacy:** the page and the PDF have the name, address and email address of the customer. Deleting a customer or an order
leaves them, because invoices have to be kept: in the Netherlands 7 years (article 52(4) AWR), and 10 years for supplies under
the OSS or IOSS schemes and for real estate. Other countries differ (Germany 8, Belgium 7 or 10, the UK 6). The module doesn't
delete them after that time.
`$invoice->delete()` in your own code also deletes the page and the file.

In your own code use `$invoice->PdfData()` for the file, with `$invoice->PdfFileName()`.

### After the update from 1.2

1. Run `dev/build`.
2. Run the task right away, before the address, logo, VAT number or templates of the shop change:

```
vendor/bin/sake tasks:invoicing-freeze-documents
```

Documents from before 1.3 were made again each time, so nobody can prove what they looked like when they were sent. The task
records them **as they are now**, and the CMS says since when. Their numbers, dates, lines and totals stay the same, and they keep
saying "Paid" or "Refunded", because that is what the customer received. Without the task a document is recorded when somebody
opens or emails it. The CMS shows how many are left. With `--pdf` the task also makes the PDF of each document that has none;
you can run that each night.

3. Look in the CMS under **Reports → Invoices to check**: version 1.2 could invoice an order twice. See
   [Orders that were invoiced twice](#orders-that-were-invoiced-twice).
4. If you have your own copy of `Invoice.ss` or `CreditMemo.ss`: it keeps working, and keeps saying "Paid" on every invoice until
   you change it as below. It has no [VAT table](#vat-per-rate) until you add it.

### After the update to 1.5

Version 1.5 adds the rules of Belgium, Germany, France, Luxembourg and Austria. The Netherlands, the EU default and shops without
a country work as before. Documents that were issued already don't change.

1. Run `dev/build` (two new settings under Settings → Shop → Invoicing, see [Notes for a business](#notes-for-a-business)).
2. With `silvershop-suite/store-profile` 1.3, fill in the [company details](#company-details) your country asks for.
3. In German, a credit memo is now a **Rechnungskorrektur**, not a "Gutschrift": in German VAT law a Gutschrift is an invoice the
   customer makes (self-billing, §14(2) UStG). The VAT number is labelled "USt-IdNr." instead of "MwSt.". This is for every shop
   that issues documents in German. A long title is set a little smaller (`doc__title--long`), so the shop's name stays on one
   line.
4. Belgium and France: the shop's registration number is required (enterprise number, SIREN). Until it is filled in, an
   invoice that issues itself stays a draft, as for the KVK number in the Netherlands.
5. Belgium: every invoice shows the unit price with and without VAT (`unit_price_display: both`).
6. Germany: a shop with only a **Steuernummer** fills it in as the **Tax number** (Store profile, or Settings → Shop → Invoicing
   without the store profile); it takes the place of the USt-IdNr. (§14(4) Nr 2 UStG). See [Tax number](#tax-number).
7. **E-invoicing is not in this module yet.** In Belgium an invoice between two Belgian VAT-registered businesses must be a
   structured e-invoice (Peppol) since 1 January 2026, so the PDF is not the legal invoice there: staff get a warning on such a
   document. Germany follows in 2027/2028 and France in 2026/2027. See [Country rules](#country-rules).

### After the update to 1.4

Version 1.4 makes Dutch invoices legally correct, through [country rules](#country-rules) that other countries can use too.
Documents that were issued already don't change.

1. Run `dev/build`.
2. Set the shop's country: **Store profile → Country** (`silvershop-suite/store-profile`), or **Settings → Shop → Invoicing →
   Country**. Without a country nothing changes: the module works as before.
3. In the Netherlands and the rest of the EU, fill in the **legal name**, the **address** and the **VAT number** of the shop, and in
   the Netherlands the **KVK number**. Until then an invoice that issues itself at a payment stays a **draft**: the payment is
   fine, and **Reports → Invoices to check** says what is missing. See [Checks before issuing](#checks-before-issuing).
4. Look at your tax classes under **Settings → Shop → Tax**: each has a **kind of VAT** now (standard, zero rate, exempt with the
   reason, margin scheme). See [VAT categories](#vat-categories).
5. **Shipping costs get VAT now** in an EU country: they follow the goods, split over their rates. Before, they had no VAT
   unless `silvershop-suite/vat-compliance` gave them one rate. That was wrong for every Dutch shop, so it is a correction: tell
   your bookkeeper. See [Shipping costs](#shipping-costs-and-other-costs).
6. Your own copy of `Invoice.ss`, `CreditMemo.ss` or `Includes/DocumentStyle.ss` keeps working, without the new parts. See
   [Your own templates](#your-own-templates).

## Paid or not

An invoice says what is true when it is issued: paid, partly paid or not yet paid, with the amount that is left. It can't become
paid later. What is true now is next to it: in the CMS (list and document), in the email, and on the customer's order page.

That page is `templates/SilverShop/Page/Layout/AccountPage_order.ss`, a copy of core's with the documents added. If your shop
doesn't show them, core's own file comes first: copy this one to your theme, or add the part with `$CustomerInvoices` to yours.

| | On the document |
| --- | --- |
| Everything is received | Paid |
| A part is received | Partly paid, with "Already paid" and "To pay" |
| Nothing is received (by bank transfer, on account) | Not yet paid, with "To pay" |
| Approved, but the shop collects it later (a card) | Payment approved. Nothing to pay for the customer. |
| A total of zero | Nothing to pay |
| Credit memo of a refund | Refunded |
| Credit memo that cancels an invoice | Credited |

Payments belong to the order. With partial invoices they are counted for the first invoice first. An order that the shop marks
as paid itself counts as paid.

Under **Settings → Shop → Invoicing** are **Days to pay** and **How to pay** (a bank account, what to mention). Both are empty at
first, and only printed when there is something to pay.

In your own copy of the templates:

```ss
<span class="badge">$PrintedPayment.Label</span>
<% if $PrintedPayment.Due %>
    $PrintedPayment.Paid.Nice, $PrintedPayment.Due.Nice, $PrintedPayment.PayBy.Nice, $SiteConfig.InvoicePaymentTextHTML
<% end_if %>
<% if $PrintedPayment.Via %>Paid via $PrintedPayment.Via<% end_if %>
```

`$PaymentNow` on an invoice gives the text for next to it ("Paid", "€20.00 to pay by Jan 9, 2027").

## What is invoiced

**All invoices of an order, minus its credit memos, are never more than the order.** A shop owes the VAT on everything it puts on
an invoice, also when that was a mistake. So everything that makes an invoice (a payment, the CMS, your own code) only invoices
what isn't invoiced yet, and an invoice that would be too much can't be issued.

There is **one invoice for the sale**. The first payment gives an invoice for the whole order, with what is paid and what is left.
Later payments are counted on it: the document doesn't change, its status in the CMS and for the customer does.

| What happens | Documents |
| --- | --- |
| Paid at once | One invoice. |
| Paid in two or three parts, or with a deposit | One invoice for the whole order, at the first payment. |
| Invoice made by hand, paid later | That invoice. The payment gives no other one. |
| A part invoiced by hand, then paid | A second invoice, for the rest. |
| There is a draft when the payment comes in | The draft is issued, with its note. If it no longer fits the order it stays a draft, and the invoice is made from the order. |
| Invoice cancelled, then paid | A new invoice. |
| Something added to the order after the invoice, and paid | A second invoice, for what was added. |
| Something taken off the order after the invoice | Nothing by itself. Use **Credit a part** on the invoice. |
| Paid too much, or twice | One invoice, for what the order costs. Returning the surplus gives no credit memo. |

If you invoice in parts (`InvoiceService::invoiceForItems()`, or lower quantities on a draft), shipping costs are on the invoice
with the last products. A discount is divided over the invoices.

When VAT is due is in the law, not on the invoice alone. In the Netherlands (article 13 Wet OB) VAT is due when the invoice is
issued or should have been, and at the latest when (part of) the payment is received; for consumers, who need no invoice, when
the goods are delivered or paid. So an invoice for the whole order at the first payment only moves the VAT for **business
customers**: for them the VAT on the whole order is due in that period, also on the part that isn't paid yet. For consumers the
invoice date changes nothing. A shop that takes large deposits from businesses for something it delivers much later may want an
invoice for each part. This module doesn't make those: ask your bookkeeper, and turn the automatic invoice off if needed.

## Credit memos

A credit memo is for one invoice. Its lines, its VAT and its total are always the same amount.

| What happens | Credit memo |
| --- | --- |
| Everything is refunded | The lines of the invoice, or what earlier credit memos left of them. One for each invoice. |
| A part is refunded | One line, "Partial refund of invoice INV-2026-00001", with that amount and the VAT in it. |
| A part is refunded, and the invoice has several VAT rates (or costs without VAT), also with reverse charge | A **draft**. The amount is divided over the rates in proportion to the invoice, rounded so that it adds up. Staff check it, change it if needed, and issue it. |
| A part is refunded, and the order has several invoices | A **draft**, for the newest invoice first. |
| More is refunded than was invoiced | Not more than the invoice. |
| The customer approved more than the shop collected | A **draft** for the rest. Nobody got money back, so it says "Credited". |
| Refund of an order without an invoice in this module | As above, with the lines of the order. A **draft** until staff fill in the number and date of the original invoice (since 1.4, see [Credit memos for invoices made elsewhere](#credit-memos-for-invoices-made-elsewhere)). |

A payment provider only says how much was returned, not for which products. To have the **products** on the credit memo, open the
invoice and press **Credit a part**. That gives a draft with everything on the invoice: lower the quantities, and delete what the
customer keeps. Discount, VAT and total follow. Return the money before or after that. If you return exactly that amount, the
draft is issued by itself.

Drafts that wait for you are on top of the list of credit memos. Until then they have no number, and the customer gets nothing.

In your own code:

```php
// Two pieces of one product, as a draft. Like InvoiceService::invoiceForItems().
CreditMemoService::creditMemoForItems($invoice, [$orderItem->ID => 2]);
```

### Orders that were invoiced twice

Until version 1.3 an order that was paid in parts, or paid after somebody had made the invoice, got an invoice for the whole order
each time. **Reports → Invoices to check** lists those orders, with a CSV export. It only reads.

For each order in the list, open the invoice that shouldn't be there (usually the last one) and press **Cancel invoice**. That
makes a credit memo for it, so both keep their number. Send it to the customer, certainly to a company: it may have deducted the
VAT twice. Give the list to your bookkeeper: if the VAT was in a tax return already, that has to be corrected too.

Credit memos of version 1.2 for a partial refund list all products, with the right total. They stay as they are. What is credited
after that takes only their total into account.

## VAT per rate

Under the totals of an invoice or credit memo is a small table: for each VAT rate the amount without VAT and the VAT, and the
totals of both. An invoice needs those: the EU VAT Directive asks for the taxable amount per rate or exemption, the rate and the
VAT ([2006/112/EC, article 226](https://eur-lex.europa.eu/eli/dir/2006/112/oj), points 8 to 11a), and so does the Belastingdienst
([factuureisen](https://www.belastingdienst.nl/wps/wcm/connect/bldcontentnl/belastingdienst/zakelijk/btw/administratie_bijhouden/facturen_maken/factuureisen/factuureisen),
[verleggingsregeling](https://www.belastingdienst.nl/wps/wcm/connect/bldcontentnl/belastingdienst/zakelijk/btw/administratie_bijhouden/facturen_maken/factuureisen/aangepaste_regels_facturen/u_maakt_gebruik_van_de_verleggingsregeling)).

| On the document | In the table |
| --- | --- |
| Prices with VAT | Each rate with what its lines have, without the VAT that is in it. |
| Prices without VAT (a tax modifier adds it) | Each rate with what its lines have, and its part of the VAT. |
| One tax on top of everything (core's FlatTax without tax classes) | That rate, for the products and the costs that come before the tax. |
| Shipping costs | Since 1.4 by the country rules: divided over the rates of the goods (EU), the highest rate, one fixed rate, or none (no country). See [Shipping costs](#shipping-costs-and-other-costs). |
| A discount | Divided over the products in proportion to their price, as core's FlatTax does. |
| A part of an order, a credit memo for products or for an amount | Its own table, from its own lines. |
| Reverse charge (`silvershop-suite/vat-compliance`) | Each rate with its amount without VAT, "VAT reverse-charged" (the text of vat-compliance) and no VAT. |
| Zero rate, exempt, intra-Community supply, export, outside the scope | A row per category, with its text (since 1.4). See [VAT categories](#vat-categories). |
| Margin scheme, small business scheme | No VAT at all: below the table, the text with the amount. |
| Nothing with a rate, no category and no reverse charge | No table. |

Amounts without a rate and without a category (a product without a tax class, costs that aren't shipping) are "No VAT".

**Rounding.** The VAT of a rate is rounded once, on everything of that rate on the document, and the amount without VAT is what is
left. With prices without VAT the VAT of the tax modifier is divided over the rates instead, and the cents that are left go to the
rates that lost most by the rounding. So each column adds up, and the table is the total of the document, to the cent. Line by
line it can be a cent more or less: three lines of 0.03 with 21% have 0.01 VAT each, together 0.02.

The VAT in the table is the VAT summary of the document (its lines "VAT 21%"), which the VAT reports count
(`silvershop-suite/vat-compliance`, VAT by rate). The last credit memo of an invoice gets the VAT that is left of each rate, so
an invoice and its credit memos are the same amounts.

With `vat_rounding: per_line` (1.5) the VAT is rounded for each line and then added up per rate: a product after its part of the
discount, or the part of the shipping at that rate. Then the three lines of 0.03 have 0.03 VAT together. The default is
`per_rate`; Belgium, Germany, France, Luxembourg and Austria allow it, and Japan asks for it.

**An issued document doesn't change**: it keeps the page that was recorded. One from before this version has no table.

In your own copy of `Invoice.ss` or `CreditMemo.ss`, under the totals:

```ss
<% include SilverShop\Invoicing\Includes\VatTable %>
```

The VAT is in the table then, so the `<% loop $TaxLines %>` with "Includes" can go (the module's templates keep it for documents
without a table: `<% if not $VatTable %>`). A copy of `Includes/DocumentStyle.ss` needs the rules for `vat-table` from the
module's file. For no table at all, put an empty `Includes/VatTable.ss` in your theme.

In your own code: `$document->VatTable()` (`Rows` with `Rate`, `Note`, `Net`, `Vat` and since 1.4 `Category`; `Net`, `Vat`,
`IsReverseCharge`, and since 1.4 `HasRows` and `Notes` with `Text` and `Amount`), or `DocumentVat::table($lines)`. Since 1.4 the
keys of `DocumentVat::table()` are the rate (`0.2100`) for taxed lines and lines without a category, and `category:rate`
(`K:0.2100`) for the others.

## Country rules

What differs between countries is data, in `_config/profiles.yml` (`SilverShop\Invoicing\CountryProfile`). The shop's country
picks the profile: its own if there is one (now `NL`), else `eu` for a member state, else `generic`, which is how the module worked
before 1.4. A profile builds on `eu` and `generic`.

| Setting | What | NL | EU | generic |
| --- | --- | --- | --- | --- |
| `ancillary_vat` | VAT on shipping and other costs: `follow_goods`, `highest`, `fixed`, `none` | follow_goods | follow_goods | none |
| `ancillary_modifiers` | Which costs (`OrderModifier` classes) | shipping | shipping | shipping |
| `unit_price_display` | `net_for_business`, `net`, `gross`, `both` | net_for_business | net_for_business | gross |
| `issue_on` | When an invoice is made by itself: `placement` (1.7), `payment`, `dispatch`, `manual` | payment | payment | payment |
| `required_seller_fields` | `LegalName`, `Address`, `VatNumber`, `RegistrationNumber` | all four | first three | none |
| `recommended_seller_fields` | The same, and the [company details](#company-details), as a warning (1.5) | | | |
| `required_buyer_fields` | For a business: `Address` | Address | Address | none |
| `buyer_vat_threshold` | For a business: the total with VAT above which the invoice needs its VAT number, as a warning (1.5) | | | |
| `tax_number_instead_of_vat` | A [tax number](#tax-number) can take the place of the required VAT number (1.5) | off | off | off |
| `tax_number_label` | The name of the tax number: a text or a lang key (1.5) | | | (Tax number) |
| `domestic_business_einvoice` | `from` (a date) and `text`: from then a document to a business with a VAT number of the shop's country must be a structured e-invoice; staff get a warning (1.5) | | | |
| `registration_label` | The name of the registration number: a text, or a lang key (1.5) | KVK | | (Reg.) |
| `register_court_label` | The name of the register court in the company details, with `{court}` (1.5) | | | |
| `invoice_deadline` | For "Shipped, not yet invoiced": `next_month_15`, `days_<n>`, `months_<n>` (1.5) | next_month_15 | | |
| `supply_date` | The date of supply: `when_different` from the date of the invoice, or `always` (1.5) | when_different | when_different | when_different |
| `vat_rounding` | `per_rate` or `per_line`, see [VAT per rate](#vat-per-rate) (1.5) | per_rate | per_rate | per_rate |
| `retention_years` | Years to keep documents, from the end of the year of issue, for "Keep until" (1.5) | 7 | 10 | |
| `number_year_start_month` | The month the year of a number series starts, see [Numbering](#numbering) (1.5) | 1 | 1 | 1 |
| `small_business` | The small business scheme (also in the CMS) | off | off | off |
| `small_business_text` | Lang key of its text | KOR | | general |
| `category_texts` | Category => lang key, for a text of the country | | | |
| `business_notes` | Texts under the totals of an invoice to a business (lang keys) (1.5) | | | |
| `early_payment_default`, `late_payment_default` | What the notes say when the two settings below are empty (1.5) | | | |
| `credit_memo_notes` | Texts on a credit memo that shows VAT (lang keys) (1.5) | | | |
| `vat_return_boxes` | The boxes of the VAT return, for `silvershop-suite/vat-compliance` | 1a 1b 1c 1e 3a 3b | | |

Since 1.5 there are profiles for Belgium, Germany, France, Luxembourg and Austria. Each builds on `eu`. What they change, with the
law behind it (also in the comments of `_config/profiles.yml`; the law as in force in December 2026, not legal advice):

| | BE | DE | FR | LU | AT |
| --- | --- | --- | --- | --- | --- |
| Registration number | Enterprise number, **required** (WER III.25) | Handelsregister (HGB §37a, GmbHG §35a) | SIREN, **required** (C. com. R123-237) | R.C.S. Luxembourg | FN (UGB §14) |
| VAT number | | **Steuernummer will do** (§14(4) Nr 2 UStG) | | | |
| Unit price | **with and without VAT, for everybody** (KB nr. 1 art. 5 §1, 8°) | without VAT for a business | without VAT for a business | without VAT for a business | without VAT for a business |
| Register court | RPR / RPM + court (WVV 2:20) | Registergericht | RCS + city | | Firmenbuchgericht |
| Date of supply | when different | **always** (§14(4) Nr 6 UStG) | **always** (C. com. L441-9) | when different | **always** (§11(1) Z 3 lit d UStG) |
| Invoice deadline | 15th of next month | 6 months | at the supply | 15th of next month | 6 months |
| Small business text | Bijzondere vrijstellingsregeling van belasting | Steuerbefreiung für Kleinunternehmer gemäß § 19 UStG | TVA non applicable, article 293 B du CGI | TVA non applicable – Article 57bis … | Umsatzsteuerfrei … § 6 Abs. 1 Z 27 UStG |
| Notes | credit memo: "Btw terug te storten aan de Staat …" (KB nr. 4 art. 4) | | for a business: due date, discount, penalties, 40 € (C. com. L441-9, L441-10, D441-5) | | |
| Checks (warnings) | bank account (WER III.25); **a Belgian business customer needs a Peppol e-invoice** (law of 6 February 2024) | | | | customer's UID above 10,000 € (§11(1) Z 3 lit b UStG) |
| Keep for | 10 years | 8 years | 10 years | 10 years | 7 years |
| VAT return | periodic return, grids 00-03, 44-49, credit notes in 48/49 (VAT 64) | Voranmeldung, Kz 81, 86, 35, 41, 43, 48, 21, 45 | CA3, lines 08, 9B, 09, T6, F2, E1, E2, credit memos in B5/F8 (VAT line 21) | TVA_DECM, 701-706, 031, 457, 014, 016, 423, 019 | UVA, KZ 022, 029, 006, 124, 017, 011, 020 |

Shipping follows the goods in all five, divided over the rates in proportion to the goods (Belgium art. 26 WBTW, Germany UStAE 3.10,
France BOI-TVA-BASE-10-20-10, Luxembourg art. 29 LTVA, Austria UStR Rz 347 and 1519). None of them prescribes the key for the
division; the proportional one is the one Germany and Austria describe. VAT is rounded once per rate in all five; Belgium allows it
per document, per line or per rate (KB nr. 8), Germany asks for half up (UStAE 14.5).

**Not checked by the module**: what depends on the legal form (the managing directors of a German GmbH, the share capital of a French
company); the language rules of Belgium (an enterprise with its seat in Flanders invoices in Dutch); e-invoicing (Belgium since
2026, Germany 2027/2028, France 2026/2027; a later module); the new French mentions of the e-invoicing reform (the customer's
SIREN, the delivery address, goods or services, VAT on debits), which an SME must print from 1 September 2027.

Change one in your own YAML, or add a country:

```yaml
SilverShop\Invoicing\CountryProfile:
  profiles:
    NL:
      unit_price_display: net
      ancillary_modifiers:
        'App\Model\PaymentSurchargeModifier': true
    CH:
      extends: generic
      registration_label: 'UID'
      retention_years: 10
```

A label or text can be a lang key, `Namespace\Class.KEY`, so that it follows the language of the document:
`registration_label: 'App\Invoicing.REGISTRATION'` with `App\Invoicing: REGISTRATION: 'Firmennummer'` in your `lang/de.yml`.

Lists are maps of `name: true`, so you turn one off with `name: false`.

## VAT categories

Each line has a VAT category since 1.4, with the codes of the European standard for e-invoices (EN 16931, UNCL5305): `S` taxed,
`Z` zero rate, `E` exempt, `AE` reverse charge, `K` intra-Community supply, `G` export, `O` outside the scope, and `F` the margin
scheme for second-hand goods. Each has the text an invoice needs (article 226(11), (11a) and (14) of Directive 2006/112/EC; article
35a Wet OB), in six languages, under `SilverShop\Invoicing\VatCategory` in the lang files.

The tax class says which (Settings → Shop → Tax): **standard** (a rate; 0% is the zero rate in the EU), **zero rate**, **exempt** (with the
reason that the document prints, and optionally its VATEX code), or **margin scheme** (the document shows no VAT for it, and says
"Margin scheme: second-hand goods"). `silvershop-suite/vat-compliance` decides intra-Community supplies, reverse charge and exports.

**Small business scheme** (KOR in the Netherlands): Settings → Shop → Invoicing → Small business scheme. Documents then show no VAT
and say why. Set the rate of your tax classes to 0% too, so the checkout charges none: the checks before issuing warn while one
has a rate.

A line records its category, exemption code and text, tax country and unit price without VAT when the document is made. A line
from before 1.4 has none of these and is read as before.

**Your own rule**: the VAT of a product line comes from a `SilverShop\Invoicing\Tax\TaxDecider`, replaceable through Injector.
It returns a `TaxDecision` (rate, category, exemption code and text, tax country, whether it is a service).

## Shipping costs and other costs

Shipping costs take the VAT of the goods they come with. With goods at several rates they are divided in proportion to the goods'
amounts without VAT (Belastingdienst, "combinatie van goederen en diensten"). That happens in `DocumentVat`, so the table, the VAT
summary and the reports agree. A credit memo gives each part back with the VAT it had on the invoice.

| `ancillary_vat` | Shipping costs |
| --- | --- |
| `follow_goods` | Divided over the rates of the goods (not over services, such as a download) |
| `highest` | The highest rate of the goods |
| `fixed` | The shipping tax class of `silvershop-suite/vat-compliance`, or `ancillary_fixed_rate` |
| `none` | No VAT (with a shipping tax class of vat-compliance: that one, as before) |

With prices without VAT the document can only show the VAT that was charged. If your tax modifier charged none on shipping, the
shipping keeps no VAT on the document, and the checks before issuing warn.

## Unit price without VAT

An invoice needs the unit price without VAT (article 226(8)). Each line records it, with four decimals. `unit_price_display` says
who sees it: `net_for_business` (the Dutch default) shows it to a business (a customer with a VAT number or a company name) and
the price with VAT to a consumer; `net`, `gross` and `both` are for everybody. The amount column then says "Amount incl. VAT".

## Checks before issuing

Before a document is issued, `SilverShop\Invoicing\Check\DocumentValidator` checks it (replaceable through Injector; an extension
can add its own with `updateDocumentCheck`). The default checks what the country profile asks:

- the legal name, address, VAT number and registration number of the shop; the VAT number in the format of its country when
  `silvershop-suite/vat-compliance` is installed;
- for a business customer, its address;
- for an intra-Community supply or reverse charge, the customer's VAT number;
- for a credit memo of an order that has no invoice here, the number and date of the original invoice.

| Issued | When a check fails |
| --- | --- |
| By hand (Issue invoice) | It stays a draft, with the message. |
| By itself, at a payment, refund or dispatch | It stays a draft, the log says why, and **Reports → Invoices to check** lists it. The payment is never stopped. |

Warnings (the small business scheme with a rate, VAT that doesn't fit the rates) don't stop anything: they are on the draft in the
CMS.

The invoice prints the **legal name** first, and the shop name as "trading as" when it is another name. The registration number
has its country's name ("KVK 12345678").

## Date of supply, and when an invoice is made

An invoice records the **date of supply**: when the order was sent (core's `Dispatched`, recorded when the status becomes Sent),
else when it was paid. It is printed only when it isn't the date of the invoice (article 226(7)). Staff can fill it in on a draft.

`issue_on` says when an invoice is made by itself: `placement` (since 1.7: when the order is placed, also when it isn't paid yet,
such as a bank transfer or a business customer on account), `payment` (as before), `dispatch` (when the order is sent; an order with
nothing to send at the payment), or `manual`. With `placement` a later payment is counted on that invoice; an online payment comes
before the placement and makes the invoice then, so there is still one. Where every invoice prints its date of supply (Germany,
Austria) an order that is neither paid nor sent has no date yet: its invoice comes at the payment or at dispatch, whichever is
first. The setting **Create and issue invoices automatically**
stays the switch for all of it. Shop staff can choose at placement, at payment or at dispatch under **Settings → Shop → Invoicing →
When the invoice is made**; that wins over the profile, and empty follows it.

Since 1.7, when an order that nobody paid for is cancelled (AdminCancelled or MemberCancelled), each of its issued invoices is
cancelled with a reversing credit memo, as the invoice's **Cancel invoice** does, and emailed when invoices are. Only while invoices
are made by themselves. An order with money paid is left to staff: its refund makes the credit memo.
**Reports → Shipped, not yet invoiced** lists the orders that are sent and not fully invoiced, with the last day for the invoice
(Netherlands: the 15th of the month after the supply).

## Tax number

Some countries accept the number at the tax office instead of a VAT number: in Germany an invoice needs the Steuernummer **or**
the USt-IdNr. (§14(4) Nr 2 UStG). Fill it in as **Tax number** in the store profile (`silvershop-suite/store-profile` 1.3), or
under Settings → Shop → Invoicing without it. A document prints it when it is filled in, with the label of the country
("Steuernummer 27/123/45678"); its format is not checked. With `tax_number_instead_of_vat` (Germany) it takes the place of the
required VAT number, also for a Kleinunternehmer. An intra-Community supply or reverse charge still needs the VAT number of the
shop (article 226(3) of the Directive): such a document stays a draft until it is filled in.

## Company details

Company law asks for more on business documents in some countries. With `silvershop-suite/store-profile` 1.3 a shop fills these
in under **Settings → Shop → Store profile → Company details for invoices**, and the documents print the ones that are filled in,
in their foot, with the labels of the country: "Sitz: Berlin · Registergericht: Amtsgericht Berlin-Charlottenburg ·
Geschäftsführer: Erika Mustermann".

| Field | Where the law asks for it |
| --- | --- |
| Legal form | DE, AT, BE, FR, LU (printed only when the legal name doesn't already say it) |
| Registered office | DE (GmbH, AG), AT, BE, LU |
| Register court | DE (Amtsgericht), AT (Firmenbuchgericht), BE (RPR/RPM and the court), FR (the city of the RCS) |
| Managing directors | DE: all managing directors of a GmbH, the board of an AG |
| Share capital | FR (companies); elsewhere only when it is printed at all |
| Bank account | BE: every enterprise (WER art. III.25, since 2023) |

What depends on the legal form is never checked. Belgium's bank account is a warning. Something else, such as the business permit
number in Luxembourg ("Autorisation d'établissement n°"), goes in the document footer text.

## Notes for a business

A country can print texts under the totals of an invoice to a business (`business_notes`) or of a credit memo that shows VAT
(`credit_memo_notes`). France prints the due date, the discount for early payment, the late payment penalties and the fixed 40 euro
for recovery costs (Code de commerce L441-9, L441-10, D441-5). The two settings for them are under Settings → Shop → Invoicing, when
the country has such texts:

- **Late payment interest**: empty prints the rate of the law (France: "taux de la BCE majoré de 10 points", the profile's
  `late_payment_default`).
- **Discount for early payment**: empty prints "néant" (`early_payment_default`).

The due date is the last day to pay (Days to pay), or the date of the invoice when it is paid. Belgium prints on a credit memo with
VAT that the VAT goes back to the State, in so far as it was deducted (KB nr. 4 art. 4 §1, 3°).

## Numbering

Invoices are numbered INV-2026-00001 and credit memos CM-2026-00001, a series per year, without gaps. Since 1.5:

- `number_year_start_month` (on `ShopInvoice` and `ShopCreditMemo`, or in the country profile): the month the year starts, for a
  fiscal year. With 4 an invoice of February 2027 is INV-2026-000nn.
- `number_pattern`: your own form, with `{prefix}`, `{year}`, `{fy}` (2026, or 2026-27 for a fiscal year) and `{number}`, such as
  `'{prefix}{number}/{fy}'`. The series starts again when what is around `{number}` changes.
- One series for both: give credit memos the prefix of the invoices (`number_prefix: 'INV-'`).
- A number that exists already is never given again: the series goes on to the next free number.

None of the five countries asks for more than unique numbers in one or more series; all of them allow a series per year and one of
its own for credit memos. Without these settings the numbers are as before.

## How long to keep documents

Each profile has `retention_years`: NL 7, BE 10, DE 8, FR 10, LU 10, AT 7, the EU default 10. An issued document shows **Keep
until** in the CMS: 31 December of the year of issue plus these years. Under the OSS scheme it is 10 years everywhere. The module
deletes nothing.

## Credit memos for invoices made elsewhere

A credit memo has to name the invoice it corrects (article 219). For an order without an invoice in this module (invoiced elsewhere,
or before the shop had it), a refund makes a draft with the fields **Number of the original invoice** and **Date of the original
invoice**; fill them in and issue it. In code: `CreditMemoService::creditMemoForOrder($order, $payment, $reason, $number, $date)`.
A credit memo prints the number and the date of its invoice, the customer's VAT number and the texts of the VAT categories.

## Your own templates

A copy of `Invoice.ss` or `CreditMemo.ss` from before 1.4 keeps working. For the new parts:

```ss
<%-- Header: the legal name, the trade name, the registration number with its label --%>
<div class="brand">$SiteConfig.InvoiceSellerNameOrDefault</div>
<% if $SiteConfig.InvoiceTradingName %><%t SilverShop\Invoicing\Document.TRADING_AS "trading as {name}" name=$SiteConfig.InvoiceTradingName %><% end_if %>
<% if $SiteConfig.InvoiceRegistrationNumberOrDefault %>$SiteConfig.InvoiceRegistrationLabel $SiteConfig.InvoiceRegistrationNumberOrDefault<% end_if %>

<%-- Invoice: the date of supply --%>
<% if $ShowSupplyDate %>$SupplyDateLabel $SupplyDate.Nice<% end_if %>

<%-- The customer's VAT number (also on a credit memo) --%>
<% if $BuyerVat %><%t SilverShop\Invoicing\Document.VAT "VAT" %> $BuyerVat<% end_if %>

<%-- Credit memo: the invoice it corrects, with its date --%>
<% if $OriginalNumber %>$OriginalNumber<% if $OriginalDate %> &middot; $OriginalDate.Nice<% end_if %><% end_if %>

<%-- The texts of the country (1.5) and the company details in the foot --%>
<% if $CountryNotes %><% loop $CountryNotes %><p>$Text</p><% end_loop %><% end_if %>
<% if $SiteConfig.InvoiceCompanyDetails %>$SiteConfig.InvoiceCompanyDetails<% end_if %>

<%-- The note for intra-Community supply and reverse charge: only when the VAT table doesn't already say it --%>
<% if $ReverseCharge && not $VatTable.ShowsReverseCharge %>$ReverseChargeNote<% end_if %>

<%-- Lines: the unit price without VAT, and the margin scheme --%>
<% if $UnitPriceColumns == 'gross' %>$UnitAmount.Nice<% else %>$UnitNetAmount.Nice<% end_if %>   (inside the loop: $Up.UnitPriceColumns)
<% if $VatNote %>$VatNote<% end_if %>
```

`<% include SilverShop\Invoicing\Includes\VatTable %>` gives the rows per category and the texts without VAT. A copy of
`Includes/VatTable.ss` needs `<% if $HasRows %>` around the table and the `$Notes` loop; a copy of `Includes/DocumentStyle.ss` the
rules for `brand__trading`, `vat-table--texts` and `vat-note`.

## Who can open a document

Staff with access to the CMS; the customer, when logged in; and a guest, for an order of this visit or with the key of the order
(`silvershop-suite/order-confirmation`). Use `$PdfLink` for a link that has that key. A draft is only for staff.

## What a line says

Under the title of a product line are its **details**: size and colour, the contents of a bundle
(`silvershop-suite/product-bundles` 1.2 or newer) and an engraving (`silvershop-suite/personalisation`). The quantity has its
unit for a product sold by measure (`silvershop-suite/decimal-quantity`), with the decimal sign of the shop's prices. None of
those modules is required.

Both are recorded on the line when the document is made, as `Details` (plain text, one detail on each line) and
`QuantityText`. An issued document doesn't follow later changes to the product, and a document from before version 1.3 keeps
the lines it was issued with. To add something of your own, use the `updateSnapshotLine` hook on the line:

```php
public function updateSnapshotLine($source, $order): void
{
    if ($source instanceof OrderItem) {
        $this->getOwner()->Details = trim($this->getOwner()->Details . "\n" . $source->MyDetail);
    }
}
```

In your own copy of `Invoice.ss` or `CreditMemo.ss`, inside `<% loop $ItemLines %>`:

```ss
$Title<% if $Details %><div class="details">$Details</div><% end_if %>
<% if $QuantityText %>$QuantityText<% else %>$Quantity<% end_if %>
```

A copy of `Includes/DocumentStyle.ss` needs the rules for `lines--detailed` and `details` from the module's file.

## What it adds

- **`ShopInvoice`** / **`ShopInvoiceLine`** — immutable, numbered (INV-00001), item + modifier snapshot.
- **`FrozenDocument`** — the recorded page and the kept PDF of an issued document.
- **`ShopCreditMemo`** / **`ShopCreditMemoLine`** — the same for what is taken off an invoice (CM-00001).
- **`PaymentInvoiceExtension`** — on payment capture, issues an invoice for what isn't invoiced yet (idempotent per payment). A
  problem with it is in the log and never stops the payment.
- **`PaymentCreditMemoExtension`** — the same for a refund.
- **`OrderInvoiceExtension`** — the **Invoices** and **Credit memos** tabs on the order, with what they add up to.
- **`InvoicesToCheckReport`** — orders with too much or too little invoiced, and documents that the checks kept a draft.
- **`ShippedNotInvoicedReport`** — orders that are sent and not fully invoiced, with the last day for the invoice.
- **`CountryProfile`** — the rules per country (`_config/profiles.yml`): generic, EU, NL, BE, DE, FR, LU, AT.
- **`Tax\TaxDecider`** / **`Tax\ProductTaxClassDecider`** / **`Tax\TaxDecision`** — the VAT of each line.
- **`Tax\AncillaryCosts`** — the VAT of shipping and other costs.
- **`Check\DocumentValidator`** / **`Check\ProfileDocumentValidator`** — the checks before issuing.
- **`OrderSupplyExtension`** — records the dispatch date, and issues the invoice at dispatch with `issue_on: dispatch`.
- **`OrderPlacementExtension`** — issues the invoice when the order is placed with `issue_on: placement` (1.7).
- **`OrderCancellationExtension`** — cancels the invoices of a cancelled order that isn't paid, with a credit memo (1.7).
- **`InvoiceAdmin`** (`/admin/invoices`) — global, filterable, Order/Customer columns, CSV export, no import.

## Hooks for other modules

Since 1.6, for modules that do something with an issued document, such as
[silvershop-suite/e-invoice](https://github.com/silvershop-suite/silvershop-e-invoice) and
[silvershop-suite/peppol](https://github.com/silvershop-suite/silvershop-peppol):

- `onAfterIssue()` on `ShopInvoice` and `ShopCreditMemo`: after a document is issued, outside the transaction that issues it. A
  problem in an extension is logged and never stops the payment or refund it may be part of.
- `updateDocumentEmail(Email $email)` on the document: change the email of a document before it is sent, such as attach a file.
  A problem is logged and the email still goes.
- `DocumentVat::components($lines)`: what each group of the VAT table is made of (each product after its share of the
  discounts, each cost or its share). An e-invoice needs an amount without VAT for each line, discount and cost that adds up to
  the table.

The older ones: `updateDocumentFromOrder`, `updateSnapshotLine`, `updateDocumentCheck`, `updateDocumentCMSFields`,
`updateDocumentCMSActions`, `updateDocumentsGridField`.

## Ledger integration

When [`silvershop-suite/ledger`](https://github.com/silvershop-suite/silvershop-ledger) is installed, every invoice
and credit memo is **linked to its matching posting entry** (by payment), so the ledger references the
source document and its CMS **Document** column shows the invoice number. A payment for an invoice that was there already is
linked to that one. The link is established
whichever side is created second — the document after the entry (via `InvoiceService` / `CreditMemoService`)
or the entry after the document (via `PostingEntryDocumentExtension`) — and is wired automatically under a
`moduleexists: silvershop-suite/ledger` config guard. Without the ledger module everything is a silent no-op, so
invoicing works standalone.

## Licence

BSD-3-Clause.

## Credits

Built and maintained by **Remy Vaartjes** (<remy@xd.nl>) — part of the **SilverShop-Suite**.
