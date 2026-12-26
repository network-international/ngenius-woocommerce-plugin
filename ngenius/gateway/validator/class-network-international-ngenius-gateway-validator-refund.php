<?php

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }

    if (!defined('ABSPATH')) {
        exit;
    }
});

/**
 * Class NetworkInternationalNgeniusGatewayValidatorRefund
 */
class NetworkInternationalNgeniusGatewayValidatorRefund
{
    /**
     * Performs validation for capture transaction
     *
     * @param array $response
     *
     * @return bool|null
     */
    public function validate($response)
    {
        if (is_wp_error($response)) {
            throw new InvalidArgumentException(wp_kses_post($response->get_error_message()));
        } else {
            if (!isset($response['result']) && !is_array($response['result'])) {
                return false;
            } else {
                return $response['result'];
            }
        }
    }
}
