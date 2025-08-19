<?php

use Tygh\Registry;

if (!defined('BOOTSTRAP')) { die('Access denied'); }


function fn_ds_speedex_product_weight($product_id)
{
    $weight = db_get_field('SELECT weight FROM ?:products WHERE product_id = ?i', $product_id);

    if (empty($weight)) {
        return false; 
    }
    return $weight;
}

function fn_ds_speedex_tracking_number($shipment_id)
{
    $tracking_number = db_get_field('SELECT tracking_number FROM ?:shipments WHERE shipment_id = ?i', $shipment_id);

    if (empty($tracking_number)) {
        return false; 
    }

    return $tracking_number;
}

function fn_ds_speedex_speedex_carrier($shipment_id)
{
    $carrier = db_get_field('SELECT carrier FROM ?:shipments WHERE shipment_id = ?i', $shipment_id);

    if (empty($carrier)) {
        return false; 
    }

    return $carrier;
}


function fn_ds_speedex_create_shipment_post($shipment_data, $shipment_id, $order_info)
{
    if (empty($shipment_data['carrier']) || $shipment_data['carrier'] !== 'speedex') {
        return;
    }

    $order_info = fn_get_order_info($shipment_data['order_id']);
    if (empty($order_info)) {
        error_log("SPEEDEX: Could not load order {$shipment_data['order_id']}");
        return;
    }

    $username = trim((string) Registry::get('addons.ds_speedex.username'));
    $password = trim((string) Registry::get('addons.ds_speedex.password'));
    $agreement_id = trim((string) Registry::get('addons.ds_speedex.agreement_id'));
    $customer_id = trim((string) Registry::get('addons.ds_speedex.client_id'));
    $cod_id = trim((string) Registry::get('addons.ds_speedex.cod_id'));
    $is_cod = (int) $order_info['payment_id'] === (int) $cod_id;
    $total_weight = 0;
    $staging_mode = Registry::get('addons.ds_speedex.staging_mode');

    if (!empty($order_info['products'])) {
            foreach ($order_info['products'] as $cart_id => $product) {
                $product_weight = fn_ds_speedex_product_weight($product['product_id']);
                if ($product_weight) {
                    $total_weight += $product_weight * $product['amount']  ;
                } else {
                    $total_weight = 1; // Default weight if not found
                }
            }
    }

    // error_log(sprintf(
    //     "SPEEDEX creds: user='%s' (len=%d, hex=%s) pass='***%s' (len=%d)",
    //     $username, strlen($username), bin2hex($username),
    //     substr(bin2hex($password), -4), strlen($password)
    // ));

    $endpoint = ($staging_mode === 'Y') 
    ? 'https://devspdxws.gr/accesspoint.asmx' 
    : 'https://spdxws.gr/accesspoint.asmx';

    // --- Strict SOAP POST ---
    $post_soap = static function (string $url, string $action, string $xml) {
        $ch = curl_init($url);
        $headers = [
            'Content-Type: text/xml; charset=utf-8',
            'SOAPAction: "' . $action . '"',
        ];
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $xml,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_FAILONERROR    => false,
        ]);
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            $code = curl_errno($ch);
            curl_close($ch);
            throw new \RuntimeException('HTTP error (' . $code . '): ' . $err);
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status >= 400) {
            throw new \RuntimeException("HTTP {$status}: " . $resp);
        }
        return $resp;
    };

    // --- DOM helpers ---
    $dom_load = static function (string $xml): \DOMDocument {
        $dom = new \DOMDocument();
        @$dom->loadXML($xml, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_PARSEHUGE);
        return $dom;
    };
    $xpath_first = static function (\DOMNode $ctx, string $expr): ?\DOMNode {
        $xp = new \DOMXPath($ctx instanceof \DOMDocument ? $ctx : $ctx->ownerDocument);
        return $xp->query($expr, $ctx)->item(0) ?: null;
    };
    $text = static function (?\DOMNode $n): string {
        return $n ? trim($n->textContent) : '';
    };

    // =====================
    // 1) CreateSession
    // =====================
    $create_session_xml = <<<XML
        <?xml version="1.0" encoding="utf-8"?>
        <soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                    xmlns:xsd="http://www.w3.org/2001/XMLSchema"
                    xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
        <soap:Body>
            <CreateSession xmlns="https://spdxws.gr/">
            <username>{$username}</username>
            <password>{$password}</password>
            </CreateSession>
        </soap:Body>
        </soap:Envelope>
        XML;

    try {
        $session_resp = $post_soap($endpoint, 'https://spdxws.gr/CreateSession', $create_session_xml);
    } catch (\Throwable $e) {
        error_log('SPEEDEX CreateSession request failed: ' . $e->getMessage());
        return;
    }

    $session_id = '';
    try {
        $dom = $dom_load($session_resp);
        $body = $xpath_first($dom, '//*[local-name()="Body"]') ?: $dom;
        $resp = $xpath_first($body, './/*[local-name()="CreateSessionResponse"]');
        $session_id  = $text($xpath_first($resp, './/*[local-name()="sessionId"]'));
        $return_code = $text($xpath_first($resp, './/*[local-name()="returnCode"]'));
        $return_msg  = $text($xpath_first($resp, './/*[local-name()="returnMessage"]'));
        //error_log("SPEEDEX CreateSession: code={$return_code} msg={$return_msg}");
    } catch (\Throwable $e) {
        error_log('SPEEDEX CreateSession parse error: ' . $e->getMessage());
        error_log('SPEEDEX CreateSession raw: ' . $session_resp);
        return;
    }

    if (!$session_id) {
        error_log('SPEEDEX: sessionId not found in CreateSession response: ' . $session_resp);
        return;
    }
 
    // =====================
    // 2) CreateBOL
    // =====================
    $comments1        = $order_info['notes']; 
    $rcv_name         = trim(($order_info['firstname'] ?? '') . ' ' . ($order_info['lastname'] ?? ''));
    $rcv_addr1        = $order_info['b_address'] ?? $order_info['s_address'] ;
    $rcv_zip          = str_pad(str_replace(' ', '', ($order_info['b_zipcode'] ?? $order_info['s_zipcode'])), 5, '0', STR_PAD_LEFT);
    $rcv_country      = 'GR';
    $rcv_tel          = $order_info['phone'] ?? '+306900000000';
    $items            = 1;
    $paycode_flag     = $is_cod ? 2 : 1; // 1=prepaid, 2=cod
    $cod_amount       = $is_cod ? number_format($order_info['total'], 2, '.', '') : 0.00;
    $pod_descr        = 'M';
    $sat_delivery     = 0;
    $security_value   = 0;

    //error_log('paycode_flag:' . $paycode_flag) ;
    
    $voucher_weight   = $total_weight;

    $create_bol_xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
               xmlns:xsd="http://www.w3.org/2001/XMLSchema"
               xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <CreateBOL xmlns="https://spdxws.gr/">
      <sessionID>{$session_id}</sessionID>
      <inListPod>
        <BOL>
          <_cust_Flag>0</_cust_Flag>
          <BranchBankCode></BranchBankCode>
          <Comments_2853_1>{$comments1}</Comments_2853_1>
          <Comments_2853_2></Comments_2853_2>
          <Comments_2853_3></Comments_2853_3>
          <Items>{$items}</Items>
          <PayCode_Flag>{$paycode_flag}</PayCode_Flag>
          <Pod_Amount_Cash>{$cod_amount}</Pod_Amount_Cash>
          <Pod_Amount_Description>{$pod_descr}</Pod_Amount_Description>
          <RCV_Addr1>{$rcv_addr1}</RCV_Addr1>
          <RCV_Country>{$rcv_country}</RCV_Country>
          <RCV_Name>{$rcv_name}</RCV_Name>
          <RCV_Tel1>{$rcv_tel}</RCV_Tel1>
          <RCV_Zip_Code>{$rcv_zip}</RCV_Zip_Code>
          <Saturday_Delivery>{$sat_delivery}</Saturday_Delivery>
          <Security_Value>{$security_value}</Security_Value>
          <Snd_agreement_id>{$agreement_id}</Snd_agreement_id>
          <SND_Customer_Id>{$customer_id}</SND_Customer_Id>
          <Time_Limit></Time_Limit>
          <Voucher_Weight>{$voucher_weight}</Voucher_Weight>
        </BOL>
      </inListPod>
      <tableFlag>0</tableFlag>
    </CreateBOL>
  </soap:Body>
</soap:Envelope>
XML;

    try {
        $bol_resp = $post_soap($endpoint, 'https://spdxws.gr/CreateBOL', $create_bol_xml);
        //error_log('SPEEDEX CreateBOL raw response: ' . $bol_resp);
    } catch (\Throwable $e) {
        error_log('SPEEDEX CreateBOL request failed: ' . $e->getMessage());
        return;
    }

    // =====================
    // 3) Parse voucher_code & save to shipment
    // =====================
    try {
        $dom = $dom_load($bol_resp);
        $body = $xpath_first($dom, '//*[local-name()="Body"]') ?: $dom;
        $resp = $xpath_first($body, './/*[local-name()="CreateBOLResponse"]');
        $tracking_number = $text($xpath_first($resp, './/*[local-name()="voucher_code"]'));

        if ($tracking_number) {
            $real_shipment_id = db_get_field(
                'SELECT s.shipment_id FROM ?:shipments AS s
                 INNER JOIN ?:shipment_items AS si ON si.shipment_id = s.shipment_id
                 WHERE si.order_id = ?i
                 ORDER BY s.shipment_id DESC',
                $shipment_data['order_id']
            );

            if (!empty($real_shipment_id)) {
                db_query(
                    'UPDATE ?:shipments SET tracking_number = ?s WHERE shipment_id = ?i',
                    $tracking_number, $real_shipment_id
                );
                //error_log("Tracking number {$tracking_number} saved to shipment {$real_shipment_id}");
            } else {
                error_log("ERROR: Could not find shipment linked to order_id {$shipment_data['order_id']}");
            }
        } else {
            error_log('WARNING: No voucher_code found in CreateBOL response.');
        }
    } catch (\Throwable $e) {
        error_log('SPEEDEX voucher_code parse error: ' . $e->getMessage());
    }
}

