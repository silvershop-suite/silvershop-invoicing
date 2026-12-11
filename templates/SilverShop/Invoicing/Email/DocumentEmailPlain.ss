<% if $SiteConfig.StoreProfileName %>$SiteConfig.StoreProfileName<% else %>$SiteConfig.Title<% end_if %>

$Label $Document.Number

<%t SilverShop\Invoicing\Document.EMAIL_DEAR "Dear {name}," name=$Order.Name %>

<%t SilverShop\Invoicing\Document.EMAIL_INTRO "Please find your {label} {number} attached, for order {ref}." label=$Label number=$Document.Number ref=$Order.Reference %>

<%t SilverShop\Invoicing\Document.TOTAL "Total" %>: $Document.Total.Nice
<% if $Payment.Due %>
<%t SilverShop\Invoicing\Document.TO_PAY "To pay" %>: $Payment.Due.Nice
<% if $Payment.PayBy %><%t SilverShop\Invoicing\Document.PAY_BY "Please pay by {date}." date=$Payment.PayBy.Nice %>
<% end_if %>$SiteConfig.InvoicePaymentText
<% end_if %>
<%t SilverShop\Invoicing\Document.EMAIL_REGARDS "Kind regards," %>
$SiteConfig.InvoiceSellerNameOrDefault
