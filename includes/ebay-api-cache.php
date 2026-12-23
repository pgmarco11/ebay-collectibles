<?php

require_once __DIR__ . '/class-tcs-ebay-inventory-importer.php';

function tcs_ebay_inventory_importer(): TCS_Ebay_Inventory_Importer {
    static $instance;
    if (!$instance) {
        $instance = new TCS_Ebay_Inventory_Importer();
    }
    return $instance;
}

/**
 * Retrieve and cache individual eBay item details
 * using the Browse API.
 *
 * @return array|WP_Error
 */
function tcs_get_cached_ebay_item($item_id) {

    global $env_ebay;

    $item_id = (string) $item_id;

    if (!preg_match('/^\d{9,20}$/D', $item_id)) {
        return new WP_Error(
            'tcs_ebay_item_id',
            'Enter a valid numeric eBay item ID.'
        );
    }

    $marketplace = 'EBAY_US';

    $key = 'tcs_ebay_browse_item_v1_' . md5(
        wp_json_encode([
            $item_id,
            $marketplace,
            $env_ebay['EBAY_PRODUCTION_APPID'] ?? '',
        ])
    );

    // Read either a successful response or a cached error.
    $read_cache = static function () use ($key) {

        $cached = get_transient($key);

        if (is_array($cached) && isset($cached['error'])) {
            return new WP_Error(
                'tcs_ebay_item_cached_error',
                $cached['error']
            );
        }

        if (
            is_array($cached) &&
            !empty($cached['itemId']) &&
            !empty($cached['title'])
        ) {
            return $cached;
        }

        return null;
    };

    // Return cached data before requesting an OAuth token.
    $cached = $read_cache();

    if ($cached !== null) {
        return $cached;
    }

    // Prevent simultaneous requests for the same item.
    $lock = $key . '_lock';
    $owner = TCS_Ebay_API_Client::acquire_lock($lock);

    if (!$owner) {
        return new WP_Error(
            'tcs_ebay_item_busy',
            'This eBay item is already being fetched. Try again shortly.'
        );
    }

    try {

        // Another request may have populated the cache.
        $cached = $read_cache();

        if ($cached !== null) {
            return $cached;
        }

        // Browse uses an application OAuth token.
        $token = get_ebay_oauth_token();

        if (!$token) {
            return new WP_Error(
                'tcs_ebay_auth',
                'Unable to obtain an eBay access token.'
            );
        }

        $url = add_query_arg(
            [
                'legacy_item_id' => $item_id,
            ],
            'https://api.ebay.com/buy/browse/v1/item/get_item_by_legacy_id'
        );

        $response = TCS_Ebay_API_Client::request(
            'browse',
            $url,
            [
                'method' => 'GET',
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'X-EBAY-C-MARKETPLACE-ID' => $marketplace,
                    'X-EBAY-C-ENDUSERCTX' => 'contextualLocation=country=US',
                    'Accept' => 'application/json',
                ],
                'timeout' => 15,
            ]
        );

        if (is_wp_error($response)) {

            error_log(
                'TCS eBay Browse item request failed: ' .
                wp_json_encode([
                    'item_id' => $item_id,
                    'code' => $response->get_error_code(),
                ])
            );

            $message = str_replace(
                $token,
                '[redacted]',
                $response->get_error_message()
            );

            set_transient(
                $key,
                ['error' => $message],
                MINUTE_IN_SECONDS
            );

            return new WP_Error(
                $response->get_error_code(),
                $message,
                $response->get_error_data()
            );
        }

        $status = wp_remote_retrieve_response_code($response);

        $body = json_decode(
            wp_remote_retrieve_body($response),
            true
        );

        if (
            $status !== 200 ||
            !is_array($body) ||
            empty($body['itemId']) ||
            empty($body['title']) ||
            !empty($body['errors'])
        ) {

            error_log(
                'TCS eBay Browse item failed: ' .
                wp_json_encode([
                    'item_id' => $item_id,
                    'http_status' => $status,
                    'error_id' => $body['errors'][0]['errorId'] ?? '',
                ])
            );

            $message = $status === 404
                ? 'This eBay item could not be found or is no longer available.'
                : 'eBay could not return this item. Try again later.';

            $error = new WP_Error(
                'tcs_ebay_item_failed',
                $message
            );

            set_transient(
                $key,
                ['error' => $message],
                MINUTE_IN_SECONDS
            );

            return $error;
        }

        // Ensure the result belongs to the requested listing.
        if (
            !preg_match(
                '/^v1\|(\d+)\|\d+$/D',
                (string) $body['itemId'],
                $matches
            ) ||
            $matches[1] !== $item_id
        ) {
            return new WP_Error(
                'tcs_ebay_item_mismatch',
                'eBay returned an unexpected item ID.'
            );
        }

        $buying_options = (array) ($body['buyingOptions'] ?? []);

        $is_auction = in_array(
            'AUCTION',
            $buying_options,
            true
        );

        // Preserve the existing cache durations.
        $ttl = ($is_auction ? 5 : 15) * MINUTE_IN_SECONDS;

        set_transient(
            $key,
            $body,
            $ttl
        );

        return $body;

    } finally {

        TCS_Ebay_API_Client::release_lock(
            $lock,
            $owner
        );
    }
}

function tcs_validate_ebay_selling_pages($pages) {
    $expected_total = null;
    $seen = [];

    if (!is_array($pages) || !$pages) {
        return new WP_Error(
            'tcs_inventory_empty_response',
            'No inventory pages were received.'
        );
    }

    foreach ($pages as $xml) {
        // Fail safely on warnings until specific harmless warnings
        // have been reviewed and explicitly allowed.
        if ((string) $xml->Ack !== 'Success') {
            return new WP_Error(
                'tcs_inventory_warning',
                'eBay reported an inventory warning or error.'
            );
        }

        $pagination = $xml->ActiveList->PaginationResult;

        if (
            !isset($pagination->TotalNumberOfEntries) ||
            !isset($pagination->TotalNumberOfPages)
        ) {
            return new WP_Error(
                'tcs_inventory_pagination',
                'Inventory pagination information is missing.'
            );
        }

        $total = (int) $pagination->TotalNumberOfEntries;
        $page_count = max(
            1,
            (int) $pagination->TotalNumberOfPages
        );

        if (
            $total < 0 ||
            $page_count !== count($pages) ||
            ($expected_total !== null && $total !== $expected_total)
        ) {
            return new WP_Error(
                'tcs_inventory_changed',
                'Inventory changed or pages are missing. Retry later.'
            );
        }

        $expected_total = $total;

        if (!isset($xml->ActiveList->ItemArray)) {
            continue;
        }

        foreach ($xml->ActiveList->ItemArray->Item as $item) {
            $id = (string) $item->ItemID;

            if (
                !preg_match('/^\d{9,20}$/', $id) ||
                isset($seen[$id])
            ) {
                return new WP_Error(
                    'tcs_inventory_duplicate',
                    'Inventory contains an invalid or duplicate item.'
                );
            }

            $seen[$id] = true;
        }
    }

    if (count($seen) !== $expected_total) {
        return new WP_Error(
            'tcs_inventory_incomplete',
            'Inventory is incomplete. Existing posts were preserved.'
        );
    }

    return true;
}

/** Fetch every seller-inventory page before imports change or remove any posts. */
function tcs_get_cached_ebay_selling_pages($force = false) {

    $token = tcs_get_ebay_seller_oauth_token();

    if (!$token) {
        return new WP_Error(
            'tcs_ebay_auth',
            'Unable to obtain an eBay seller OAuth token.'
        );
    }

    $key = 'tcs_ebay_selling_pages_v3_' .
        md5(tcs_ebay_seller_auth_key());
    
    $cached = $force ? false : get_transient($key);

    if (is_array($cached) && isset($cached['error'])) {
        return new WP_Error('tcs_ebay_inventory_failed', $cached['error']);
    }
    if (is_array($cached)) {
        $pages = [];
    
        foreach ($cached as $raw) {
            $xml = TCS_Ebay_API_Client::parse_xml($raw);
    
            if (is_wp_error($xml)) {
                set_transient(
                    $key,
                    ['error' => $xml->get_error_message()],
                    MINUTE_IN_SECONDS
                );
    
                return $xml;
            }
    
            $pages[] = $xml;
        }
    
        $validation = tcs_validate_ebay_selling_pages($pages);
    
        if (is_wp_error($validation)) {
            set_transient(
                $key,
                ['error' => $validation->get_error_message()],
                MINUTE_IN_SECONDS
            );
    
            return $validation;
        }
    
        return $pages;
    }
    $lock = $key . '_lock';
    $owner = TCS_Ebay_API_Client::acquire_lock($lock, 1800);
    if (!$owner) return new WP_Error('tcs_ebay_inventory_busy', 'Seller inventory is already being fetched. Try again shortly.');
    try {
        $pages = []; $raw_pages = []; $total_pages = 1;
        for ($page = 1; $page <= $total_pages; $page++) {

            $body = '<?xml version="1.0" encoding="utf-8"?>'
                . '<GetMyeBaySellingRequest xmlns="urn:ebay:apis:eBLBaseComponents">'
                . '<ActiveList>'
                . '<Include>true</Include>'
                . '<Sort>TimeLeft</Sort>'
                . '<Pagination>'
                . '<EntriesPerPage>100</EntriesPerPage>'
                . '<PageNumber>' . $page . '</PageNumber>'
                . '</Pagination>'
                . '</ActiveList>'
                . '<DetailLevel>ReturnAll</DetailLevel>'
                . '</GetMyeBaySellingRequest>';

            $response = TCS_Ebay_API_Client::request('trading', 'https://api.ebay.com/ws/api.dll', [
                'method' => 'POST', 'body' => $body, 'timeout' => 15,
                'headers' => [
                    'X-EBAY-API-COMPATIBILITY-LEVEL' => '967',
                    'X-EBAY-API-CALL-NAME' => 'GetMyeBaySelling',
                    'X-EBAY-API-SITEID' => '0',
                    'X-EBAY-API-IAF-TOKEN' => $token,
                    'Content-Type' => 'text/xml',
                ],
            ]);
            if (is_wp_error($response)) {
                set_transient($key, ['error' => $response->get_error_message()], MINUTE_IN_SECONDS);
                return $response;
            }
            $raw = wp_remote_retrieve_body($response);
            $xml = TCS_Ebay_API_Client::parse_xml($raw);
            if (wp_remote_retrieve_response_code($response) !== 200 || is_wp_error($xml) ||
                !in_array((string) $xml->Ack, ['Success', 'Warning'], true)) {
                $error = new WP_Error('tcs_ebay_inventory_failed', 'eBay inventory retrieval failed. Existing posts were preserved.');
                set_transient($key, ['error' => $error->get_error_message()], MINUTE_IN_SECONDS);
                return $error;
            }
            if (!isset($xml->ActiveList->PaginationResult->TotalNumberOfPages)) {
                $error = new WP_Error('tcs_ebay_inventory_incomplete', 'eBay returned incomplete inventory pagination. Existing posts were preserved.');
                set_transient($key, ['error' => $error->get_error_message()], MINUTE_IN_SECONDS);
                return $error;
            }
            $reported = max(1, (int) $xml->ActiveList->PaginationResult->TotalNumberOfPages);
            if ($page > 1 && $reported !== $total_pages) {
                return new WP_Error('tcs_ebay_inventory_changed', 'Seller inventory changed during pagination. Retry the import.');
            }
            $total_pages = $reported;
            if ($total_pages > 100) {
                return new WP_Error('tcs_ebay_inventory_large', 'This inventory requires a batched import. Existing posts were preserved.');
            }
            $pages[] = $xml; $raw_pages[] = $raw;
        }
        $validation = tcs_validate_ebay_selling_pages($pages);

        if (is_wp_error($validation)) {
            set_transient(
                $key,
                ['error' => $validation->get_error_message()],
                MINUTE_IN_SECONDS
            );

            return $validation;
        }

        set_transient($key, $raw_pages, MINUTE_IN_SECONDS);

        return $pages;
    } finally {
        TCS_Ebay_API_Client::release_lock($lock, $owner);
    }
}

function tcs_ebay_selling_items($pages) {
    $items = [];
    foreach ($pages as $page) {
        if (!isset($page->ActiveList->ItemArray)) continue;
        foreach ($page->ActiveList->ItemArray->Item as $item) {
            $items[(string) $item->ItemID] = $item;
        }
    }
    return array_values($items);
}

/**
 * Retrieve all active seller listing IDs for a specific format.
 *
 * @return array|WP_Error
 */
function tcs_get_graphql_seller_listing_ids(
    $format,
    $force = false
) {
    $environment = tcs_ebay_graphql_environment();

    if (!in_array($environment, ['production', 'sandbox'], true)) {
        return new WP_Error(
            'tcs_ebay_environment',
            'Invalid eBay environment.'
        );
    }

    if (!in_array($format, ['AUCTION', 'FIXED_PRICE'], true)) {
        return new WP_Error(
            'tcs_ebay_listing_format',
            'Invalid eBay listing format.'
        );
    }

    $marketplace = 'EBAY_US';

    $key = 'tcs_ebay_graphql_ids_v1_' . md5(
        wp_json_encode([
            $environment,
            $marketplace,
            $format,
            tcs_ebay_seller_auth_key($environment),
        ])
    );

    if (!$force) {
        $cached = get_transient($key);

        if (
            is_array($cached) &&
            isset($cached['ids'], $cached['total']) &&
            is_array($cached['ids']) &&
            count($cached['ids']) === $cached['total']
        ) {
            return $cached['ids'];
        }
    }

    $lock = $key . '_lock';

    $owner = TCS_Ebay_API_Client::acquire_lock(
        $lock,
        3600
    );

    if (!$owner) {
        return new WP_Error(
            'tcs_ebay_inventory_busy',
            'Seller inventory is already being fetched.'
        );
    }

    try {
        if (!$force) {
            $cached = get_transient($key);

            if (
                is_array($cached) &&
                isset($cached['ids'], $cached['total']) &&
                is_array($cached['ids']) &&
                count($cached['ids']) === $cached['total']
            ) {
                return $cached['ids'];
            }
        }

        $query = <<<'GRAPHQL'
query sellerListingSearch(
    $searchInput: SellerActiveListingSearchInput
) {
    sellerListingSearch {
        activeListings(searchInput: $searchInput) {
            __typename

            ... on SellerListings {
                listings {
                    listingId
                }

                pagination {
                    nextCursor
                    totalElements
                    totalPages
                }
            }

            ... on SellerListingSearchInvalidInput {
                errorCode
                errorMessage
            }
        }
    }
}
GRAPHQL;

        $ids = [];
        $seen = [];
        $seen_cursors = [];

        $page = 0;
        $page_size = 100;
        $cursor = null;

        $expected_total = null;
        $expected_pages = null;

        while (true) {
            $pagination = $cursor === null
                ? ['maxPageSize' => $page_size]
                : [
                    'pageCursor' => $cursor,
                    'pageIndex' => $page,
                ];

            $variables = [
                'searchInput' => [
                    'filters' => [
                        'marketplaces' => [$marketplace],
                        'formatType' => $format,
                    ],
                    'pagination' => $pagination,
                ],
            ];

            $result = TCS_Ebay_API_Client::graphql_request(
                'sellerListingSearch',
                $query,
                $variables,
                $environment,
                $marketplace
            );

            if (is_wp_error($result)) {
                return $result;
            }

            $active = $result['activeListings'] ?? null;

            if (
                !is_array($active) ||
                ($active['__typename'] ?? '') !== 'SellerListings'
            ) {
                return new WP_Error(
                    'tcs_ebay_inventory_response',
                    'eBay did not return a successful inventory response.'
                );
            }

            $listings = $active['listings'] ?? null;
            $metadata = $active['pagination'] ?? null;

            if (
                !is_array($listings) ||
                !is_array($metadata) ||
                !isset(
                    $metadata['totalElements'],
                    $metadata['totalPages']
                ) ||
                !ctype_digit(
                    (string) $metadata['totalElements']
                ) ||
                !ctype_digit(
                    (string) $metadata['totalPages']
                )
            ) {
                return new WP_Error(
                    'tcs_ebay_inventory_pagination',
                    'Inventory pagination information is missing or invalid.'
                );
            }

            $total = (int) $metadata['totalElements'];
            $total_pages = (int) $metadata['totalPages'];

            // Allow a successful empty result.
            $total_pages = max(1, $total_pages);

            if (
                $total_pages > 100 ||
                $total > 10000
            ) {
                return new WP_Error(
                    'tcs_ebay_inventory_large',
                    'Inventory requires a batched import.'
                );
            }

            if ($expected_total === null) {
                $expected_total = $total;
                $expected_pages = $total_pages;
            }

            if (
                $total !== $expected_total ||
                $total_pages !== $expected_pages
            ) {
                return new WP_Error(
                    'tcs_ebay_inventory_changed',
                    'Inventory changed during pagination. Retry later.'
                );
            }

            foreach ($listings as $listing) {
                $id = (string) ($listing['listingId'] ?? '');

                if (
                    !preg_match('/^\d{9,20}$/D', $id) ||
                    isset($seen[$id])
                ) {
                    return new WP_Error(
                        'tcs_ebay_inventory_duplicate',
                        'An invalid or duplicate listing ID was returned.'
                    );
                }

                $seen[$id] = true;
                $ids[] = $id;
            }

            if (count($ids) > $expected_total) {
                return new WP_Error(
                    'tcs_ebay_inventory_count',
                    'More listings were returned than expected.'
                );
            }

            $next_cursor = $metadata['nextCursor'] ?? null;

            // Stop only when the expected final page is reached.
            if (($page + 1) >= $expected_pages) {
                if ($next_cursor !== null && $next_cursor !== '') {
                    return new WP_Error(
                        'tcs_ebay_inventory_cursor',
                        'Unexpected additional inventory page.'
                    );
                }

                break;
            }

            if (
                !is_string($next_cursor) ||
                $next_cursor === '' ||
                isset($seen_cursors[$next_cursor])
            ) {
                return new WP_Error(
                    'tcs_ebay_inventory_cursor',
                    'An inventory pagination cursor is missing or duplicated.'
                );
            }

            $seen_cursors[$next_cursor] = true;
            $cursor = $next_cursor;

            $page++;
        }

        if (count($ids) !== $expected_total) {
            return new WP_Error(
                'tcs_ebay_inventory_incomplete',
                'Inventory is incomplete. Existing posts were preserved.'
            );
        }

        // Cache only a fully retrieved and validated inventory.
        set_transient(
            $key,
            [
                'ids' => $ids,
                'total' => $expected_total,
            ],
            MINUTE_IN_SECONDS
        );

        return $ids;

    } finally {
        TCS_Ebay_API_Client::release_lock(
            $lock,
            $owner
        );
    }
}

/**
 * Build a normalized inventory item using Browse API data.
 *
 * @return array|WP_Error
 */
function tcs_normalize_graphql_inventory_item(
    $item_id,
    $format
) {
    $item = tcs_get_cached_ebay_item($item_id);

    if (is_wp_error($item)) {
        return $item;
    }

    $options = (array) ($item['buyingOptions'] ?? []);
    $is_auction = $format === 'AUCTION';

    if (
        ($is_auction && !in_array('AUCTION', $options, true)) ||
        (
            !$is_auction &&
            (
                !in_array('FIXED_PRICE', $options, true) ||
                in_array('AUCTION', $options, true)
            )
        )
    ) {
        return new WP_Error(
            'tcs_ebay_listing_format_changed',
            'The listing format changed during inventory retrieval.'
        );
    }

    $title = trim((string) ($item['title'] ?? ''));

    $url = esc_url_raw(
        (string) ($item['itemWebUrl'] ?? '')
    );

    $image_url = esc_url_raw(
        (string) ($item['image']['imageUrl'] ?? '')
    );

    if ($title === '' || $url === '') {
        return new WP_Error(
            'tcs_ebay_item_incomplete',
            'Required item information is missing.'
        );
    }

    // Reuse your existing taxonomy lookup.
    $category_name = get_item_category($item_id);

    if (!$category_name) {
        return new WP_Error(
            'tcs_ebay_item_category',
            'Could not retrieve the item category.'
        );
    }

    $description = wp_kses_post(
        (string) (
            $item['description'] ??
            $item['shortDescription'] ??
            ''
        )
    );

    $data = [
        'itemId' => (string) $item_id,
        'title' => $title,
        'viewItemURL' => $url,
        'imageURL' => $image_url,
        'categoryName' => $category_name,
        'description' => $description,
    ];

    if ($is_auction) {
        $bid_count = $item['bidCount'] ?? null;

        if (
            $bid_count === null ||
            !ctype_digit((string) $bid_count)
        ) {
            return new WP_Error(
                'tcs_ebay_bid_count',
                'Auction bid count is unavailable.'
            );
        }

        $bid_count = (int) $bid_count;

        // Current highest bid, or starting bid if no bids exist.
        $amount = $item['currentBidPrice'] ?? null;

        if ($bid_count === 0 && !isset($amount['value'])) {
            $amount = $item['minimumPriceToBid'] ?? null;
        }

        $end_time = (string) ($item['itemEndDate'] ?? '');

        if (
            $end_time === '' ||
            strtotime($end_time) === false ||
            strtotime($end_time) <= time()
        ) {
            return new WP_Error(
                'tcs_ebay_auction_end_time',
                'Auction end time is missing or the auction has ended.'
            );
        }

        $buy_now_price = null;

        if (in_array('FIXED_PRICE', $options, true)) {
            $buy_now_amount = $item['price'] ?? [];

            if (
                !isset($buy_now_amount['value']) ||
                !is_numeric($buy_now_amount['value']) ||
                ($buy_now_amount['currency'] ?? '') !== 'USD'
            ) {
                return new WP_Error(
                    'tcs_ebay_buy_now_price',
                    'Auction Buy It Now price is unavailable.'
                );
            }

            $buy_now_price = (float) $buy_now_amount['value'];
        }

        $data['buyNowPrice'] = $buy_now_price;
        $data['bidCount'] = $bid_count;
        $data['endTime'] = $end_time;

    } else {
        $amount = $item['price'] ?? null;
    }

    if (
        !is_array($amount) ||
        !isset($amount['value']) ||
        !is_numeric($amount['value']) ||
        (float) $amount['value'] < 0 ||
        ($amount['currency'] ?? '') !== 'USD'
    ) {
        return new WP_Error(
            'tcs_ebay_item_price',
            'Item price is unavailable or invalid.'
        );
    }

    $data['currentPrice'] = (float) $amount['value'];

    return $data;
}

/**
 * Fetch and normalize a complete seller inventory.
 *
 * @return array Contains items or an error.
 */
function tcs_fetch_graphql_inventory(
    $format,
    $force = false
) {
    $environment = tcs_ebay_graphql_environment();

    // Browse item retrieval currently uses production credentials.
    // Do not mix sandbox inventory with production Browse data.
    if ($environment !== 'production') {
        return [
            'error' =>
                'Sandbox inventory synchronization is disabled.'
        ];
    }

    $key = 'tcs_ebay_graphql_inventory_v1_' . md5(
        wp_json_encode([
            $environment,
            'EBAY_US',
            $format,
            tcs_ebay_seller_auth_key($environment),
        ])
    );

    if (!$force) {
        $cached = get_transient($key);

        if (
            is_array($cached) &&
            isset($cached['items']) &&
            is_array($cached['items'])
        ) {
            return $cached;
        }
    }

    $ids = tcs_get_graphql_seller_listing_ids(
        $format,
        $force
    );

    if (is_wp_error($ids)) {
        return [
            'error' => $ids->get_error_message(),
        ];
    }

    $data = ['items' => []];

    foreach ($ids as $item_id) {
        $item = tcs_normalize_graphql_inventory_item(
            $item_id,
            $format
        );

        if (is_wp_error($item)) {
            error_log(
                'TCS eBay inventory item failed: ' .
                $item_id . ' | ' .
                $item->get_error_code()
            );

            return [
                'error' =>
                    'Inventory item retrieval failed. Existing posts were preserved.'
            ];
        }

        $data['items'][] = $item;
    }

    if (count($data['items']) !== count($ids)) {
        return [
            'error' =>
                'Inventory normalization is incomplete.'
        ];
    }

    $ttl = $format === 'AUCTION'
        ? 5 * MINUTE_IN_SECONDS
        : 15 * MINUTE_IN_SECONDS;

    set_transient(
        $key,
        $data,
        $ttl
    );

    return $data;
}

/** Shared import lock; aborted fetches cannot reach inventory-deletion logic. */
function tcs_run_ebay_import($type, $force = false) {
    return tcs_ebay_inventory_importer()->run($type, $force);
}
