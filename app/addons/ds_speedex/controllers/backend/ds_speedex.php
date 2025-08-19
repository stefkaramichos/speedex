<?php

use Tygh\Registry;

if (!defined('BOOTSTRAP')) { die('Access denied'); }

if ($mode == 'get_label') {

    $shipment_id = isset($_REQUEST['shipment_id']) ? intval($_REQUEST['shipment_id']) : 0;

    if ($shipment_id) {
        $tracking_number = fn_ds_speedex_tracking_number($shipment_id);

        if (!$tracking_number) {
            return [CONTROLLER_STATUS_NO_PAGE];
        }

        // Credentials
        $username = trim((string) Registry::get('addons.ds_speedex.username'));
        $password = trim((string) Registry::get('addons.ds_speedex.password'));
        $staging_mode = Registry::get('addons.ds_speedex.staging_mode');

        $endpoint = ($staging_mode === 'Y') 
        ? 'https://devspdxws.gr/accesspoint.asmx' 
        : 'https://spdxws.gr/accesspoint.asmx';

        // SOAP post helper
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

        // DOM helpers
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

        // 1) CreateSession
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
            fn_set_notification('E', __('error'), 'SPEEDEX CreateSession request failed: ' . $e->getMessage());
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        $session_id = '';
        try {
            $dom = $dom_load($session_resp);
            $body = $xpath_first($dom, '//*[local-name()="Body"]') ?: $dom;
            $resp = $xpath_first($body, './/*[local-name()="CreateSessionResponse"]');
            $session_id  = $text($xpath_first($resp, './/*[local-name()="sessionId"]'));
            $return_code = $text($xpath_first($resp, './/*[local-name()="returnCode"]'));
            $return_msg  = $text($xpath_first($resp, './/*[local-name()="returnMessage"]'));
            error_log("SPEEDEX GetLabel CreateSession: code={$return_code} msg={$return_msg}");
        } catch (\Throwable $e) {
            fn_set_notification('E', __('error'), 'SPEEDEX CreateSession parse error: ' . $e->getMessage());
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        if (!$session_id) {
            fn_set_notification('E', __('error'), __('Unable to obtain session ID from Speedex.'));
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        // 2) GetBOLPdf
        $get_bol_pdf_xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
               xmlns:xsd="http://www.w3.org/2001/XMLSchema"
               xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <GetBOLPdf xmlns="https://spdxws.gr/">
      <paperType>3</paperType>
      <perVoucher>false</perVoucher>
      <sessionID>{$session_id}</sessionID>
      <voucherIDs>
        <string>{$tracking_number}</string>
      </voucherIDs>
    </GetBOLPdf>
  </soap:Body>
</soap:Envelope>
XML;

        try {
            $pdf_resp = $post_soap($endpoint, 'https://spdxws.gr/GetBOLPdf', $get_bol_pdf_xml);
        } catch (\Throwable $e) {
            fn_set_notification('E', __('error'), 'SPEEDEX GetBOLPdf request failed: ' . $e->getMessage());
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        // 3) Extract PDF from response
        try {
            $dom = $dom_load($pdf_resp);
            $body = $xpath_first($dom, '//*[local-name()="Body"]') ?: $dom;
            $resp = $xpath_first($body, './/*[local-name()="GetBOLPdfResponse"]');
            $base64_pdf = $text($xpath_first($resp, './/*[local-name()="GetBOLPdfResult"]'));

            if ($base64_pdf) {
                $pdf_data = base64_decode($base64_pdf);
                header('Content-Type: application/pdf');
                header('Content-Disposition: inline; filename="speedex_label_' . $tracking_number . '.pdf"');
                header('Content-Length: ' . strlen($pdf_data));
                echo $pdf_data;
                exit;
            } else {
                fn_set_notification('E', __('error'), __('No PDF data received from Speedex.'));
            }
        } catch (\Throwable $e) {
            fn_set_notification('E', __('error'), 'SPEEDEX GetBOLPdf parse error: ' . $e->getMessage());
        }

        return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
    }
}
 


if ($mode == 'cancel_shipment') {
    $shipment_id = isset($_REQUEST['shipment_id']) ? intval($_REQUEST['shipment_id']) : 0;

    $order_id = isset($_REQUEST['order_id']) ? intval($_REQUEST['order_id']) : 0;

    if ($shipment_id) {
        $tracking_number = fn_ds_speedex_tracking_number($shipment_id);

        if (!$tracking_number) {
            fn_set_notification('E', __('error'), __('Tracking number not found for this shipment.'));
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        // Credentials
        $username = trim((string) Registry::get('addons.ds_speedex.username'));
        $password = trim((string) Registry::get('addons.ds_speedex.password'));
        $staging_mode = Registry::get('addons.ds_speedex.staging_mode');

        $endpoint = ($staging_mode === 'Y') 
        ? 'https://devspdxws.gr/accesspoint.asmx' 
        : 'https://spdxws.gr/accesspoint.asmx';

        // SOAP post helper (reusing your existing)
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

        // DOM helpers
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

        // 1) CreateSession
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
            fn_set_notification('E', __('error'), 'SPEEDEX CreateSession request failed: ' . $e->getMessage());
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        $session_id = '';
        try {
            $dom = $dom_load($session_resp);
            $resp = $xpath_first($dom, '//*[local-name()="CreateSessionResponse"]');
            $session_id  = $text($xpath_first($resp, './/*[local-name()="sessionId"]'));
            $return_code = $text($xpath_first($resp, './/*[local-name()="returnCode"]'));
            $return_msg  = $text($xpath_first($resp, './/*[local-name()="returnMessage"]'));
            error_log("SPEEDEX CancelShipment CreateSession: code={$return_code} msg={$return_msg}");
        } catch (\Throwable $e) {
            fn_set_notification('E', __('error'), 'SPEEDEX CreateSession parse error: ' . $e->getMessage());
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        if (!$session_id) {
            fn_set_notification('E', __('error'), __('Unable to obtain session ID from Speedex.'));
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        // 2) CancelBOL request
        $cancel_bol_xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
               xmlns:xsd="http://www.w3.org/2001/XMLSchema"
               xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <CancelBOL xmlns="https://spdxws.gr/">
      <sessionID>{$session_id}</sessionID>
      <voucherID>{$tracking_number}</voucherID>
    </CancelBOL>
  </soap:Body>
</soap:Envelope>
XML;

        try {
            $cancel_resp = $post_soap($endpoint, 'https://spdxws.gr/CancelBOL', $cancel_bol_xml);
        } catch (\Throwable $e) {
            fn_set_notification('E', __('error'), 'SPEEDEX CancelBOL request failed: ' . $e->getMessage());
            return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage'];
        }

        try {
            $dom = $dom_load($cancel_resp);
            $resp = $xpath_first($dom, '//*[local-name()="CancelBOLResponse"]');
            $return_code = $text($xpath_first($resp, './/*[local-name()="returnCode"]'));
            $return_msg  = $text($xpath_first($resp, './/*[local-name()="returnMessage"]'));

            if ($return_code === '1') {
                fn_set_notification('N', __('notice'), __('Shipment successfully canceled in Speedex.'));
                fn_delete_shipments([$shipment_id]);
            } else {
                fn_set_notification('E', __('error'), "SPEEDEX cancel failed: [{$return_code}] {$return_msg}");
            }
        } catch (\Throwable $e) {
            fn_set_notification('E', __('error'), 'SPEEDEX CancelBOL parse error: ' . $e->getMessage());
        }

        return [CONTROLLER_STATUS_REDIRECT, 'shipments.manage&order_id=' . $order_id];
    }
}
 