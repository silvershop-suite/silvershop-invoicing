<%-- Invoice / credit memo email; the PDF is attached.
     Rides core's shared shop-email shell (SilverShop\Includes\OrderEmailHeader / OrderEmailFooter), so it has the
     same header, footer and look as the other shop emails; overriding the shell restyles them all. --%>
<% include SilverShop\Includes\OrderEmailHeader Modifier="document" %>
                        <tr>
                            <th class="silvershop-email__title-cell" scope="col" colspan="2">
                                <% if $SiteConfig.ShopEmailBrand %>$SiteConfig.ShopEmailBrand<% else %><span class="silvershop-email__brand">$SiteConfig.Title</span><% end_if %>
                                <h1 class="silvershop-email__title">$Label $Document.Number</h1>
                            </th>
                        </tr>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography" colspan="2">
                                <p><%t SilverShop\Invoicing\Document.EMAIL_DEAR "Dear {name}," name=$Order.Name %></p>
                                <p><%t SilverShop\Invoicing\Document.EMAIL_INTRO "Please find your {label} {number} attached, for order {ref}." label=$Label number=$Document.Number ref=$Order.Reference %></p>
                                <p><strong><%t SilverShop\Invoicing\Document.TOTAL "Total" %>:</strong> $Document.Total.Nice</p>
                                <% if $Payment.Due %>
                                    <p><strong><%t SilverShop\Invoicing\Document.TO_PAY "To pay" %>:</strong> $Payment.Due.Nice<% if $Payment.PayBy %><br /><%t SilverShop\Invoicing\Document.PAY_BY "Please pay by {date}." date=$Payment.PayBy.Nice %><% end_if %></p>
                                    <% if $SiteConfig.InvoicePaymentText %><p>$SiteConfig.InvoicePaymentTextHTML</p><% end_if %>
                                <% end_if %>
                                <% if $SiteConfig.InvoiceFooterText %>
                                    <p class="silvershop-email__muted" style="font-size:12px;color:#888888;">$SiteConfig.InvoiceFooterTextHTML</p>
                                <% end_if %>
                                <p><%t SilverShop\Invoicing\Document.EMAIL_REGARDS "Kind regards," %><br />$SiteConfig.InvoiceSellerNameOrDefault</p>
                            </td>
                        </tr>
<% include SilverShop\Includes\OrderEmailFooter %>
