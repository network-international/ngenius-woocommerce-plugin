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
 * Settings for N-Genius Gateway.
 */

class NetworkInternationalNgeniusSettings extends WC_Settings_API
{
    public static $currencies = [
        'AED',
        'ALL',
        'AOA',
        'AUD',
        'BHD',
        'BWP',
        'CAD',
        'DKK',
        'EGP',
        'EUR',
        'GBP',
        'GHS',
        'GNF',
        'HKD',
        'INR',
        'JOD',
        'JPY',
        'KES',
        'KWD',
        'LKR',
        'MAD',
        'MWK',
        'MYR',
        'NAD',
        'NGN',
        'OMR',
        'PHP',
        'PKR',
        'QAR',
        'SAR',
        'SEK',
        'SGD',
        'THB',
        'TRY',
        'TZS',
        'UGX',
        'USD',
        'XAF',
        'XOF',
        'ZAR',
        'ZMW',
        'ZWL'
    ];

    public function overrideFormFieldsVariable()
    {
        return array(
            'onboarding_link' => array(
            'title'       => '',
            'type'        => 'title',
            'description' => 'Don&rsquo;t have credentials yet?<br>For UAE, Click <a href="https://apply.network.ae/?channels=NI_WEBSITE&utm_source=woocommerce&utm_medium=referral&utm_content=link&utm_term=partner-plugins&utm_campaign=woocommerce-partner" target="_blank" rel="noopener noreferrer" style="font-weight:600; text-decoration:underline;">here</a> to get started with Network International and gain access to N-Genius&trade; payments for WooCommerce.<br>For KSA, Click <a href="https://self-onboarding.ksa.network.global/" target="_blank" rel="noopener noreferrer" style="font-weight:600; text-decoration:underline;">here</a> to get started with Network International and gain access to N-Genius&trade; payments for WooCommerce.',
        ),
            'enabled'                       => array(
                'title'   => __('Enable/Disable', 'ngenius'),
                'label'   => __('Enable N-Genius Online by Network', 'ngenius'),
                'type'    => 'checkbox',
                'default' => 'no',
            ),
            'title'                         => array(
                'title'       => __('Title', 'ngenius'),
                'type'        => 'text',
                'description' => __('The title which the user sees during checkout.', 'ngenius'),
                'default'     => __('N-Genius Online', 'ngenius'),
            ),
            'description'                   => array(
                'title'       => __('Description', 'ngenius'),
                'type'        => 'textarea',
                'css'         => 'width: 400px;height:60px;',
                'description' => __('The description which the user sees during checkout.', 'ngenius'),
                'default'     => __('You will be redirected to payment gateway.', 'ngenius'),
            ),
            'environment'                   => array(
                'title'   => __('Environment', 'ngenius'),
                'type'    => 'select',
                'class'   => 'wc-enhanced-select',
                'options' => array(
                    'uat'  => __('Sandbox', 'ngenius'),
                    'live' => __('Live', 'ngenius'),
                ),
                'default' => 'uat',
            ),
            'uat_api_url'                   => array(
                'title'   => __('Sandbox API URL', 'ngenius'),
                'type'    => 'text',
                'default' => 'https://api-gateway.sandbox.ngenius-payments.com',
            ),
            'live_api_url'                  => array(
                'title'   => __('Live API URL', 'ngenius'),
                'type'    => 'text',
                'default' => 'https://api-gateway.ngenius-payments.com',
            ),
            'paymentAction'                 => array(
                'title'   => __('Payment Action', 'ngenius'),
                'type'    => 'select',
                'class'   => 'wc-enhanced-select',
                'options' => array(
                    'authorize' => __('Authorize', 'ngenius'),
                    'sale'      => __('Sale', 'ngenius'),
                    'purchase'  => __('Purchase', 'ngenius'),
                ),
                'default' => 'sale',
            ),
            'orderStatus'                   => array(
                'title'   => __('Status of new order', 'ngenius'),
                'type'    => 'select',
                'class'   => 'wc-enhanced-select',
                'options' => array(
                    'ngenius_pending' => __('N-Genius Pending', 'ngenius'),
                ),
                'default' => 'ngenius_pending',
            ),
            'default_complete_order_status' => array(
                'title'   => __("Set successful orders to 'Processing'", 'ngenius'),
                'type'    => 'checkbox',
                'default' => 'no',
            ),
            'outletRef'                     => array(
                'title' => __('Outlet Reference ID', 'ngenius'),
                'type'  => 'text',
            ),
            'outlet_override_currency'      => [
                'title'       => __('Outlet 2 Currencies (Optional)', 'ngenius'),
                'type'        => 'multiselect',
                'class'       => 'wc-enhanced-select',
                'options'     => self::$currencies,
                'label'       => __('Outlet 2 Currencies (Optional)', 'ngenius'),
                'description' => __(
                    'If these currencies are selected, Outlet 2 Reference ID will be used.',
                    'ngenius'
                ),
            ],
            'outlet_override_ref'           => array(
                'title' => __('Outlet 2 Reference ID (Optional)', 'ngenius'),
                'type'  => 'text',
            ),
            'apiKey'                        => array(
                'title'             => __('API Key', 'ngenius'),
                'type'              => 'password',
                'css'               => 'width: 400px;',
                'description'       => __(
                    'The saved key is not shown. Leave this field empty to keep it, or enter a new key to replace it.',
                    'ngenius'
                ),
                'custom_attributes' => array('autocomplete' => 'new-password'),
            ),
            'curl_http_version'             => array(
                'title'   => __('HTTP Version', 'ngenius'),
                'type'    => 'select',
                'class'   => 'wc-enhanced-select',
                'options' => array(
                    "CURL_HTTP_VERSION_NONE"              => __('None', 'ngenius'),
                    "CURL_HTTP_VERSION_1_0"               => __('1.0', 'ngenius'),
                    "CURL_HTTP_VERSION_1_1"               => __('1.1', 'ngenius'),
                    "CURL_HTTP_VERSION_2_0"               => __('2.0', 'ngenius'),
                    "CURL_HTTP_VERSION_2TLS"              => __('2 (TLS)', 'ngenius'),
                    "CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE" => __('2 (prior knowledge)', 'ngenius'),
                ),
                'default' => 'CURL_HTTP_VERSION_NONE',
            ),
            'customOrderFields'             => array(
                'title'       => __('Custom Order Meta', 'ngenius'),
                'type'        => 'text',
                'css'         => 'width: 400px;height: auto;',
                'desc_tip'    => true,
                'description' => __(
                    'Add order meta to the custom merchant fields using a meta key (e.g. _billing_first_name)',
                    'ngenius'
                ),
            ),
            // ── AFT (Account Funding Transaction) Settings ────────────────────────
            'aft_section_title'             => array(
                'title'       => __( 'Account Funding Transaction (AFT)', 'ngenius' ),
                'type'        => 'title',
                'description' => __(
                    'Configure AFT settings for cross-border transactions. When enabled, additional fields are shown at checkout and AFT token data is appended to each payment request.',
                    'ngenius'
                ),
            ),
            'aft_enabled'                   => array(
                'title'   => __( 'Enable AFT', 'ngenius' ),
                'label'   => __( 'Enable Account Funding Transaction logic', 'ngenius' ),
                'type'    => 'checkbox',
                'default' => 'no',
            ),
            'aft_purpose_fallback'          => array(
                'title'       => __( 'Purpose of Payment (Fallback)', 'ngenius' ),
                'type'        => 'text',
                'description' => __( 'Default purpose injected into the SK token when the customer leaves the checkout field blank. Maximum 12 characters.', 'ngenius' ),
                'default'     => '',
                'custom_attributes' => array( 'maxlength' => 12 ),
            ),
            'aft_payfac_name'               => array(
                'title'       => __( 'PayFac Name', 'ngenius' ),
                'type'        => 'text',
                'description' => __( 'Payment Facilitator name for SK token. Maximum 25 characters.', 'ngenius' ),
                'default'     => '',
                'custom_attributes' => array( 'maxlength' => 25 ),
            ),
            // ── End AFT Settings ──────────────────────────────────────────────────
            'debug'                         => array(
                'title'       => __('Debug Log', 'ngenius'),
                'type'        => 'checkbox',
                'label'       => __('Enable logging', 'ngenius'),
                'description' => sprintf(
                /* translators: %s: log file path */
                    __('Log file will be %s', 'ngenius'),
                    '<code>' . WC_Log_Handler_File::get_log_file_path('ngenius') . '</code>'
                ),
                'default'     => 'no',
            ),
            'debugMode'                     => array(
                'title'       => __('Cron Debug Mode', 'ngenius'),
                'type'        => 'checkbox',
                'label'       => __('Enable cron debug mode', 'ngenius'),
                'description' => __(
                    'Activate/deactivate cron debug mode',
                    'ngenius'
                ),
                'default'     => 'no',
            )
        );
    }
}
