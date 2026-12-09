<?php

namespace WPStaging\Framework\Traits;

use WPStaging\Backup\Exceptions\StorageException;
use WPStaging\Backup\Exceptions\UntrustedConnectionException;

trait HttpRequestTrait
{
    use ThrottledResponseTrait;











    protected function getRequestBody(string $url, array $args = [], bool $decodeBody = true, bool $deferUpload = false)
    {
        $response = $this->getRemoteRequest($url, $args, $deferUpload);
        $body     = wp_remote_retrieve_body($response);
        if ($decodeBody) {
            return json_decode($body, true);
        }

        return $body;
    }









    protected function getRemoteRequest(string $url, array $args = [], bool $deferUpload = false): array
    {
        $defaults = [
            'timeout'     => 40,
            'httpversion' => '1.0',
            'sslverify'   => true,
            'method'      => 'GET',
        ];
        $args         = wp_parse_args($args, $defaults);
        $response     = $this->requestFollowingRedirectsWithinOrigin($url, $args, $deferUpload);
        $responseCode = wp_remote_retrieve_response_code($response);

        if (is_wp_error($response) || (!in_array($responseCode, [200, 201, 202, 204, 206, 302, 308]))) {
            $errorMessage = is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_body($response);

            $xml = @simplexml_load_string($errorMessage);
            if ($xml !== false) {
                $errorMessage = (string)$xml->Message ?? (string)$xml->message ?? $errorMessage;
                if (!empty((string)$xml->Code) || !empty((string)$xml->code)) {
                    $errorMessage .= " (Code: " . ((string)$xml->Code ?? (string)$xml->code) . ")";
                }
            }

            $requestHost  = (string)wp_parse_url($url, PHP_URL_HOST);
            $errorMessage = str_replace($url, $requestHost, $errorMessage);
            $detail       = "Error Message: $errorMessage; Error Code: $responseCode; Host: $requestHost";

            if ($this->responseNamesAnUntrustedConnection($response)) {
                throw new UntrustedConnectionException($detail);
            }

            throw new StorageException($detail, (int)$responseCode);
        }

        return $response;
    }






    private function requestFollowingRedirectsWithinOrigin(string $url, array $args, bool $deferUpload)
    {
        $args['redirection'] = 0;
        $origin              = $this->getOriginOfUrl($url);
        for ($redirects = 0; $redirects <= 5; $redirects++) {
            $response = $this->requestUntilNotThrottled($url, $args, $deferUpload);
            $location = wp_remote_retrieve_header($response, 'location');
            $location = (string)(is_array($location) ? reset($location) : $location);
            if ($location === '' || !in_array((int)wp_remote_retrieve_response_code($response), [301, 302, 307, 308], true)) {
                return $response;
            }

            $url = \WP_Http::make_absolute_url($location, $url);
            if ($this->getOriginOfUrl($url) !== $origin) {
                return new \WP_Error('wpstg_untrusted_connection', sprintf('Refused to follow a redirect to another origin: %s', (string)wp_parse_url($url, PHP_URL_HOST)));
            }
        }

        return new \WP_Error('http_request_failed', 'Too many redirects.');
    }







    private function responseNamesAnUntrustedConnection($response): bool
    {
        if (!is_wp_error($response)) {
            return false;
        }

        return $response->get_error_code() === 'wpstg_untrusted_connection'
            || preg_match('/cURL error (51|60):|certificate verify failed|did not match the requested domain/i', $response->get_error_message()) === 1;
    }

    private function getOriginOfUrl(string $url): string
    {
        $parts  = wp_parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme . '://' . strtolower($parts['host'] ?? '') . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }
}
