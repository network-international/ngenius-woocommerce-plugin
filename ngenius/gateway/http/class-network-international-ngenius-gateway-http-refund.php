<?php

use Ngenius\NgeniusCommon\Formatter\ValueFormatter;

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }

    if (!defined('ABSPATH')) {
        exit;
    }
});

/**
 * NetworkInternationalNgeniusGatewayHttpRefund class.
 */
class NetworkInternationalNgeniusGatewayHttpRefund extends NetworkInternationalNgeniusGatewayHttpAbstract
{
    public function get_refunded_amount($response): array
    {
        $refunded_amt    = 0;
        $data            = array();
        $transaction_arr = array();
        $embedded        = self::NGENIUS_EMBEDED;
        $refund_stmt     = self::NGENIUS_REFUND;
        $cnp_capture     = self::NGENIUS_CAPTURE;
        $cmp_refund      = 'cnp:refund';

        // Case 1: root-level _embedded->cnp:refund (UAE and KSA Wallet purchase refund responses)
        if (isset($response->$embedded->$refund_stmt)) {
            $transaction_arr = end($response->$embedded->$cmp_refund);
            foreach ($response->$embedded->$refund_stmt as $refund) {
                if (isset($refund->state) && ('SUCCESS' === $refund->state) && isset($refund->amount->value)) {
                    $refunded_amt += $refund->amount->value;
                }
            }
        } elseif (isset($response->{$embedded}->{$cnp_capture}[0]->{$embedded}->{$refund_stmt})) {
            // Case 2: cnp:refund nested inside cnp:capture[0] (KSA Card CAPTURED refund response)
            $nested_refunds  = $response->{$embedded}->{$cnp_capture}[0]->{$embedded}->{$refund_stmt};
            $transaction_arr = end($nested_refunds);
            foreach ($nested_refunds as $refund) {
                if (isset($refund->state) && ('SUCCESS' === $refund->state) && isset($refund->amount->value)) {
                    $refunded_amt += $refund->amount->value;
                }
            }
        }

        $last_refunded_amt = 0;
        if (
            isset($transaction_arr->state)
            && ('SUCCESS' === $transaction_arr->state || 'REQUESTED' === $transaction_arr->state)
            && isset($transaction_arr->amount->value)
        ) {
            $last_refunded_amt = $transaction_arr->amount->value;
        }

        $data['refunded_amount']   = $refunded_amt;
        $data['transaction_arr']   = $transaction_arr;
        $data['last_refunded_amt'] = $last_refunded_amt;

        return $data;
    }

    public function get_transaction_id($transaction_arr)
    {
        $cupResults = self::NGENIUS_CUP_RESULTS;

        if (isset($transaction_arr->_links->self->href)) {
            $transaction_arr = explode('/', $transaction_arr->_links->self->href);

            return end($transaction_arr);
        } elseif (isset($transaction_arr->_links->$cupResults)) {
            $transaction_arr = explode('/', $transaction_arr->_links->$cupResults->href);

            return array_slice($transaction_arr, -2, 1)[0];
        }

        return "";
    }

    public function get_order_status($captured_amt, $refunded_amt)
    {
        if ($captured_amt === $refunded_amt) {
            $order_status = 'refunded';
        } else {
            $order_status = substr($this->orderStatus[6]['status'], 3);
        }

        return $order_status;
    }

    /**
     * Message shown when the refund request was sent and no readable reply came back.
     *
     * @return string
     */
    protected function outcome_unknown_message(): string
    {
        return __(
            'N-Genius did not confirm the refund. It may still have been applied: check the transaction in the N-Genius portal before retrying.',
            'ngenius'
        );
    }

    /**
     * Processing of API request body
     *
     * @param array $data
     *
     * @return string
     */
    protected function pre_process(array $data): string
    {
        return wp_json_encode($data);
    }

    /**
     * Processing of API response
     *
     * @param stdClass $response
     *
     * @return array
     */
    protected function post_process(stdClass $response): array
    {
        if (isset($response->errors)) {
            return [
                'result' => []
            ];
        } else {
            $refunded_data = $this->get_refunded_amount($response);
            $transaction_arr = $refunded_data['transaction_arr'];

            // Resolve currency and top-level amount from response or from the nested refund
            $currencyCode = $response->amount->currencyCode
                ?? $response->_embedded->{'cnp:refund'}[0]->amount->currencyCode
                ?? '';

            $topLevelValue = $response->amount->value
                ?? null;

            if ($currencyCode === '' || $topLevelValue === null) {
                // Fall back: sum captured amount from nested cnp:capture if present
                $embedded   = self::NGENIUS_EMBEDED;
                $cnpCapture = self::NGENIUS_CAPTURE;
                if (isset($response->{$embedded}->{$cnpCapture}[0]->amount->value)) {
                    $topLevelValue = $response->{$embedded}->{$cnpCapture}[0]->amount->value;
                    $currencyCode  = $response->{$embedded}->{$cnpCapture}[0]->amount->currencyCode ?? $currencyCode;
                }
            }

            $refunded_amt = ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $refunded_data['refunded_amount']
            );
            $last_refunded_amt = ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $refunded_data['last_refunded_amt']
            );
            $captured_amt = ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                (int) $topLevelValue
            );

            $transaction_id = $this->get_transaction_id($transaction_arr);

            $state = $response->state ?? '';

            $order_status = $this->get_order_status($captured_amt, $refunded_amt);

            return [
                'result' => [
                    'captured_amt'          => $refunded_amt,
                    'refunded_amt'          => $last_refunded_amt,
                    'state'                 => $state,
                    'orderStatus'           => $order_status,
                    'transaction_id'        => $transaction_id,
                    'total_refunded_amount' => $refunded_amt,
                ],
            ];
        }
    }
}
