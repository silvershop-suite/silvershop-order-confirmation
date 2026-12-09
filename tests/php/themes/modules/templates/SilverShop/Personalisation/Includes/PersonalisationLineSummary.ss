<%-- Test-only stand-in for the silvershop-suite/personalisation include of the same name (not installed in the clean
     room). --%>
<% if $IsPersonalised %>
    <dl class="personalisation-summary">
        <% loop $PersonalisationSummary %>
            <div class="personalisation-summary__row">
                <dt class="personalisation-summary__label">$Label</dt>
                <dd class="personalisation-summary__value">$Value</dd>
            </div>
        <% end_loop %>
    </dl>
<% end_if %>
