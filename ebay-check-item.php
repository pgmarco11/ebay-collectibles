<?php 

add_shortcode('ebay_item_form', 'render_ebay_item_form');

function render_ebay_item_form($atts = []) {

    $atts = shortcode_atts([
        'mode' => 'tool',
    ], $atts, 'ebay_item_form');

    $search_only = $atts['mode'] === 'search';

    $initial_query = $search_only
        ? get_search_query(false)
        : '';

    ob_start();
    ?>

    <section
        id="ebay-item-container"
        class="<?php echo $search_only
            ? 'ebay-item-container--search'
            : ''; ?>"
        aria-labelledby="ebay-tool-heading"
        data-initial-query="<?php echo esc_attr($initial_query); ?>"
        data-tools-url="<?php echo esc_url(home_url('/tools/')); ?>"
    >

        <?php if ($search_only) : ?>

            <h2 id="ebay-tool-heading">
                Live eBay Listings
            </h2>

        <?php else : ?>

            <header class="ebay-tool-header">

                <p class="ebay-tool-eyebrow">
                    CollectibleSpot Marketplace Tool
                </p>

                <h1 id="ebay-tool-heading">
                    Find an eBay Item
                </h1>

                <p class="ebay-tool-intro">
                    Search active eBay listings, choose the correct
                    item, and inspect its complete listing details.
                </p>

            </header>

        <?php endif; ?>

        <div class="ebay-tool-panel ebay-search-section">

            <?php if (!$search_only) : ?>

                <div class="ebay-panel-heading">

                    <span
                        class="ebay-step-number"
                        aria-hidden="true"
                    >1</span>

                    <div>
                        <h2>Search eBay</h2>

                        <p>
                            Enter an item title, model number,
                            or identifying keywords.
                        </p>
                    </div>

                </div>

            <?php endif; ?>

            <form id="ebay-title-search-form">

                <label for="ebay-title-search">
                    <?php echo $search_only
                        ? 'Refine eBay results'
                        : 'Item title or keywords'; ?>
                </label>

                <div class="ebay-search-controls">

                    <input
                        type="search"
                        id="ebay-title-search"
                        name="search_query"
                        value="<?php echo esc_attr($initial_query); ?>"
                        placeholder="Search eBay listings"
                        minlength="3"
                        autocomplete="off"
                        enterkeyhint="search"
                        required
                    >

                    <button
                        type="submit"
                        id="search-ebay"
                    >
                        Search eBay
                    </button>

                </div>

            </form>

            <div
                id="ebay-search-message"
                role="status"
                aria-live="polite"
                aria-atomic="true"
            ></div>

            <div id="ebay-search-results"></div>

            <p class="ebay-load-more-row">

                <button
                    type="button"
                    id="ebay-load-more"
                    aria-controls="ebay-search-results"
                    hidden
                    disabled
                >
                    Load more
                </button>

            </p>

        </div>

        <?php if (!$search_only) : ?>

            <div class="ebay-tool-divider">
                <span>or enter an ID directly</span>
            </div>

            <div class="ebay-tool-panel ebay-check-section">

                <div class="ebay-panel-heading">

                    <span
                        class="ebay-step-number"
                        aria-hidden="true"
                    >2</span>

                    <div>
                        <h2>Check Item ID</h2>

                        <p>
                            Select a search result above
                            or enter an eBay Item ID.
                        </p>
                    </div>

                </div>

                <form id="ebay-item-form">

                    <label
                        class="screen-reader-text"
                        for="ebay-item-id"
                    >
                        eBay Item ID
                    </label>

                    <input
                        type="text"
                        id="ebay-item-id"
                        name="item_id"
                        pattern="(?:[0-9]{9,20}|v1\|[0-9]{9,20}\|[0-9]{1,20})"
                        placeholder="Enter eBay Item ID"
                        required
                    >

                    <button
                        type="submit"
                        id="check-item"
                    >
                        Check Item
                    </button>

                </form>

            </div>

            <div
                id="item-details"
                aria-live="polite"
            ></div>

        <?php endif; ?>

    </section>

    <?php if (!$search_only) : ?>

        <script>
            document.addEventListener('DOMContentLoaded', function() {

                const params = new URLSearchParams(
                    window.location.search
                );

                const itemId = params.get('item_id');

                if (
                    !itemId ||
                    !/^(?:[0-9]{9,20}|v1\|[0-9]{9,20}\|[0-9]{1,20})$/.test(itemId)
                ) {
                    return;
                }

                const input = document.querySelector('#ebay-item-id');
                const form = document.querySelector('#ebay-item-form');

                if (input && form) {

                    input.value = itemId;

                    setTimeout(function() {
                        form.requestSubmit();
                    }, 300);

                }

            });
        </script>

    <?php endif; ?>

    <?php

    return ob_get_clean();
}

add_action(
    'wp_ajax_search_ebay_items',
    'handle_search_ebay_items'
);

add_action(
    'wp_ajax_nopriv_search_ebay_items',
    'handle_search_ebay_items'
);

/**
 * Extract the numeric legacy listing ID returned inside a Browse API item ID.
 *
 * Browse IDs normally look like:
 * v1|123456789012|0
 */
function ebay_get_legacy_item_id(array $item) {
    $browse_item_id = isset($item['itemId'])
        ? (string) $item['itemId']
        : '';

    if (
        preg_match(
            '/^v1\|(\d+)\|/',
            $browse_item_id,
            $matches
        )
    ) {
        return $matches[1];
    }

    /*
     * Fallback for any response that provides a numeric ID directly.
     */
    if (ctype_digit($browse_item_id)) {
        return $browse_item_id;
    }

    /*
     * Final fallback: extract the ID from the public item URL.
     */
    $item_url = isset($item['itemWebUrl'])
        ? (string) $item['itemWebUrl']
        : '';

    if (
        preg_match(
            '~/(?:itm|p)/[^/?#]*/?(\d{9,})~',
            $item_url,
            $matches
        )
    ) {
        return $matches[1];
    }

    return '';
}

function handle_search_ebay_items() {
    check_ajax_referer(
        'ebay_nonce',
        'nonce'
    );

    $query = isset($_GET['query']) && is_string($_GET['query'])
        ? sanitize_text_field(wp_unslash($_GET['query']))
        : '';

    if (mb_strlen($query) < 3) {
        wp_send_json_error(
            [
                'message' => 'Enter at least three characters.',
            ],
            400
        );
    }

    $limit = 12;
    $raw_offset = $_GET['offset'] ?? '0';

    if (
        !is_string($raw_offset) ||
        !preg_match('/^\d{1,4}$/D', $raw_offset) ||
        (int) $raw_offset > 9996 ||
        (int) $raw_offset % $limit !== 0
    ) {
        wp_send_json_error(
            ['message' => 'Invalid results page.'],
            400
        );
    }

    $offset = (int) $raw_offset;

    if (!TCS_Ebay_API_Client::throttle('search', 12)) {
        wp_send_json_error(['message' => 'Too many searches. Wait a minute before trying again.'], 429);
    }
    // Resolve only an existing WordPress category through the cached eBay tree.
    $category_id = '';
    $term_id = isset($_GET['category_term']) && is_scalar($_GET['category_term'])
        ? absint(wp_unslash($_GET['category_term'])) : 0;
    if ($term_id && function_exists('tcs_ebay_resolve_search') && function_exists('tcs_ebay_category_search_phrase')) {
        $term = get_term($term_id, 'category');
        if ($term instanceof WP_Term) {
            $resolved = tcs_ebay_resolve_search(tcs_ebay_category_search_phrase($term));
            if (!is_wp_error($resolved) && !empty($resolved['id'])) {
                $category_id = (string) $resolved['id'];
            }
        }
    }
    $cache_key = 'tcs_ebay_title_search_v3_' . md5(
        wp_json_encode([
            $query,
            $category_id,
            $offset,
            $limit,
        ])
    );
    $cached = get_transient($cache_key);
    if (is_array($cached)) {
        $response = $cached;
    } else {
        $access_token = get_transient('ebay_oauth_token')
            ?: get_ebay_oauth_token();

        if (!$access_token) {
            wp_send_json_error(
                [
                    'message' => 'Unable to obtain an eBay access token.',
                ],
                500
            );
        }

        $params = [
            'q' => rawurlencode($query),
            'limit' => $limit,
            'offset' => $offset,
            'filter' => rawurlencode(
                'buyingOptions:{AUCTION|FIXED_PRICE}'
            ),
        ];
        if ($category_id !== '') $params['category_ids'] = $category_id;
        $url = add_query_arg(
            $params,
            'https://api.ebay.com/buy/browse/v1/item_summary/search'
        );

        $response = TCS_Ebay_API_Client::request(
            'browse',
            $url,
            [
                'headers' => [
                    'Authorization'                  => 'Bearer ' . $access_token,
                    'X-EBAY-C-MARKETPLACE-ID'       => 'EBAY_US',
                    'X-EBAY-C-ENDUSERCTX'           => 'contextualLocation=country=US',
                    'Accept'                        => 'application/json',
                ],
                'timeout' => 12,
            ]
        );

    }

    if (is_wp_error($response)) {
        error_log(
            'eBay title search failed: ' .
            $response->get_error_message()
        );

        wp_send_json_error(
            [
                'message' => 'The eBay search request failed.',
            ],
            500
        );
    }

    $status = wp_remote_retrieve_response_code($response);
    $body   = json_decode(
        wp_remote_retrieve_body($response),
        true
    );

    if ($status !== 200) {
        $message = $body['errors'][0]['message']
            ?? 'eBay returned an unsuccessful response.';

        error_log(
            sprintf(
                'eBay title search HTTP %d: %s',
                $status,
                $message
            )
        );

        wp_send_json_error(
            [
                'message' => $message,
            ],
            $status
        );
    }

    if (
        !is_array($body) ||
        (
            isset($body['itemSummaries']) &&
            !is_array($body['itemSummaries'])
        )
    ) {
        wp_send_json_error(
            ['message' => 'Invalid eBay search response.'],
            502
        );
    }

    if (!is_array($cached)) {
        set_transient($cache_key, [
            'response' => ['code' => 200, 'message' => 'OK'],
            'body' => wp_json_encode($body), 'headers' => [], 'cookies' => [],
        ], 5 * MINUTE_IN_SECONDS);
    }

    $results = [];
    $image_fallback_count = 0;
    $image_fallback_limit = 2;

    foreach ($body['itemSummaries'] ?? [] as $item) {


        $legacy_item_id = ebay_get_legacy_item_id($item);

        if (!$legacy_item_id) {
            continue;
        }

        $parsed_id = tcs_ebay_parse_lookup_id(
            $item['itemId'] ?? ''
        );

        $lookup_id = $legacy_item_id;

        if (
            $parsed_id &&
            $parsed_id['browse_id'] !== '' &&
            $parsed_id['variation_id'] !== '0'
        ) {
            $lookup_id = $parsed_id['browse_id'];
        }

        $shipping_cost = '';

        if (isset($item['shippingOptions'][0]['shippingCost']['value'])) {
            $shipping_cost = (string)
                $item['shippingOptions'][0]['shippingCost']['value'];
        }
        
        $image_url = tcs_ebay_get_image_url($item);

        if (
            $image_url === '' &&
            $image_fallback_count < $image_fallback_limit
        ) {
            $image_fallback_count++;

            $details = tcs_get_cached_ebay_item($lookup_id);

            if (!is_wp_error($details)) {
                $image_url = tcs_ebay_get_image_url($details);
            }
        }

        $results[] = [
            'item_id' => $legacy_item_id,
            'lookup_id' => $lookup_id,
            'title'         => sanitize_text_field(
                $item['title'] ?? 'Untitled item'
            ),
            'image_url'     => $image_url,
            'item_url'      => esc_url_raw(
                $item['itemWebUrl'] ?? ''
            ),
            'price'         => sanitize_text_field(
                $item['price']['value'] ?? ''
            ),
            'currency'      => sanitize_text_field(
                $item['price']['currency'] ?? 'USD'
            ),
            'current_bid' => sanitize_text_field(
                $item['currentBidPrice']['value'] ?? ''
            ),
            'bid_currency' => sanitize_text_field(
                $item['currentBidPrice']['currency'] ?? 'USD'
            ),
            'bid_count' => isset($item['bidCount'])
                ? max(0, (int) $item['bidCount'])
                : null,
            'condition'     => sanitize_text_field(
                $item['condition'] ?? ''
            ),
            'shipping_cost' => sanitize_text_field(
                $shipping_cost
            ),
            'buying_options' => array_values(
                array_map(
                    'sanitize_text_field',
                    $item['buyingOptions'] ?? []
                )
            ),
        ];
    }

    $next_offset = $offset + $limit;

    $has_more =
        !empty($body['next']) &&
        $next_offset < 10000;
    
    wp_send_json_success(
        [
            'items' => $results,
            'next_offset' => $has_more
                ? $next_offset
                : null,
        ]
    );
}

// Handle AJAX request
add_action('wp_ajax_get_ebay_item_details', 'handle_get_ebay_item_details');
add_action('wp_ajax_nopriv_get_ebay_item_details', 'handle_get_ebay_item_details');

function handle_get_ebay_item_details() {
    check_ajax_referer('ebay_nonce', 'nonce');
    if (!TCS_Ebay_API_Client::throttle('details', 12)) {
        status_header(429);
        echo '<p class="error">Too many item requests. Wait a minute before trying again.</p>';
        wp_die();

    }

    $lookup_id = isset($_GET['item_id'])
        ? sanitize_text_field(wp_unslash($_GET['item_id']))
        : '';

    $parsed_id = tcs_ebay_parse_lookup_id($lookup_id);

    if (!$parsed_id) {
        status_header(400);
        echo '<p class="error">Enter a valid eBay item ID.</p>';
        wp_die();
    }

    $item_info = get_ebay_item_info($lookup_id);

    // Preserve compatibility with the wishlist.
    $item_id = $parsed_id['legacy_id'];
    $ebay_item_id = $item_id;

    if (isset($item_info['error'])) {
        echo '<p class="error">Error: ' . esc_html($item_info['error']) . '</p>';
        wp_die();
    }    

    $output = '<div class="ebay-item-card">';
    $output .= '<div class="ebay-item-header">';
    $output .= '<h2>' . esc_html($item_info['title']) . '</h2>';
    $output .= '</div>';
    
    $output .= '<div class="ebay-item-body">';
    $output .= '<div class="ebay-item-image">';
    $output .= '<img src="' . esc_url($item_info['pictureURL']) . '" alt="' . esc_attr($item_info['title']) . '">';
    $output .= '</div>';    
    $output .= '<div class="ebay-item-meta">';
    $output .= '<ul class="item-meta-list">';
   
    $current_price = trim($item_info['currentPrice'] . ' ' . $item_info['currentPriceCurrency']);
    $minimum_bid = trim($item_info['minimumBid'] . ' ' . $item_info['minimumBidCurrency']);

    
    if ($current_price === '') {
        $current_price = 'Not available';
    }
    
    if ($item_info['ListingType'] !== 'FixedPriceItem') {
    
        $bid_count = $item_info['bidCount'] !== ''
            ? $item_info['bidCount']
            : 'Not available';
    
        $bid_label = $item_info['bidCount'] === '0'
            ? 'Starting Bid'
            : 'Current Bid';
    
        $output .= '<li><strong>Listing Type:</strong> Auction</li>';
    
        $output .= '<li><strong>Bids:</strong> '
            . esc_html($bid_count)
            . '</li>';
    
        $output .= '<li><strong>'
            . esc_html($bid_label)
            . ':</strong> '
            . esc_html($current_price)
            . '</li>';
    
        if ($item_info['minimumBid'] !== '') {
    
            $output .= '<li><strong>Minimum Bid:</strong> '
                . esc_html($minimum_bid)
                . '</li>';
        }
    
    } else {
    
        $output .= '<li><strong>Listing Type:</strong> Buy Now</li>';
    
        $output .= '<li><strong>Current Price:</strong> '
            . esc_html($current_price)
            . '</li>';
    }

    $output .= '<li><strong>Time Left:</strong> ' . esc_html(format_time_remaining($item_info['endTime'])) . '</li>';

    $output .= '<li><strong>Condition:</strong> ' . esc_html($item_info['conditionDisplayName']) . '<p>' . esc_html($item_info['conditionDescription']) . '</p></li>';
    $output .= '<li><strong>Seller:</strong> ' . esc_html($item_info['sellerUsername']) . '</li>';

    $feedback = $item_info['sellerFeedback'] !== ''
        ? $item_info['sellerFeedback'] . '%'
        : 'Not available';

    
    $output .= '<li><strong>Feedback:</strong> '
        . esc_html($feedback)
        . '</li>';
    $output .= '<li><strong>Shipping:</strong> ' . esc_html($item_info['shippingType']) . '</li>';

    $item_url = $item_info['itemWebUrl'];

    if ($item_url === '' && $parsed_id['variation_id'] === '0') {
        $item_url = 'https://www.ebay.com/itm/' . $item_id;
    }
    
    if ($item_url !== '') {
        $output .= '<li class="pt-2"><strong>eBay Link:</strong> ' .
            '<a href="' . esc_url($item_url) . '" ' .
            'target="_blank" rel="noopener noreferrer">' .
            'View on eBay' .
            '</a></li>';
    }
    
    $output .= '</ul>';
    $output .= '</div>'; // .ebay-item-meta
    $output .= '</div>'; // .ebay-item-body
    
    if (!empty($item_info['itemSpecifics'])) {
        $allowed_keys = [
            'Issue Number', 'Grade', 'Vintage', 'Features', 'Signed', 'Artist/Writer', 'Cover Artist',
            'Universe',  'Publisher', 'Inscribed', 'Certification',
            'Intended Audience', 'Publication Year', 'Type', 'Era'
        ];
    
        $output .= '<div class="ebay-item-specifics">';
        $output .= '<h3>Item Specifics</h3><ul>';
        foreach ($item_info['itemSpecifics'] as $name => $value) {
            if (in_array($name, $allowed_keys)) {
                $output .= '<li><strong>' . esc_html($name) . ':</strong> ' . esc_html($value) . '</li>';
            }
        }
        $output .= '</ul></div>';
    }
    
    $output .= '<div class="ebay-item-footer">';
    $output .= '<a href="https://www.ebay.com/sch/i.html?_nkw=' . urlencode($item_info['title']) . '&_sop=13" target="_blank" class="view-similar">View similar items</a>';
   
    if (is_user_logged_in()):
        $user_wishlist = function_exists('mwp_get_user_wishlist')
            ? mwp_get_user_wishlist(get_current_user_id())
            : get_user_meta(get_current_user_id(), 'user_wishlist', true);
    
        $in_wishlist = false;
    
        // Default ID for a new wishlist entry.
        $wishlist_item_id = (string) $item_id;
    
        if (
            is_array($user_wishlist) &&
            function_exists('mwp_wishlist_ebay_id')
        ) {
            foreach ($user_wishlist as $wish_item) {
                if (!is_array($wish_item)) {
                    continue;
                }
    
                if (
                    mwp_wishlist_ebay_id($wish_item) === (string) $item_id &&
                    !empty($wish_item['item_id'])
                ) {
                    $in_wishlist = true;
    
                    // Remove using the ID that is actually saved.
                    $wishlist_item_id = (string) $wish_item['item_id'];
                    break;
                }
            }
        }
    
        $wishlist_class = $in_wishlist
            ? 'add-to-wishlist in-wishlist'
            : 'add-to-wishlist';
    
        $wishlist_style = $in_wishlist
            ? 'background-color: red; color: white;'
            : '';
    
            if ($parsed_id['variation_id'] !== '0') {
                $wishlist_label = $in_wishlist
                    ? 'Remove Listing from Wishlist'
                    : 'Add Listing to Wishlist';
            } else {
                $wishlist_label = $in_wishlist
                    ? 'Remove from Wishlist'
                    : 'Add to Wishlist';
            }
    
        $output .= '<button
            type="button"
            class="' . esc_attr($wishlist_class) . '"
            style="' . esc_attr($wishlist_style) . '"
            data-type="post"
            data-item-id="' . esc_attr($wishlist_item_id) . '"
            data-title="' . esc_attr($item_info['title']) . '"
            data-ebay-id="' . esc_attr($item_id) . '"
            data-item-url="' . esc_url('https://www.ebay.com/itm/' . $item_id) . '"
            data-image-url="' . esc_url($item_info['pictureURL']) . '"
        >' . esc_html($wishlist_label) . '</button>';
    endif;

    $output .= '</div>';
    
    $output .= '</div>'; // .ebay-item-card

    echo $output;
    wp_die();
}

//Helper Functions - Fetch eBay item info - Format time
function get_ebay_item_info($item_id) {

    $item = tcs_get_cached_ebay_item($item_id);

    if (is_wp_error($item)) {
        return [
            'error' => $item->get_error_message(),
        ];
    }

    /*
     * Item specifics.
     */
    $item_specifics = [];

    foreach ($item['localizedAspects'] ?? [] as $aspect) {

        $name = (string) ($aspect['name'] ?? '');
        $value = (string) ($aspect['value'] ?? '');

        if ($name === '' || $value === '') {
            continue;
        }

        // Preserve multiple values for the same aspect.
        if (isset($item_specifics[$name])) {

            if ($item_specifics[$name] !== $value) {
                $item_specifics[$name] .= ', ' . $value;
            }

        } else {

            $item_specifics[$name] = $value;
        }
    }

    /*
     * Determine listing type.
     */
    $buying_options = (array) ($item['buyingOptions'] ?? []);

    $is_auction = in_array(
        'AUCTION',
        $buying_options,
        true
    );

    $is_fixed_price = in_array(
        'FIXED_PRICE',
        $buying_options,
        true
    );

    if (!$is_auction && !$is_fixed_price) {
        return [
            'error' => 'This eBay listing type is not supported.',
        ];
    }

    $listing_type = $is_auction
        ? 'Chinese'
        : 'FixedPriceItem';

    /*
     * Price and auction information.
     */
    $bid_count = isset($item['bidCount'])
        ? max(0, (int) $item['bidCount'])
        : '';

    $minimum_bid = $is_auction
        ? ($item['minimumPriceToBid'] ?? [])
        : [];

    if ($is_auction) {

        $current_price = $item['currentBidPrice'] ?? [];

        // An auction with no bids may only provide
        // its minimum starting bid.
        if (
            empty($current_price) &&
            $bid_count === 0
        ) {
            $current_price = $minimum_bid;
        }

    } else {

        $current_price = $item['price'] ?? [];
    }

    /*
     * Seller information.
     */
    $seller = $item['seller'] ?? [];

    /*
     * Shipping information.
     */
    $shipping_types = [];

    foreach ($item['shippingOptions'] ?? [] as $shipping) {

        $type = (string) ($shipping['shippingCostType'] ?? '');

        switch ($type) {

            case 'FIXED':
                $shipping_types[] = 'Flat';
                break;

            case 'CALCULATED':
                $shipping_types[] = 'Calculated';
                break;

            default:
                if ($type !== '') {
                    $shipping_types[] = $type;
                }
                break;
        }
    }

    $shipping_type = $shipping_types
        ? implode(', ', array_unique($shipping_types))
        : 'Not available';

    /*
     * Return the existing array structure so the
     * Check Item frontend remains compatible.
     */
    return [

       'title' => (string) ($item['title'] ?? ''),

        'itemWebUrl' => esc_url_raw(
            $item['itemWebUrl'] ?? ''
        ),

        'currentPrice' => (string) (
            $current_price['value'] ?? ''
        ),

        'currentPriceCurrency' => (string) (
            $current_price['currency'] ?? ''
        ),

        'minimumBid' => (string) (
            $minimum_bid['value'] ?? ''
        ),

        'minimumBidCurrency' => (string) (
            $minimum_bid['currency'] ?? ''
        ),

        'endTime' => (string) (
            $item['itemEndDate'] ?? ''
        ),

        'bidCount' => (string) $bid_count,

        'sellerUsername' => (string) (
            $seller['username'] ?? 'Not available'
        ),

        'sellerFeedback' => (string) (
            $seller['feedbackPercentage'] ?? ''
        ),

        // Browse does not return the seller's registration date.
        'sellerJoinYear' => '',

        'shippingType' => $shipping_type,

        'pictureURL' => tcs_ebay_get_image_url($item),

        'conditionDisplayName' => (string) (
            $item['condition'] ?? 'Not available'
        ),

        'conditionDescription' => (string) (
            $item['conditionDescription'] ?? ''
        ),

        'ListingType' => $listing_type,

        'itemSpecifics' => $item_specifics,
    ];
}

function format_time_remaining($end_time) {

    if (empty($end_time)) {
        return 'Not available';
    }

    $timestamp = strtotime($end_time);

    if ($timestamp === false) {
        return 'Not available';
    }

    $diff = $timestamp - time();

    if ($diff <= 0) {
        return 'Ended';
    }

    $hours = floor($diff / 3600);

    $minutes = floor(
        ($diff % 3600) / 60
    );

    return "{$hours}h {$minutes}m";
}




