<%-- The gift options chosen in the checkout (silvershop-suite/gift-wrap): wrapping, To / From and the message, shown
     through that module's own GiftDetails include (an h3 "Gift" block). Order scope. Renders nothing without that
     module or a gift. --%>
<% if $ConfirmationHasGift %>
    <div class="order-confirmation__gift">
        <% include SilverShop\GiftWrap\Includes\GiftDetails %>
    </div>
<% end_if %>
