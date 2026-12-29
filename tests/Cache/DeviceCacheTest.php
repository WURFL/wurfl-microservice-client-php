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

namespace ScientiaMobile\WMClient\Cache;

use PHPUnit\Framework\TestCase;
use ScientiaMobile\WMClient\Cache\Adapters\FileCache;
use ScientiaMobile\WMClient\Cache\Adapters\WMAdapterCacheInterface;

class DeviceCacheTest extends TestCase
{
    public function testNamespaceScopeIsAppendedToBaseNamespace()
    {
        // Use a real adapter so we can read the namespace it was given.
        $adapter = new FileCache(\sys_get_temp_dir());
        $cache = new DeviceCache($adapter, null);

        $cache->setNamespaceScope('abc123');

        $cacheProp = new \ReflectionProperty(AbstractCache::class, 'cache');
        $cacheProp->setAccessible(true);
        $clonedAdapter = $cacheProp->getValue($cache);

        $nsProp = new \ReflectionProperty(FileCache::class, 'namespace');
        $nsProp->setAccessible(true);

        $this->assertSame('wm_device_abc123', $nsProp->getValue($clonedAdapter));

        // An empty scope leaves the base namespace untouched.
        $cache->setNamespaceScope('');
        $this->assertSame('wm_device', $nsProp->getValue($clonedAdapter));
    }

    public function testShouldRetrieveItemFromCache()
    {
        $key = 'key';
        $expected = 'value';

        $adapter = $this->createMock(WMAdapterCacheInterface::class);
        $adapter->method('get')->with($key)->willReturn($expected);
        $cache = new DeviceCache($adapter, null);

        $this->assertSame($expected, $cache->get($key));
    }


    public function testShouldAddItemToCache()
    {
        $key = 'key';
        $value = 'value';
        $ttl = 10;

        $adapter = $this->createMock(WMAdapterCacheInterface::class);
        $adapter->method('set')->with($key, $value, $ttl)->willReturn(true);
        $cache = new DeviceCache($adapter, $ttl);

        $this->assertTrue($cache->add($key, $value));
    }

    public function testShouldClearNamespaceCache()
    {
        $adapter = $this->createMock(WMAdapterCacheInterface::class);
        $adapter->method('clear')->willReturn(0);
        $cache = new DeviceCache($adapter, 0);
        $this->assertSame(0, $cache->clear());
    }
}
