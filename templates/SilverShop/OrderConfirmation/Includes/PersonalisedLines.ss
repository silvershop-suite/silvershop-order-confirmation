<%-- What the customer had personalised per order line (silvershop-suite/personalisation), e.g. an engraving, shown
     through that module's own line summary include. Order scope; sits under the order lines, so its heading is an
     h3. Renders nothing without that module or a personalised line. --%>
<% if $ConfirmationPersonalisedLines %>
    <div class="order-confirmation__personalisation">
        <h3><%t SilverShop\OrderConfirmation.Personalisation 'Personalisation' %></h3>
        <ul class="order-confirmation__personalised-lines">
            <% loop $ConfirmationPersonalisedLines %>
                <li class="order-confirmation__personalised-line">
                    <span class="order-confirmation__personalised-title">$TableTitle<% if $SubTitle %> ($SubTitle)<% end_if %></span>
                    <% include SilverShop\Personalisation\Includes\PersonalisationLineSummary %>
                </li>
            <% end_loop %>
        </ul>
    </div>
<% end_if %>
