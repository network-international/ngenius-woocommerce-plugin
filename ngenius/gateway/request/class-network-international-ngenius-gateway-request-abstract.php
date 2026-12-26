<?php

add_action('plugins_loaded', function () {
    if (!defined('ABSPATH')) {
        exit;
    }

    if (!class_exists('WooCommerce')) {
        return;
    }
});

/**
 * NetworkInternationalNgeniusGatewayRequestAbstract class.
 */
abstract class NetworkInternationalNgeniusGatewayRequestAbstract
{
    /**
     * @var Config
     */
    protected $config;

    /**
     * Constructor
     *
     * @param NetworkInternationalNgeniusGatewayConfig $config
     */
    public function __construct(NetworkInternationalNgeniusGatewayConfig $config)
    {
        $this->config = $config;
    }

    /**
     * Builds request array
     *
     * @param array $order
     *
     * @return array
     */
    public function build($order)
    {
        return [
            'token'   => $this->config->get_token(),
            'request' => $this->get_build_array($order),
        ];
    }

    /**
     * Gets custom order meta field string
     *
     * @param $order
     *
     * @return string
     */
    public function getCustomOrderFields($order): string
    {
        $metaKey = $this->config->get_custom_order_fields();

        return $order->get_meta($metaKey, true);
    }

    /**
     * Builds a signed callback URL so only genuine payment redirects can update orders.
     *
     * @param WC_Order $order
     *
     * @return string
     */
    protected function get_redirect_url($order): string
    {
        $order_id = (int) $order->get_id();
        $order_key = (string) $order->get_order_key();
        $signature = hash_hmac('sha256', $order_id . '|' . $order_key, wp_salt('auth'));

        return add_query_arg(
            array(
                'wc-api'      => 'ngeniusonline',
                'oid'         => $order_id,
                'ngenius_sig' => $signature,
            ),
            home_url('/')
        );
    }

    /**
     * Builds abstract request array
     *
     * @param array $order
     *
     * @return array
     */
    abstract public function get_build_array($order);

    /**
     * Builds and returns the AFT token payload for a given order, or an empty
     * array when AFT is disabled.
     *
     * The returned value is intended to be merged into the top-level `data`
     * array of the payment request body under the key `aftInternationalData`.
     *
     * @param  WC_Order $order  The WooCommerce order being processed.
     * @return array            AFT structured token payload, or [].
     */
    protected function get_aft_data( $order ): array {
        if ( ! $this->config->is_aft_enabled() ) {
            return [];
        }

        // Billing name: combine first + last name as stored on the order.
        $billing_name = trim(
            $order->get_billing_first_name() . ' ' . $order->get_billing_last_name()
        );

        // Retrieve AFT fields saved during process_payment validation.
        $recipient_name = (string) $order->get_meta( '_ngenius_aft_recipient_name', true );
        $aft_purpose    = (string) $order->get_meta( '_ngenius_aft_purpose', true );

        return AFT_Helper::build_aft_tokens( [
            'billing_name'       => $billing_name,
            'billing_address'    => $order->get_billing_address_1(),
            'billing_city'       => $order->get_billing_city(),
            'billing_country'    => $order->get_billing_country(),
            'recipient_name'     => $recipient_name,
            'purpose_of_payment' => $aft_purpose,
            'purpose_fallback'   => $this->config->get_aft_purpose_fallback(),
            'payfac_name'        => $this->config->get_aft_payfac_name(),
        ] );
    }
}
