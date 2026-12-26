<?php

namespace Ngenius\NgeniusCommon;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;

class NgeniusHTTPCommon
{
    /**
     * Seconds allowed for establishing the connection to the gateway (Guzzle `connect_timeout`).
     */
    public const CONNECT_TIMEOUT_SECONDS = 10;

    /**
     * Seconds allowed for the whole request, including the connection and the response (Guzzle `timeout`).
     * This holds for Guzzle's cURL handler; its stream fallback, used without ext-curl, applies the
     * value to each read instead.
     */
    public const REQUEST_TIMEOUT_SECONDS = 30;

    /**
     * Sends the request and returns the response body. A request that cannot be completed, including a
     * connection failure or a timeout, returns the error message instead of throwing.
     *
     * @param NgeniusHTTPTransfer $ngeniusHTTPTransfer
     * @param ClientInterface|null $client Optional Guzzle client; a new Client is used when omitted.
     *
     * @return string|bool
     */
    public static function placeRequest(
        NgeniusHTTPTransfer $ngeniusHTTPTransfer,
        ?ClientInterface $client = null
    ): string|bool {
        $client       = $client ?? new Client();
        $method       = $ngeniusHTTPTransfer->getMethod();
        $url          = $ngeniusHTTPTransfer->getUrl();
        $headersArray = $ngeniusHTTPTransfer->getHeaders();
        $data         = $ngeniusHTTPTransfer->getData();

        $httpVersion = match ($ngeniusHTTPTransfer->getHttpVersion()) {
            "CURL_HTTP_VERSION_1_0" => '1.0',
            "CURL_HTTP_VERSION_2_0", "CURL_HTTP_VERSION_2TLS", "CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE" => '2.0',
            default => '1.1',
        };

        // Convert the headers array to an associative array for Guzzle
        $headers = [];
        foreach ($headersArray as $header) {
            [$key, $value] = explode(':', $header, 2);
            $headers[trim($key)] = trim($value);
        }

        // Prepare options for the Guzzle request
        $options = [
            'headers'         => $headers,
            'http_errors'     => false, // To handle non-2xx responses gracefully
            'version'         => $httpVersion,
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            'timeout'         => self::REQUEST_TIMEOUT_SECONDS,
        ];

        // Add the payload if the request includes data
        if (!empty($data)) {
            $options['json'] = $data;
        }

        try {
            $response = $client->request($method, $url, $options);

            // Return the response body as a string
            return $response->getBody()->getContents();
        } catch (TransferException $e) {
            // RequestException and ConnectException (connection failures and timeouts) both extend
            // TransferException, the narrowest type covering both; return the error message so the
            // caller sees a failed request. Guzzle's InvalidArgumentException is not covered.
            return $e->getMessage();
        }
    }
}
