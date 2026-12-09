<%-- The delivery or pick-up moment chosen in the checkout (silvershop-suite/delivery-scheduling): the date and time
     window, or "as soon as possible". Order scope. Renders nothing without that module or a chosen window. --%>
<% if $ConfirmationDeliveryWindow %>
    <p class="order-confirmation__window">
        <% if $ConfirmationIsPickup %><%t SilverShop\OrderConfirmation.ChosenPickupTime 'Chosen pick-up time' %><% else %><%t SilverShop\OrderConfirmation.ChosenDeliveryTime 'Chosen delivery time' %><% end_if %>:
        <strong>$ConfirmationDeliveryWindow</strong>
    </p>
<% end_if %>
