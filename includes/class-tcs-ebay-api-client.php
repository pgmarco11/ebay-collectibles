<?php
/** Shared transport and quota guards. Listing caches remain with their fetchers. */
class TCS_Ebay_API_Client {
    private static function clear_lock_cache($name) {
        wp_cache_delete($name, 'options');
        wp_cache_delete('notoptions', 'options');
    }
    
    public static function acquire_lock($name, $seconds = 60) {
        global $wpdb;
    
        $owner = wp_generate_uuid4();
        $value = maybe_serialize([
            'owner'   => $owner,
            'expires' => time() + max(1, (int) $seconds),
        ]);
    
        // A duplicate option name must not overwrite another owner.
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options}
                    (option_name, option_value, autoload)
                 VALUES (%s, %s, 'no')",
                $name,
                $value
            )
        );
    
        if ($inserted === 1) {
            self::clear_lock_cache($name);
            return $owner;
        }
    
        if ($inserted === false) {
            return false;
        }
    
        $old_raw = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options}
                 WHERE option_name = %s",
                $name
            )
        );
    
        if ($old_raw === null) {
            return false;
        }
    
        $old = maybe_unserialize($old_raw);
    
        if (
            !is_array($old) ||
            (int) ($old['expires'] ?? PHP_INT_MAX) > time()
        ) {
            return false;
        }
    
        // Take over only if the exact expired value is still present.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options}
                 SET option_value = %s, autoload = 'no'
                 WHERE option_name = %s
                   AND BINARY option_value = BINARY %s",
                $value,
                $name,
                $old_raw
            )
        );
    
        if ($updated === 1) {
            self::clear_lock_cache($name);
            return $owner;
        }
    
        return false;
    }
    
    public static function release_lock($name, $owner) {
        global $wpdb;
    
        $raw = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options}
                 WHERE option_name = %s",
                $name
            )
        );
    
        $lock = maybe_unserialize($raw);
    
        if (
            !is_array($lock) ||
            ($lock['owner'] ?? '') !== $owner
        ) {
            return;
        }
    
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options}
                 WHERE option_name = %s
                   AND BINARY option_value = BINARY %s",
                $name,
                $raw
            )
        );
    
        if ($deleted === 1) {
            self::clear_lock_cache($name);
        }
    }

    /**
     * Read budget counters without using WordPress's option cache.
     * Call only while holding the API's budget lock.
     */
    private static function read_budget_counters($name) {
        global $wpdb;

        $raw = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value
                FROM {$wpdb->options}
                WHERE option_name = %s",
                $name
            )
        );

        if ($wpdb->last_error !== '') {
            throw new RuntimeException(
                'Could not read the eBay API budget.'
            );
        }

        if ($raw === null) {
            return [];
        }

        $counters = maybe_unserialize($raw);

        if (!is_array($counters)) {
            throw new RuntimeException(
                'The stored eBay API budget is invalid.'
            );
        }

        foreach ($counters as $bucket => $count) {
            if (
                !ctype_digit((string) $bucket) ||
                !is_scalar($count) ||
                !ctype_digit((string) $count)
            ) {
                throw new RuntimeException(
                    'The stored eBay API counters are invalid.'
                );
            }

            $counters[$bucket] = (int) $count;
        }

        return $counters;
    }

    /**
     * Save counters directly, including when the option does not exist.
     */
    private static function write_budget_counters(
        $name,
        array $counters
    ) {
        global $wpdb;

        $result = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$wpdb->options}
                    (option_name, option_value, autoload)
                VALUES (%s, %s, 'no')
                ON DUPLICATE KEY UPDATE
                    option_value = VALUES(option_value),
                    autoload = 'no'",
                $name,
                maybe_serialize($counters)
            )
        );

        if ($result === false) {
            throw new RuntimeException(
                'Could not save the eBay API budget.'
            );
        }

        self::clear_lock_cache($name);
    }

    /**
     * Remove the old counter only after its values have been saved.
     */
    private static function delete_legacy_budget($name) {
        global $wpdb;

        $result = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options}
                WHERE option_name = %s",
                $name
            )
        );

        if ($result === false) {
            throw new RuntimeException(
                'Could not complete the eBay budget migration.'
            );
        }

        self::clear_lock_cache($name);
    }

    public static function request(
        $api,
        $url,
        $args = [],
        $environment = 'production'
    ) {
        if (!in_array($environment, ['production', 'sandbox'], true)) {
            return new WP_Error(
                'tcs_ebay_environment',
                'Invalid eBay environment.'
            );
        }
    
        $paths = [
            'browse' => '/buy/browse/',
            'taxonomy' => '/commerce/taxonomy/',
            'trading' => '/ws/api.dll',
            'oauth' => '/identity/v1/oauth2/token',
    
            // GraphQL operations.
            'graphql_sellerListingSearch' => '/graphql',
            'graphql_sellerListings' => '/graphql',
        ];
    
        $is_graphql = in_array($api, [
            'graphql_sellerListingSearch',
            'graphql_sellerListings',
        ], true);
    
        $parts = wp_parse_url($url);
    
        if (!is_array($parts) || !isset($paths[$api])) {
            return new WP_Error(
                'tcs_ebay_endpoint',
                'Invalid eBay API endpoint.'
            );
        }
    
        $expected_host = $is_graphql
            ? 'graphqlapi.ebay.com'
            : 'api.ebay.com';
    
        if ($environment === 'sandbox') {
            $expected_host = $is_graphql
                ? 'graphqlapi.sandbox.ebay.com'
                : 'api.sandbox.ebay.com';
        }
    
        $path = $parts['path'] ?? '';
    
        // Browse and Taxonomy use multiple resource paths.
        $prefix_match = in_array($api, [
            'browse',
            'taxonomy',
        ], true);
    
        $valid_path = $prefix_match
            ? strpos($path, $paths[$api]) === 0
            : $path === $paths[$api];
    
        if (
            ($parts['scheme'] ?? '') !== 'https' ||
            ($parts['host'] ?? '') !== $expected_host ||
            (isset($parts['port']) && $parts['port'] !== 443) ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            isset($parts['fragment']) ||
            (!$prefix_match && isset($parts['query'])) ||
            !$valid_path
        ) {
            return new WP_Error(
                'tcs_ebay_endpoint',
                'Invalid eBay API endpoint.'
            );
        }
    
        if (
            $is_graphql &&
            strtoupper($args['method'] ?? 'GET') !== 'POST'
        ) {
            return new WP_Error(
                'tcs_ebay_graphql_method',
                'GraphQL requests must use POST.'
            );
        }
    
        // Keep existing production quota keys intact.
        // Sandbox requests receive independent quota keys.
        $quota_api = $api;
    
        if ($environment === 'sandbox') {
            $quota_api .= '_sandbox';
        }

        $cooldown = (int) get_option('tcs_ebay_api_cooldown_' . $quota_api, 0);

        // Honor a cooldown recorded by the previous shortcode implementation.
        if (
            $api === 'browse' &&
            $environment === 'production'
        ) {
            $cooldown = max($cooldown, (int) get_option('tcs_ebay_browse_cooldown', 0));
        }

        if ($cooldown > time()) {
            return new WP_Error('tcs_ebay_backoff', 'eBay requests are temporarily paused. Try again later.', ['retry_after' => $cooldown - time()]);
        }

        $lock_name = 'tcs_ebay_budget_lock_' . $quota_api;
        
        $owner = self::acquire_lock($lock_name, 15);

        if (!$owner) {
            return new WP_Error('tcs_ebay_busy', 'Another eBay request is being reserved. Try again shortly.');
        }
        try {
            $limits = apply_filters('tcs_ebay_api_budgets', [
                'browse' => 4000,
                'trading' => 4000,
                'taxonomy' => 4000,
                'oauth' => 800,
            
                // Independent GraphQL operation budgets.
                'graphql_sellerListingSearch' => 4000,
                'graphql_sellerListings' => 4000,
            ]);
            
            $limit = max(0, (int) (
                $limits[$quota_api] ??
                $limits[$api] ??
                0
            ));
            
            $hour = (int) floor(time() / HOUR_IN_SECONDS);
            $key = 'tcs_ebay_api_calls_' . $quota_api;
            $buckets = self::read_budget_counters($key);

            // Conservatively include the entire oldest hour of the trailing day.
            foreach ($buckets as $bucket => $count) {
                if ((int) $bucket < $hour - 24) unset($buckets[$bucket]);
            }
            if (
                $api === 'browse' &&
                $environment === 'production'
            ) {
                // Count prior shortcode requests during migration; do not reset usage.
                $old = self::read_budget_counters(
                    'tcs_ebay_shortcode_browse_calls'
                );

                foreach (is_array($old) ? $old : [] as $bucket => $count) {
                    if ((int) $bucket >= $hour - 24) {
                        $buckets[$bucket] = (int) ($buckets[$bucket] ?? 0) + (int) $count;
                    }
                }

                if ($old !== []) {
                    self::write_budget_counters(
                        $key,
                        $buckets
                    );
                
                    self::delete_legacy_budget(
                        'tcs_ebay_shortcode_browse_calls'
                    );
                }
            }
            if (array_sum($buckets) >= $limit) {
                self::write_budget_counters($key, $buckets);
            
                $expires = [];
            
                foreach ($buckets as $bucket => $count) {
                    if ((int) $count > 0) {
                        $expires[] =
                            ((int) $bucket + 25) * HOUR_IN_SECONDS;
                    }
                }
            
                $resume_at = $expires
                    ? max(time() + 60, min($expires))
                    : time() + HOUR_IN_SECONDS;
            
                $cooldown_key = 'tcs_ebay_api_cooldown_' . $quota_api;
            
                $resume_at = max(
                    $resume_at,
                    (int) get_option($cooldown_key, 0)
                );
            
                update_option($cooldown_key, $resume_at, false);
            
                return new WP_Error(
                    'tcs_ebay_budget',
                    'The local eBay API budget has been reached. Try again later.',
                    [
                        'retry_after' => $resume_at - time(),
                    ]
                );
            }
            $minute = (int) floor(time() / MINUTE_IN_SECONDS);
            $burst_key = 'tcs_ebay_api_burst_' . $quota_api;
            $burst = self::read_budget_counters($burst_key);

            foreach ($burst as $bucket => $count) {
                if ((int) $bucket < $minute - 1) unset($burst[$bucket]);
            }

            $burst_limits = apply_filters(
                'tcs_ebay_api_burst_limits',
                [
                    'browse' => 120,
                    'taxonomy' => 120,
                    'trading' => 120,
                    'oauth' => 10,
                    'graphql_sellerListingSearch' => 60,
                    'graphql_sellerListings' => 60,
                ]
            );
            
            $burst_limit = max(0, (int) (
                $burst_limits[$quota_api] ??
                $burst_limits[$api] ??
                0
            ));
            
            if (array_sum($burst) >= $burst_limit) {
                self::write_budget_counters($key, $buckets);
                return new WP_Error('tcs_ebay_burst', 'Too many eBay requests in a short period. Try again shortly.');
            }
            $buckets[$hour] = (int) ($buckets[$hour] ?? 0) + 1;
            $burst[$minute] = (int) ($burst[$minute] ?? 0) + 1;
            self::write_budget_counters($key, $buckets);
            self::write_budget_counters($burst_key, $burst);
        } catch (RuntimeException $error) {
            return new WP_Error(
                'tcs_ebay_budget_storage',
                $error->getMessage()
            );
        } finally {
            self::release_lock($lock_name, $owner);
        }

        $args['timeout'] = min(
            30,
            max(1, (int) ($args['timeout'] ?? 15))
        );
        
        $args['redirection'] = 0;
        $args['sslverify'] = true;
        
        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) return $response;

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        $limited = $status === 429 ||
            (
                $status === 403 &&
                preg_match('/rate.?limit|call.?limit|quota/i', $body)
            );

        // GraphQL can return quota errors with HTTP 200.
        if ($is_graphql) {
            $decoded = json_decode($body, true);

            if (
                is_array($decoded) &&
                is_array($decoded['errors'] ?? null)
            ) {
                foreach ($decoded['errors'] as $error) {
                    $message = (string) ($error['message'] ?? '');

                    if (
                        preg_match(
                            '/too many requests|rate.?limit|call.?limit|quota|exceeded.*(?:call|request)|(?:call|request).*exceeded/i',
                            $message
                        )
                    ) {
                        $limited = true;
                        break;
                    }
                }
            }
        }

        if ($api === 'trading') {
            // Trading can report quota errors within an HTTP 200 XML response.
            $xml = self::parse_xml($body);
            if (!is_wp_error($xml)) {
                foreach ($xml->Errors as $error) {
                    $message = (string) $error->ShortMessage . ' ' . (string) $error->LongMessage;
                    if (preg_match('/call.?limit|rate.?limit|quota|exceeded.*(?:call|request)|(?:call|request).*exceeded/i', $message)) {
                        $limited = true;
                    }
                }
            }
        }
        if ($limited) {
            $retry = trim((string) wp_remote_retrieve_header($response, 'retry-after'));
            $date = $retry !== '' && !preg_match('/^\d+$/', $retry) ? strtotime($retry) : false;
            $wait = preg_match('/^\d+$/', $retry) ? max(60, (int) $retry)
                : ($date ? max(60, $date - time()) : HOUR_IN_SECONDS);
            update_option('tcs_ebay_api_cooldown_' . $quota_api, time() + $wait, false);
            return new WP_Error('tcs_ebay_backoff', 'eBay has limited requests. Try again later.', ['retry_after' => $wait]);
        }
        if ($status >= 500) {
            $cooldown_key = 'tcs_ebay_api_cooldown_' . $quota_api;
        
            update_option(
                $cooldown_key,
                max(
                    time() + 60,
                    (int) get_option($cooldown_key, 0)
                ),
                false
            );
        }
        
        if ($is_graphql) {
            if ($status !== 200) {
                return new WP_Error(
                    'tcs_ebay_graphql_http',
                    'The eBay GraphQL request failed.',
                    ['status' => $status]
                );
            }
        
            $parsed = self::parse_graphql($body);
        
            if (is_wp_error($parsed)) {
                return $parsed;
            }
        }
        
        return $response;
    }

    /**
     * Execute a supported eBay seller GraphQL operation.
     *
     * Only use trusted, server-defined GraphQL documents.
     *
     * @return array|WP_Error
     */
    public static function graphql_request(
        $operation,
        $query,
        array $variables = [],
        $environment = 'production',
        $marketplace = 'EBAY_US'
    ) {
        $allowed_operations = [
            'sellerListingSearch',
            'sellerListings',
        ];

        if (!in_array($operation, $allowed_operations, true)) {
            return new WP_Error(
                'tcs_ebay_graphql_operation',
                'Unsupported eBay GraphQL operation.'
            );
        }

        if (!in_array($environment, ['production', 'sandbox'], true)) {
            return new WP_Error(
                'tcs_ebay_environment',
                'Invalid eBay environment.'
            );
        }

        if (!is_string($query) || trim($query) === '') {
            return new WP_Error(
                'tcs_ebay_graphql_query',
                'The GraphQL query is empty.'
            );
        }

        // Each trusted query must use the specified operation name.
        $body = wp_json_encode([
            'operationName' => $operation,
            'query' => $query,
            'variables' => (object) $variables,
        ]);

        if ($body === false) {
            return new WP_Error(
                'tcs_ebay_graphql_encode',
                'Could not encode the GraphQL request.'
            );
        }

        $token = tcs_get_ebay_seller_oauth_token($environment);

        if (!$token) {
            return new WP_Error(
                'tcs_ebay_graphql_auth',
                'Could not obtain a seller OAuth access token.'
            );
        }

        $url = $environment === 'sandbox'
            ? 'https://graphqlapi.sandbox.ebay.com/graphql'
            : 'https://graphqlapi.ebay.com/graphql';

        $response = self::request(
            'graphql_' . $operation,
            $url,
            [
                'method' => 'POST',
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                    'X-EBAY-C-MARKETPLACE-ID' => $marketplace,
                ],
                'body' => $body,
                'timeout' => 20,
            ],
            $environment
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $data = self::parse_graphql(
            wp_remote_retrieve_body($response)
        );

        if (is_wp_error($data)) {
            return $data;
        }

        if (!isset($data[$operation])) {
            return new WP_Error(
                'tcs_ebay_graphql_result',
                'The GraphQL operation returned no result.'
            );
        }

        return $data[$operation];
    }

    public static function parse_xml($body) {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $xml ?: new WP_Error('tcs_ebay_xml', 'eBay returned an invalid XML response.');
    }

    /**
     * Parse and validate an eBay GraphQL response.
     *
     * @return array|WP_Error
     */
    public static function parse_graphql($body) {
        $decoded = json_decode($body, true);

        if (
            json_last_error() !== JSON_ERROR_NONE ||
            !is_array($decoded)
        ) {
            return new WP_Error(
                'tcs_ebay_graphql_json',
                'eBay returned an invalid JSON response.'
            );
        }

        if (array_key_exists('errors', $decoded)) {
            if (!is_array($decoded['errors'])) {
                return new WP_Error(
                    'tcs_ebay_graphql_json',
                    'eBay returned an invalid GraphQL error response.'
                );
            }

            if (!empty($decoded['errors'])) {
                return new WP_Error(
                    'tcs_ebay_graphql_error',
                    'eBay reported an error processing the GraphQL query.'
                );
            }
        }

        if (
            !isset($decoded['data']) ||
            !is_array($decoded['data'])
        ) {
            return new WP_Error(
                'tcs_ebay_graphql_data',
                'The eBay GraphQL response contains no valid data.'
            );
        }

        return $decoded['data'];
    }

    public static function throttle($action, $limit = 12) {
        // Do not trust client-supplied forwarded IP headers.
        $identity = get_current_user_id() ? 'user:' . get_current_user_id()
            : 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $key = 'tcs_ebay_ajax_' . hash_hmac('sha256', $action . ':' . $identity, wp_salt('nonce'));
        $owner = self::acquire_lock($key . '_lock', 10);
        if (!$owner) return false;
        try {
            $count = (int) get_transient($key);
            if ($count >= $limit) return false;
            // Sliding inactivity window; repeated requests cannot reset the count downward.
            set_transient($key, $count + 1, MINUTE_IN_SECONDS);
            return true;
        } finally {
            self::release_lock($key . '_lock', $owner);
        }
    }
}
