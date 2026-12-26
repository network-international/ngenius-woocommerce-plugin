<?php

use Ngenius\NgeniusCommon\NgeniusHTTPCommon;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;

$f = dirname(__DIR__, 2);
require_once "$f/vendor/autoload.php";

add_action('plugins_loaded', function () {
    if (!defined('ABSPATH')) {
        exit;
    }

    if (!class_exists('WooCommerce')) {
        return;
    }
});

/**
 * Class NetworkInternationalNgeniusGatewayRequestToken
 */
class NetworkInternationalNgeniusGatewayRequestToken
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
     * Builds access token request
     *
     * @return WP_Error|string|null
     */
    public function get_access_token()
    {
        require_once(dirname(__DIR__) . '/http/class-network-international-ngenius-gateway-http-fetch.php');

        $url = $this->config->get_token_request_url();
        $key = $this->config->get_api_key();

        $httpTokenTransfer = new NgeniusHTTPTransfer($url, $this->config->get_http_version(), "POST");
        $httpTokenTransfer->setTokenHeaders($key);

        try {
            $raw    = (string)NgeniusHTTPCommon::placeRequest($httpTokenTransfer);
            $result = json_decode($raw);
        } catch (\Throwable $e) {
            return new WP_Error('error', 'Unable to obtain access token: ' . $e->getMessage());
        }

        if ($result === null && $raw !== '') {
            // A connection failure or timeout comes back from the library as plain error text.
            wc_get_logger()->error(
                '[N-Genius] Access token response was not valid JSON: '
                . substr(wp_strip_all_tags($raw), 0, 300),
                ['source' => 'ngenius']
            );
        }

        if (isset($result->access_token) && is_string($result->access_token) && $result->access_token !== '') {
            return $result->access_token;
        } else {
            $errors        = is_object($result) && isset($result->errors) ? $result->errors : null;
            $error_message = is_array($errors) && is_object($errors[0] ?? null) ? ($errors[0]->message ?? null) : null;

            if (!is_string($error_message) || $error_message === '') {
                $error_message = 'Unable to obtain access token';
            }

            return new WP_Error('error', $error_message);
        }
    }
}
