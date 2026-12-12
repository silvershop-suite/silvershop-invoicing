<%-- Default credit-memo document. Override at the same path in your app or theme.
     Table-based layout so it renders identically in the browser and in dompdf (PDF). --%>
<!DOCTYPE html>
<html lang="$DocumentLang">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><%t SilverShop\Invoicing\Document.CREDITMEMO_TITLE "Credit Memo" %> $Number</title>
    <% if not $IsFromBefore13 %><meta name="silvershop-page-label" content="<%t SilverShop\Invoicing\Document.CREDITMEMO_TITLE "Credit Memo" %> $Number" /><% end_if %>
    <% include SilverShop\Invoicing\Includes\DocumentStyle %>
</head>
<body>
<div class="doc<% if not $IsFromBefore13 %> doc--all-letters<% end_if %>">
    <% if not $IsIssued %><div class="draft-banner"><%t SilverShop\Invoicing\Document.DRAFT_BANNER "DRAFT — not yet issued. This is a preview and has no number." %></div><% end_if %>
    <table class="head">
        <tr>
            <td>
                $SiteConfig.InvoiceLogoImageTag
                <div class="brand">$SiteConfig.InvoiceSellerNameOrDefault</div>
                <% if $SiteConfig.InvoiceTradingName %><p class="brand__trading"><%t SilverShop\Invoicing\Document.TRADING_AS "trading as {name}" name=$SiteConfig.InvoiceTradingName %></p><% end_if %>
                <% if $SiteConfig.InvoiceSellerAddressHTML %><p class="brand__addr">$SiteConfig.InvoiceSellerAddressHTML</p><% end_if %>
                <% if $SiteConfig.InvoiceVatNumberOrDefault %><p class="brand__meta"><%t SilverShop\Invoicing\Document.VAT "VAT" %> $SiteConfig.InvoiceVatNumberOrDefault</p><% end_if %>
                <% if $SiteConfig.InvoiceTaxNumberOrDefault %><p class="brand__meta">$SiteConfig.InvoiceTaxNumberLabel $SiteConfig.InvoiceTaxNumberOrDefault</p><% end_if %>
                <% if $SiteConfig.InvoiceRegistrationNumberOrDefault %><p class="brand__meta">$SiteConfig.InvoiceRegistrationLabel $SiteConfig.InvoiceRegistrationNumberOrDefault</p><% end_if %>
            </td>
            <td class="head__right">
                <div class="doc__title<% if $HasLongTitle %> doc__title--long<% end_if %>"><%t SilverShop\Invoicing\Document.CREDITMEMO_TITLE "Credit Memo" %></div>
                <p class="doc__ref"><% if $IsIssued %>$Number &middot; $Issued.Nice<% else %><%t SilverShop\Invoicing\Document.DRAFT "Draft" %><% end_if %></p>
                <p class="doc__ref"><%t SilverShop\Invoicing\Document.ORDER "Order" %> $Order.Reference</p>
                <% if $IsIssued %><span class="badge badge--refund">$PrintedPayment.Label</span><% else %><span class="badge badge--draft"><%t SilverShop\Invoicing\Document.DRAFT "Draft" %></span><% end_if %>
            </td>
        </tr>
    </table>

    <table class="parties">
        <tr>
            <td>
                <p class="party__label"><%t SilverShop\Invoicing\Document.CREDITED_TO "Credited to" %></p>
                <p class="party__body"><% if $Order.BillingAddress %>$Order.BillingAddress<br /><% else %>$Order.Name<br /><% end_if %>$Order.LatestEmail<% if $BuyerVat %><br /><%t SilverShop\Invoicing\Document.VAT "VAT" %> $BuyerVat<% end_if %></p>
            </td>
            <td>
                <% if $OriginalNumber %><p class="party__label"><%t SilverShop\Invoicing\Document.AGAINST_INVOICE "Against invoice" %></p><p class="party__body">$OriginalNumber<% if $OriginalDate %> &middot; $OriginalDate.Nice<% end_if %></p><% end_if %>
                <% if $Reason %><p class="party__note">$Reason</p><% end_if %>
            </td>
        </tr>
    </table>

    <table class="lines<% if $HasLineTexts %> lines--detailed<% end_if %><% if $UnitPriceColumns == 'both' %> lines--both<% end_if %>">
        <thead>
            <tr>
                <th class="desc"><%t SilverShop\Invoicing\Document.DESCRIPTION "Description" %></th>
                <th class="num"><%t SilverShop\Invoicing\Document.QTY "Qty" %></th>
                <% if $UnitPriceColumns == 'gross' %>
                    <th class="num"><%t SilverShop\Invoicing\Document.UNIT "Unit" %></th>
                <% else %>
                    <th class="num"><%t SilverShop\Invoicing\Document.UNIT_NET "Unit excl. VAT" %></th>
                    <% if $UnitPriceColumns == 'both' %><th class="num"><%t SilverShop\Invoicing\Document.UNIT_GROSS "Unit incl. VAT" %></th><% end_if %>
                <% end_if %>
                <th class="num"><% if $UnitPriceColumns != 'gross' && $PricesIncludeVat %><%t SilverShop\Invoicing\Document.AMOUNT_GROSS "Amount incl. VAT" %><% else %><%t SilverShop\Invoicing\Document.AMOUNT "Amount" %><% end_if %></th>
            </tr>
        </thead>
        <tbody>
            <% loop $ItemLines %>
                <tr>
                    <td class="desc">$Title<% if $Details %><div class="details">$Details</div><% end_if %><% if $VatNote %><div class="details vat-note">$VatNote</div><% end_if %><% if $SKU %><span class="sku"><%t SilverShop\Invoicing\Document.SKU "SKU" %> $SKU</span><% end_if %></td>
                    <td class="num"><% if $QuantityText %>$QuantityText<% else %>$Quantity<% end_if %></td>
                    <% if $Up.UnitPriceColumns == 'gross' %>
                        <td class="num">$UnitAmount.Nice</td>
                    <% else %>
                        <td class="num">$UnitNetAmount.Nice</td>
                        <% if $Up.UnitPriceColumns == 'both' %><td class="num">$UnitAmount.Nice</td><% end_if %>
                    <% end_if %>
                    <td class="num">$Amount.Nice</td>
                </tr>
            <% end_loop %>
        </tbody>
    </table>

    <table class="totals-wrap">
        <tr>
            <td class="totals-spacer"></td>
            <td class="totals-cell">
                <table class="totals">
                    <tr><td><%t SilverShop\Invoicing\Document.SUBTOTAL "Subtotal" %></td><td class="num">$Subtotal.Nice</td></tr>
                    <% loop $ModifierLines %>
                        <tr><td>$Title</td><td class="num">$Amount.Nice</td></tr>
                    <% end_loop %>
                    <tr class="grand"><td>$PrintedPayment.Label</td><td class="num">$Total.Nice</td></tr>
                    <% if not $VatTable %><% loop $TaxLines %>
                        <tr class="tax-memo"><td><%t SilverShop\Invoicing\Document.INCLUDES "Includes {title}" title=$Title %></td><td class="num">$Amount.Nice</td></tr>
                    <% end_loop %><% end_if %>
                </table>
            </td>
        </tr>
    </table>

    <% include SilverShop\Invoicing\Includes\VatTable %>

    <%-- The legal note when the VAT table doesn't already say that the customer pays the VAT. --%>
    <% if not $IsFromBefore13 && not $VatTable.ShowsReverseCharge %><% if $ReverseChargeNote %><div class="doc__note doc__note--reverse-charge">$ReverseChargeNote</div><% else_if $Invoice.ReverseCharge %><div class="doc__note doc__note--reverse-charge">$Invoice.ReverseChargeNote</div><% end_if %><% end_if %>

    <%-- What the rules of the shop's country ask for here, such as payment terms for a business (France), since 1.5. --%>
    <% if $CountryNotes %><div class="doc__note doc__note--country"><% loop $CountryNotes %><p>$Text</p><% end_loop %></div><% end_if %>

    <% if $CustomerNote %><div class="doc__note">$CustomerNote</div><% end_if %>

    <table class="foot">
        <tr>
            <td><% if $SiteConfig.InvoiceFooterText %>$SiteConfig.InvoiceFooterTextHTML<% else %><%t SilverShop\Invoicing\Document.CM_FOOTER "Credit memo for order {ref}." ref=$Order.Reference %><% end_if %></td>
            <td class="foot__right"><% if $PrintedPayment.Via %><%t SilverShop\Invoicing\Document.REFUNDED_VIA "Refunded via {gateway}" gateway=$PrintedPayment.Via %><% end_if %></td>
        </tr>
        <%-- The company details of the store profile that the law asks for, since 1.5. --%>
        <% if $SiteConfig.InvoiceCompanyDetails %><tr><td colspan="2" class="foot__company">$SiteConfig.InvoiceCompanyDetails</td></tr><% end_if %>
    </table>
</div>
</body>
</html>
