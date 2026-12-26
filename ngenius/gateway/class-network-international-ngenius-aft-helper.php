<?php

/**
 * AFT (Account Funding Transaction) Helper Utility
 *
 * Provides static utilities for building the cross-border AFT payload.
 *
 * @package NGenius
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AFT_Helper {

    // ── Byte limits as defined in the TLV / Token specification ──────────────

    /** @var int Maximum byte length for Sender Name (CT / 5F03) */
    const CT_SENDER_NAME_LEN = 30;

    /** @var int Maximum byte length for Sender Address (CT / 5F04) */
    const CT_SENDER_ADDRESS_LEN = 35;

    /** @var int Maximum byte length for Recipient Name (CT / 5F0A) */
    const CT_RECIPIENT_NAME_LEN = 30;

    /** @var int Maximum byte length for Purpose of Payment (SK / 5782) */
    const SK_PURPOSE_LEN = 12;

    /** @var int Maximum byte length for Payment Facilitator Name (SK / 5783) */
    const SK_PAYFAC_NAME_LEN = 25;

    /** @var int Maximum byte length for Account Owner name segments (SJ / 0583-0585) */
    const SJ_NAME_LEN = 35;

    // ── Name-parsing utility ─────────────────────────────────────────────────

    /**
     * Parse a full name string into first, middle, and last components.
     *
     * Rules:
     *  - 1 word  → first = word,  middle = '',         last = ''
     *  - 2 words → first = w[0],  middle = '',         last = w[1]
     *  - 3+ words→ first = w[0],  middle = w[1..n-2],  last = w[n-1]
     *
     * Each segment is sanitized (alphanumeric + spaces only) and hard-truncated
     * to AN 35 characters via mb_substr().
     *
     * @param  string $fullname  Raw full name string.
     * @return array{first: string, middle: string, last: string}
     */
    public static function parse_billing_name( string $fullname ): array {
        // Strip illegal characters – keep only alphanumerics and spaces.
        $clean = preg_replace( '/[^a-zA-Z0-9 ]/', '', $fullname );

        // Collapse multiple spaces and trim whitespace.
        $clean = trim( preg_replace( '/\s+/', ' ', $clean ) );

        $parts = ( $clean !== '' ) ? explode( ' ', $clean ) : [];

        $count = count( $parts );

        if ( $count === 0 ) {
            return [ 'first' => '', 'middle' => '', 'last' => '' ];
        }

        if ( $count === 1 ) {
            return [
                'first'  => mb_substr( $parts[0], 0, self::SJ_NAME_LEN ),
                'middle' => '',
                'last'   => '',
            ];
        }

        if ( $count === 2 ) {
            return [
                'first'  => mb_substr( $parts[0], 0, self::SJ_NAME_LEN ),
                'middle' => '',
                'last'   => mb_substr( $parts[1], 0, self::SJ_NAME_LEN ),
            ];
        }

        // Three or more words.
        $first  = $parts[0];
        $last   = $parts[ $count - 1 ];
        $middle = implode( ' ', array_slice( $parts, 1, $count - 2 ) );

        return [
            'first'  => mb_substr( $first,  0, self::SJ_NAME_LEN ),
            'middle' => mb_substr( $middle, 0, self::SJ_NAME_LEN ),
            'last'   => mb_substr( $last,   0, self::SJ_NAME_LEN ),
        ];
    }

    // ── Token payload builder ────────────────────────────────────────────────

    /**
     * Build the `aftInternationalData` payload for cross-border transactions.
     *
     * Field mapping (token tag → JSON key → length limit → source):
     *   CT / 5F03  → senderName              (30)  Billing full name
     *   CT / 5F04  → senderAddress           (35)  Billing address line 1
     *   CT / 5F06  → senderCity              (35)  Billing city
     *   CT / 5F07  → senderCountry           (3)   Billing country
     *   CT / 5F0A  → recipientName           (30)  Checkout form input
     *   SK / 5782  → purposeOfPayment        (12)  Form input or admin fallback
     *   SK / 5783  → paymentFacilitatorName  (25)  Admin config
     *   SJ / 0583  → accountOwnerFirstName   (35)  Parsed from billing name
     *   SJ / 0584  → accountOwnerMiddleName  (35)  Parsed from billing name
     *   SJ / 0585  → accountOwnerLastName    (35)  Parsed from billing name
     *
     * @param array{
     *     billing_name:        string,  Full billing name (first + last).
     *     billing_address:     string,  Billing address line 1.
     *     billing_city:        string,  Billing city.
     *     billing_country:     string,  Billing country.
     *     recipient_name:      string,  Checkout input – recipient name.
     *     purpose_of_payment:  string,  Checkout input – purpose (may be empty).
     *     purpose_fallback:    string,  Admin-configured fallback for purpose.
     *     payfac_name:         string,  Admin-configured payment facilitator name.
     * } $args  Input data.
     *
     * @return array  Structured `aftInternationalData` payload.
     */
    public static function build_aft_tokens( array $args ): array {

        // ── Sanitize inputs ───────────────────────────────────────────────────
        $billing_name   = sanitize_text_field( $args['billing_name']       ?? '' );
        $billing_address = sanitize_text_field( $args['billing_address']   ?? '' );
        $billing_city    = sanitize_text_field( $args['billing_city']       ?? '' );
        $billing_country = sanitize_text_field( $args['billing_country']    ?? '' );
        $recipient_name  = sanitize_text_field( $args['recipient_name']     ?? '' );
        $purpose         = sanitize_text_field( $args['purpose_of_payment'] ?? '' );
        $fallback        = sanitize_text_field( $args['purpose_fallback']   ?? '' );
        $payfac_name     = sanitize_text_field( $args['payfac_name']        ?? '' );

        // Use fallback purpose when the submitted value is empty.
        if ( '' === $purpose ) {
            $purpose = $fallback;
        }

        // ── Parse billing name for account owner tags (SJ) ───────────────────
        $name_parts = self::parse_billing_name( $billing_name );

        // ── Assemble payload (hard-truncate per spec) ────────────────────────
        return [
            'senderName'             => mb_substr( $billing_name,              0, self::CT_SENDER_NAME_LEN ),   // CT / 5F03
            'senderAddress'          => mb_substr( $billing_address,           0, self::CT_SENDER_ADDRESS_LEN ), // CT / 5F04
            'senderCity'             => mb_substr( $billing_city,              0, self::CT_SENDER_ADDRESS_LEN ), // CT / 5F06
            'senderCountry'          => mb_substr( $billing_country,           0, 3 ),                           // CT / 5F07
            'recipientName'          => mb_substr( $recipient_name,            0, self::CT_RECIPIENT_NAME_LEN ), // CT / 5F0A
            'purposeOfPayment'       => mb_substr( $purpose,                   0, self::SK_PURPOSE_LEN ),        // SK / 5782
            'paymentFacilitatorName' => mb_substr( $payfac_name,               0, self::SK_PAYFAC_NAME_LEN ),   // SK / 5783
            'accountOwnerFirstName'  => mb_substr( $name_parts['first'],       0, self::SJ_NAME_LEN ),          // SJ / 0583
            'accountOwnerMiddleName' => mb_substr( $name_parts['middle'],      0, self::SJ_NAME_LEN ),          // SJ / 0584
            'accountOwnerLastName'   => mb_substr( $name_parts['last'],        0, self::SJ_NAME_LEN ),          // SJ / 0585
        ];
    }

    // ── Decline handling ─────────────────────────────────────────────────────

    /** Message shown when the gateway declines an AFT for missing cross-border data. */
    const MISSING_DATA_DECLINE_MESSAGE = 'Transaction was declined due to missing additional information required for a crossborder transaction';

    /**
     * Whether a payment result is a decline for missing additional cross-border AFT data.
     *
     * Network International publishes no dedicated result code for this decline, so the
     * codes are filterable (`ngenius_aft_missing_data_decline_codes`) and the gateway's
     * own decline text is matched as well.
     *
     * @param  array|null $payment_result The payment object of the gateway response.
     * @return bool
     */
    public static function is_missing_data_decline( ?array $payment_result ): bool {
        if ( empty( $payment_result ) ) {
            return false;
        }

        $auth    = isset( $payment_result['authResponse'] ) && is_array( $payment_result['authResponse'] )
            ? $payment_result['authResponse']
            : [];
        $code    = strtoupper( trim( (string) ( $auth['resultCode'] ?? '' ) ) );
        $message = strtolower( trim( (string) ( $auth['resultMessage'] ?? '' ) ) );

        $codes = array_map( 'strtoupper', (array) apply_filters( 'ngenius_aft_missing_data_decline_codes', [] ) );
        if ( '' !== $code && in_array( $code, $codes, true ) ) {
            return true;
        }

        if ( '' === $message ) {
            return false;
        }

        $mentions_missing_data = (bool) preg_match( '/\b(missing|additional|required)\b.*\b(information|data|fields?)\b/', $message );
        $mentions_cross_border = (bool) preg_match( '/cross[\s-]?border|international|\baft\b|account funding/', $message );

        return $mentions_missing_data && $mentions_cross_border;
    }
}
