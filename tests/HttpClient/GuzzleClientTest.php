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

namespace ScientiaMobile\WMClient;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use ScientiaMobile\WMClient\HttpClient\GuzzleClient;
use ScientiaMobile\WMClient\Model\JsonRequestData;

class GuzzleClientTest extends TestCase
{
    public function testGetMethod()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
        ]);
        $client = $this->makeClient($mock);
        $response = $client->get('/endpoint', []);
        $this->assertInstanceOf('Psr\Http\Message\ResponseInterface', $response);
    }

    public function testGetMethodWithHeaders()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
        ]);
        $client = $this->makeClient($mock);
        $response = $client->get('/endpoint', ['User-Agent' => 'Mozilla']);
        $this->assertInstanceOf('Psr\Http\Message\ResponseInterface', $response);
    }

    public function testGetMethodException()
    {
        $mock = new MockHandler([
            new RequestException('Error', new Request('GET', '/endpoint')),
        ]);
        $client = $this->makeClient($mock);

        $this->expectException('\ScientiaMobile\WMClient\HttpClient\HttpClientException');
        $client->get('/endpoint', []);
    }

    public function testPostMethod()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
        ]);
        $client = $this->makeClient($mock);
        $response = $client->post('/endpoint', [], []);
        $this->assertInstanceOf('Psr\Http\Message\ResponseInterface', $response);
    }

    public function testPostMethodException()
    {
        $mock = new MockHandler([
            new RequestException('Error', new Request('POST', '/endpoint')),
        ]);
        $client = $this->makeClient($mock);

        $this->expectException('\ScientiaMobile\WMClient\HttpClient\HttpClientException');
        $client->post('/endpoint', [], []);
    }

    public function testPostMethodWithPayload()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
        ]);
        $client = $this->makeClient($mock);
        $jsonBody = (new JsonRequestData())->jsonSerialize();
        $response = $client->post('/endpoint', [], $jsonBody);
        $this->assertInstanceOf('Psr\Http\Message\ResponseInterface', $response);
    }

    public function testPostMethodWithPayloadAndHeaders()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
        ]);
        $client = $this->makeClient($mock);
        $jsonBody = (new JsonRequestData())->jsonSerialize();
        $headers = ['User-Agent' => 'Mozilla'];
        $response = $client->post('/endpoint', $headers, $jsonBody);
        $this->assertInstanceOf('Psr\Http\Message\ResponseInterface', $response);
    }

    public function testGetDefaultUserAgent()
    {
        $mock = new MockHandler([]);
        $client = $this->makeClient($mock);
        $this->assertStringStartsWith('GuzzleHttp/', $client->getDefaultUserAgent());
    }

    public function testDefaultTimeoutsAreApplied()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
        ]);
        $client = $this->makeClient($mock);
        $client->get('/endpoint', []);
        $options = $mock->getLastOptions();
        $this->assertSame(GuzzleClient::DEFAULT_CONNECT_TIMEOUT, $options['connect_timeout']);
        $this->assertSame(GuzzleClient::DEFAULT_TRANSFER_TIMEOUT, $options['timeout']);
    }

    public function testSetHTTPTimeoutAppliesCustomValues()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
        ]);
        $client = $this->makeClient($mock);
        $client->setHTTPTimeout(3, 7);
        $client->post('/endpoint', [], []);
        $options = $mock->getLastOptions();
        $this->assertSame(3, $options['connect_timeout']);
        $this->assertSame(7, $options['timeout']);
    }

    public function testSetHTTPTimeoutNonPositiveSelectsDefault()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
        ]);
        $client = $this->makeClient($mock);
        $client->setHTTPTimeout(0, -5);
        $client->get('/endpoint', []);
        $options = $mock->getLastOptions();
        $this->assertSame(GuzzleClient::DEFAULT_CONNECT_TIMEOUT, $options['connect_timeout']);
        $this->assertSame(GuzzleClient::DEFAULT_TRANSFER_TIMEOUT, $options['timeout']);
    }

    public function testBasePathIsPreservedInRequestUri()
    {
        $mock = new MockHandler([
            new Response(200, [], 'body response'),
            new Response(200, [], 'body response'),
        ]);
        $handlerStack = HandlerStack::create($mock);
        $guzzle = new Client(['handler' => $handlerStack]);
        // Base URI carries a path prefix, as when the server sits behind a reverse proxy.
        $client = new GuzzleClient($guzzle, new Uri('http://test.local/wurfl'));

        $client->get('/v2/alldevices/json', []);
        $this->assertSame('/wurfl/v2/alldevices/json', $mock->getLastRequest()->getUri()->getPath());

        $client->post('/v2/lookupuseragent/json', [], []);
        $this->assertSame('/wurfl/v2/lookupuseragent/json', $mock->getLastRequest()->getUri()->getPath());
    }

    public function testTrailingSlashInBasePathIsNotDoubled()
    {
        $mock = new MockHandler([new Response(200, [], 'body response')]);
        $handlerStack = HandlerStack::create($mock);
        $guzzle = new Client(['handler' => $handlerStack]);
        $client = new GuzzleClient($guzzle, new Uri('http://test.local/wurfl/'));

        $client->get('/v2/alldevices/json', []);
        $this->assertSame('/wurfl/v2/alldevices/json', $mock->getLastRequest()->getUri()->getPath());
    }

    public function testEndpointPathUnchangedWithoutBasePath()
    {
        $mock = new MockHandler([new Response(200, [], 'body response')]);
        $client = $this->makeClient($mock); // base http://test.local, no path prefix
        $client->get('/v2/alldevices/json', []);
        $this->assertSame('/v2/alldevices/json', $mock->getLastRequest()->getUri()->getPath());
    }

    private function makeClient(MockHandler $mock): GuzzleClient
    {
        $handlerStack = HandlerStack::create($mock);
        $guzzle = new Client(['handler' => $handlerStack]);
        $uri = new Uri('http://test.local');
        return new GuzzleClient($guzzle, $uri);
    }
}
