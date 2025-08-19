 {if fn_ds_speedex_speedex_carrier($shipment.shipment_id)  === "speedex"}
        {assign var="label_url" value=fn_url("ds_speedex.get_label?shipment_id=`$shipment.shipment_id`", "A")}
        {assign var="cancel_url" value=fn_url("ds_speedex.cancel_shipment?shipment_id=`$shipment.shipment_id`", "A")}
        <li>
            <a href="{$label_url}" target="_blank">{__("speedex_print_label")}</a>
        </li>
    
        <li>
            <a href="{$cancel_url}" class="cm-confirm" data-ca-confirm-text="{__("text_are_you_sure_to_cancel_speedex")}">
                {__("speedex_cancel_shipment")}
            </a>
        </li>
    {/if}