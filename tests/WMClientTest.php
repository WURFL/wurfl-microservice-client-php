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

use PHPUnit\Framework\TestCase;
use ScientiaMobile\WMClient\HttpClient\HttpClientInterface;
use ScientiaMobile\WMClient\HttpClient\HttpTimeoutInterface;
use ScientiaMobile\WMClient\Model\JsonRequestData;
use ScientiaMobile\WMClient\Model\JsonStatsData;

class WMClientTest extends TestCase
{
    public function testFactoryInvalidScheme()
    {
        $this->expectException(\InvalidArgumentException::class);
        WMClient::create('ftp', 'localhost', 80);
    }

    public function testRequestedCapabilities()
    {
        $httpClient = $this->mockHttpClient();
        $client = new WMClient($httpClient);
        $this->assertTrue($client->hasStaticCapability('brand_name'));
        $this->assertFalse($client->hasStaticCapability('mobile_browser'));
        $this->assertTrue($client->hasVirtualCapability('is_app'));
        $this->assertFalse($client->hasVirtualCapability('invalid_cap'));

        $client->setRequestedCapabilities(['is_app', 'brand_name', 'mobile_browser', 'invalid_cap']);

        $ref = new \ReflectionProperty($client, 'requestedVirtualCapabilities');
        $this->assertSame(['is_app'], $ref->getValue($client));

        $ref = new \ReflectionProperty($client, 'requestedStaticCapabilities');
        $this->assertSame(['brand_name'], $ref->getValue($client));
    }

    public function testCapabilityChangeRescopesCacheNamespace()
    {
        $httpClient = $this->mockHttpClient();
        $client = new WMClient($httpClient);

        $scope = new \ReflectionProperty($client, 'cacheScope');
        $before = $scope->getValue($client);

        // Changing the requested capabilities must re-scope the cache namespace, so entries
        // written under a different configuration are not reused.
        $client->setRequestedStaticCapabilities(['brand_name']);
        $after = $scope->getValue($client);

        $this->assertNotSame($before, $after);
        $this->assertNotEmpty($after);
    }

    public function testLookupDeviceID()
    {
        $httpClient = $this->mockHttpClient();
        $httpClient->method('post')->willReturn(ResponseMocker::wmValidDeviceResponse());

        $client = new WMClient($httpClient);

        $device = $client->lookupDeviceID('samsung_sm_g950f_int_ver1');

        $this->assertSame('samsung_sm_g950f_int_ver1', $device->capabilities('wurfl_id'));
    }

    public function testGetApiVersion()
    {
        $httpClient = $this->mockHttpClient();
        $client = new WMClient($httpClient);
        $this->assertIsString($client->getApiVersion());
    }

    public function testSetHTTPTimeoutForwardsToTimeoutAwareClient()
    {
        $httpClient = $this->createMockForIntersectionOfInterfaces([
            HttpClientInterface::class,
            HttpTimeoutInterface::class,
        ]);
        $httpClient->method('getDefaultUserAgent')->willReturn('WM-test');
        $httpClient->method('get')->willReturn(ResponseMocker::wmValidServerInfoResponse());
        $httpClient->expects($this->once())
            ->method('setHTTPTimeout')
            ->with(5, 15);
        $client = new WMClient($httpClient);
        $client->setHTTPTimeout(5, 15);
    }

    public function testSetHTTPTimeoutIgnoredWhenClientNotTimeoutAware()
    {
        // A plain HttpClientInterface has no timeout support; forwarding is skipped without error.
        $httpClient = $this->mockHttpClient();
        $client = new WMClient($httpClient);
        $client->setHTTPTimeout(5, 15);
        $this->assertIsString($client->getApiVersion());
    }

    public function testGetWmClientUserAgent()
    {
        $httpClient = $this->mockHttpClient();
        $client = new WMClient($httpClient);

        $method = new \ReflectionMethod($client, 'getWmClientUserAgent');

        // Token carries the client version, mirroring the Go client's token shape.
        $this->assertSame('php-wmclient-api-' . $client->getApiVersion(), $method->invoke($client, ''));
        // A wrapper prefix is prepended before the token.
        $this->assertSame(
            'wrapper-1.0 php-wmclient-api-' . $client->getApiVersion(),
            $method->invoke($client, 'wrapper-1.0 ')
        );
    }

    public function testMakeHeadersUserAgentToken()
    {
        $httpClient = $this->mockHttpClient();
        $client = new WMClient($httpClient);

        $method = new \ReflectionMethod($client, 'makeHeaders');

        // Token leads, Guzzle default UA ('WM-test' from the mock) is kept as postfix.
        $ua = $method->invoke($client, [])['User-Agent'];
        $this->assertStringStartsWith('php-wmclient-api-' . $client->getApiVersion() . ' ', $ua);
        $this->assertStringContainsString('WM-test', $ua);

        // A passed User-Agent is still appended after the postfix.
        $ua = $method->invoke($client, ['User-Agent' => 'Mozilla/5.0'])['User-Agent'];
        $this->assertStringEndsWith('Mozilla/5.0', $ua);
    }

    public function testGetCacheStatsInitiallyZero()
    {
        $httpClient = $this->mockHttpClient();
        $client = new WMClient($httpClient);

        $stats = $client->getCacheStats();
        $this->assertInstanceOf(JsonStatsData::class, $stats);
        $this->assertSame(0, $stats->userAgentCacheHits());
        $this->assertSame(0, $stats->userAgentCacheMisses());
        $this->assertSame(0, $stats->deviceIdCacheHits());
        $this->assertSame(0, $stats->deviceIdCacheMisses());
        $this->assertGreaterThan(0, $stats->lastResetTimestamp());
    }

    public function testCacheStatsNotCountedWhenCacheDisabled()
    {
        $httpClient = $this->mockHttpClient();
        $httpClient->method('post')->willReturn(ResponseMocker::wmValidDeviceResponse());
        $client = new WMClient($httpClient);

        // Caching is disabled by default: neither hits nor misses are counted
        $client->lookupDeviceID('samsung_sm_g950f_int_ver1');
        $client->lookupDeviceID('samsung_sm_g950f_int_ver1');

        $stats = $client->getCacheStats();
        $this->assertSame(0, $stats->userAgentCacheHits());
        $this->assertSame(0, $stats->userAgentCacheMisses());
        $this->assertSame(0, $stats->deviceIdCacheHits());
        $this->assertSame(0, $stats->deviceIdCacheMisses());
    }

    public function testResetCacheStats()
    {
        $httpClient = $this->mockHttpClient();
        $client = new WMClient($httpClient);

        $client->resetCacheStats();
        $stats = $client->getCacheStats();
        $this->assertSame(0, $stats->userAgentCacheHits());
        $this->assertSame(0, $stats->userAgentCacheMisses());
        $this->assertSame(0, $stats->deviceIdCacheHits());
        $this->assertSame(0, $stats->deviceIdCacheMisses());
        $this->assertGreaterThan(0, $stats->lastResetTimestamp());
    }

    public function testErrorResponseIsNotCached()
    {
        $httpClient = $this->mockHttpClient();
        // Both lookups return a server error (HTTP 200, non-empty error, empty ltime).
        $httpClient->expects($this->exactly(2))
            ->method('post')
            ->willReturn(ResponseMocker::wmInvalidDeviceResponse());

        $client = new WMClient($httpClient);
        $client->enableCache();
        $client->clearCache();

        $client->lookupDeviceID('nonexistent');
        $client->lookupDeviceID('nonexistent');

        // An errored lookup must not be cached, so the second call reaches the server again
        // (post is called twice) and is counted as a miss, never a hit.
        $stats = $client->getCacheStats();
        $this->assertSame(0, $stats->deviceIdCacheHits());
        $this->assertSame(2, $stats->deviceIdCacheMisses());
    }

    /**
     * @return HttpClientInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private function mockHttpClient()
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $response = ResponseMocker::wmValidServerInfoResponse();
        $httpClient->method('getDefaultUserAgent')->willReturn('WM-test');
        $httpClient->method('get')->willReturn($response);
        return $httpClient;
    }
}
