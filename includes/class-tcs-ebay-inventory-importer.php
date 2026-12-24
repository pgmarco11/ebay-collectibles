<?php
defined('ABSPATH') || exit;

/** Owns ebay inventory importer behavior; legacy function entry points delegate here. */
class TCS_Ebay_Inventory_Importer {
    public function run($type, $force = false) {
        if (tcs_ebay_graphql_environment() !== 'production') {
            $error = new WP_Error(
                'tcs_ebay_sandbox_import',
                'Inventory synchronization is disabled outside Production.'
            );
    
            echo '<div class="notice notice-warning"><p>' .
                esc_html($error->get_error_message()) .
                '</p></div>';
    
            return $error;
        }
    
        $lock = 'tcs_ebay_inventory_import_v1';
        $owner = TCS_Ebay_API_Client::acquire_lock($lock, 3600);
        if (!$owner) {
            $error = new WP_Error('tcs_ebay_import_busy', 'An eBay import is already running. Try again after it finishes.');
            echo '<div class="notice notice-warning"><p>' . esc_html($error->get_error_message()) . '</p></div>';
            return $error;
        }
        try {
            $items = $type === 'auction'
            ? fetch_ebay_auctions($force)
            : fetch_ebay_buy_it_now_collectibles($force);

            if (
                !is_array($items) ||
                isset($items['error']) ||
                !isset($items['items']) ||
                !is_array($items['items'])
            ) {
                $message = is_array($items) ? ($items['error'] ?? 'eBay inventory retrieval failed.') : 'eBay inventory retrieval failed.';
                $error = new WP_Error('tcs_ebay_import_failed', $message);
                echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
                return $error;
            }
            // Reconcile only a confirmed, complete empty inventory.
            if (empty($items['items'])) {

                if (!tcs_ebay_graphql_cleanup_allowed()) {
                    echo '<div class="notice notice-warning"><p>' .
                        'No active listings found. Inventory cleanup is disabled.' .
                        '</p></div>';

                    return true;
                }

                $format = $type === 'auction'
                    ? 'AUCTION'
                    : 'FIXED_PRICE';

                // Confirm empty inventory without relying on cached results.
                if (!$force) {
                    $items = tcs_fetch_graphql_inventory($format, true);
                }

                $scope = tcs_ebay_inventory_scope($format);

                if (
                    !is_array($items) ||
                    isset($items['error']) ||
                    !isset($items['items'], $items['scope']) ||
                    !is_array($items['items']) ||
                    $scope === '' ||
                    $items['scope'] !== $scope
                ) {
                    $error = new WP_Error(
                        'tcs_ebay_empty_inventory_unverified',
                        'Could not verify inventory. Existing posts were preserved.'
                    );

                    echo '<div class="notice notice-error"><p>' .
                        esc_html($error->get_error_message()) .
                        '</p></div>';

                    return $error;
                }

                if (empty($items['items'])) {
                    $result = $this->reconcile_empty_inventory($scope);

                    if (is_wp_error($result)) {
                        echo '<div class="notice notice-error"><p>' .
                            esc_html($result->get_error_message()) .
                            '</p></div>';
                    }

                    return $result;
                }
            }
            $result = $type === 'auction'
                ? create_auction_posts_unlocked($items)
                : create_buy_it_now_posts_unlocked($items);

            if (is_wp_error($result)) {
                echo '<div class="notice notice-error"><p>' .
                    esc_html($result->get_error_message()) .
                    '</p></div>';

                return $result;
            }

            if ($result !== true) {
                $error = new WP_Error(
                    'tcs_import_no_result',
                    'The import did not finish successfully. ' .
                    'Some changes may already have been applied.'
                );

                echo '<div class="notice notice-error"><p>' .
                    esc_html($error->get_error_message()) .
                    '</p></div>';

                return $error;
            }

            return true;
        } finally {
            TCS_Ebay_API_Client::release_lock($lock, $owner);
        }
    }
    
    private function reconcile_empty_inventory($scope) {

        if (
            !defined('EMPTY_TRASH_DAYS') ||
            EMPTY_TRASH_DAYS <= 0
        ) {
            return new WP_Error(
                'tcs_ebay_trash_disabled',
                'Cleanup aborted because WordPress trash is disabled.'
            );
        }
    
        $posts = get_posts([
            'post_type' => 'post',
            'post_status' => 'publish',
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => '_tcs_ebay_inventory_scope',
                    'value' => $scope,
                    'compare' => '=',
                ],
                [
                    'key' => 'ebay_item_id',
                    'compare' => 'EXISTS',
                ],
            ],
        ]);
    
        $trashed_count = 0;
    
        foreach ($posts as $post_id) {
            if (
                !wp_trash_post($post_id) ||
                get_post_status($post_id) !== 'trash'
            ) {
                return new WP_Error(
                    'tcs_ebay_empty_cleanup_failed',
                    'Inventory cleanup did not finish successfully.'
                );
            }
    
            $trashed_count++;
        }
    
        echo '<div class="notice notice-success"><p>' .
            esc_html(sprintf(
                'Confirmed empty eBay inventory. %d outdated posts moved to trash.',
                $trashed_count
            )) .
            '</p></div>';
    
        return true;
    }

}
