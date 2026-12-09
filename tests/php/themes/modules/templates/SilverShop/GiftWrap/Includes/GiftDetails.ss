<%-- Test-only stand-in for the silvershop-suite/gift-wrap include of the same name (not installed in the clean room). --%>
<% if $HasGiftDetails %>
<div class="gift-details">
    <h3 class="gift-details__heading">Gift</h3>
    <% if $GiftTo %><p class="gift-details__to">To: $GiftTo</p><% end_if %>
    <% if $GiftMessage %><div class="gift-details__message">$GiftMessage</div><% end_if %>
</div>
<% end_if %>
