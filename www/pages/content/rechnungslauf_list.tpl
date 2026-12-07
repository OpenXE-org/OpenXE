<!--
SPDX-FileCopyrightText: 2022 Andreas Palm
SPDX-License-Identifier: LicenseRef-EGPL-3.1
-->
<div id="tabs">
    <ul>
        <li><a href="#tabs-1">Rechnungen</a></li>
        <li><a href="#tabs-2">Aufträge</a></li>
    </ul>
    <div id="tabs-1">
        [MESSAGE]
        [MESSAGE_INVOICES]
        <form method="post" action="#">
            [TAB_INVOICES]
            <fieldset>
                <legend>{|Stapelverarbeitung|}</legend>
                <input type="checkbox" onchange="alleauswaehlen('#rechnungslauf_invoices', this.checked);" />&nbsp;{|alle markieren|}
                <input type="submit" class="btnBlue" name="createInvoices" value="{|ausf&uuml;hren|}" />
            </fieldset>
        </form>
    </div>
    <div id="tabs-2">
        [MESSAGE]
        [MESSAGE_ORDERS]
        <form method="post" action="#">
            [TAB_ORDERS]
            <fieldset>
                <legend>{|Stapelverarbeitung|}</legend>
                <input type="checkbox" onchange="alleauswaehlen('#rechnungslauf_orders', this.checked);" />&nbsp;{|alle markieren|}
                <input type="submit" class="btnBlue" name="createOrders" value="{|ausf&uuml;hren|}" />
            </fieldset>
        </form>
    </div>
</div>

<script>
    function alleauswaehlen(target, checked)
    {
        $(target).find(':checkbox').prop('checked',checked);
    }
</script>
