<?php

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }

    if (!defined('ABSPATH')) {
        exit;
    }
});

use Automattic\WooCommerce\Admin\Overrides\Order;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;
use Ngenius\NgeniusCommon\NgeniusOrderStatuses;
use Ngenius\NgeniusCommon\Processor\ApiProcessor;

$f = dirname(__DIR__, 1);
require_once "$f/vendor/autoload.php";

/**
 * NetworkInternationalNgeniusGatewayPayment class.
 */
class NetworkInternationalNgeniusGatewayPayment
{
    /**
     * N-Genius states
     */
    public const NGENIUS_STARTED    = 'STARTED';
    public const NGENIUS_AUTHORISED = 'AUTHORISED';
    public const NGENIUS_CAPTURED   = 'CAPTURED';
    public const NGENIUS_PURCHASED  = 'PURCHASED';
    public const NGENIUS_FAILED     = 'FAILED';
    public const NGENIUS_CANCELED   = 'CANCELED';
    public const NGENIUS_EMBEDED    = '_embedded';
    public const NGENIUS_LINKS      = '_links';
    public const NGENIUS_AWAIT_3DS  = 'AWAIT_3DS';
    public const NGENIUS_CRON       = 'CRON';
    public const NGENIUS_CRON_FAILED = 'CRON_FAILED';
    public const NGENIUS_PROCESS_FAILED = 'PROCESS_FAILED';
    private const MAX_CRON_RETRIES   = 5;
    private const RETRY_TTL_SECONDS  = 604800; // 7 days in seconds

    /**
     *
     * @var array Order Status
     */
    protected array $orderStatus;

    /**
     *
     * @var string N-Genius state
     */
    protected string $ngeniusState = '';

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->orderStatus = NgeniusOrderStatuses::orderStatuses('N-Genius', 'ng');
    }

    /**
     * Execute action.
     *
     * @param string $order_ref Order reference
     */
    public function execute($order_ref): void
    {
        global $woocommerce;
        $log = wc_get_logger();
        $ctx = ['source' => 'ngenius'];

        $redirect_url = wc_get_checkout_url();
        if (empty($order_ref)) {
            $log->warning('[N-Genius] execute: order_ref is empty — cannot process callback', $ctx);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $order_item = $this->fetch_order_by_reference($order_ref);
        if (!$order_item || !isset($order_item->order_id)) {
            $log->warning('[N-Genius] execute: no DB row found for order_ref=' . $order_ref, $ctx);
            wp_safe_redirect($redirect_url);
            exit;
        }

        if (!$this->is_valid_signed_callback_request((int) $order_item->order_id)) {
            $log->warning(
                'N-GENIUS: Blocked unsigned or invalid callback request for ref ' . sanitize_text_field($order_ref),
                $ctx
            );
            wp_safe_redirect($redirect_url);
            exit;
        }

        $config = new NetworkInternationalNgeniusGatewayConfig(new NetworkInternationalNgeniusGateway());

        if ($config->get_debug_mode() === 'yes') {
            $log->debug('[N-Genius] execute: debug mode is on — skipping callback processing', $ctx);
            wc_add_notice(__('This is a cron debugging test, the order is still pending.', 'ngenius'), 'notice');
            wp_safe_redirect($redirect_url);
            exit;
        }

        $log->debug(
            '[N-Genius] execute: redirect callback received — order_ref=' . $order_ref
            . ' order_id=' . $order_item->order_id,
            $ctx
        );

        try {
            $result = $this->get_response_api($order_ref);
        } catch (InvalidArgumentException $e) {
            wc_get_logger()->error(
                'N-GENIUS: Failed to fetch order for ref ' . sanitize_text_field($order_ref) . ': ' . $e->getMessage(),
                array('source' => 'ngenius')
            );
            wc_add_notice(__('We could not confirm your payment status. Please contact the store.', 'ngenius'), 'error');
            $result = false;
        }

        if (!$result) {
            $log->warning('[N-Genius] execute: get_response_api returned empty/false for order_ref=' . $order_ref, $ctx);
            wp_safe_redirect($redirect_url);
            exit;
        }

        $paymentState = $result->{self::NGENIUS_EMBEDED}->payment[0]->state ?? 'UNKNOWN';
        $action       = $result->action ?? '';
        $log->debug(
            '[N-Genius] execute: payment state=' . $paymentState . ' action=' . $action,
            $ctx
        );

        $responseArray = $this->objectToArray($result);
        if (isset($result->{self::NGENIUS_EMBEDED}->payment) && is_array($result->{self::NGENIUS_EMBEDED}->payment)) {
            $apiProcessor = new ApiProcessor($responseArray);
            $ksa_data     = $this->extract_ksa_metadata($result);
            $order        = $this->process_order($apiProcessor, $order_item, $result->action ?? '', false, $ksa_data);

            if ($order instanceof WC_Order) {
                $log->debug('[N-Genius] execute: order processed, redirecting to thank-you page (order_id=' . $order->get_id() . ')', $ctx);
                $redirect_url = $order->get_checkout_order_received_url();
            } else {
                $log->warning('[N-Genius] execute: process_order did not return a WC_Order for order_ref=' . $order_ref, $ctx);
                if (is_wp_error($order)) {
                    wc_add_notice(__('We could not confirm your payment status. Please contact the store.', 'ngenius'), 'error');
                }
            }
        } else {
            $log->warning('[N-Genius] execute: no payment object in response for order_ref=' . $order_ref, $ctx);
        }
        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Validates callback signature generated in merchantAttributes.redirectUrl.
     *
     * @param int $expected_order_id
     * @return bool
     */
    private function is_valid_signed_callback_request(int $expected_order_id): bool
    {
        $order_id = (int) filter_input(INPUT_GET, 'oid', FILTER_VALIDATE_INT);
        $signature = (string) filter_input(INPUT_GET, 'ngenius_sig', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if ($order_id <= 0 || empty($signature) || $order_id !== $expected_order_id) {
            return false;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return false;
        }

        $expected_signature = hash_hmac(
            'sha256',
            $order_id . '|' . (string) $order->get_order_key(),
            wp_salt('auth')
        );

        return hash_equals($expected_signature, $signature);
    }

    public function update_order_status($action, $order, ApiProcessor $apiProcessor)
    {
        $capture_id      = '';
        $captured_amt    = 0;
        $data_table_data = array();

        $apiProcessor->processPaymentAction($action, $this->ngeniusState);

        if ($apiProcessor->isPaymentConfirmed()) {
            if ($action === "AUTH") {
                $this->order_authorize($order);
            } elseif ($action === "SALE" || $action === "PURCHASE") {
                list($captured_amt, $capture_id, $order, $sendInvoice) = $this->order_sale($order, $apiProcessor);
            }
            $data_table['status'] = $order->get_status();

            $config = new NetworkInternationalNgeniusGatewayConfig(new NetworkInternationalNgeniusGateway());

            if ($config->get_default_complete_order_status() === "yes") {
                $order->update_status('processing');
            }
        } elseif (self::NGENIUS_STARTED === $this->ngeniusState) {
            $data_table['status'] = substr($this->orderStatus[0]['status'], 3);
            $order->update_status($this->orderStatus[2]['status'], 'The transaction has been canceled.');
            $order->update_status('failed');
        } else {
            $failure_note = 'The transaction has been failed.';
            if (AFT_Helper::is_missing_data_decline($apiProcessor->getPaymentResult())) {
                $failure_note = AFT_Helper::MISSING_DATA_DECLINE_MESSAGE;
                $order->update_meta_data('_ngenius_aft_decline_reason', $failure_note);
            }
            $order->update_status($this->orderStatus[2]['status'], $failure_note);
            $order->update_status('failed');
            $data_table['status'] = substr($this->orderStatus[2]['status'], 3);
        }

        $data_table_data['capture_id']   = $capture_id;
        $data_table_data['captured_amt'] = $captured_amt;
        $data_table_data['data_table']   = $data_table;

        return [$data_table_data, $sendInvoice ?? ''];
    }

    /**
     * Process Order.
     *
     * @param ApiProcessor $apiProcessor
     * @param object $order_item
     * @param string $action
     * @param bool $abandoned_order
     * @param array $ksa_data Optional KSA wallet metadata to persist.
     *
     * @return WC_Order|WP_Error|null
     */
    public function process_order(ApiProcessor $apiProcessor, $order_item, $action, $abandoned_order = false, array $ksa_data = [])
    {
        $data_table = [];
        $order      = null;
        if ($order_item && isset($order_item->order_id)) {
            $payment_id = $apiProcessor->getPaymentId();
            $lock_name = $this->acquire_order_lock((int) $order_item->order_id);
            try {
                if ($lock_name === null) {
                    wc_get_logger()->debug(
                        "N-GENIUS: Order #" . $order_item->order_id . " lock timeout, skipping"
                    );

                    return wc_get_order($order_item->order_id) ?: null;
                }

                $order = wc_get_order($order_item->order_id);
                if ($order instanceof WC_Order) {
                    $allow_late_recovery = !$abandoned_order && $apiProcessor->isPaymentConfirmed();

                    if ($this->is_already_processed((int) $order_item->nid, $allow_late_recovery)) {
                        wc_get_logger()->debug(
                            "N-GENIUS: Order #" . $order_item->order_id . " already processed, skipping"
                        );

                        return $order;
                    }

                    try {
                        list($data_table_data) = $this->update_order_status($action, $order, $apiProcessor);
                    } catch (\Throwable $e) {
                        // The order may already be marked paid, with notes and emails sent. Retire the row so
                        // neither the cron nor a reloaded return URL runs those side effects again.
                        $this->mark_process_failed((int) $order_item->nid, $payment_id, $order, $e);

                        return new WP_Error('ngenius_process_failed', 'Order update failed after payment check');
                    }
                    $data_table                 = $data_table_data['data_table'];
                    $data_table['payment_id']   = $payment_id;
                    $data_table['captured_amt'] = $data_table_data['captured_amt'];
                    $data_table['capture_id']   = $data_table_data['capture_id'];

                    // Merge KSA wallet metadata when present (nullable – safe for UAE / non-wallet orders).
                    if (!empty($ksa_data)) {
                        wc_get_logger()->debug(
                            'N-GENIUS KSA: Merging metadata into DB update for order #' . $order_item->order_id
                            . ' – fields: ' . implode(', ', array_keys($ksa_data)),
                            ['source' => 'ngenius']
                        );
                        $data_table = array_merge($data_table, $ksa_data);
                    } else {
                        wc_get_logger()->debug(
                            'N-GENIUS KSA: No KSA metadata to merge for order #' . $order_item->order_id . ' (UAE or non-wallet payment).',
                            ['source' => 'ngenius']
                        );
                    }

                    $updated = $this->update_table($data_table, (int) $order_item->nid, $abandoned_order);

                    if ($updated) {
                        wc_get_logger()->debug(
                            'N-GENIUS KSA: DB update successful for order #' . $order_item->order_id . ' (nid: ' . $order_item->nid . ').',
                            ['source' => 'ngenius']
                        );
                    } else {
                        wc_get_logger()->error(
                            'N-GENIUS KSA: DB update FAILED for order #' . $order_item->order_id . ' (nid: ' . $order_item->nid . '). Check wpdb last_error.',
                            ['source' => 'ngenius']
                        );
                    }

                    delete_transient('ngenius_cron_retries_' . (int) $order_item->nid);

                    return $order;
                } else {
                    $this->mark_cron_failed((int) $order_item->nid);
                    $order = new WP_Error('ngenius_error', 'Order Not Found');
                    wc_get_logger()->debug("N-GENIUS: Platform order not found");
                }
            } finally {
                $this->release_order_lock($lock_name);
            }
        }

        return $order;
    }

    /**
     * Reads the N-Genius row straight from the DB (bypassing caches) to see whether another request
     * already recorded this payment's outcome. Allows recovery if the cron previously marked the row
     * CANCELED and a late return arrives with a confirmed payment.
     */
    private function is_already_processed(int $nid, bool $allow_late_recovery = false): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT state, payment_id FROM ' . NETWORK_INTERNATIONAL_NGENIUS_TABLE . ' WHERE nid = %d', $nid)
        );

        if ($row && $row->state === self::NGENIUS_PROCESS_FAILED) {
            return true;
        }

        if (!$row || empty($row->payment_id)) {
            return false;
        }

        if (in_array($row->state, [self::NGENIUS_STARTED, self::NGENIUS_CRON], true)) {
            return false;
        }

        if ($allow_late_recovery && $row->state === self::NGENIUS_CANCELED) {
            return false;
        }

        return true;
    }

    /**
     * Permanently removes an unrecoverable row from the pending-order cron queue.
     */
    private function mark_cron_failed(int $nid, ?WC_Order $order = null): void
    {
        $this->retire_row($nid, ['state' => self::NGENIUS_CRON_FAILED]);

        if ($order instanceof WC_Order) {
            $order->add_order_note(
                'N-Genius pending-order cron could not verify payment after maximum retries. Order left Pending for manual review.'
            );
        }
    }

    /**
     * Retires a row whose order update threw part-way through. Recording the payment ID and a terminal
     * state keeps the cron from picking it up again and makes is_already_processed() skip it.
     */
    private function mark_process_failed(int $nid, string $payment_id, WC_Order $order, \Throwable $e): void
    {
        wc_get_logger()->error(
            'N-GENIUS: Order update failed part-way for nid ' . $nid . ', marking ' . self::NGENIUS_PROCESS_FAILED
            . ': ' . get_class($e) . ': ' . $e->getMessage(),
            array('source' => 'ngenius')
        );

        $this->retire_row($nid, ['state' => self::NGENIUS_PROCESS_FAILED, 'payment_id' => $payment_id]);

        try {
            $order->add_order_note(
                'N-Genius could not finish updating this order after checking the payment. '
                . 'Check the payment in the N-Genius portal and set the order status manually.'
            );
        } catch (\Throwable $noteError) {
            wc_get_logger()->error(
                'N-GENIUS: Could not add order note for nid ' . $nid . ': ' . $noteError->getMessage(),
                array('source' => 'ngenius')
            );
        }
    }

    /**
     * Writes a terminal state to a row and clears its retry counter and cached copies.
     */
    private function retire_row(int $nid, array $data): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $reference = $wpdb->get_var(
            $wpdb->prepare('SELECT reference FROM ' . NETWORK_INTERNATIONAL_NGENIUS_TABLE . ' WHERE nid = %d', $nid)
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            NETWORK_INTERNATIONAL_NGENIUS_TABLE,
            $data,
            ['nid' => $nid],
            array_fill(0, count($data), '%s'),
            ['%d']
        );
        delete_transient('ngenius_cron_retries_' . $nid);
        wp_cache_delete('ngenius_order_' . $nid, 'ngenius_orders');
        if (!empty($reference)) {
            wp_cache_delete('ngenius_order_ref_' . md5($reference), 'ngenius_orders');
        }
    }

    /**
     * Acquires a per-order MySQL named lock.
     *
     * @return string|null Lock name, or null if the lock could not be obtained.
     */
    private function acquire_order_lock(int $order_id): ?string
    {
        global $wpdb;

        $lock_name = 'ngenius_' . md5($wpdb->prefix . $order_id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 15));

        return (string) $acquired === '1' ? $lock_name : null;
    }

    private function release_order_lock(?string $lock_name): void
    {
        global $wpdb;

        if ($lock_name !== null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        }
    }

    /**
     * Atomically moves a row from STARTED to CRON so only one process can claim it.
     */
    private function claim_cron_row(int $nid): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $affected = $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . NETWORK_INTERNATIONAL_NGENIUS_TABLE
                . " SET state = %s WHERE nid = %d AND state = %s AND payment_id = ''",
                self::NGENIUS_CRON,
                $nid,
                self::NGENIUS_STARTED
            )
        );

        return $affected === 1;
    }

    /**
     * Returns a row still claimed by the cron (no outcome recorded) to STARTED so a later run retries it.
     */
    private function release_cron_claim(int $nid): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . NETWORK_INTERNATIONAL_NGENIUS_TABLE
                . " SET state = %s WHERE nid = %d AND state = %s AND payment_id = ''",
                self::NGENIUS_STARTED,
                $nid,
                self::NGENIUS_CRON
            )
        );
        wp_cache_delete('ngenius_order_' . $nid, 'ngenius_orders');
    }

    /**
     * Order Authorize.
     *
     * @param Order $order
     *
     * @return null
     */
    public function order_authorize($order)
    {
        if (self::NGENIUS_AUTHORISED === $this->ngeniusState) {
            $message = 'Authorised Amount: ' . $order->get_formatted_order_total();
            $order->payment_complete();
            // Nothing has been captured yet, so the order is not paid until the authorisation is captured.
            $order->set_date_paid(null);
            $order->update_status($this->orderStatus[4]['status']);
            $order->add_order_note($message);
        }
    }

    /**
     * Order Sale.
     *
     * @param object $order
     * @param array $paymentResult
     *
     * @return null|array
     */
    public function order_sale($order, ApiProcessor $apiProcessor)
    {
        $paymentResult = $apiProcessor->getPaymentResult();

        if (self::NGENIUS_CAPTURED === $this->ngeniusState) {
            $transaction_id = '';
            $embedded       = self::NGENIUS_EMBEDED;
            $capture        = "cnp:capture";
            if (isset($paymentResult[$embedded][$capture][0])) {
                $transaction_id = $apiProcessor->getTransactionId();
            }
            $message = 'Captured Amount: ' . $order->get_formatted_order_total(
            ) . ' | Transaction ID: ' . $transaction_id;
            $order->payment_complete($transaction_id);
            $order->update_status($this->orderStatus[3]['status']);
            $order->add_order_note($message);
            $order->save();

            $config = new NetworkInternationalNgeniusGatewayConfig(new NetworkInternationalNgeniusGateway());

            if ($config->get_default_complete_order_status() !== "yes") {
                $order->update_status('completed');
                $order->save();
            }
            $order->update_status($this->orderStatus[3]['status']);
            $order->save();

            return array($order->get_total(), $transaction_id, $order, true);
        } elseif (self::NGENIUS_PURCHASED === $this->ngeniusState) {
            $transaction_id = '';
            $message        = "Purchased Amount with action PURCHASED";
            $order->payment_complete($transaction_id);
            $order->update_status($this->orderStatus[3]['status']);
            $order->add_order_note($message);

            $this->sendCustomerInvoice($order);

            return array($order->get_total(), $transaction_id, $order, false);
        }
    }

    /**
     * @param $order
     *
     * @return void
     */
    public function sendCustomerInvoice($order): void
    {
        if (!class_exists('WC_Emails')) {
            return;
        }

        if (!$order) {
            return;
        }

        $mailer = WC()->mailer(); // Get the WooCommerce mailer
        $mails  = $mailer->get_emails(); // Get all the email classes

        if (isset($mails['WC_Email_Customer_Invoice'])) {
            $mails['WC_Email_Customer_Invoice']->trigger($order->get_id());
        }
    }

    /**
     * Gets Response API.
     *
     * @param string $order_ref
     *
     * @return array|boolean
     */
    public function get_response_api($order_ref)
    {
        include_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-abstract.php';
        include_once dirname(__FILE__) . '/config/class-network-international-ngenius-gateway-config.php';
        include_once dirname(__FILE__) . '/request/class-network-international-ngenius-gateway-request-token.php';
        include_once dirname(__FILE__) . '/http/class-network-international-ngenius-gateway-http-fetch.php';

        $log = wc_get_logger();
        $ctx = ['source' => 'ngenius'];

        $gateway     = new NetworkInternationalNgeniusGateway();
        $order       = $this->fetch_order_by_reference($order_ref);
        $config       = new NetworkInternationalNgeniusGatewayConfig($gateway, $order);
        $token_class = new NetworkInternationalNgeniusGatewayRequestToken($config);
        $token       = $token_class->get_access_token();

        if ($token && !is_wp_error($token)) {
            $fetch_class = new NetworkInternationalNgeniusGatewayHttpFetch();

            // Prefer the stored order_url (set at order creation time) so that
            // refunds always hit the exact gateway endpoint the order belongs to,
            // even if the plugin's API URL or outlet settings have since changed.
            if (! empty($order->order_url)) {
                $fetch_url = $order->order_url;
                $log->debug(
                    '[N-Genius] get_response_api: using stored order_url for fetch: ' . $fetch_url,
                    $ctx
                );
            } else {
                $fetch_url = $config->get_fetch_request_url($order_ref);
                $log->debug(
                    '[N-Genius] get_response_api: no stored order_url, using config fetch URL'
                    . ' (outlet=' . $config->get_outlet_reference_id() . '): ' . $fetch_url,
                    $ctx
                );
            }

            $transfer_class = new NgeniusHttpTransfer(
                $fetch_url,
                $config->get_http_version(),
                'GET'
            );

            $transfer_class->setPaymentHeaders($token);

            $response = $fetch_class->place_request($transfer_class);

            // If the fetch failed (e.g. 404 "Entity not found") and we don't have a stored
            // order_url, the order may have been created under different outlet settings.
            // Try the alternative outlet (primary ↔ override) as a fallback.
            if (is_wp_error($response) && empty($order->order_url)) {
                $alt_outlet_ref = $config->should_use_outlet_override_ref()
                    ? $gateway->get_option('outletRef')           // was using override → try primary
                    : $gateway->get_option('outlet_override_ref'); // was using primary  → try override

                if (!empty($alt_outlet_ref)) {
                    $alt_fetch_url = $config->get_api_url()
                        . sprintf('/transactions/outlets/%s/orders/%s', $alt_outlet_ref, $order_ref);
                    $log->debug(
                        '[N-Genius] get_response_api: primary outlet fetch failed, retrying with alt outlet: ' . $alt_fetch_url,
                        $ctx
                    );
                    $alt_transfer = new NgeniusHttpTransfer($alt_fetch_url, $config->get_http_version(), 'GET');
                    $alt_transfer->setPaymentHeaders($token);
                    $response = $fetch_class->place_request($alt_transfer);
                }
            }

            return $this->result_validator($response);
        }
    }

    /**
     * Result Validator.
     *
     * @param array $result
     *
     * @return array|boolean
     */
    public function result_validator($result)
    {
        if (is_wp_error($result)) {
            throw new InvalidArgumentException(wp_kses_post($result->get_error_message()));
        } else {
            if (isset($result->errors)) {
                return false;
            } else {
                $embedded           = self::NGENIUS_EMBEDED;
                $this->ngeniusState = $result->$embedded->payment[0]->state ?? '';

                return $result;
            }
        }
    }
    public function fetch_orders(string $whereClause, array $params = [], bool $use_cache = true): array
    {
        global $wpdb;

        $table = NETWORK_INTERNATIONAL_NGENIUS_TABLE;

        $cache_key = 'ngenius_orders_' . md5($whereClause . serialize($params));
        $cache_group = 'ngenius_orders';

        if ($use_cache) {
            $cached_results = wp_cache_get($cache_key, $cache_group);
            if ($cached_results !== false) {
                return $cached_results;
            }
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe constant.
        $sql = "SELECT * FROM {$table} WHERE {$whereClause}";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL query passed as variable, safely prepared.
        $prepared_sql = $wpdb->prepare($sql, ...$params);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Query is properly prepared and result is cached.
        $results = $wpdb->get_results($prepared_sql);

        $results = is_array($results) ? $results : [];

        if ($use_cache) {
            wp_cache_set($cache_key, $results, $cache_group, 3600);
        }

        return $results;
    }

    /**
     * Fetch Order details.
     *
     * @param string $order_ref
     * @return object|null
     */
    public function fetch_order_by_reference(string $order_ref)
    {
        global $wpdb;

        $cache_key   = 'ngenius_order_ref_' . md5($order_ref);
        $cache_group = 'ngenius_orders';

        $cached = wp_cache_get($cache_key, $cache_group);
        if ($cached !== false) {
            return $cached;
        }

        $table = NETWORK_INTERNATIONAL_NGENIUS_TABLE;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Query is properly prepared and result is cached.
        $sql = "SELECT * FROM {$table} WHERE reference = %s ORDER BY nid DESC LIMIT 1";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL query passed as variable, safely prepared.
        $prepared_sql = $wpdb->prepare($sql, $order_ref);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Query is properly prepared and result is cached.
        $result = $wpdb->get_row($prepared_sql);

        wp_cache_set($cache_key, $result, $cache_group, 3600);

        return $result ?: null;
    }

    /**
     * Update Table.
     *
     * @param array $data
     * @param int $nid
     *
     * @return bool true
     */
    public function update_table(array $data, int $nid, bool $abandoned_order): bool
    {
        global $wpdb;

        // Generate a unique cache key for the given nid
        $cache_key = 'ngenius_order_' . $nid;

        if (!isset($data['state'])) {
            $data['state'] = $abandoned_order ? self::NGENIUS_CANCELED : $this->ngeniusState;
        }

        // Perform the update operation
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $reference = $wpdb->get_var(
            $wpdb->prepare('SELECT reference FROM ' . NETWORK_INTERNATIONAL_NGENIUS_TABLE . ' WHERE nid = %d', $nid)
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $data    = network_international_ngenius_filter_columns($data);
        $updated = $wpdb->update(NETWORK_INTERNATIONAL_NGENIUS_TABLE, $data, array('nid' => $nid));

        if (false !== $updated) {
            wp_cache_delete($cache_key, 'ngenius_orders');
            if (!empty($reference)) {
                wp_cache_delete('ngenius_order_ref_' . md5($reference), 'ngenius_orders');
            }
        }

        return false !== $updated;
    }

    /**
     * Cron Job function
     *
     * @return bool|string
     */
    public function order_update()
    {
        wc_get_logger()->debug("N-GENIUS: Cron started");

        // Uncached: a stale list would re-run orders that are already finished.
        $order_items = $this->fetch_orders(
            "state = %s AND payment_id = '' AND DATE_ADD(created_at, INTERVAL 60 MINUTE) < NOW()"
            . " ORDER BY created_at ASC, nid ASC LIMIT 5",
            [self::NGENIUS_STARTED],
            false
        );
        $log         = [];
        $embedded    = self::NGENIUS_EMBEDED;
        $cronSuccess = false;
        if (is_array($order_items)) {
            wc_get_logger()->debug("N-GENIUS: Found " . count($order_items) . " unprocessed order(s)");

            foreach ($order_items as $order_item) {
                $nid     = (int) $order_item->nid;
                $claimed = false;
                $failed  = false;
                $wc_order = null;

                try {
                    wc_get_logger()->debug("N-GENIUS: Processing order #" . $order_item->order_id);

                    if (!$this->claim_cron_row($nid)) {
                        wc_get_logger()->debug(
                            "N-GENIUS: Order #" . $order_item->order_id . " no longer pending, skipping"
                        );
                        continue;
                    }
                    $claimed = true;
                    $wc_order = wc_get_order($order_item->order_id);
                    if (!($wc_order instanceof WC_Order)) {
                        wc_get_logger()->debug("N-GENIUS: Platform order not found, retiring nid " . $nid);
                        $this->mark_cron_failed($nid);
                        $claimed = false;
                        continue;
                    }

                    $order_ref     = $order_item->reference;
                    $result        = $this->get_response_api($order_ref);
                    $responseArray = $this->objectToArray($result);

                    if ($result && isset($result->$embedded->payment) && $responseArray) {
                        $apiProcessor = new ApiProcessor($responseArray);
                        wc_get_logger()->debug("N-GENIUS: State is " . $order_item->state);
                        $action   = $result->action ?? '';
                        $ksa_data = $this->extract_ksa_metadata($result);

                        if ($apiProcessor->isPaymentAbandoned()) {
                            $order = $this->process_order($apiProcessor, $order_item, $action, true, $ksa_data);
                        } else {
                            $order = $this->process_order($apiProcessor, $order_item, $action, false, $ksa_data);
                        }

                        if ($order instanceof WC_Order) {
                            $log[] = $order->get_id();
                        } elseif (is_wp_error($order)) {
                            $claimed = false;
                        } else {
                            $failed = true;
                        }
                    } else {
                        wc_get_logger()->debug("N-GENIUS: Payment result not found");
                    }
                } catch (\Throwable $e) {
                    wc_get_logger()->debug("N-GENIUS: Exception " . $e->getMessage());
                    if ($this->is_invalid_reference_exception($e)) {
                        $failed = true;
                    }
                }

                if ($claimed) {
                    if ($failed) {
                        $retry_key = 'ngenius_cron_retries_' . $nid;
                        $retries   = (int) get_transient($retry_key) + 1;

                        if ($retries >= self::MAX_CRON_RETRIES) {
                            wc_get_logger()->warning(
                                "N-GENIUS: Order #" . $order_item->order_id . " reached max cron retries, marking CRON_FAILED",
                                array('source' => 'ngenius')
                            );
                            $this->mark_cron_failed($nid, $wc_order instanceof WC_Order ? $wc_order : null);
                            continue;
                        }

                        set_transient($retry_key, $retries, self::RETRY_TTL_SECONDS);
                    }

                    $this->release_cron_claim($nid);
                }
            }
            $cronSuccess = wp_json_encode($log);
        }
        wc_get_logger()->debug("N-GENIUS: Cron ended");

        return $cronSuccess;
    }

    /**
     * Extracts KSA wallet metadata from a raw N-Genius order response object.
     *
     * The fields `isSaudiPaymentEnabled` and `isSamsungPayV2` live at the top level
     * of the order response. `maskedVirtualPan` lives inside the first payment entry's
     * paymentMethod object.
     *
     * Returns an empty array when none of the fields are present (e.g. UAE orders /
     * non-wallet payments) so callers can safely merge without errors.
     *
     * @param object $result Raw stdClass response from the N-Genius fetch API.
     * @return array
     */
    private function extract_ksa_metadata(object $result): array
    {
        $ksa    = [];
        $logger = wc_get_logger();
        $ctx    = ['source' => 'ngenius'];

        if (isset($result->isSaudiPaymentEnabled)) {
            $ksa['is_saudi_payment_enabled'] = (int)(bool)$result->isSaudiPaymentEnabled;
            $logger->debug(
                'N-GENIUS KSA: isSaudiPaymentEnabled found – value: ' . ($ksa['is_saudi_payment_enabled'] ? 'true' : 'false'),
                $ctx
            );
        } else {
            $logger->debug('N-GENIUS KSA: isSaudiPaymentEnabled not present in response (non-KSA or unsupported order).', $ctx);
        }

        if (isset($result->isSamsungPayV2)) {
            $ksa['is_samsung_pay_v2'] = (int)(bool)$result->isSamsungPayV2;
            $logger->debug(
                'N-GENIUS KSA: isSamsungPayV2 found – value: ' . ($ksa['is_samsung_pay_v2'] ? 'true' : 'false'),
                $ctx
            );
        } else {
            $logger->debug('N-GENIUS KSA: isSamsungPayV2 not present in response.', $ctx);
        }

        $embedded = self::NGENIUS_EMBEDED;
        if (isset($result->$embedded->payment[0]->paymentMethod->maskedVirtualPan)) {
            $ksa['masked_virtual_pan'] = (string)$result->$embedded->payment[0]->paymentMethod->maskedVirtualPan;
            $logger->debug('N-GENIUS KSA: masked_virtual_pan=present', $ctx);
        } else {
            $logger->debug('N-GENIUS KSA: maskedVirtualPan not present in response (non-wallet payment).', $ctx);
        }

        // Log which KSA fields were present (for Samsung Pay / MADA debugging).
        if (!empty($ksa)) {
            $logger->debug(
                'N-GENIUS KSA: fields_present=' . implode(',', array_keys($ksa)),
                $ctx
            );
        }

        return $ksa;
    }

    function objectToArray($obj)
    {
        if (is_object($obj)) {
            // Convert object to array
            $obj = (array)$obj;
        }

        if (is_array($obj)) {
            $arr = [];
            foreach ($obj as $key => $value) {
                // Recursively convert nested objects
                $arr[$key] = $this->objectToArray($value);
            }

            return $arr;
        }

        // Base case: return value if it's not an object or array
        return $obj;
    }

    /**
     * Returns true only when the gateway exception clearly indicates an invalid or nonexistent
     * order reference, so transient outages, timeouts, and auth errors do not burn retries.
     */
    private function is_invalid_reference_exception(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'invalid order reference')
            || str_contains($message, 'order not found');
    }
}
