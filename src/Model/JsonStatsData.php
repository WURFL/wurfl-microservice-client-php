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

namespace ScientiaMobile\WMClient\Model;

/**
 * Immutable snapshot of the client cache hit/miss statistics, as returned by WMClient::getCacheStats().
 */
class JsonStatsData implements \JsonSerializable
{
    private $data = [
        'user_agent_cache_hits' => 0,
        'user_agent_cache_misses' => 0,
        'device_id_cache_hits' => 0,
        'device_id_cache_misses' => 0,
        'last_reset_timestamp' => 0,
    ];

    /**
     * @param array $data
     */
    public function __construct(array $data)
    {
        $this->data = array_merge($this->data, $data);
    }

    /**
     * @return int number of user-agent/headers lookups served from the cache
     */
    public function userAgentCacheHits()
    {
        return $this->data['user_agent_cache_hits'];
    }

    /**
     * @return int number of user-agent/headers lookups fetched from the server
     */
    public function userAgentCacheMisses()
    {
        return $this->data['user_agent_cache_misses'];
    }

    /**
     * @return int number of device-id lookups served from the cache
     */
    public function deviceIdCacheHits()
    {
        return $this->data['device_id_cache_hits'];
    }

    /**
     * @return int number of device-id lookups fetched from the server
     */
    public function deviceIdCacheMisses()
    {
        return $this->data['device_id_cache_misses'];
    }

    /**
     * @return int Unix timestamp (seconds) of the last statistics reset
     */
    public function lastResetTimestamp()
    {
        return $this->data['last_reset_timestamp'];
    }

    // Suppress return type deprecation to maintain PHP 7.4 compatibility
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return $this->data;
    }
}
