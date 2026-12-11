<%-- Sent when the money arrives for an order that was confirmed as still to pay. Uses core's shared email header and footer, so it
     looks like the other emails of the shop. --%>
<% include SilverShop\Includes\OrderEmailHeader Modifier="payment-received" %>
                        <tr>
                            <th class="silvershop-email__title-cell" scope="col" colspan="2">
                                <% if $SiteConfig.ShopEmailBrand %>$SiteConfig.ShopEmailBrand<% else %><span class="silvershop-email__brand">$SiteConfig.Title</span><% end_if %>
                                <h1 class="silvershop-email__title"><%t SilverShop\OrderConfirmation.PaymentReceivedTitle "We have received your payment" %></h1>
                            </th>
                        </tr>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography" colspan="2">
                                <p><%t SilverShop\OrderConfirmation.PaymentReceivedText "Thank you. The order is paid." %></p>
                                <p><%t SilverShop\OrderConfirmation.OrderReference "Order reference" %>: <strong>$Order.Reference</strong><br>
                                    <%t SilverShop\OrderConfirmation.PaymentReceivedAmount "Paid" %>: <strong>$Order.GrandTotal.Nice</strong></p>
                                <% if $OrderLink %><p><a href="$OrderLink"><%t SilverShop\OrderConfirmation.PaymentReceivedLink "View the order" %></a></p><% end_if %>
                            </td>
                        </tr>
<% include SilverShop\Includes\OrderEmailFooter %>
