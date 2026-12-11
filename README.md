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
leaves them, because invoices have to be kept (in the Netherlands 7 years). The module doesn't delete them after that time.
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

An invoice for the whole order at the first payment means that the VAT on all of it belongs in the tax return of that period. A
shop that takes large deposits for something it delivers much later may want an invoice for each part. This module doesn't make
those: ask your bookkeeper, and turn the automatic invoice off if needed.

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
| Refund of an order without an invoice in this module | As above, with the lines of the order. |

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
| Shipping costs | In the row of their rate (`silvershop-suite/vat-compliance`, shipping tax class). Without a rate: "No VAT". |
| A discount | Divided over the products in proportion to their price, as core's FlatTax does. |
| A part of an order, a credit memo for products or for an amount | Its own table, from its own lines. |
| Reverse charge (`silvershop-suite/vat-compliance`) | Each rate with its amount without VAT, "VAT reverse-charged" (the text of vat-compliance) and no VAT. |
| Nothing with a rate, and no reverse charge | No table. |

Amounts without a rate are "No VAT". If they are exempt, give that row the reason in your own lang file, for example
`SilverShop\Invoicing\VatTable.NONE: 'Exempt from VAT (article 132 of Directive 2006/112/EC)'`.

**Rounding.** The VAT of a rate is rounded once, on everything of that rate on the document, and the amount without VAT is what is
left. With prices without VAT the VAT of the tax modifier is divided over the rates instead, and the cents that are left go to the
rates that lost most by the rounding. So each column adds up, and the table is the total of the document, to the cent. Line by
line it can be a cent more or less: three lines of 0.03 with 21% have 0.01 VAT each, together 0.02.

The VAT in the table is the VAT summary of the document (its lines "VAT 21%"), which the VAT reports count
(`silvershop-suite/vat-compliance`, VAT by rate). The last credit memo of an invoice gets the VAT that is left of each rate, so
an invoice and its credit memos are the same amounts.

**An issued document doesn't change**: it keeps the page that was recorded. One from before this version has no table.

In your own copy of `Invoice.ss` or `CreditMemo.ss`, under the totals:

```ss
<% include SilverShop\Invoicing\Includes\VatTable %>
```

The VAT is in the table then, so the `<% loop $TaxLines %>` with "Includes" can go (the module's templates keep it for documents
without a table: `<% if not $VatTable %>`). A copy of `Includes/DocumentStyle.ss` needs the rules for `vat-table` from the
module's file. For no table at all, put an empty `Includes/VatTable.ss` in your theme.

In your own code: `$document->VatTable()` (`Rows` with `Rate`, `Note`, `Net` and `Vat`, and `Net`, `Vat`, `IsReverseCharge`), or
`DocumentVat::table($lines)`.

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
- **`InvoicesToCheckReport`** — orders with too much or too little invoiced.
- **`InvoiceAdmin`** (`/admin/invoices`) — global, filterable, Order/Customer columns, CSV export, no import.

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
