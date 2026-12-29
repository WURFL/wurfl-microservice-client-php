<?php

/*
   Copyright 2019 ScientiaMobile Inc. http://www.scientiamobile.com

   Licensed under the Apache License, Version 2.0 (the "License");
   you may not use this file except in compliance with the License.
   You may obtain a copy of the License at

   http://www.apache.org/licenses/LICENSE-2.0

   Unless required by applicable law or agreed to in writing, software
   distributed under the License is distributed on an "AS IS" BASIS,
   WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
   See the License for the specific language governing permissions and
   limitations under the License.
 */

namespace ScientiaMobile\WMClient\HttpClient;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Utils;
use Psr\Http\Message\UriInterface;

class GuzzleClient implements HttpClientInterface, HttpTimeoutInterface
{
    // Default HTTP timeouts, in seconds (10s connection, 60s transfer), matching the Go client defaults
    const DEFAULT_CONNECT_TIMEOUT = 10;
    const DEFAULT_TRANSFER_TIMEOUT = 60;

    /**
     * @var UriInterface
     */
    private $uri;

    /**
     * @var \GuzzleHttp\ClientInterface
     */
    private $client;

    /**
     * Connection timeout in seconds, injected into every request as Guzzle's connect_timeout
     * @var int
     */
    private $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT;

    /**
     * Transfer timeout in seconds, injected into every request as Guzzle's timeout (a true total-request cap)
     * @var int
     */
    private $transferTimeout = self::DEFAULT_TRANSFER_TIMEOUT;

    /**
     * GuzzleHttpClient constructor.
     * @param Client $guzzleClient
     * @param UriInterface $baseUri
     * @codeCoverageIgnore
     */
    public function __construct(Client $guzzleClient, UriInterface $baseUri)
    {
        $this->uri = $baseUri;
        $this->client = $guzzleClient;
    }

    /**
     * @param string $scheme
     * @param string $host
     * @param int $port
     * @param string $path
     * @return GuzzleClient
     * @codeCoverageIgnore
     */
    public static function create($scheme, $host, $port, $path)
    {
        $uri = Uri::fromParts([
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'path' => $path
        ]);

        return new self(new Client(), $uri);
    }

    /**
     * Builds the request URI for an endpoint, preserving the base path configured on the client.
     * PSR-7 withPath() replaces the whole path, so the base path (e.g. a reverse-proxy prefix)
     * must be prepended explicitly; otherwise it is dropped.
     * @param string $endpoint endpoint path, starting with '/'
     * @return UriInterface
     */
    private function buildUri($endpoint)
    {
        return $this->uri->withPath(rtrim($this->uri->getPath(), '/') . $endpoint);
    }

    /**
     * @param string $endpoint
     * @param array $headers
     * @return \GuzzleHttp\Psr7\Response
     */
    public function get($endpoint, $headers)
    {
        $uri = $this->buildUri($endpoint);
        $options = [];
        if ($headers) {
            $options['headers'] = $headers;
        }
        $this->applyTimeouts($options);

        try {
            $response = $this->client->get($uri, $options);
        } catch (\Exception $e) {
            throw new HttpClientException($e->getMessage(), $e->getCode(), $e);
        }

        return $response;
    }

    /**
     * @param string $endpoint
     * @param array $headers
     * @param array $json_body
     * @return \GuzzleHttp\Psr7\Response
     */
    public function post($endpoint, $headers, $json_body)
    {
        $uri = $this->buildUri($endpoint);
        $options = [];
        if ($headers) {
            $options['headers'] = $headers;
        }

        if ($json_body) {
            $options['json'] = $json_body;
        }
        $this->applyTimeouts($options);

        try {
            $response = $this->client->post($uri, $options);
        } catch (\Exception $e) {
            throw new HttpClientException($e->getMessage(), $e->getCode(), $e);
        }

        return $response;
    }

    /**
     * Set the connection and transfer timeouts, in seconds. A value <= 0 selects the default.
     * @param int $connection connection timeout in seconds
     * @param int $transfer transfer timeout in seconds
     */
    public function setHTTPTimeout($connection, $transfer)
    {
        $this->connectTimeout = ($connection > 0) ? (int) $connection : self::DEFAULT_CONNECT_TIMEOUT;
        $this->transferTimeout = ($transfer > 0) ? (int) $transfer : self::DEFAULT_TRANSFER_TIMEOUT;
    }

    /**
     * Inject the current connection/transfer timeouts into the per-request Guzzle options.
     * Guzzle's "timeout" is a true total-request cap (connection + transfer), matching the Go client.
     * @param array $options
     */
    private function applyTimeouts(array &$options)
    {
        $options['connect_timeout'] = $this->connectTimeout;
        $options['timeout'] = $this->transferTimeout;
    }

    /**
     * @return string
     */
    public function getDefaultUserAgent()
    {
        // Utils::defaultUserAgent() exists since Guzzle 7; the function is removed in Guzzle 8
        if (method_exists(Utils::class, 'defaultUserAgent')) {
            return Utils::defaultUserAgent();
        }

        return \GuzzleHttp\default_user_agent();
    }
}
