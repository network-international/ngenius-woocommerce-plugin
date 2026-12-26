<?php

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }

    if (!defined('ABSPATH')) {
        exit;
    }
});

use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;
use Ngenius\NgeniusCommon\NgeniusOrderStatuses;


$f = dirname(__DIR__, 1);
require_once "$f/vendor/autoload.php";

require_once dirname(__FILE__) . '/class-network-international-ngenius-abstract.php';

/**
 * NetworkInternationalNgeniusGateway class.
 */
class NetworkInternationalNgeniusGateway extends NetworkInternationalNgeniusAbstract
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
    public $logger = null;

    /**
     * Singleton instance
     *
     * @var NetworkInternationalNgeniusGateway
     */
    private static NetworkInternationalNgeniusGateway $instance;

    /**
     * Parsed checkout request body cache for Store API requests.
     *
     * @var array<string, mixed>|null
     */
    private ?array $parsed_checkout_request_body = null;

    /**
     * get_instance
     *
     * Returns a new instance of self, if it does not already exist.
     *
     * @access public
     * @static
     * @return NetworkInternationalNgeniusGateway
     */
    public function __construct()
    {
        parent::__construct();
        $this->logger = wc_get_logger();
        // Initialize form fields and settings
        $this->init_form_fields();
        $this->init_settings();
        // Load settings
        $this->title = $this->get_option('title', __('N-Genius by Network', 'ngenius'));
        $this->description = $this->get_option('description', __('Pay securely via N-Genius by Network.', 'ngenius'));
        $this->enabled = $this->get_option('enabled', 'no');
    }

    public static function get_instance(): NetworkInternationalNgeniusGateway
    {
        if (!isset(self::$instance)) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Logging method.
     *
     * @param string $message Log message.
     * @param string $level Optional. Default 'info'. Possible values:
     *                        emergency|alert|critical|error|warning|notice|info|debug.
     */
    public function log(string $message, string $level = 'debug')
    {
        if ('yes' === $this->get_option('debug', 'no')) {
            $this->logger->log($level, $message, array('source' => 'ngenius'));
        }
    }

    /**
     * Cron Job Hook
     */
    public function ngenius_cron_task()
    {
        if (!wp_next_scheduled('network_international_ngenius_cron_order_update')) {
            wp_schedule_event(time(), 'hourly', 'network_international_ngenius_cron_order_update');
        }
        add_action('network_international_ngenius_cron_order_update', array($this, 'cron_order_update'));
    }

    /**
     * Initialize module hooks
     */
    /**
     * Tells the shopper why a cross-border AFT payment was declined, on the order-received page.
     *
     * @param int $order_id The order being shown.
     */
    public function show_aft_decline_reason($order_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order || !$order->has_status('failed')) {
            return;
        }

        $reason = (string) $order->get_meta('_ngenius_aft_decline_reason');
        if ($reason === AFT_Helper::MISSING_DATA_DECLINE_MESSAGE) {
            echo '<div class="woocommerce-error ngenius-aft-decline" role="alert">' . esc_html($reason) . '</div>';
        }
    }

    public function init_hooks()
    {
        add_action('init', array($this, 'ngenius_cron_task'));
        add_action('woocommerce_api_ngeniusonline', array($this, 'update_ngenius_response'));
        add_action('upgrader_process_complete', array($this, 'clear_cron_on_update'), 10, 2); // New: Clear cron on update
        add_action('woocommerce_before_thankyou', array($this, 'show_aft_decline_reason'), 5);
        if (is_admin()) {
            add_action(
                'woocommerce_update_options_payment_gateways_' . $this->id,
                array($this, 'processAdminOptions')
            );
            add_action('add_meta_boxes', array($this, 'ngenius_online_meta_boxes'), 10, 2);
            add_action('woocommerce_order_action_ngenius_capture', array($this, 'ngenius_capture_order_action'), 10, 1);
            add_action('woocommerce_order_action_ngenius_void', array($this, 'ngenius_void_order_action'), 10, 1);
            add_action('woocommerce_order_actions', array($this, 'wc_add_order_meta_box_action'), 1, 2);
        }
        add_action('wp_enqueue_scripts', array($this, 'enqueue_checkout_assets'));
        register_deactivation_hook(__FILE__, array($this, 'clear_cron_on_deactivation'));
    }

    /**
     * Clear cron event when plugin is updated
     *
     * @param object $upgrader_object Unused parameter from upgrader_process_complete hook
     * @param array $options
     */
    public function clear_cron_on_update($upgrader_object, array $options)
    {
        if ($options['action'] === 'update' && $options['type'] === 'plugin') {
            $updated_plugins = $options['plugins'] ?? array();
            $plugin_file = plugin_basename(__FILE__);

            if (in_array($plugin_file, $updated_plugins)) {
                $cron_hook = 'ngenius_cron_order_update';

                if (wp_next_scheduled($cron_hook)) {
                    wp_clear_scheduled_hook($cron_hook);
                }

                if (function_exists('as_unschedule_all_actions')) {
                    as_unschedule_all_actions($cron_hook);
                }

                $this->log('Cleared cron event on plugin update: ' . $cron_hook, 'info');
            }
        }
    }

    /**
     * Clear cron event when plugin is deactivated
     */
    public function clear_cron_on_deactivation()
    {
        $cron_hook = 'network_international_ngenius_cron_order_update';

        if (wp_next_scheduled($cron_hook)) {
            wp_clear_scheduled_hook($cron_hook);
        }

        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions($cron_hook);
        }

        $this->log('Cleared cron event on plugin deactivation: ' . $cron_hook, 'info');
    }

    /**
     * Add order meta box actions
     *
     * @param array $actions
     * @param WC_Order $order
     * @return array
     */
    public function wc_add_order_meta_box_action($actions, $order)
    {
        $order_item = $this->fetch_order($order->get_id());

        if ($order_item && 'ng-authorised' === $order_item->status) {
            $actions['ngenius_capture'] = __('Capture N-Genius Online', 'ngenius');
            $actions['ngenius_void']    = __('Void N-Genius Online', 'ngenius');
        }

        return $actions;
    }

    public function ngenius_capture_order_action($order)
    {
        $ngenius_state = ['ngenius_capture' => true];
        $this->ngeniusAction($order, $ngenius_state);
    }

    public function ngenius_void_order_action($order)
    {
        $order_id  = $order->get_id();
        $order_item = $this->fetch_order($order_id);

        if (!$order_item) {
            $this->add_ngenius_order_action_notice('Order #' . $order_id . ' not found.');

            return;
        }

        if ($this->is_ngenius_order_already_voided($order_item)) {
            $this->add_ngenius_order_action_notice(
                __('This N-Genius authorization has already been voided.', 'ngenius')
            );

            return;
        }

        if ('ng-authorised' !== $order_item->status) {
            $this->add_ngenius_order_action_notice(
                __('Void is only available for authorised N-Genius orders.', 'ngenius')
            );

            return;
        }

        $lock_key = $this->get_ngenius_void_lock_key($order_id);
        if (false !== get_transient($lock_key)) {
            $this->add_ngenius_order_action_notice(
                __('A void request is already being processed for this order.', 'ngenius')
            );

            return;
        }

        set_transient($lock_key, 'processing', MINUTE_IN_SECONDS);

        $ngenius_state = ['ngenius_void' => true];
        try {
            $this->ngeniusAction($order, $ngenius_state);
        } finally {
            delete_transient($lock_key);
        }
    }

    /**
     * Adds an admin notice for an N-Genius order action and preserves it across redirect.
     *
     * @param string $message
     *
     * @return void
     */
    private function add_ngenius_order_action_notice(string $message): void
    {
        $this->message = $message;
        WC_Admin_Notices::remove_all_notices();
        WC_Admin_Notices::add_custom_notice('ngenius', $this->message);
        add_filter('redirect_post_location', array($this, 'add_notice_query_var'), 99);
    }

    /**
     * Returns whether the stored N-Genius transaction has already been voided.
     *
     * @param object $order_item
     *
     * @return bool
     */
    private function is_ngenius_order_already_voided(object $order_item): bool
    {
        return (
            ('REVERSED' === ($order_item->state ?? ''))
            || ('ng-auth-reversed' === ($order_item->status ?? ''))
        );
    }

    /**
     * Builds the transient key used to suppress duplicate void submissions.
     *
     * @param int $order_id
     *
     * @return string
     */
    private function get_ngenius_void_lock_key(int $order_id): string
    {
        return 'ngenius_void_lock_' . $order_id;
    }

    /**
     * Handle actions on order page
     *
     * @param $order
     *
     * @return void
     */
    public function ngeniusAction($order, $ngenius_state): void
    {
        $this->message = '';
        WC_Admin_Notices::remove_all_notices();
        $orderID    = $order->get_id();
        $order_item = $this->fetch_order($orderID);

        if ($order_item) {
            $config      = new NetworkInternationalNgeniusGatewayConfig($this, $order);
            $token_class = new NetworkInternationalNgeniusGatewayRequestToken($config);

            $this->validate_complete($config, $token_class, $order, $order_item, $ngenius_state);
        } else {
            $this->message = 'Order #' . $orderID . ' not found.';
            WC_Admin_Notices::add_custom_notice('ngenius', $this->message);
        }
        add_filter('redirect_post_location', array($this, 'add_notice_query_var'), 99);
    }

    /**
     * N-Genius Meta Boxes
     */
    public function ngenius_online_meta_boxes($post_type, $post)
    {
        // With High-Performance Order Storage the order screen passes its own screen ID and the order itself.
        if ($post instanceof WC_Order) {
            $order = $post;
        } elseif ('shop_order' === $post_type && $post instanceof WP_Post) {
            $order = wc_get_order($post->ID);
        } else {
            return;
        }

        // Check if the order object is valid
        if (!$order instanceof WC_Order) {
            $this->log("Invalid order object for post ID: {$post->ID}", 'error');

            return;
        }

        // Get the payment method used for the order
        $payment_method = $order->get_meta('_payment_method', true);

        // Check if the payment method matches the current gateway ID
        if ($this->id === $payment_method) {
            add_meta_box(
                'ngenius-payment-actions',
                __('N-Genius Online by Network', 'ngenius'),
                array($this, 'ngenius_online_meta_box_payment'),
                $post_type,
                'side',
                'high'
            );
        }
    }

    /**
     * Generate the N-Genius payment meta box and echos the HTML
     */
    public function ngenius_online_meta_box_payment($post)
    {
        $order_id = $post instanceof WC_Order ? $post->get_id() : $post->ID;
        $order    = wc_get_order($order_id);
        if (!empty($order)) {
            $order_item = $this->fetch_order($order_id);
            if (is_null($order_item)) {
                $this->log("No order item found for order ID: " . $order_id, 'warning');

                return;
            }
            $currency_code = $order_item->currency . ' ';
            ValueFormatter::formatCurrencyDecimals(trim($currency_code), $order_item->amount);
            $html = '';
            try {
                $ngAuthorised            = "";
                $ngAuthorisedAmount      = $currency_code . $order_item->amount;
                $ngAuthorisedAmountLabel = __('Authorized:', 'ngenius');
                if ('ng-authorised' === $order_item->status) {
                    $ngAuthorised = "
                        <tr>
                            <td> $ngAuthorisedAmountLabel </td>
                            <td> $ngAuthorisedAmount </td>
                        </tr>
";
                }
                $refunded = 0;
                if (
                    'ng-full-refunded' === $order_item->status || 'ng-part-refunded' === $order_item->status ||
                    'refunded' === $order_item->status
                ) {
                    $refunds = $order->get_refunds();
                    foreach ($refunds as $refund) {
                        $refunded += (double)($refund->get_data()["amount"]);
                    }
                }

                $ngAuthorised2 = "";

                $orderStatuses  = NgeniusOrderStatuses::orderStatuses('N-Genius', 'ng');
                $ng_state       = __('Status:', 'ngenius');
                $ng_state_value = $order->get_status();

                $itemState = $order_item->state;
                foreach ($orderStatuses as $status) {
                    if ("wc-" . $ng_state_value === $status["status"]) {
                        $ng_state_value = $status["label"];
                    }
                }

                $ng_payment_id_label = __('Payment_ID:', 'ngenius');
                $ng_payment_id       = $order_item->payment_id;

                $ng_captured_label  = __('Captured:', 'ngenius');
                $ng_captured_amount = $currency_code . $order_item->amount;

                $ng_refunded_label  = __('Refunded:', 'ngenius');
                $ng_refunded_amount = $currency_code . $refunded;

                $html = "
                    <table>
                    <tr>
                        <td> $ng_state </td>
                        <td> $ng_state_value </td>
                    </tr>
                    <tr>
                        <td> $ng_payment_id_label </td>
                        <td> $ng_payment_id </td>
                    </tr>
                    $ngAuthorised
                 
                    <tr>
				        <td> $ng_refunded_label </td>
				        <td> $ng_refunded_amount </td>
				    </tr>
				    $ngAuthorised2

";
                // Don't display captured line on 'STARTED' and 'AUTHORISED' states
                if (
                    $itemState !== 'STARTED'
                    && $itemState !== 'AUTHORISED'
                    && $itemState !== 'REVERSED'
                ) {
                    $html .= "
                    <tr>
                        <td> $ng_captured_label </td>
				        <td> $ng_captured_amount </td>
                    </tr>
";
                }
                $html .= '
 </table>
';

                if ('ng-authorised' === $order_item->status) {
                    $html .= '
 <hr>
 <p style="color: gray;">Void and capture moved to order actions.</p>
 ';
                }

                echo wp_kses_post($html);
            } catch (Exception $e) {
                throw new InvalidArgumentException(wp_kses_post($e->getMessage()));
            }
        }
    }

    // WooCommerce DPO Group settings html

    public function ngenius_woocommerce_add_gateway_ngenius($methods)
    {
        $methods[] = $this->id;

        return $methods;
    }

    /**
     * Returns whether AFT checkout fields should be rendered and processed.
     *
     * @return bool
     */
    protected function is_aft_checkout_enabled(): bool
    {
        return 'yes' === $this->get_option( 'aft_enabled', 'no' );
    }

    /**
     * Retrieves and sanitizes a posted AFT checkout field.
     *
     * @param string $field_name
     * @param int    $max_length
     *
     * @return string
     */
    protected function get_posted_aft_field( string $field_name, int $max_length ): string
    {
        $value = $this->get_checkout_request_value( $field_name );

        if ( '' === $value ) {
            return '';
        }

        $value = trim( sanitize_text_field( wp_unslash( $value ) ) );

        return mb_substr( $value, 0, $max_length );
    }

    /**
     * Reads a checkout field from either classic form POST data or the Blocks Store API payload.
     *
     * @param string $field_name
     *
     * @return string
     */
    protected function get_checkout_request_value( string $field_name ): string
    {
        if ( isset( $_POST[ $field_name ] ) && is_scalar( $_POST[ $field_name ] ) ) {
            return (string) $_POST[ $field_name ];
        }

        $request_body = $this->get_parsed_checkout_request_body();

        if ( isset( $request_body[ $field_name ] ) && is_scalar( $request_body[ $field_name ] ) ) {
            return (string) $request_body[ $field_name ];
        }

        if ( isset( $request_body['payment_data'] ) && is_array( $request_body['payment_data'] ) ) {
            $payment_data_value = $this->extract_checkout_value_from_payment_data( $request_body['payment_data'], $field_name );
            if ( '' !== $payment_data_value ) {
                return $payment_data_value;
            }
        }

        if (
            isset( $request_body['extensions']['ngenius'][ $field_name ] )
            && is_scalar( $request_body['extensions']['ngenius'][ $field_name ] )
        ) {
            return (string) $request_body['extensions']['ngenius'][ $field_name ];
        }

        return '';
    }

    /**
     * Parses and caches the raw checkout request body.
     *
     * @return array<string, mixed>
     */
    private function get_parsed_checkout_request_body(): array
    {
        if ( null !== $this->parsed_checkout_request_body ) {
            return $this->parsed_checkout_request_body;
        }

        $this->parsed_checkout_request_body = array();

        $raw_request_body = file_get_contents( 'php://input' );
        if ( ! is_string( $raw_request_body ) || '' === trim( $raw_request_body ) ) {
            return $this->parsed_checkout_request_body;
        }

        $decoded_request_body = json_decode( $raw_request_body, true );
        if ( is_array( $decoded_request_body ) ) {
            $this->parsed_checkout_request_body = $decoded_request_body;
        }

        return $this->parsed_checkout_request_body;
    }

    /**
     * Extracts a specific value from Store API payment_data payloads.
     *
     * Supports both associative arrays and arrays of key/value objects.
     *
     * @param array<int|string, mixed> $payment_data
     * @param string                   $field_name
     *
     * @return string
     */
    private function extract_checkout_value_from_payment_data( array $payment_data, string $field_name ): string
    {
        if ( isset( $payment_data[ $field_name ] ) && is_scalar( $payment_data[ $field_name ] ) ) {
            return (string) $payment_data[ $field_name ];
        }

        foreach ( $payment_data as $payment_data_entry ) {
            if (
                is_array( $payment_data_entry )
                && isset( $payment_data_entry['key'], $payment_data_entry['value'] )
                && $payment_data_entry['key'] === $field_name
                && is_scalar( $payment_data_entry['value'] )
            ) {
                return (string) $payment_data_entry['value'];
            }
        }

        return '';
    }

    /**
     * Validates the posted AFT checkout fields.
     *
     * @return bool
     */
    protected function validate_aft_checkout_fields(): bool
    {
        if ( ! $this->is_aft_checkout_enabled() ) {
            return true;
        }

        $recipient_name = $this->get_posted_aft_field( 'ngenius_aft_recipient_name', 30 );

        if ( '' === $recipient_name ) {
            wc_add_notice(
                __( 'Recipient Name is required for this payment method.', 'ngenius' ),
                'error'
            );

            return false;
        }

        return true;
    }

    /**
     * WooCommerce validation hook for gateway checkout fields.
     *
     * @return bool
     */
    public function validate_fields(): bool
    {
        return $this->validate_aft_checkout_fields();
    }

    public function payment_fields()
    {
        $html = new stdClass();
        $recipient_name = $this->get_posted_aft_field( 'ngenius_aft_recipient_name', 30 );
        $aft_purpose    = $this->get_posted_aft_field( 'ngenius_aft_purpose', 12 );

        parent::payment_fields();
        if (isset($html->html)) {
            echo esc_html($html->html);
        }

        // ── AFT Checkout Field Injection ──────────────────────────────────────
        if ( $this->is_aft_checkout_enabled() ) {
            ?>
            <fieldset class="ngenius-aft-fields" style="margin-top:1em;">
                <legend style="font-weight:600; margin-bottom:0.5em;">
                    <?php esc_html_e( 'Beneficiary Details', 'ngenius' ); ?>
                </legend>
                <p class="form-row form-row-wide" style="margin-bottom:0.75em;">
                    <?php esc_html_e( 'Provide the recipient details required for AFT cross-border payments.', 'ngenius' ); ?>
                </p>
                <p class="form-row form-row-wide ngenius-aft-recipient-name">
                    <label for="ngenius_aft_recipient_name">
                        <?php esc_html_e( 'Recipient Name', 'ngenius' ); ?>
                        <span class="required" aria-hidden="true">*</span>
                    </label>
                    <input
                        type="text"
                        id="ngenius_aft_recipient_name"
                        name="ngenius_aft_recipient_name"
                        maxlength="30"
                        value="<?php echo esc_attr( $recipient_name ); ?>"
                        autocomplete="off"
                        placeholder="<?php esc_attr_e( 'Enter recipient name', 'ngenius' ); ?>"
                        class="input-text"
                        aria-required="true"
                    />
                </p>
                <p class="form-row form-row-wide ngenius-aft-purpose">
                    <label for="ngenius_aft_purpose">
                        <?php esc_html_e( 'Purpose of Payment', 'ngenius' ); ?>
                        <span class="optional"><?php esc_html_e( '(optional)', 'ngenius' ); ?></span>
                    </label>
                    <input
                        type="text"
                        id="ngenius_aft_purpose"
                        name="ngenius_aft_purpose"
                        maxlength="12"
                        value="<?php echo esc_attr( $aft_purpose ); ?>"
                        autocomplete="off"
                        placeholder="<?php esc_attr_e( 'e.g. GIFT', 'ngenius' ); ?>"
                        class="input-text"
                    />
                </p>
            </fieldset>
            <?php
        }
    }

    /**
     * Add notice query variable
     *
     * @param string $location
     *
     * @return string
     */
    public function add_notice_query_var(string $location): string
    {
        remove_filter('redirect_post_location', array($this, 'add_notice_query_var'), 99);

        return add_query_arg(array('message' => false), $location);
    }

    /**
     * Processing order
     *
     * @param int $order_id
     *
     * @return array
     * @throws Exception
     * @global object $woocommerce
     */
    public function process_payment($order_id): array
    {
        include_once dirname(__FILE__) . '/request/class-network-international-ngenius-gateway-request-authorize.php';
        include_once dirname(__FILE__) . '/request/class-network-international-ngenius-gateway-request-sale.php';
        include_once dirname(__FILE__) . '/request/class-network-international-ngenius-gateway-request-purchase.php';
        include_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-authorize.php';
        include_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-purchase.php';
        include_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-sale.php';
        include_once dirname(__FILE__) . '/validator/class-network-international-ngenius-gateway-validator-response.php';

        // ── AFT Checkout Field Validation & Persistence ───────────────────────
        if ( $this->is_aft_checkout_enabled() ) {
            if ( ! $this->validate_aft_checkout_fields() ) {
                return [];
            }

            $recipient_name = $this->get_posted_aft_field( 'ngenius_aft_recipient_name', 30 );
            $aft_purpose    = $this->get_posted_aft_field( 'ngenius_aft_purpose', 12 );

            // Persist AFT fields on the order so request builders can read them.
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $order->update_meta_data( '_ngenius_aft_recipient_name', $recipient_name );
                $order->update_meta_data( '_ngenius_aft_purpose', $aft_purpose );
                $order->save_meta_data();
            }
        }
        // ── End AFT Validation ────────────────────────────────────────────────

        global $woocommerce;
        $order       = wc_get_order($order_id);
        $config       = new NetworkInternationalNgeniusGatewayConfig($this, $order);
        $token_class = new NetworkInternationalNgeniusGatewayRequestToken($config);
        $data        = [];


        if ($config->is_complete()) {
            $token = $token_class->get_access_token();
            if ($token && !is_wp_error($token)) {
                $config->set_token($token);

                $payment_action = $config->get_payment_action();
                switch ($payment_action) {
                    case 'authorize':
                        $request_class = new NetworkInternationalNgeniusGatewayRequestAuthorize($config);
                        $request_http  = new NetworkInternationalNgeniusGatewayHttpAuthorize();
                        break;
                    case 'sale':
                        $request_class = new NetworkInternationalNgeniusGatewayRequestSale($config);
                        $request_http  = new NetworkInternationalNgeniusGatewayHttpSale();
                        break;
                    case 'purchase':
                    default:
                        $request_class = new NetworkInternationalNgeniusGatewayRequestPurchase($config);
                        $request_http  = new NetworkInternationalNgeniusGatewayHttpPurchase();
                        break;
                }


                $validator = new NetworkInternationalNgeniusGatewayValidatorResponse();

                $tokenRequest = $request_class->build($order);

                $transferClass = new NgeniusHttpTransfer(
                    $tokenRequest['request']['uri'],
                    $config->get_http_version(),
                    $tokenRequest['request']['method'],
                    $tokenRequest['request']['data']
                );

                $transferClass->setPaymentHeaders($token);

                $this->log(
                        'N-GENIUS Request: aft_attached=' .
                        (empty($tokenRequest['request']['data']['aftInternationalData']) ? 'no' : 'yes')
                );

                if (is_wp_error($tokenRequest['token'])) {
                    $this->checkoutErrorThrow('Invalid Server Config');
                }

                $response = $request_http->place_request($transferClass);

                $result = $validator->validate($response);

                if ($result) {
                    $this->save_data($order);
                    $woocommerce->cart->empty_cart();
                    $data = array(
                        'result'   => 'success',
                        'redirect' => $result,
                    );
                }
            } else {
                $errorMsg = $token->errors['error'][0];

                if ($errorMsg === '') {
                    $errorMsg = 'Invalid configuration';
                }
                $this->checkoutErrorThrow("Error! " . $errorMsg . ".");
            }
        } else {
            $this->checkoutErrorThrow("Error! Invalid configuration.");
        }

        return $data;
    }

    /**
     * @throws Exception
     */
    private function checkoutErrorThrow($message)
    {
        throw new Exception(wp_kses_post($message));
    }

    /**
     * Save data
     *
     * @param object $order
     *
     * @global object $wp_session
     * @global object $wpdb
     */
    public function save_data(object $order)
    {
        global $wpdb;
        global $wp_session;

        $log      = wc_get_logger();
        $ctx      = ['source' => 'ngenius'];
        $order_id = $order->get_id();

        // ── 1. Read session data ──────────────────────────────────────────────
        // Prefer WC()->session (reliable, always available in payment flows).
        $ngenius_session_data = [];

        if (function_exists('WC') && WC()->session) {
            $wc_data = WC()->session->get('ngenius_order_data');
            if (! empty($wc_data) && is_array($wc_data)) {
                $ngenius_session_data = $wc_data;
                $log->debug('[N-Genius] save_data: read from WC session', $ctx);
            }
        }

        // Fallback: legacy $wp_session global (plain array or ArrayAccess object).
        if (empty($ngenius_session_data)) {
            if (isset($wp_session) && ( is_array($wp_session) || $wp_session instanceof ArrayAccess ) && isset($wp_session['ngenius'])) {
                $ngenius_session_data = (array) $wp_session['ngenius'];
                $log->debug('[N-Genius] save_data: read from $wp_session fallback', $ctx);
            }
        }

        if (empty($ngenius_session_data)) {
            $log->warning('[N-Genius] save_data: no session data found for order_id=' . $order_id, $ctx);
        }

        // ── 2. Build DB payload ───────────────────────────────────────────────
        $reference = $ngenius_session_data['reference'] ?? '';
        $cache_key = 'ngenius_order_' . ( $reference ?: $order_id );

        $data = array_merge(
            $ngenius_session_data,
            [
                'order_id' => $order_id,
                'currency' => $order->get_currency(),
                'amount'   => $order->get_total(),
            ]
        );

        // ── 3. Persist to DB (skip only on genuine cache hit) ─────────────────
        $cached_data = wp_cache_get($cache_key, 'ngenius');

        if ($cached_data === false) {
            // Drop any column the table does not have (e.g. migration failed or has not run yet).
            $data = network_international_ngenius_filter_columns($data);

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $result = $wpdb->replace(NETWORK_INTERNATIONAL_NGENIUS_TABLE, $data);

            if ($result === false) {
                $log->error(
                    '[N-Genius] save_data: DB replace FAILED for order_id=' . $order_id
                    . ' reference=' . $reference
                    . ' | last_error=' . $wpdb->last_error,
                    $ctx
                );
            } else {
                $log->debug(
                    '[N-Genius] save_data: saved — order_id=' . $order_id . ' reference=' . $reference,
                    $ctx
                );
                wp_cache_set($cache_key, $data, 'ngenius');

                // Clear the WC session slot now that the row is persisted.
                if (function_exists('WC') && WC()->session) {
                    WC()->session->__unset('ngenius_order_data');
                }
            }
        } else {
            $log->debug('[N-Genius] save_data: skipped DB write (cache hit) for key=' . $cache_key, $ctx);
        }
    }

    /**
     * Update data
     *
     * @param array $data
     * @param array $where
     *
     * @global object $wpdb
     */
    public function updateData(array $data, array $where): void
    {
        global $wpdb;

        // Define a unique cache key based on the update data and conditions
        $cache_key = 'ngenius_' . md5(serialize($where));

        // Perform the database update
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $data    = network_international_ngenius_filter_columns($data);
        $updated = $wpdb->update(NETWORK_INTERNATIONAL_NGENIUS_TABLE, $data, $where);

        // If the update is successful, update the cache
        if ($updated !== false) {
            wp_cache_set($cache_key, $data, 'ngenius_cache');
        }
    }

    /**
     * Processes and saves options.
     * If there is an error thrown, will continue to save and validate fields, but will leave the error field out.
     *
     * @return bool was anything saved?
     */
    public function processAdminOptions(): bool
    {
        $saved = parent::process_admin_options();
        foreach ($this->get_errors() as $error) {
            $this->add_ngenius_settings_error('ngenius_error', esc_attr('settings_updated'), $error, 'error');
            add_action('admin_notices', 'network_international_ngenius_print_errors');
        }
        if ('yes' === $this->get_option('enabled', 'no')) {
            if (empty($this->get_option('outletRef'))) {
                $this->add_ngenius_settings_error(
                    'ngenius_error',
                    esc_attr('settings_updated'),
                    __('Invalid Reference ID', 'ngenius'),
                    'error'
                );
            }
            if (empty($this->get_option('apiKey'))) {
                $this->add_ngenius_settings_error(
                    'ngenius_error',
                    esc_attr('settings_updated'),
                    __('Invalid API Key', 'ngenius'),
                    'error'
                );
            }
            add_action('admin_notices', 'network_international_ngenius_print_errors');
        }
        if ('yes' !== $this->get_option('debug', 'no')) {
            $this->logger->clear('ngenius');
        }

        return $saved;
    }

    /**
     * Keeps the saved Outlet Reference ID when the field is submitted empty: the save of that field is refused.
     *
     * @param string $key Field key
     * @param string|null $value Posted value
     *
     * @return string
     * @throws Exception When a saved Outlet Reference ID would be emptied.
     */
    public function validate_outletRef_field($key, $value)
    {
        $value = $this->validate_text_field($key, $value);
        if ('' === $value && '' !== (string)$this->get_option($key)) {
            throw new Exception(esc_html__('Invalid Reference ID', 'ngenius'));
        }

        return $value;
    }

    /**
     * Keeps the saved API Key when the field is submitted empty, as the saved key is never sent back to the page.
     *
     * @param string $key Field key
     * @param string|null $value Posted value
     *
     * @return string
     */
    public function validate_apiKey_field($key, $value)
    {
        $value = $this->validate_password_field($key, $value);

        return '' === $value ? (string)$this->get_option($key) : $value;
    }

    /**
     * Generates the API Key field without the saved key in it.
     *
     * @param string $key Field key
     * @param array $data Field data
     *
     * @return string
     */
    public function generate_password_html($key, $data)
    {
        $saved                = $this->get_option($key);
        $this->settings[$key] = '';
        if ('' !== (string)$saved) {
            $data['placeholder'] = str_repeat('*', 16);
        }
        $html                 = parent::generate_password_html($key, $data);
        $this->settings[$key] = $saved;

        return $html;
    }

    /**
     * Add settings error using WordPress native functionality
     *
     * @param string $setting Setting name
     * @param string $code Error code
     * @param string $message Error message
     * @param string $type Error type (error, warning, info, success)
     */
    public function add_ngenius_settings_error($setting, $code, $message, $type = 'error')
    {
        // Ensure we're in admin context and the function is available
        if (is_admin() && !function_exists('add_settings_error')) {
            require_once ABSPATH . 'wp-admin/includes/template.php';
        }

        // Check if function exists before calling it
        if (function_exists('add_settings_error')) {
            add_settings_error($setting, $code, $message, $type);
        } else {
            // Fallback to WooCommerce admin notices
            WC_Admin_Notices::add_custom_notice($setting, $message);
        }
    }

    /**
     * Catch response from N-Genius
     */
    public function update_ngenius_response()
    {
        $order_ref = filter_input(INPUT_GET, 'ref', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        wc_get_logger()->debug(
            '[N-Genius] update_ngenius_response: callback fired — ref=' . ( $order_ref ?: '(empty)' ),
            [ 'source' => 'ngenius' ]
        );

        include_once plugin_dir_path(__FILE__) . '/class-network-international-ngenius-gateway-payment.php';
        $payment = new NetworkInternationalNgeniusGatewayPayment();
        $payment->execute($order_ref);
        die;
    }

    /**
     * Cron Job Action
     */
    public function cron_order_update()
    {
        include_once plugin_dir_path(__FILE__) . '/class-network-international-ngenius-gateway-payment.php';
        $payment = new NetworkInternationalNgeniusGatewayPayment();

        $cronSuccess = $payment->order_update();
        if ($cronSuccess) {
            $this->log('Cron updated the orders: ' . $cronSuccess);
        }
    }

    /**
     * Can the order be refunded?
     *
     * @param WC_Order $order Order object.
     *
     * @return bool
     */
    public function can_refund_order($order): bool
    {
        $order_item = $this->fetch_order($order->get_id());

        if (is_null($order_item)) {
            return false;
        }

        if (in_array($order_item->status, array('ng-complete', 'ng-captured', 'ng-part-refunded'), true)) {
            return true;
        }

        return false;
    }

    /**
     * Fetch Order details.
     *
     * @param int $order_id
     * @return object|null
     */
    public function fetch_order(int $order_id)
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'ngenius_networkinternational';

        // Define a unique cache key
        $cache_key = 'ngenius_order_' . $order_id;

        // Try to get the order data from cache
        $order = wp_cache_get($cache_key, 'ngenius_orders');

        if ($order === false) {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // Custom table query and constant table name are required for N-Genius data.
            $order = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$table_name} WHERE order_id = %d",
                    $order_id
                )
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            wp_cache_set($cache_key, $order, 'ngenius_orders', 3600);
        }

        return $order;
    }

    public function validate_complete($config, $token_class, $order, $order_item, $ngenius_state)
    {
        if ($config->is_complete()) {
            $token = $token_class->get_access_token();
            if ($token && !is_wp_error($token)) {
                $config->set_token($token);
                if ($ngenius_state['ngenius_capture']) {
                    $this->ngenius_capture($order, $config, $order_item);
                } elseif ($ngenius_state['ngenius_void']) {
                    $this->ngenius_void($order, $config, $order_item);
                }
                WC_Admin_Notices::add_custom_notice('ngenius', $this->message);
            } else {
                $this->message = 'Failed! Unable to obtain an access token from the payment gateway.';
                if (is_wp_error($token) && $token->get_error_message() !== '') {
                    $this->message .= ' (' . $token->get_error_message() . ')';
                }
                WC_Admin_Notices::add_custom_notice('ngenius', esc_html($this->message));
            }
        } else {
            $this->message = 'Payment gateway credential are not configured properly.';
            WC_Admin_Notices::add_custom_notice('ngenius', $this->message);
        }
    }

    /**
     * Process Capture
     *
     * @param WC_Order $order
     * @param NetworkInternationalNgeniusGatewayConfig $config
     * @param object $orderItem
     */
    public function ngenius_capture(WC_Order $order, NetworkInternationalNgeniusGatewayConfig $config, object $orderItem)
    {
        include_once dirname(__FILE__) . '/request/class-network-international-ngenius-gateway-request-capture.php';
        include_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-capture.php';
        include_once dirname(__FILE__) . '/validator/class-network-international-ngenius-gateway-validator-capture.php';

        $requestClass = new NetworkInternationalNgeniusGatewayRequestCapture($config);
        $requestHttp  = new NetworkInternationalNgeniusGatewayHttpCapture();
        $validator    = new NetworkInternationalNgeniusGatewayValidatorCapture();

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

        if (isset($result['status']) && $result['status'] === "failed") {
            $this->message = $result['message'] ?? 'The capture transaction failed.';
            $order->add_order_note($this->message);

            return;
        }

        $currencyCode = $orderItem->currency;

        $capturedAmount = $result['captured_amt'];
        $totalCaptured  = $result['total_captured'];

        ValueFormatter::formatCurrencyDecimals($currencyCode, $capturedAmount);

        $data                 = [];
        $data['status']       = $result['orderStatus'];
        $data['state']        = $result['state'];
        $data['captured_amt'] = $totalCaptured;
        $data['capture_id']   = $result['transaction_id'];

        // Persist masked_virtual_pan when present in the capture response.
        if (!empty($result['masked_virtual_pan'])) {
            $data['masked_virtual_pan'] = $result['masked_virtual_pan'];
            $this->log(
                'N-GENIUS KSA Capture: maskedVirtualPan found in capture response – masked_virtual_pan=present: '
                . ' (order #' . $orderItem->order_id . ')',
                'debug'
            );
        } else {
            $this->log(
                'N-GENIUS KSA Capture: maskedVirtualPan not present in capture response for order #' . $orderItem->order_id . ' (non-wallet or UAE payment).',
                'debug'
            );
        }

        $this->updateData($data, array('nid' => $orderItem->nid));

        global $wpdb;
        if (!empty($wpdb->last_error)) {
            $this->log(
                'N-GENIUS KSA Capture: DB updateData ERROR for order #' . $orderItem->order_id . ' – ' . $wpdb->last_error,
                'error'
            );
        } else {
            $this->log(
                'N-GENIUS KSA Capture: DB updateData successful for order #' . $orderItem->order_id . ' (nid: ' . $orderItem->nid . ').',
                'debug'
            );
        }
        $order_message = 'Captured an amount ' . $currencyCode . $capturedAmount;
        $this->message = 'Success! ' . $order_message . ' of an order #' . $orderItem->order_id;
        $order_message .= ' | Transaction ID: ' . $result['transaction_id'];
        $order->payment_complete($result['transaction_id']);
        if (!$order->get_date_paid('edit')) {
            $order->set_date_paid(time());
        }
        $order->update_status($result['orderStatus']);
        $order->add_order_note($order_message);
        $eMailer = new WC_Emails();
        $eMailer->customer_invoice($order);
    }
    /**
     * Display custom payment method icon.
     *
     * @return string
     */
    public function get_icon()
    {
        $plugin_url = plugin_dir_url(dirname(__FILE__));
        $logo_url   = $plugin_url . 'resources/network_logo.png';

        $icon = '<img src="' . esc_url($logo_url) . '" alt="' . esc_attr($this->get_title()) . '" style="height: 18px;vertical-align: middle;" />';

        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    /**
     * Enqueue frontend JS for AFT checkout fields on CLASSIC checkout only.
     * WooCommerce Blocks checkout uses React components and is handled separately.
     * The script is only registered/enqueued when AFT is enabled.
     */
    public function enqueue_checkout_assets(): void
    {
        if ( ! is_checkout() || ! $this->is_aft_checkout_enabled() ) {
            return;
        }

        // Only load for classic checkout, not Blocks checkout.
        if ( $this->is_blocks_checkout() ) {
            return;
        }

        wp_enqueue_script(
                'ngenius-aft-checkout-js',
                NETWORK_INTERNATIONAL_NGENIUS_URL . '/resources/js/ngenius-aft-checkout.js',
                array( 'jquery' ),
                NETWORK_INTERNATIONAL_NGENIUS_VERSION,
                true
        );

        wp_localize_script(
                'ngenius-aft-checkout-js',
                'ngeniusAftCheckout',
                array(
                        'gatewayId'       => $this->id,
                        'requiredMessage' => __( 'Recipient Name is required for this payment method.', 'ngenius' ),
                )
        );
    }

    /**
     * Detects if the current checkout page is using WooCommerce Blocks.
     *
     * @return bool
     */
    private function is_blocks_checkout(): bool
    {
        // Check if Blocks plugin is active and checkout block is being used
        if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Blocks' ) ) {
            return false;
        }

        // Check if the page content contains the checkout block
        $post = get_queried_object();
        if ( ! $post || ! isset( $post->post_content ) ) {
            return false;
        }

        // Check for the checkout block in page content
        return strpos( $post->post_content, 'wp:woocommerce/checkout' ) !== false
               || has_block( 'woocommerce/checkout', $post );
    }
}
