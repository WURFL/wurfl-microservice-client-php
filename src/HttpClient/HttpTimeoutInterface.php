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

/**
 * Optional capability for HTTP clients that support per-request timeouts.
 * Kept separate from HttpClientInterface so adding it does not break existing
 * custom HttpClientInterface implementations.
 */
interface HttpTimeoutInterface
{
    /**
     * Set the connection and transfer timeouts, in seconds.
     * A value <= 0 selects the default (10s connection, 60s transfer).
     * @param int $connection connection timeout in seconds
     * @param int $transfer transfer timeout in seconds
     */
    public function setHTTPTimeout($connection, $transfer);
}
