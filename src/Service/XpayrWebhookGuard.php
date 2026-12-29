<?php
namespace XPayrPlugin\Service;
/**
 * XPayr webhook guard (shared by every XPayr store plugin).
 *
 * A valid HMAC signature only proves that XPayr sent the event. It does not prove that the
 * event belongs to the order named in its metadata, that the amount matches, or that it is
 * a live payment. This class binds an event to one order by asking the XPayr API for the
 * session and comparing what the API says with what the store expects.
 *
 * Rules for "payment.completed" (all must hold):
 *  1. The API (queried with the store's own secret key) knows the session and reports it
 *     completed or confirmed.
 *  2. The session's metadata names this order.
 *  3. A store that uses a live key only accepts live sessions.
 *  4. Currency matches and the session amount covers the order total.
 *  5. If the store saved a session id for the order, the event must be that session
 *     (or a coupon session derived from it).
 */
class XpayrWebhookGuard
{
    const VERSION = '2026.12.29';

    /** @return bool */
    public static function verifySignature($raw, $header, $secret)
    {
        $secret = trim((string) $secret);
        $header = trim((string) $header);
        if ($secret === '' || $header === '') {
            return false;
        }
        if (stripos($header, 'sha256=') === 0) {
            $header = substr($header, 7);
        }
        return hash_equals(hash_hmac('sha256', (string) $raw, $secret), strtolower($header));
    }

    /**
     * Normalises an XPayr event. Returns null when the body is not a usable event.
     * @return array|null
     */
    public static function parseEvent($raw)
    {
        $p = json_decode((string) $raw, true);
        if (!is_array($p)) {
            return null;
        }
        $data = (isset($p['data']) && is_array($p['data'])) ? $p['data'] : array();
        $type = strtolower(trim((string) (isset($p['type']) ? $p['type'] : (isset($p['event']) ? $p['event'] : ''))));
        $session = '';
        foreach (array(isset($data['session_id']) ? $data['session_id'] : null, isset($p['session_id']) ? $p['session_id'] : null, isset($data['id']) ? $data['id'] : null) as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                $session = trim($candidate);
                break;
            }
        }
        $meta = array();
        if (isset($data['metadata']) && is_array($data['metadata'])) {
            $meta = $data['metadata'];
        } elseif (isset($p['metadata']) && is_array($p['metadata'])) {
            $meta = $p['metadata'];
        }
        $livemode = null;
        if (array_key_exists('livemode', $p)) {
            $livemode = (bool) $p['livemode'];
        }
        if (!empty($p['is_sandbox']) || (isset($p['environment']) && strtolower((string) $p['environment']) === 'sandbox')) {
            $livemode = false;
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{6,96}$/', $session)) {
            $session = '';
        }
        return array(
            'type' => $type,
            'session_id' => $session,
            'livemode' => $livemode,
            'metadata' => $meta,
            'tx_hash' => isset($data['tx_hash']) ? (string) $data['tx_hash'] : '',
        );
    }

    /** @return bool */
    public static function isTestKey($secretKey)
    {
        return strpos(trim((string) $secretKey), 'sk_test_') === 0;
    }

    /**
     * Reads one payment session from the XPayr API with the store's secret key.
     * @return array array('ok' => bool, 'http' => int, 'data' => array)
     */
    public static function fetchSession($apiBase, $secretKey, $sessionId, $timeout = 20)
    {
        $out = array('ok' => false, 'http' => 0, 'data' => array());
        $apiBase = rtrim(trim((string) $apiBase), '/');
        $secretKey = trim((string) $secretKey);
        if ($apiBase === '' || $secretKey === '' || !preg_match('/^[A-Za-z0-9_\-]{6,96}$/', (string) $sessionId)) {
            return $out;
        }
        if (stripos($apiBase, 'https://') !== 0) {
            return $out; // never send the secret key over plain HTTP
        }
        $url = $apiBase . '/payments/' . rawurlencode((string) $sessionId);
        $headers = array('Authorization: Bearer ' . $secretKey, 'Accept: application/json');
        $body = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => (int) $timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ));
            $body = curl_exec($ch);
            $out['http'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } else {
            $ctx = stream_context_create(array('http' => array(
                'method' => 'GET',
                'header' => implode("\r\n", $headers) . "\r\n",
                'timeout' => (int) $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            )));
            $body = @file_get_contents($url, false, $ctx);
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
                $out['http'] = (int) $m[1];
            }
        }
        $json = is_string($body) ? json_decode($body, true) : null;
        if ($out['http'] >= 200 && $out['http'] < 300 && is_array($json)) {
            $out['ok'] = true;
            $out['data'] = $json;
        }
        return $out;
    }

    /**
     * Decides whether an event may change the order it claims to be about.
     *
     * $ctx keys:
     *   order_ref        string   the order identifier the store put into session metadata
     *   ref_keys         string[] metadata keys that may carry that identifier
     *   order_total      float    amount the store expects for the order
     *   currency         string   currency the store asks XPayr for (may be '')
     *   secret_key       string   the store's XPayr secret key
     *   stored_session   string   session id saved with the order ('' when the store keeps none)
     *   require_paid     bool     true for payment.completed
     *
     * @return array array('ok' => bool, 'reason' => string)
     */
    public static function evaluate(array $event, array $api, array $ctx)
    {
        $fail = function ($reason) {
            return array('ok' => false, 'reason' => $reason);
        };
        if (empty($event['session_id'])) {
            return $fail('event_without_session');
        }
        if (empty($api['ok']) || !is_array($api['data'])) {
            return $fail('api_unavailable');
        }
        $s = $api['data'];
        $apiId = (string) (isset($s['id']) ? $s['id'] : (isset($s['session_id']) ? $s['session_id'] : ''));
        if ($apiId === '' || !hash_equals($apiId, (string) $event['session_id'])) {
            return $fail('api_session_mismatch');
        }
        $meta = (isset($s['metadata']) && is_array($s['metadata'])) ? $s['metadata'] : array();

        // 2. the session names this order
        $ref = (string) (isset($ctx['order_ref']) ? $ctx['order_ref'] : '');
        $named = false;
        foreach ((array) (isset($ctx['ref_keys']) ? $ctx['ref_keys'] : array()) as $key) {
            if ($ref !== '' && isset($meta[$key]) && is_scalar($meta[$key]) && hash_equals($ref, (string) $meta[$key])) {
                $named = true;
            }
        }
        if (!$named) {
            return $fail('order_not_named_by_session');
        }

        // 5. saved session binding
        $stored = trim((string) (isset($ctx['stored_session']) ? $ctx['stored_session'] : ''));
        if ($stored !== '') {
            $source = isset($meta['coupon_source_session_id']) ? (string) $meta['coupon_source_session_id'] : '';
            if (!hash_equals($stored, $apiId) && !($source !== '' && hash_equals($stored, $source))) {
                return $fail('not_the_orders_session');
            }
        }

        // 3. live stores only accept live sessions
        if (!self::isTestKey(isset($ctx['secret_key']) ? $ctx['secret_key'] : '')) {
            $sandbox = (array_key_exists('livemode', $s) && $s['livemode'] !== true)
                || !empty($meta['is_sandbox'])
                || (isset($meta['environment']) && strtolower((string) $meta['environment']) === 'sandbox')
                || (isset($s['environment']) && strtolower((string) $s['environment']) === 'sandbox')
                || !array_key_exists('livemode', $s)
                || $event['livemode'] === false;
            if ($sandbox) {
                return $fail('sandbox_session_on_live_store');
            }
        }

        if (empty($ctx['require_paid'])) {
            return array('ok' => true, 'reason' => 'bound');
        }

        // 1. the API says it is paid
        $status = strtolower((string) (isset($s['status']) ? $s['status'] : ''));
        if (!in_array($status, array('completed', 'confirmed'), true)) {
            return $fail('api_status_' . ($status === '' ? 'unknown' : preg_replace('/[^a-z_]/', '', $status)));
        }

        // 4. currency and amount
        $want = strtoupper(trim((string) (isset($ctx['currency']) ? $ctx['currency'] : '')));
        $got = strtoupper(trim((string) (isset($s['currency']) ? $s['currency'] : '')));
        if ($want !== '' && $got !== $want) {
            return $fail('currency_mismatch');
        }
        $total = (float) (isset($ctx['order_total']) ? $ctx['order_total'] : 0);
        $amount = (float) (isset($s['amount']) ? $s['amount'] : 0);
        if (isset($meta['coupon_original_amount']) && is_numeric($meta['coupon_original_amount']) && (float) $meta['coupon_original_amount'] > $amount) {
            $amount = (float) $meta['coupon_original_amount']; // merchant coupon applied at XPayr checkout
        }
        if ($total <= 0 || $amount <= 0 || $amount + 0.01 < $total) {
            return $fail('amount_mismatch');
        }
        return array('ok' => true, 'reason' => 'paid');
    }
}
