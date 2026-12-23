<?php

require_once __DIR__ . '/includes/class-tcs-ebay-auction-importer.php';
require_once __DIR__ . '/includes/ebay-category-tree.php';

function tcs_ebay_auction_importer(): TCS_Ebay_Auction_Importer {
    static $instance;
    if (!$instance) {
        $instance = new TCS_Ebay_Auction_Importer();
    }
    return $instance;
}


function get_item_details($item_id) {

    $item = tcs_get_cached_ebay_item($item_id);

    if (is_wp_error($item)) {
        return false;
    }

    $end_time = (string) ($item['itemEndDate'] ?? '');

    return [
        'endTime' => $end_time !== '' && strtotime($end_time) !== false
            ? $end_time
            : 'Not available',

        'description' => wp_kses_post(
            (string) ($item['description'] ?? '')
        ),
    ];
}

function fetch_ebay_auctions($force = false) {
    return tcs_fetch_graphql_inventory(
        'AUCTION',
        $force
    );
}

function get_item_category($item_id, $item = null) {

    if ($item === null) {
        $item = tcs_get_cached_ebay_item($item_id);
    }

    if (is_wp_error($item) || !is_array($item)) {
        return false;
    }

    $category_id = (string) ($item['categoryId'] ?? '');

    // Fall back to the final ID in the category path.
    if ($category_id === '') {

        $id_path = explode(
            '|',
            (string) ($item['categoryIdPath'] ?? '')
        );

        $category_id = (string) end($id_path);
    }

    if (!ctype_digit($category_id)) {
        return false;
    }

    // Reuse the existing cached US category tree.
    $index = tcs_ebay_tree_index();

    if (is_wp_error($index)) {
        return false;
    }

    $nodes = $index['nodes'] ?? [];

    $category_names = [];
    $visited = [];
    $current_id = $category_id;

    // Walk from the leaf category to the root.
    while ($current_id !== null) {

        if (
            isset($visited[$current_id]) ||
            !isset($nodes[$current_id])
        ) {
            return false;
        }

        $visited[$current_id] = true;

        $node = $nodes[$current_id];

        if (!array_key_exists('parent', $node)) {
            return false;
        }

        // Exclude the artificial eBay taxonomy root.
        if ($node['parent'] === null) {
            break;
        }

        $name = trim((string) ($node['name'] ?? ''));

        if ($name === '') {
            return false;
        }

        $category_names[] = $name;

        $current_id = (string) $node['parent'];
    }

    if (!$category_names) {
        return false;
    }

    // Return the same hierarchy format the importers support.
    return implode(
        ' > ',
        array_reverse($category_names)
    );
}

/**
 * Download an eBay image, attach it to a post, and set it as featured.
 *
 * Tries multiple eBay image sizes because a particular size may occasionally
 * be unavailable even though another variant exists.
 *
 * @return int|WP_Error Attachment ID on success, WP_Error on failure.
 */
function set_featured_image_from_url($post_id, $image_url) {
    $post_id   = absint($post_id);
    $image_url = esc_url_raw(html_entity_decode(trim($image_url)));

    if (!$post_id || empty($image_url)) {
        return new WP_Error(
            'invalid_ebay_image',
            'A valid post ID and image URL are required.'
        );
    }

    $host = strtolower((string) wp_parse_url($image_url, PHP_URL_HOST));

    if (
        $host !== 'i.ebayimg.com' &&
        !str_ends_with($host, '.ebayimg.com')
    ) {
        return new WP_Error(
            'invalid_ebay_image_host',
            'The supplied image is not hosted by eBay.'
        );
    }

    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $clean_url  = strtok($image_url, '?');
    $candidates = [$image_url];

    /*
     * Convert URLs such as:
     * /s-l140.jpg
     *
     * Into several possible eBay sizes.
     */
    if (
        preg_match(
            '~^(.*)/s-l\d+\.(jpe?g|png|webp)$~i',
            $clean_url,
            $matches
        )
    ) {
        $base      = $matches[1];
        $extension = strtolower($matches[2]);

        $candidates = [
            "{$base}/s-l1600.{$extension}",
            "{$base}/s-l500.{$extension}",
            $image_url,
            "{$base}/s-l300.{$extension}",
            "{$base}/s-l140.{$extension}",
        ];
    }

    $candidates = array_values(array_unique($candidates));
    $errors     = [];

    foreach ($candidates as $candidate_url) {
        $attachment_id = media_sideload_image(
            $candidate_url,
            $post_id,
            get_the_title($post_id),
            'id'
        );

        if (is_wp_error($attachment_id)) {
            $errors[] = sprintf(
                '%s: %s',
                $candidate_url,
                $attachment_id->get_error_message()
            );

            error_log(
                sprintf(
                    'eBay image download failed for post ID %d using %s: %s',
                    $post_id,
                    $candidate_url,
                    $attachment_id->get_error_message()
                )
            );

            continue;
        }

        $featured_image_set = set_post_thumbnail(
            $post_id,
            $attachment_id
        );

        if (!$featured_image_set) {
            wp_delete_attachment($attachment_id, true);

            $errors[] = sprintf(
                '%s: downloaded but could not be set as featured image',
                $candidate_url
            );

            continue;
        }

        update_post_meta(
            $attachment_id,
            '_ebay_source_image_url',
            $image_url
        );

        update_post_meta(
            $post_id,
            '_ebay_featured_image_url',
            $image_url
        );

        error_log(
            sprintf(
                'eBay featured image set for post ID %d. Attachment ID: %d. Downloaded from: %s',
                $post_id,
                $attachment_id,
                $candidate_url
            )
        );

        return $attachment_id;
    }

    return new WP_Error(
        'ebay_image_download_failed',
        'All eBay image variants failed: ' . implode(' | ', $errors)
    );
}

function create_auction_posts($force = false) {
    return tcs_run_ebay_import('auction', $force);
}

function create_auction_posts_unlocked($auctions) {
    return tcs_ebay_auction_importer()->synchronize($auctions);
}
add_action('ebay_update_posts', 'create_auction_posts');

// Schedule the cron job if not already scheduled
function schedule_ebay_auction_refresh() {
    if (!wp_next_scheduled('ebay_update_posts')) {
        wp_schedule_event(time(), 'weekly', 'ebay_update_posts');
    }
}
add_action('wp', 'schedule_ebay_auction_refresh');

// Function to generate the eBay auction carousel
function ebay_auction_carousel_shortcode($atts) {
    $atts = shortcode_atts(array(
        'posts_per_page' => 5,
        'order' => 'ASC', 
    ), $atts, 'ebay_auction_carousel');

    $args = array(
        'post_type'      => 'post',
        'meta_key'       => 'ebay_item_id',
        'order'            => $atts['order'],
        'orderby'           => 'date',
        'posts_per_page' => intval($atts['posts_per_page']),
        'meta_query' => [
            'relation' => 'AND',
            [
                'key'     => 'is_buy_it_now',
                'compare' => 'NOT EXISTS',
            ],
            [
                'key'     => 'ebay_end_date',
                'value'   => gmdate('Y-m-d\TH:i:s\Z'),
                'compare' => '>',
                'type'    => 'CHAR',
            ],
        ],
    );

    $query = new WP_Query($args);

    ob_start();

    if ($query->have_posts()) { 
        
        $post_count = $query->post_count;

        ?>
        <div class="ebay-carousel owl-carousel" data-post-count="<?php echo esc_attr($post_count); ?>">
            <?php
            while ($query->have_posts()) {
                $query->the_post();
                $url = get_post_meta(get_the_ID(), 'ebay_url', true);
                $price = get_post_meta(get_the_ID(), 'ebay_price', true);
                $buy_now_price = get_post_meta(get_the_ID(), 'ebay_buy_now_price', true);
                $bid_count = get_post_meta(get_the_ID(), 'ebay_bid_count', true);
                $date_string = get_post_meta(get_the_ID(), 'ebay_end_date', true);
                $ebay_image_url = get_post_meta(get_the_ID(), 'ebay_image_url', true);
               
                $date = new DateTime($date_string, new DateTimeZone('UTC')); 
                $date->setTimezone(new DateTimeZone('America/New_York'));

                $end_time = $date->format('g:i A T');
                $end_date = $date->format('Y-m-d');                


                ?>
                <div class="item">
                    <div class="item-header">       
                        <?php 
                        if (has_post_thumbnail()) {                        
                             ?><a href="<?php echo the_permalink(); ?>"> <?php the_post_thumbnail('full'); ?></a> <?php
                        } ?>
                        <h2>
                            <a href="<?php echo the_permalink(); ?>"><?php echo get_the_title(); ?></a>
                        </h2>
                    </div>                 
                    <div class="item-details d-flex justify-content-evenly mt-3">

                        <div class="col-6">

                            <p>Bids: <?php echo esc_html($bid_count); ?></p>
                            <p>Ends: <br><?php echo esc_html($end_date ? $end_date : 'Not available') . '<br>' . esc_html($end_time ? $end_time : ''); ?></p>
                        </div>
                        <br>

                        <div class="col-6">
                            <p>Current Price: $<?php echo esc_html($price); ?></p>
                            <?php if ($buy_now_price) : ?>
                                <p>Buy It Now: $<?php echo esc_html($buy_now_price); ?></p>
                            <?php endif; ?>
                        </div> 

                    </div>

                    <div class="btn-group" role="group">
                    <a href="<?= $url ?>/#bidBtn_btn" class="btn btn-primary" target="_blank">Bid Now</a>
                    <a href="<?= the_permalink(); ?>" class="btn btn-secondary">View Details</a>
                    </div>

                </div>
                <?php
            }
            ?>
        </div>
        <?php
    } else {
        echo do_shortcode('[ebay_buy_it_now posts_per_page="6"]');
    }
    wp_reset_postdata();

    return ob_get_clean();
}
add_shortcode('ebay_auction_carousel', 'ebay_auction_carousel_shortcode');

// Update the Owl Carousel initialization
add_action('wp_enqueue_scripts', function() {
    wp_enqueue_script('owl-carousel', 'https://cdnjs.cloudflare.com/ajax/libs/OwlCarousel2/2.3.4/owl.carousel.min.js', array('jquery'), '2.3.4', true);
    wp_enqueue_style('owl-carousel-css', 'https://cdnjs.cloudflare.com/ajax/libs/OwlCarousel2/2.3.4/assets/owl.carousel.min.css', array(), '2.3.4');
    $inline_script = '
        jQuery(document).ready(function($) {
            $(".ebay-carousel, .ebay-buy-it-now").each(function() {
                const $carousel = $(this);
                const postCount = parseInt($carousel.data("post-count")) || 1;                

                $carousel.owlCarousel({
                    loop: postCount > 1,
                    autoplay: postCount > 1,
                    margin: 30,
                    nav: true,
                    navText: [
                        "<span>&#x2039;</span>", 
                        "<span>&#x203A;</span>"
                    ],
                    responsive: {
                        0: { items: 1 },
                        768: { items: Math.min(2, postCount) },
                        1024: { items: Math.min(3, postCount) }
                    }
                });
            });
        });
    ';
    wp_add_inline_script('owl-carousel', $inline_script);
});

