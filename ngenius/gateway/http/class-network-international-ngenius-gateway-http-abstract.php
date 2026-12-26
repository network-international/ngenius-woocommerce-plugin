<?php

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }

    if (!defined('ABSPATH')) {
        exit;
    }
});

use Ngenius\NgeniusCommon\NgeniusHTTPCommon;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;
use Ngenius\NgeniusCommon\NgeniusOrderStatuses;

$f = dirname(__DIR__, 2);
require_once "$f/vendor/autoload.php";

/**
 * NetworkInternationalNgeniusGatewayHttpAbstract class.
 */
abstract class NetworkInternationalNgeniusGatewayHttpAbstract
{
    public const NGENIUS_EMBEDED     = '_embedded';
    public const NGENIUS_CAPTURE     = 'cnp:capture';
    public const NGENIUS_REFUND      = 'cnp:refund';
    public const NGENIUS_CUP_RESULTS = 'cnp:china_union_pay_results';

    /**
     * Ngenius Order status.
     */
    protected array $orderStatus;

    /**
     * Places request to gateway.
     *
     * @param NgeniusHTTPTransfer $transferObject
     * @return WP_Error|array|stdClass|null
     */
    public function place_request(NgeniusHttpTransfer $transferObject)
    {
        $this->orderStatus = NgeniusOrderStatuses::orderStatuses('N-Genius', 'ng');

        $logger = wc_get_logger();
        $ctx    = ['source' => 'ngenius'];

        $logger->debug(
            '[N-Genius] HTTP Request → ' . $transferObject->getMethod() . ' ' . $transferObject->getUrl(),
            $ctx
        );

        try {
            $raw      = NgeniusHTTPCommon::placeRequest($transferObject);
            $response = json_decode($raw);

            if (!is_object($response)) {
                // A connection failure or timeout comes back from the library as plain error text.
                $logger->error(
                    '[N-Genius] HTTP response was not a valid object: '
                    . substr(wp_strip_all_tags((string) $raw), 0, 300),
                    $ctx
                );

                // A refund, capture or void that was sent and got no readable reply may still have been
                // applied, so the merchant is told to check before retrying.
                $unknownMessage = $this->outcome_unknown_message();
                if ($unknownMessage !== '' && !self::request_was_not_sent((string) $raw)) {
                    $logger->error('[N-Genius] ' . $unknownMessage, $ctx);

                    return new WP_Error('ngenius_error', $unknownMessage);
                }

                return new WP_Error('ngenius_error', 'Invalid gateway response.');
            }

            if (isset($response->_id)) {
                $returnData = $this->post_process($response);
            } else {
                $errorCode  = $response->errors[0]->errorCode  ?? '';
                $errorMsg   = $response->errors[0]->message    ?? 'Unknown gateway error';
                $httpCode   = $response->code ?? 0;

                // Give a merchant-friendly message for the common "not yet settled" case.
                if ($errorCode === 'notRefundable' || $httpCode === 409) {
                    $errorMsg = __(
                        'Refund failed: the capture has not yet settled with the card network. ' .
                        'Please wait a few hours (or until the next business day) and try again. ' .
                        'If the problem persists, check the N-Genius dashboard. ' .
                        '(API: ' . $errorMsg . ')',
                        'ngenius'
                    );
                }

                $logger->error('[N-Genius] Gateway error (code=' . $errorCode . '): ' . $errorMsg, $ctx);
                $returnData = new WP_Error('ngenius_error', 'Failed! ' . $errorMsg);
            }
        } catch (Exception $e) {
            $logger->error('[N-Genius] Exception in place_request: ' . $e->getMessage(), $ctx);
            $returnData = new WP_Error('error', $e->getMessage());
        }

        return $returnData;
    }

    /**
     * Message shown to the merchant when the request was sent and no readable reply came back, so its
     * outcome is unknown. Empty for requests that do not move money (order creation, status lookup).
     *
     * @return string
     */
    protected function outcome_unknown_message(): string
    {
        return '';
    }

    /**
     * Whether the error text returned by the library shows that the connection was never made, so the
     * request cannot have reached the gateway: cURL error 6 (host not resolved), 7 (connection failed)
     * or 28 while still connecting. Any other text, including a timeout while waiting for the reply,
     * is treated as possibly sent.
     *
     * @param string $raw
     * @return bool
     */
    public static function request_was_not_sent(string $raw): bool
    {
        if (preg_match('/^cURL error (6|7):/', $raw) === 1) {
            return true;
        }

        return preg_match(
            '/^cURL error 28: (Connection time(d out|out) after|Resolving timed out after|Failed to connect to)/i',
            $raw
        ) === 1;
    }

    abstract protected function pre_process(array $data);

    /**
     * Post-processes the response from the gateway.
     *
     * @param stdClass $response
     * @return array|stdClass|null
     */
    protected function post_process(stdClass $response)
    {
        if (isset($response->_links->payment->href)) {
            $data = [
                'reference' => $response->reference ?? '',
                'action'    => $response->action    ?? '',
                'state'     => $response->_embedded->payment[0]->state ?? '',
                'status'    => substr($this->orderStatus[0]['status'], 3),
                // Canonical order URL so refunds always hit the correct endpoint.
                'order_url' => $response->_links->self->href ?? '',
            ];

            // Prefer WC session (survives across request contexts, always available).
            if (function_exists('WC') && WC()->session) {
                WC()->session->set('ngenius_order_data', $data);
            }

            // Keep the legacy $wp_session global for backward-compatibility.
            global $wp_session;
            $wp_session['ngenius'] = $data;

            return ['payment_url' => $response->_links->payment->href];
        } else {
            return null;
        }
    }
}
