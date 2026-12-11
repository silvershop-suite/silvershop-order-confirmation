<%t SilverShop\OrderConfirmation.PaymentReceivedTitle "We have received your payment" %>

<%t SilverShop\OrderConfirmation.PaymentReceivedText "Thank you. The order is paid." %>

<%t SilverShop\OrderConfirmation.OrderReference "Order reference" %>: $Order.Reference
<%t SilverShop\OrderConfirmation.PaymentReceivedAmount "Paid" %>: $Order.GrandTotal.Nice
<% if $OrderLink %>
<%t SilverShop\OrderConfirmation.PaymentReceivedLink "View the order" %>: $OrderLink
<% end_if %>
