<?php

use Ngenius\NgeniusCommon\Formatter\ValueFormatter;

add_action('plugins_loaded', function () {
    if (!defined('ABSPATH')) {
        exit;
    }

    if (!class_exists('WooCommerce')) {
        return;
    }
});

if (!class_exists('WooCommerce')) {
    return;
}

/**
 * Class NetworkInternationalNgeniusGatewayRequestVoid
 */
class NetworkInternationalNgeniusGatewayRequestVoid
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
     * Builds ENV void request
     *
     * @param object $order_item
     *
     * @return array|null
     */
    public function build($order_item)
    {
        $data = [];
        // Include amount if currency is SAR
        if ($order_item->currency === 'SAR') {
            $amount = ValueFormatter::floatToIntRepresentation(
                $order_item->currency,
                (float) ($order_item->amount ?? $order_item->total ?? 0)
            );

            $data['amount'] = [
                'currencyCode' => $order_item->currency,
                'value'        => $amount,
            ];
        }

        return [
            'token'   => $this->config->get_token(),
            'request' => [
                'data'   => $data,
                'method' => 'PUT',
                'uri'    => $this->config->get_order_void_url($order_item->reference, $order_item->payment_id),
            ],
        ];
    }
}
