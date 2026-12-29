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

use Psr\Http\Message\RequestInterface;
use ScientiaMobile\WMClient\Cache\Adapters\ApcuCache;
use ScientiaMobile\WMClient\Cache\Adapters\FileCache;
use ScientiaMobile\WMClient\Cache\Adapters\NullCache;
use ScientiaMobile\WMClient\Cache\Adapters\WMAdapterCacheInterface;
use ScientiaMobile\WMClient\Cache\ClientCache;
use ScientiaMobile\WMClient\Cache\DeviceCache;
use ScientiaMobile\WMClient\Cache\UserAgentCache;
use ScientiaMobile\WMClient\HttpClient\HttpClientInterface;
use ScientiaMobile\WMClient\HttpClient\HttpTimeoutInterface;
use ScientiaMobile\WMClient\Model\JsonDeviceData;
use ScientiaMobile\WMClient\Model\JsonInfoData;
use ScientiaMobile\WMClient\Model\JsonRequestData;
use ScientiaMobile\WMClient\Model\JsonStatsData;
use ScientiaMobile\WMClient\Model\MakeModelData;
use ScientiaMobile\WMClient\Model\ModelMktNameData;

/**
 * WURFL Microservice client.
 *
 * Caching
 * -------
 * Caching is OFF by default (a NullCache is used): every lookup reaches the server. Call
 * {@see enableCache()} to turn on a real cache (APCu if available, otherwise a file cache).
 *
 * A lookup result depends not only on its input (the headers, or the device id) but also on
 * the client configuration that shaped it: the requested static/virtual capabilities and the
 * server base URL. The default file cache is a shared, on-disk store, reused by every client
 * instance and every PHP process on the machine. To stop differently configured clients from
 * reading each other's results, each configuration gets its own cache namespace, derived from a
 * "scope" hash of (base URL + requested static caps + requested virtual caps). The cache keys
 * themselves are the plain input (the header values, or the device id), exactly as in the Go
 * client; the configuration is carried entirely by the namespace. The namespace covers all three
 * caches, including the one holding the reload marker (ltime), so each configuration tracks
 * reloads independently.
 *
 * The cache is wiped in three cases, and because the namespace is per configuration each wipe
 * only affects the configuration it is called on - never the entries of other configurations
 * sharing the store:
 *   1. explicitly, via {@see clearCache()};
 *   2. on any change to the requested capabilities (the setRequested* methods); and
 *   3. when this configuration first sees that the server reloaded its WURFL data (its stored
 *      ltime no longer matches the server's). Other configurations each self-heal the same way
 *      on their own next lookup, exactly as separate Go clients would.
 *
 * On a capability change the client clears the old configuration's namespace before switching to
 * the new one, so the old entries are removed rather than orphaned. Orphaned namespaces can still
 * accumulate across distinct configurations that are abandoned without a clear (for example a
 * process that exits mid-request); their entries age out with their TTL.
 */
class WMClient
{

    /**
     * @var HttpClientInterface
     */
    private $client;

    /**
     * @var array
     */
    private $staticCapabilities = [];
    /**
     * @var array
     */
    private $virtualCapabilities = [];
    /**
     * @var array
     */
    private $importantHeaders = [];

    /**
     * @var array
     */
    private $requestedStaticCapabilities = [];
    /**
     * @var array
     */
    private $requestedVirtualCapabilities = [];

    /**
     * Base URL of the WM server, used to scope cache keys per configuration.
     * @var string
     */
    private $baseUrl = '';

    /**
     * Hash of the base URL + requested capabilities, prefixed into cache keys so that
     * differently-configured clients sharing a cache do not read each other's entries.
     * @var string
     */
    private $cacheScope = '';

    /**
     * @var DeviceCache
     */
    private $deviceCache;

    /**
     * @var UserAgentCache
     */
    private $userAgentCache;

    /**
     * @var ClientCache
     */
    private $clientCache;

    /**
     * Whether caching is currently enabled. Needed because the default cache is a NullCache, not a
     * null object: without this flag every lookup (always a server fetch) would be counted as a miss
     * even when the user never enabled caching. Stats are counted only while this is true, so a
     * cacheless client reports all zeros, like the Go/Java/.NET clients.
     * @var bool
     */
    private $cacheEnabled = false;

    // Cache hit/miss counters. PHP serves each request in its own process, with no client
    // instance shared across threads, so plain integer counters are enough.
    private $userAgentCacheHits = 0;
    private $userAgentCacheMisses = 0;
    private $deviceIdCacheHits = 0;
    private $deviceIdCacheMisses = 0;

    /**
     * Unix time (seconds) of the last statistics reset.
     * @var int
     */
    private $cacheLastResetTimestamp = 0;

    /**
     * WMClient constructor.
     * @internal
     * @param HttpClientInterface $client
     * @param string $baseUrl Base URL of the WM server, used only to scope cache keys per configuration
     * @throws \Exception
     */
    public function __construct(HttpClientInterface $client, $baseUrl = '')
    {
        $this->client = $client;
        $this->baseUrl = (string) $baseUrl;
        $this->clientCache = new ClientCache(new FileCache(), WMAdapterCacheInterface::NEVER_EXPIRES);
        $this->deviceCache = new DeviceCache(new NullCache(), null);
        $this->userAgentCache = new UserAgentCache(new NullCache(), $this->importantHeaders, null);
        $this->cacheLastResetTimestamp = time();

        $data = $this->getInfo();
        $this->staticCapabilities = $data->staticCaps();
        $this->virtualCapabilities = $data->virtualCaps();
        $this->importantHeaders = $data->importantHeaders();
        $this->refreshCacheScope();
    }

    /**
     * Create the WM Client using the default GuzzleHttpClient
     * @param string $scheme http or https
     * @param string $host
     * @param int $port
     * @param string $path
     * @return WMClient
     * @codeCoverageIgnore
     */
    public static function create($scheme, $host, $port, $path = '')
    {
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Invalid scheme. Allowed values: https or http');
        }
        $httpClient = HttpClient\GuzzleClient::create($scheme, $host, $port, $path);
        $baseUrl = $scheme . '://' . $host . ':' . $port . '/' . ltrim($path, '/');
        return new self($httpClient, $baseUrl);
    }

    /**
     * Returns the API version
     * @return string
     */
    public function getApiVersion()
    {
        return '2.2.0';
    }

    /**
     * Set the HTTP connection and transfer timeouts, in seconds, used on every request.
     * A value <= 0 selects the default (10s connection, 60s transfer).
     * Forwarded to the underlying HTTP client when it supports timeouts.
     * @param int $connection connection timeout in seconds
     * @param int $transfer transfer timeout in seconds
     */
    public function setHTTPTimeout($connection, $transfer)
    {
        if ($this->client instanceof HttpTimeoutInterface) {
            $this->client->setHTTPTimeout($connection, $transfer);
        }
    }

    /**
     * Enable cache
     * @param null|int Optional The TTL value of cache items.  If no ttl is supplied (or if the ttl is 0),
     *                           the items will persist until the cache is cleared manually,
     *                           or otherwise fails to exist in the cache (clear, restart, etc.).
     * @codeCoverageIgnore
     */
    public function enableCache($ttl = null)
    {
        try {
            $cache = new ApcuCache();
        } catch (\RuntimeException $e) {
            $cache = new FileCache();
        }

        $this->clientCache = new ClientCache($cache, $ttl);
        $this->deviceCache = new DeviceCache($cache, $ttl);
        $this->userAgentCache = new UserAgentCache($cache, $this->importantHeaders, $ttl);
        $this->cacheEnabled = true;
        // The caches were recreated on their base namespace: re-apply the current configuration scope.
        $this->refreshCacheScope();
    }

    /**
     * Wipes clean the client cache (user-agent, device-id and enumeration caches) and resets the
     * cache statistics. The caches are namespaced per configuration, so this clears only the current
     * configuration's entries; other configurations sharing the store are untouched. See the
     * class-level "Caching" notes.
     * @codeCoverageIgnore
     */
    public function clearCache()
    {
        $this->userAgentCache->clear();
        $this->deviceCache->clear();
        $this->clientCache->clear();
        // Clearing the caches invalidates the entries the stats describe: reset the counters too.
        $this->resetCacheStats();
    }

    /**
     * Set list of static capabilities to return
     * @param string[] $staticCapabilitiesList
     */
    public function setRequestedStaticCapabilities(array $staticCapabilitiesList)
    {
        $this->requestedStaticCapabilities = $this->filterStaticCapabilities($staticCapabilitiesList);
        $this->onRequestedCapabilitiesChanged();
    }

    /**
     * Set list of virtual capabilities to return
     * @param string[] $virtualCapabilitiesList
     */
    public function setRequestedVirtualCapabilities(array $virtualCapabilitiesList)
    {
        $this->requestedVirtualCapabilities = $this->filterVirtualCapabilities($virtualCapabilitiesList);
        $this->onRequestedCapabilitiesChanged();
    }

    /**
     * Set the given capability names to the set they belong
     * @param string[] $capabilitiesList
     */
    public function setRequestedCapabilities(array $capabilitiesList)
    {
        $this->requestedStaticCapabilities = $this->filterStaticCapabilities($capabilitiesList);
        $this->requestedVirtualCapabilities = $this->filterVirtualCapabilities($capabilitiesList);
        $this->onRequestedCapabilitiesChanged();
    }

    /**
     * Keep only the names this client handles as static capabilities.
     * @param string[] $list
     * @return string[]
     */
    private function filterStaticCapabilities(array $list)
    {
        $out = [];
        foreach ($list as $name) {
            if ($this->hasStaticCapability($name)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * Keep only the names this client handles as virtual capabilities.
     * @param string[] $list
     * @return string[]
     */
    private function filterVirtualCapabilities(array $list)
    {
        $out = [];
        foreach ($list as $name) {
            if ($this->hasVirtualCapability($name)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * Run after any change to the requested capabilities.
     *
     * If the new capability selection resolves to the same scope as the current one, there is nothing
     * to clear or re-namespace, so the method returns early: repeatedly setting the same capabilities
     * (e.g. once per request) must not trigger a cache clear each time. Otherwise clearCache() runs
     * first, while the client is still on the OLD configuration's namespace, so that configuration's
     * now-obsolete entries are removed instead of orphaned. refreshCacheScope() then switches the
     * caches to the new configuration's namespace, which starts empty, so the next lookups miss and
     * refetch with the new capability selection.
     */
    private function onRequestedCapabilitiesChanged()
    {
        if ($this->computeCacheScope() === $this->cacheScope) {
            return;
        }
        $this->clearCache();
        $this->refreshCacheScope();
    }

    /**
     * Recompute the cache scope from the base URL and the current requested capabilities, and apply
     * it as the namespace of every cache. Each configuration therefore reads, writes and clears its
     * own namespace (including its own reload marker), so differently configured clients sharing a
     * cache store never see each other's entries. The capability lists are sorted first, so the
     * scope depends on the set of capabilities, not the order they were requested in.
     */
    private function refreshCacheScope()
    {
        $this->cacheScope = $this->computeCacheScope();
        $this->userAgentCache->setNamespaceScope($this->cacheScope);
        $this->deviceCache->setNamespaceScope($this->cacheScope);
        $this->clientCache->setNamespaceScope($this->cacheScope);
    }

    /**
     * Compute the cache scope hash from the base URL and the current requested capabilities. The
     * capability lists are sorted first (on local copies, leaving the request-order lists untouched),
     * so the scope depends on the set of capabilities, not the order they were requested in.
     * @return string
     */
    private function computeCacheScope()
    {
        $staticCaps = $this->requestedStaticCapabilities;
        $virtualCaps = $this->requestedVirtualCapabilities;
        sort($staticCaps);
        sort($virtualCaps);
        return md5($this->baseUrl . '|' . implode(',', $staticCaps) . '|' . implode(',', $virtualCaps));
    }

    /**
     * Check if the given $capabilityName exist in this client' static capability set
     * @param string $capabilityName
     * @return bool
     */
    public function hasStaticCapability($capabilityName)
    {
        return in_array($capabilityName, $this->staticCapabilities);
    }

    /**
     * Check if the given $capabilityName exist in this client' virtual capability set
     * @param string $capabilityName
     * @return bool
     */
    public function hasVirtualCapability($capabilityName)
    {
        return in_array($capabilityName, $this->virtualCapabilities);
    }

    /**
     * Detects a device from a Request
     * @param RequestInterface $request
     * @return JsonDeviceData
     */
    public function lookupRequest(RequestInterface $request)
    {
        $endpoint = "/v2/lookuprequest/json";

        $headers = [];
        foreach ($this->importantHeaders as $importantHeader) {
            if ($request->hasHeader($importantHeader)) {
                $headers[$importantHeader] = $request->getHeaderLine($importantHeader);
            }
        }

        $deviceData = $this->userAgentCache->get($this->userAgentCache->makeKeyFromHeaders($headers));
        if ($deviceData) {
            if ($this->cacheEnabled) {
                $this->userAgentCacheHits++;
            }
            return $deviceData;
        }


        $jsonRequest = new JsonRequestData();
        $jsonRequest->lookupHeaders($headers);
        $jsonRequest->requestedCaps($this->requestedStaticCapabilities);
        $jsonRequest->requestedVCaps($this->requestedVirtualCapabilities);
        $response = $this->client->post($endpoint, $this->makeHeaders(), $jsonRequest);

        $deviceData = new JsonDeviceData($response);

        // check if server WURFL.xml has been updated and, if so, clear caches
        $this->clearCacheIfNeeded($deviceData->ltime());
        // the lookup reached the server: count a miss (only while caching is enabled)
        if ($this->cacheEnabled) {
            $this->userAgentCacheMisses++;
        }
        // Do not cache an errored lookup: the server returns errors as HTTP 200 with an error
        // message and an empty ltime, so with no TTL a cached error would be served indefinitely
        // (Go caches only when there is no error).
        if ($deviceData->error() === '') {
            $this->userAgentCache->add($this->userAgentCache->makeKeyFromHeaders($headers), $deviceData);
        }

        return $deviceData;
    }

    /**
     * Searches WURFL device data using the given user-agent for detection
     * @param string $userAgent
     * @return JsonDeviceData
     */
    public function lookupUserAgent($userAgent)
    {
        $endpoint = "/v2/lookupuseragent/json";
        $headers = ['User-Agent' => $userAgent];


        $deviceData = $this->userAgentCache->get($this->userAgentCache->makeKeyFromHeaders($headers));
        if ($deviceData) {
            if ($this->cacheEnabled) {
                $this->userAgentCacheHits++;
            }
            return $deviceData;
        }

        $jsonRequest = new JsonRequestData();
        $jsonRequest->lookupHeaders($headers);
        $jsonRequest->requestedCaps($this->requestedStaticCapabilities);
        $jsonRequest->requestedVCaps($this->requestedVirtualCapabilities);
        $response = $this->client->post($endpoint, $this->makeHeaders(), $jsonRequest);

        $deviceData = new JsonDeviceData($response);

        // check if server WURFL.xml has been updated and, if so, clear caches
        $this->clearCacheIfNeeded($deviceData->ltime());
        // the lookup reached the server: count a miss (only while caching is enabled)
        if ($this->cacheEnabled) {
            $this->userAgentCacheMisses++;
        }
        // Do not cache an errored lookup: the server returns errors as HTTP 200 with an error
        // message and an empty ltime, so with no TTL a cached error would be served indefinitely
        // (Go caches only when there is no error).
        if ($deviceData->error() === '') {
            $this->userAgentCache->add($this->userAgentCache->makeKeyFromHeaders($headers), $deviceData);
        }

        return $deviceData;
    }

    /**
     * Searches WURFL device data using its wurfl_id value
     * @param string $deviceId
     * @return JsonDeviceData
     */
    public function lookupDeviceID($deviceId)
    {
        $endpoint = "/v2/lookupdeviceid/json";

        // The configuration scope is applied through the cache namespace, so the key is the plain id.
        $deviceData = $this->deviceCache->get($deviceId);
        if ($deviceData) {
            if ($this->cacheEnabled) {
                $this->deviceIdCacheHits++;
            }
            return $deviceData;
        }

        $jsonRequest = new JsonRequestData();
        $jsonRequest->wurflID($deviceId);
        $jsonRequest->requestedCaps($this->requestedStaticCapabilities);
        $jsonRequest->requestedVCaps($this->requestedVirtualCapabilities);
        $response = $this->client->post($endpoint, $this->makeHeaders(), $jsonRequest);

        $deviceData = new JsonDeviceData($response);

        // check if server WURFL.xml has been updated and, if so, clear caches
        $this->clearCacheIfNeeded($deviceData->ltime());
        // the lookup reached the server: count a miss (only while caching is enabled)
        if ($this->cacheEnabled) {
            $this->deviceIdCacheMisses++;
        }
        // Do not cache an errored lookup (see lookupUserAgent).
        if ($deviceData->error() === '') {
            $this->deviceCache->add($deviceId, $deviceData);
        }

        return $deviceData;
    }

    /**
     * Returns information about the running WM server and API
     * @return JsonInfoData
     */
    public function getInfo()
    {
        $endpoint = '/v2/getinfo/json';
        $response = $this->client->get($endpoint, $this->makeHeaders());

        $deviceInfo = new JsonInfoData($response);
        if (!$deviceInfo->wurflInfo()) {
            throw new \Exception("Server returned empty data or a wrong json format");
        }

        // check if server WURFL.xml has been updated and, if so, clear caches
        $this->clearCacheIfNeeded($deviceInfo->ltime());

        return $deviceInfo;
    }

    /**
     * Returns an array of all devices brand_name capability
     * @return array
     */
    public function getAllDeviceMakes()
    {
        $deviceMakesMap = $this->getDeviceMakesMap();
        return array_keys($deviceMakesMap);
    }

    /**
     * Returns an array of an aggregate containing model_names + marketing_names for the given Make.
     * @param $make string
     * @throws \Exception
     * @return ModelMktNameData[]
     */
    public function getAllDevicesForMake($make)
    {
        $deviceMakesMap = $this->getDeviceMakesMap();
        if (!isset($deviceMakesMap[$make])) {
            throw new \Exception(sprintf("Error getting data from WM server: %s does not exist", $make));
        }
        return $deviceMakesMap[$make];
    }

    /**
     * @return array ModelMktNameData[]
     */
    private function getDeviceMakesMap()
    {

        $deviceMakesMap = $this->clientCache->get('deviceMakesMap');
        if (is_array($deviceMakesMap) && count($deviceMakesMap) > 0) {
            return $deviceMakesMap;
        }

        $endpoint = '/v2/alldevices/json';
        $response = $this->client->get($endpoint, $this->makeHeaders());
        $data = json_decode($response->getBody(), true);

        $deviceMakesMap = [];
        foreach ($data as $makeModelData) {
            $brand_name = $makeModelData["brand_name"];
            if ($brand_name === "") {
                continue;
            }

            unset($makeModelData["brand_name"]);
            $deviceMakesMap[$brand_name][] = new ModelMktNameData($makeModelData);
        }

        $this->clientCache->add('deviceMakesMap', $deviceMakesMap);
        return $deviceMakesMap;
    }

    /**
     * Returns an array of all devices device_os capabilities.
     * @return array
     */
    public function getAllOSes()
    {
        return array_keys($this->getDeviceOsVerMap());
    }

    /**
     * Returns an array of all devices device_os_version for a given device_os cap.
     * @param $device_os string
     * @return array
     * @throws \Exception
     */
    public function getAllVersionsForOS($device_os)
    {
        $deviceOsVerMap = $this->getDeviceOsVerMap();
        if (!isset($deviceOsVerMap[$device_os])) {
            throw new \Exception(sprintf("Error getting data from WM server: %s does not exist", $device_os));
        }
        return $deviceOsVerMap[$device_os];
    }

    /**
     * @return array
     */
    private function getDeviceOsVerMap()
    {

        $deviceOsVerMap = $this->clientCache->get('deviceOsVerMap');
        if (is_array($deviceOsVerMap) && count($deviceOsVerMap) > 0) {
            return $deviceOsVerMap;
        }

        $endpoint = '/v2/alldeviceosversions/json';
        $response = $this->client->get($endpoint, $this->makeHeaders());
        $data = json_decode($response->getBody(), true);

        $deviceOsVerMap = [];
        foreach ($data as $deviceOsVer) {
            $os = $deviceOsVer["device_os"];
            if ($os === "") {
                continue;
            }

            $deviceOsVerMap[$os][] = $deviceOsVer["device_os_version"];
        }

        $this->clientCache->add('deviceOsVerMap', $deviceOsVerMap);
        return $deviceOsVerMap;
    }

    /**
     * @param array $headers
     * @return array
     */
    private function makeHeaders(array $headers = [])
    {
        // Leading client token, then Guzzle's default UA kept as postfix (backward compatible).
        $userAgent = $this->getWmClientUserAgent() . ' ' . $this->client->getDefaultUserAgent();
                if (isset($headers['User-Agent'])) {
                    $userAgent .= ' ' . $headers['User-Agent'];
                }
                $headers['User-Agent'] = $userAgent;
                return $headers;
    }

    /**
     * Builds the client identification token for the User-Agent header:
     * <prefix> + "php-wmclient-api-" + version. Mirrors the Go client's getWmClientUserAgent;
     * the prefix lets a wrapper client prepend its own token.
     * @param string $prefix optional wrapper prefix
     * @return string
     */
    private function getWmClientUserAgent($prefix = '')
    {
        return $prefix . 'php-wmclient-api-' . $this->getApiVersion();
    }

    /**
     * Returns a snapshot of the cache hit/miss statistics for the user-agent and device-id caches.
     * A hit is counted when a lookup is served from the cache, a miss when it must be fetched from
     * the server; both are counted only while caching is enabled (see enableCache()). The counters
     * are reset by resetCacheStats() and whenever the caches are cleared (a server data reload or a
     * call to clearCache()).
     * @return JsonStatsData
     */
    public function getCacheStats()
    {
        return new JsonStatsData([
            'user_agent_cache_hits' => $this->userAgentCacheHits,
            'user_agent_cache_misses' => $this->userAgentCacheMisses,
            'device_id_cache_hits' => $this->deviceIdCacheHits,
            'device_id_cache_misses' => $this->deviceIdCacheMisses,
            'last_reset_timestamp' => $this->cacheLastResetTimestamp,
        ]);
    }

    /**
     * Resets the cache hit/miss counters to zero and stamps the last reset time with the current time.
     * It only resets the statistics; it does not clear the cached data.
     */
    public function resetCacheStats()
    {
        $this->userAgentCacheHits = 0;
        $this->userAgentCacheMisses = 0;
        $this->deviceIdCacheHits = 0;
        $this->deviceIdCacheMisses = 0;
        $this->cacheLastResetTimestamp = time();
    }

    /**
     * If given ltime is different from client internal one, all caches are cleared and client last load time is updated
     * @param $ltime
     * @return bool
     */
    private function clearCacheIfNeeded($ltime)
    {
        $cached_ltime = $this->clientCache->get('ltime');

        if (strlen($ltime) > 0 && $cached_ltime != $ltime) {
            $this->clearCache();
            $this->clientCache->add('ltime', $ltime);
            return true;
        }
        return false;
    }
}
