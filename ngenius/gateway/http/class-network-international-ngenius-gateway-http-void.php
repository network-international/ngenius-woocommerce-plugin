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
 * NetworkInternationalNgeniusGatewayHttpVoid class.
 */
class NetworkInternationalNgeniusGatewayHttpVoid extends NetworkInternationalNgeniusGatewayHttpAbstract
{
    /**
     * Message shown when the void request was sent and no readable reply came back.
     *
     * @return string
     */
    protected function outcome_unknown_message(): string
    {
        return __(
            'N-Genius did not confirm the void. It may still have been applied: check the transaction in the N-Genius portal before retrying.',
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
     * @return array|null
     */
    protected function post_process(stdClass $response): ?array
    {
        if (isset($response->errors)) {
            return null;
        } else {
            $state        = $response->state ?? '';
            $order_status = '';

            if ('REVERSED' === $state) {
                foreach ($this->orderStatus as $status) {
                    if (
                        isset($status['status'])
                        && 'auth-reversed' === substr((string) $status['status'], -13)
                    ) {
                        $order_status = substr($status['status'], 3);
                        break;
                    }
                }
            }

            return [
                'result' => [
                    'state'       => $state,
                    'orderStatus' => $order_status,
                ],
            ];
        }
    }
}
