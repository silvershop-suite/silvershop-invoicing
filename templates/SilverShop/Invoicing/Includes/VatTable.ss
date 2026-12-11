<%-- Under the totals of an invoice or credit memo: for each VAT rate the amount without VAT and the VAT, and the totals.
     Empty for a document without VAT, and for one from before version 1.3 (it keeps the page it was issued with).
     Your own copy of Invoice.ss or CreditMemo.ss includes it under the totals: include SilverShop\Invoicing\Includes\VatTable. --%>
<% if $VatTable %><% with $VatTable %>
    <table class="totals-wrap vat-table-wrap">
        <tr>
            <td class="totals-spacer"></td>
            <td class="totals-cell">
                <table class="vat-table">
                    <thead>
                        <tr>
                            <th><%t SilverShop\Invoicing\VatTable.RATE "VAT rate" %></th>
                            <th class="num"><%t SilverShop\Invoicing\VatTable.NET "Excl. VAT" %></th>
                            <th class="num"><%t SilverShop\Invoicing\VatTable.VAT "VAT" %></th>
                        </tr>
                    </thead>
                    <tbody>
                        <% loop $Rows %>
                            <tr<% if $IsLast %> class="vat-table__last"<% end_if %>>
                                <td>$Rate<% if $Note %> <span class="vat-table__note">$Note</span><% end_if %></td>
                                <td class="num">$Net.Nice</td>
                                <td class="num">$Vat.Nice</td>
                            </tr>
                        <% end_loop %>
                        <tr class="vat-table__total">
                            <td><%t SilverShop\Invoicing\VatTable.TOTAL "Total" %></td>
                            <td class="num">$Net.Nice</td>
                            <td class="num">$Vat.Nice</td>
                        </tr>
                    </tbody>
                </table>
            </td>
        </tr>
    </table>
<% end_with %><% end_if %>
