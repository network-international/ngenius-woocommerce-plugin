<?php

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }

    if (!defined('ABSPATH')) {
        exit;
    }
});

$f = dirname(__DIR__, 1);
require_once "$f/vendor/autoload.php";

use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;
use Ngenius\NgeniusCommon\Processor\RefundProcessor;

require_once dirname(__FILE__) . '/config/class-network-international-ngenius-gateway-config.php';
require_once dirname(__FILE__) . '/request/class-network-international-ngenius-gateway-request-token.php';
require_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-abstract.php';
require_once dirname(__FILE__) . '/class-network-international-ngenius-aft-helper.php';

/**
 * Class NetworkInternationalNgeniusAbstract
 */
class NetworkInternationalNgeniusAbstract extends WC_Payment_Gateway
{
    /**
     * Whether logging is enabled
     *
     * @var bool
     */
    public static bool $logEnabled = false;

    /**
     * Logger instance
     *
     * @var null|WC_Logger
     */
    public $log = null;

    /**
     * Singleton instance
     *
     * @var NetworkInternationalNgeniusGateway
     */
    private static NetworkInternationalNgeniusGateway $instance;

    /**
     * Notice variable
     *
     * @var string
     */
    protected $message = '';
    public $id;
    public $icon;
    /**
     * @var false
     */
    private bool $hasFields;
    /**
     * @var string[]
     */
    public $supports;
    public $title;
    public $description;
    public $enabled;
    public $environment;
    public $paymentAction;
    public $orderStatus;
    public $outletRef;
    public $apiKey;
    protected bool $debug;
    public $debugMode;

    /**
     * Constructor for the gateway.
     */
    public function __construct()
    {
        $this->id = 'ngenius';
        // URL of the icon that will be displayed on checkout page near your gateway name
        $this->icon         = '';
        $this->hasFields    = false; // in case you need a custom credit card form
        $this->method_title = 'N-Genius Online by Network';

        // will be displayed on the options page
        $this->method_description = 'Payment Gateway from Network International Payment Solutions';

        // gateways can support subscriptions, refunds, saved payment methods
        $this->supports = array(
            'products',
            'refunds',
        );
        include_once dirname(__FILE__) . '/class-network-international-ngenius-settings.php';

        // Method with all the options fields
        $networkInternationalNgeniusSettings   = new NetworkInternationalNgeniusSettings();
        $this->form_fields = $networkInternationalNgeniusSettings->overrideFormFieldsVariable();

        // Load the settings.
        $this->init_settings();

        $this->method_title       = __('N-Genius Online by Network', 'ngenius');
        $this->method_description = __(
            'N-Genius works by sending the customer to N-Genius to complete their payment.',
            'ngenius'
        );

        $this->title         = $this->get_option('title');
        $this->description   = $this->get_option('description');
        $this->enabled       = $this->get_option('enabled');
        $this->environment   = $this->get_option('environment');
        $this->paymentAction = $this->get_option('payment_action');
        $this->orderStatus   = $this->get_option('orderStatus');
        $this->outletRef     = $this->get_option('outlet_ref');
        $this->apiKey        = $this->get_option('api_key');
        $this->debug         = 'yes' === $this->get_option('debug', 'no');
        $this->debugMode     = $this->get_option('debugMode');

        self::$logEnabled = $this->debug;
        // Initialize logger if debug is enabled
        if ($this->debug && empty($this->log)) {
            $this->log = wc_get_logger();
        }
    }

    /**
     * get_instance
     *
     * Returns a new instance of self, if it does not already exist.
     *
     * @access public
     * @static
     * @return NetworkInternationalNgeniusGateway
     */
    public static function get_instance()
    {
        if (!isset(self::$instance)) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Process Authorization Reversal
     *
     * @param WC_Order $order
     * @param NetworkInternationalNgeniusGatewayConfig $config
     * @param object $orderItem
     */
    public function ngenius_void(WC_Order $order, NetworkInternationalNgeniusGatewayConfig $config, object $orderItem)
    {
        include_once dirname(__FILE__) . '/request/class-network-international-ngenius-gateway-request-void.php';
        include_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-void.php';
        include_once dirname(__FILE__) . '/validator/class-network-international-ngenius-gateway-validator-void.php';

        $requestClass = new NetworkInternationalNgeniusGatewayRequestVoid($config);
        $requestHttp  = new NetworkInternationalNgeniusGatewayHttpVoid();
        $validator    = new NetworkInternationalNgeniusGatewayValidatorVoid();

        $requestBuild = $requestClass->build($orderItem);

        $transferClass = new NgeniusHttpTransfer(
            $requestBuild['request']['uri'],
            $config->get_http_version(),
            $requestBuild['request']['method'],
            $requestBuild['request']['data']
        );

        $transferClass->setPaymentHeaders($requestBuild['token']);

        $response = $requestHttp->place_request($transferClass);
        $result   = $validator->validate($response);

        if (isset($result['status']) && 'failed' === $result['status']) {
            $this->message = $result['message'] ?? 'The void transaction failed.';
            $order->add_order_note($this->message);

            return;
        }

        if ($result) {
            $data           = [];
            $data['status'] = $result['orderStatus'];
            $data['state']  = $result['state'];
            $this->updateData($data, array('nid' => $orderItem->nid));
            $this->message = 'The void transaction was successful.';
            $order->update_status($result['orderStatus']);
            $order->add_order_note($this->message);
        }
    }

    /**
     * Process Refund
     *
     * @param int $orderId
     * @param float|null $amount
     * @param string $reason
     *
     * @return bool
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $this->message = '';
        if (isset($amount) && $amount > 0) {
            include_once dirname(__FILE__) . '/request/class-network-international-ngenius-gateway-request-refund.php';
            include_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-refund.php';
            include_once dirname(__FILE__) . '/validator/class-network-international-ngenius-gateway-validator-refund.php';
            include_once dirname(__FILE__) . '/class-network-international-ngenius-gateway-payment.php';

            $orderItem = $this->fetch_order($order_id);

            $order = wc_get_order($order_id);

            $config     = new NetworkInternationalNgeniusGatewayConfig($this, $order);
            $tokenClass = new NetworkInternationalNgeniusGatewayRequestToken($config);

            if ($config->is_complete()) {
                $token = $tokenClass->get_access_token();

                return $this->validateRefund($token, $config, $order, $orderItem, $amount);
            }
        }

        return false;
    }


    /**
     * Validates a refund request.
     *
     * @param string $token
     * @param object $config
     * @param object $order
     * @param object $orderItem
     * @param float $amount
     * @return bool|WP_Error
     */
    public function validateRefund($token, $config, $order, $orderItem, $amount)
    {
        $log = wc_get_logger();
        $ctx = ['source' => 'ngenius'];

        if (is_wp_error($token)) {
            $log->error('[N-Genius] validateRefund: access token request failed: ' . $token->get_error_message(), $ctx);

            return new WP_Error(
                'ngenius_refund_error',
                __('Refund failed: unable to obtain an access token from the payment gateway.', 'ngenius')
            );
        }

        if ($token) {
            $config->set_token($token);
            $requestClass = new NetworkInternationalNgeniusGatewayRequestRefund($config);
            $requestHttp  = new NetworkInternationalNgeniusGatewayHttpRefund();
            $validator    = new NetworkInternationalNgeniusGatewayValidatorRefund();

            $log->debug(
                '[N-Genius] validateRefund: order_id=' . $orderItem->order_id .
                ' reference=' . $orderItem->reference .
                ' amount=' . $amount .
                ' currency=' . $orderItem->currency,
                $ctx
            );

            $refundUrl = $this->get_refund_url($orderItem->reference);

            $log->debug('[N-Genius] Resolved refund URL: ' . (is_wp_error($refundUrl) ? $refundUrl->get_error_message() : $refundUrl), $ctx);

            if (is_wp_error($refundUrl)) {
                return $refundUrl;
            }

            if (empty($refundUrl)) {
                return new WP_Error(
                    'ngenius_refund_error',
                    __('Refund failed: could not determine refund URL for this order.', 'ngenius')
                );
            }

            $requestBuild = $requestClass->build($orderItem, $amount, $refundUrl);

            $log->debug('[N-Genius] Refund request payload: refund_payload_built=yes ', $ctx);

            $transferClass = new NgeniusHttpTransfer(
                $requestBuild['request']['uri'],
                $config->get_http_version(),
                $requestBuild['request']['method'],
                $requestBuild['request']['data']
            );

            $transferClass->setPaymentHeaders($token);

            $response = $requestHttp->place_request($transferClass);

            try {
                $result = $validator->validate($response);
            } catch (InvalidArgumentException $e) {
                return new WP_Error('ngenius_refund_error', $e->getMessage());
            }

            $responseResult = $this->validateRefundResult($result, $order, $orderItem);
            if ($responseResult) {
                return true;
            }
        }

        return false;
    }

    public function validateRefundResult($result, $order, $orderItem)
    {
        if ($result) {
            $currencyCode   = $orderItem->currency;
            $capturedAmount = $result['captured_amt'];
            $refundedAmount = $result['refunded_amt'];

            ValueFormatter::formatCurrencyDecimals($currencyCode, $refundedAmount);

            $data                 = [];
            $data['status']       = $result['orderStatus'];
            $data['state']        = $result['state'];
            $data['captured_amt'] = $capturedAmount;
            $this->updateData($data, array('nid' => $orderItem->nid));
            $orderMessage  = 'Refunded an amount ' . $currencyCode . $refundedAmount;
            $this->message = 'Success! ' . $orderMessage . ' of an order #' . $orderItem->order_id;
            $orderMessage  .= ' | Transaction ID: ' . $result['transaction_id'];
            $order->add_order_note($orderMessage);
            WC_Admin_Notices::add_custom_notice('ngenius', $this->message);

            return true;
        }
    }

    /**
     * Fetches the refund URL for an order reference from the live N-Genius API.
     *
     * @param string $orderRef
     * @return string|WP_Error Empty string or WP_Error on failure, absolute URL on success.
     */
    public function get_refund_url($orderRef)
    {
        $log = wc_get_logger();
        $ctx = ['source' => 'ngenius'];

        $payment  = new NetworkInternationalNgeniusGatewayPayment();
        $response = $payment->get_response_api($orderRef);

        $log->debug('[N-Genius] get_refund_url: orderRef=' . $orderRef, $ctx);

        if (empty($response)) {
            $log->error('[N-Genius] get_refund_url: empty API response', $ctx);
            return new WP_Error(
                'ngenius_refund_error',
                __('Refund failed: unable to retrieve order status from the payment gateway.', 'ngenius')
            );
        }

        if (isset($response->errors)) {
            $message = $response->errors[0]->message ?? __('Unknown gateway error.', 'ngenius');
            $log->error('[N-Genius] get_refund_url: gateway errors: ' . wp_json_encode($response->errors), $ctx);
            return new WP_Error('ngenius_refund_error', $message);
        }

        if (empty($response->_embedded->payment[0])) {
            $log->error('[N-Genius] get_refund_url: no payment object in response.', $ctx);
            return new WP_Error(
                'ngenius_refund_error',
                __('Refund failed: payment details not found in gateway response.', 'ngenius')
            );
        }

        $paymentObj = $response->_embedded->payment[0];

        $log->debug(
            '[N-Genius] get_refund_url: payment state=' . ($paymentObj->state ?? 'unknown') , $ctx
        );

        // Pre-flight check for CAPTURED/PARTIALLY_CAPTURED: if the API has already settled
        // the capture it exposes a cnp:refund link on the capture. If that link is absent
        // the capture may not have settled yet — log a warning so this is easy to diagnose.
        if (in_array($paymentObj->state ?? '', ['CAPTURED', 'PARTIALLY_CAPTURED'])) {
            $cnpCapture  = 'cnp:capture';
            $cnpRefund   = 'cnp:refund';
            $hasRefundLink = isset($paymentObj->_embedded->{$cnpCapture}[0]->_links->{$cnpRefund}->href);
            if (!$hasRefundLink) {
                $log->warning(
                    '[N-Genius] get_refund_url: capture has no cnp:refund link — ' .
                    'the capture may not have settled yet. The refund will still be attempted ' .
                    'using the captures/{id}/refund URL, but may return 409 notRefundable. ' .
                    'If this happens, wait for settlement and retry.',
                    $ctx
                );
            } else {
                $log->debug('[N-Genius] get_refund_url: cnp:refund link found on capture — capture is settled.', $ctx);
            }
        }

        $url = RefundProcessor::extractUrl($paymentObj);

        $log->debug('[N-Genius] get_refund_url: extractUrl returned → ' . $url, $ctx);

        return $url;
    }
}
