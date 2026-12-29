# Changelog

## [Unreleased]
- Behaviour change: error responses are no longer cached. The server returns errors with HTTP 200 and an empty `ltime`, so with no TTL a transient error used to be cached and served indefinitely; an errored lookup is now re-fetched on the next call, matching the Go client
- Fix: a base path passed to `create()` (for example a reverse-proxy path prefix) is now preserved in requests; previously PSR-7 `withPath()` replaced the whole path and dropped the prefix, so such deployments were unreachable

## [2.2.0] - 2026-12-22
- Added `getCacheStats()` / `resetCacheStats()` and the `JsonStatsData` model to read cache hit/miss statistics for the user-agent and device-id caches
- Requests now send a versioned `php-wmclient-api-<version>` token in the User-Agent header (was `php-wmclient-api` with no version); the Guzzle default UA is kept as postfix
- `getApiVersion()` now reports the package version (2.2.0)
- Added `setHTTPTimeout($connection, $transfer)` (seconds; `<= 0` selects the default) and now applies default timeouts of 10s connect / 60s transfer; previously requests could block indefinitely. Behaviour change: a request to an unresponsive server now fails instead of hanging
- Behaviour change: changing the requested capabilities (`setRequestedCapabilities` / `setRequestedStaticCapabilities` / `setRequestedVirtualCapabilities`) now clears the cache; previously a capability change left stale entries cached under the old selection
- Cache behaviour: each client configuration now caches in its own namespace, derived from the requested capabilities and the server base URL, so clients sharing a cache store (for example a FileCache directory) no longer read each other's results. Cache keys are the plain lookup input (header values, or the device id) as before; the configuration is carried by the namespace. The server-reload marker (ltime) is tracked per configuration, so each configuration independently detects a WURFL data reload and refreshes its own cache; and `clearCache()` (and the implicit clear on a capability change) now affects only the current configuration, not every configuration in the store. Previously all configurations shared a single namespace, so different configurations could collide and a clear wiped them all

## [2.1.0] - 2026-10-13
- Supports Guzzle 7: `guzzlehttp/guzzle` constraint is now `^6.5.8 || ^7.0` (Composer 2.10+ blocks all Guzzle 6 releases due to security advisories)
- Allows `psr/http-message` 2.x
- Uses `GuzzleHttp\Utils::defaultUserAgent()` when available instead of the deprecated `GuzzleHttp\default_user_agent()` function
- Removes `Reflection*::setAccessible()` calls from tests (deprecated in PHP 8.5)
- Fix: `GuzzleClient::post()` now wraps errors in `HttpClientException` with the original message, code and previous exception
- Tested on PHP 8.2, 8.3, 8.4 and 8.5

## [2.0.4] - 2026-02-13
- Minimum required PHP version: 7.4 (runtime), 8.2 (development and testing)
- PHPUnit dependency updated in order to solve Unsafe Deserialization vulnerability
- Suppresses return type deprecation warnings when running on PHP 8.2+ while maintaining backward compatibility with PHP 7.4.
- Migrated test suite to PHPUnit 11

## [2.0.3] - 2022-12-05

- Fix: This Now wurfl microservice client sends only its internal user-agent as header in HTTP requests. All headers used for device detection are only sent as JSON request payload.

## [2.0.2] - 2020-07-06
- Update web example to use Laminas\Diactoros. Now requires PHP >= 7.1
- [README] Update installation step with composer

## [2.0.1] - 2020-04-04
- Updated unit tests to run on different WURFL Microservice server configurations

## [2.0.0] - 2020-02-17
- Initial release: All lookup* functions
- getInfo
- All enumerator functions
