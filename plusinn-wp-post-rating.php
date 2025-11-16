<?php
/**
 * Plugin Name: Plusinn WP Post Rating
 * Description: Adds thumbs-up / thumbs-down ratings with duplicate protection, shortcode support, and a popup contact form link.
 * Version: 1.2.0
 * Author: Plus Innovative
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: plusinn-wp-post-rating
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

class WP_Post_Rating_Plugin {
    const META_UP = '_wpr_up_votes';
    const META_DOWN = '_wpr_down_votes';
    const USER_META = '_wpr_voted_posts';

    const OPTION_CF7_SHORTCODE = 'wpr_cf7_shortcode';
    const OPTION_DISABLED_CATEGORIES = 'wpr_disabled_categories';
    const OPTION_DB_VERSION = 'wpr_db_version';
    const DB_VERSION = '1';

    private static $instance = null;
    private $modal_rendered = false;
    private $should_render_modal = false;
    private $votes_table_exists = null;
    private $disabled_categories = null;

    public static function init() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public static function activate() {
        self::create_votes_table();
        update_option(self::OPTION_DB_VERSION, self::DB_VERSION);
    }

    private function __construct() {
        add_action('plugins_loaded', [$this, 'load_textdomain']);
        add_action('plugins_loaded', [$this, 'maybe_upgrade_db']);
        add_action('init', [$this, 'register_shortcodes']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_ajax_wpr_submit_vote', [$this, 'handle_vote']);
        add_action('wp_ajax_nopriv_wpr_submit_vote', [$this, 'handle_vote']);
        add_filter('the_content', [$this, 'append_rating_to_content']);
        add_action('wp_footer', [$this, 'render_contact_modal']);
        add_action('admin_menu', [$this, 'register_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);
    }

    public function load_textdomain() {
        load_plugin_textdomain(
            'plusinn-wp-post-rating',
            false,
            dirname(plugin_basename(__FILE__)) . '/languages'
        );
    }

    public function register_settings_page() {
        add_options_page(
            __('WP Post Rating Settings', 'plusinn-wp-post-rating'),
            __('WP Post Rating', 'plusinn-wp-post-rating'),
            'manage_options',
            'plusinn-wp-post-rating',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings() {
        register_setting(
            'wpr_contact',
            self::OPTION_CF7_SHORTCODE,
            [
                'type'              => 'string',
                'sanitize_callback' => [$this, 'sanitize_shortcode'],
                'default'           => '',
            ]
        );

        register_setting(
            'wpr_contact',
            self::OPTION_DISABLED_CATEGORIES,
            [
                'type'              => 'array',
                'sanitize_callback' => [$this, 'sanitize_disabled_categories'],
                'default'           => [],
            ]
        );

        add_settings_section(
            'wpr_contact_section',
            __('Contact form (Contact Form 7)', 'plusinn-wp-post-rating'),
            function () {
                esc_html_e('Paste any Contact Form 7 shortcode. It will render inside the popup modal under each post.', 'plusinn-wp-post-rating');
            },
            'plusinn-wp-post-rating'
        );

        add_settings_field(
            'wpr_cf7_shortcode_field',
            __('Contact Form 7 shortcode', 'plusinn-wp-post-rating'),
            [$this, 'render_contact_shortcode_field'],
            'plusinn-wp-post-rating',
            'wpr_contact_section'
        );

        add_settings_section(
            'wpr_display_section',
            __('Display settings', 'plusinn-wp-post-rating'),
            function () {
                esc_html_e('Control where the rating widget appears.', 'plusinn-wp-post-rating');
            },
            'plusinn-wp-post-rating'
        );

        add_settings_field(
            'wpr_disabled_categories_field',
            __('Disable on categories', 'plusinn-wp-post-rating'),
            [$this, 'render_disabled_categories_field'],
            'plusinn-wp-post-rating',
            'wpr_display_section'
        );
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings';
        $tabs = [
            'settings' => __('Settings', 'plusinn-wp-post-rating'),
            'log'      => __('Vote Log', 'plusinn-wp-post-rating'),
        ];
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('WP Post Rating Settings', 'plusinn-wp-post-rating'); ?></h1>
            <h2 class="nav-tab-wrapper">
                <?php foreach ($tabs as $slug => $label) : ?>
                    <?php
                    $class = 'nav-tab';
                    if ($active_tab === $slug) {
                        $class .= ' nav-tab-active';
                    }
                    $tab_url = esc_url(add_query_arg(
                        [
                            'page' => 'plusinn-wp-post-rating',
                            'tab'  => $slug,
                        ],
                        admin_url('options-general.php')
                    ));
                    ?>
                    <a href="<?php echo $tab_url; ?>" class="<?php echo esc_attr($class); ?>">
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </h2>

            <?php if ('settings' === $active_tab) : ?>
                <form action="options.php" method="post">
                    <?php
                    settings_fields('wpr_contact');
                    do_settings_sections('plusinn-wp-post-rating');
                    submit_button(__('Save Settings', 'plusinn-wp-post-rating'));
                    ?>
                </form>
            <?php else : ?>
                <?php $this->render_vote_log_section(); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_vote_log_section() {
        if (!current_user_can('manage_options')) {
            return;
        }

        ?>
        <h2><?php esc_html_e('Recent Votes', 'plusinn-wp-post-rating'); ?></h2>
        <p><?php esc_html_e('Use this log to see who voted on your posts. Logged-in voters show their profile names; guests display a hashed reference.', 'plusinn-wp-post-rating'); ?></p>
        <?php

        if (!$this->votes_table_exists()) {
            ?>
            <p class="description">
                <?php esc_html_e('Vote logging is not available yet. Reactivate the plugin to create the required database table.', 'plusinn-wp-post-rating'); ?>
            </p>
            <?php
            return;
        }

        $post_id_filter = isset($_GET['wpr_post_id']) ? absint(wp_unslash($_GET['wpr_post_id'])) : 0;
        $paged = isset($_GET['wpr_page']) ? max(1, absint(wp_unslash($_GET['wpr_page']))) : 1;
        $per_page = 20;

        $logs = $this->get_vote_logs([
            'post_id'  => $post_id_filter,
            'paged'    => $paged,
            'per_page' => $per_page,
        ]);
        $total_logs = $this->count_vote_logs($post_id_filter);
        $total_pages = $total_logs > 0 ? (int) ceil($total_logs / $per_page) : 1;

        ?>
        <form method="get" class="wpr-log-filter">
            <input type="hidden" name="page" value="plusinn-wp-post-rating">
            <label for="wpr_post_id_filter">
                <?php esc_html_e('Filter by Post ID', 'plusinn-wp-post-rating'); ?>
            </label>
            <input type="number" min="0" id="wpr_post_id_filter" name="wpr_post_id" value="<?php echo esc_attr($post_id_filter ?: ''); ?>">
            <button type="submit" class="button"><?php esc_html_e('Filter', 'plusinn-wp-post-rating'); ?></button>
            <?php if ($post_id_filter) : ?>
                <a class="button" href="<?php echo esc_url(admin_url('options-general.php?page=plusinn-wp-post-rating')); ?>">
                    <?php esc_html_e('Clear filter', 'plusinn-wp-post-rating'); ?>
                </a>
            <?php endif; ?>
        </form>
        <?php

        if (empty($logs)) {
            ?>
            <p><?php esc_html_e('No votes have been recorded yet.', 'plusinn-wp-post-rating'); ?></p>
            <?php
            return;
        }

        ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e('Time', 'plusinn-wp-post-rating'); ?></th>
                    <th><?php esc_html_e('Post', 'plusinn-wp-post-rating'); ?></th>
                    <th><?php esc_html_e('Vote', 'plusinn-wp-post-rating'); ?></th>
                    <th><?php esc_html_e('Voter', 'plusinn-wp-post-rating'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $log) : ?>
                    <tr>
                        <td>
                            <?php
                            $time_format = get_option('date_format') . ' ' . get_option('time_format');
                            echo esc_html(get_date_from_gmt($log->created_at, $time_format));
                            ?>
                        </td>
                        <td>
                            <?php
                            $title = $log->post_title ? $log->post_title : sprintf(__('Post #%d', 'plusinn-wp-post-rating'), $log->post_id);
                            $link = get_edit_post_link($log->post_id);
                            if ($link) {
                                printf(
                                    '<a href="%1$s">%2$s</a>',
                                    esc_url($link),
                                    esc_html($title)
                                );
                            } else {
                                echo esc_html($title);
                            }
                            ?>
                        </td>
                        <td>
                            <?php
                            $label = 'up' === $log->vote
                                ? __('Helpful', 'plusinn-wp-post-rating')
                                : __('Not Helpful', 'plusinn-wp-post-rating');
                            echo esc_html($label);
                            ?>
                        </td>
                        <td>
                            <?php
                            if (!empty($log->display_name)) {
                                echo esc_html($log->display_name);
                            } else {
                                $hash = $log->ip_hash ? substr($log->ip_hash, 0, 10) : __('Unknown guest', 'plusinn-wp-post-rating');
                                printf(
                                    /* translators: %s: part of hashed guest identifier */
                                    esc_html__('Guest (%s)', 'plusinn-wp-post-rating'),
                                    esc_html($hash)
                                );
                            }
                            ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($total_pages > 1) : ?>
            <div class="tablenav">
                <div class="tablenav-pages">
                    <?php
                    $base_url = add_query_arg(
                        [
                            'page'       => 'plusinn-wp-post-rating',
                            'wpr_post_id' => $post_id_filter ?: null,
                            'wpr_page'   => '%#%',
                        ],
                        admin_url('options-general.php')
                    );

                    echo paginate_links([
                        'base'    => $base_url,
                        'format'  => '',
                        'current' => $paged,
                        'total'   => $total_pages,
                    ]);
                    ?>
                </div>
            </div>
        <?php endif; ?>
        <?php
    }

    public function maybe_upgrade_db() {
        $installed = get_option(self::OPTION_DB_VERSION);
        if ((string) $installed !== (string) self::DB_VERSION) {
            self::create_votes_table();
            update_option(self::OPTION_DB_VERSION, self::DB_VERSION);
            $this->votes_table_exists = null;
        }
    }

    private function get_vote_logs($args = []) {
        if (!$this->votes_table_exists()) {
            return [];
        }

        global $wpdb;

        $defaults = [
            'post_id'  => 0,
            'paged'    => 1,
            'per_page' => 20,
        ];
        $args = wp_parse_args($args, $defaults);
        $args['paged'] = max(1, (int) $args['paged']);
        $args['per_page'] = max(1, (int) $args['per_page']);
        $args['post_id'] = !empty($args['post_id']) ? absint($args['post_id']) : 0;

        $table = $this->get_votes_table_name();
        $offset = ($args['paged'] - 1) * $args['per_page'];
        $where = '';
        $params = [];

        if (!empty($args['post_id'])) {
            $where = 'WHERE l.post_id = %d';
            $params[] = $args['post_id'];
        }

        $params[] = $args['per_page'];
        $params[] = $offset;

        $sql = "
            SELECT l.*, p.post_title, u.display_name
            FROM {$table} l
            LEFT JOIN {$wpdb->posts} p ON p.ID = l.post_id
            LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id
            {$where}
            ORDER BY l.created_at DESC
            LIMIT %d OFFSET %d
        ";

        return $wpdb->get_results($wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
    }

    private function count_vote_logs($post_id = 0) {
        if (!$this->votes_table_exists()) {
            return 0;
        }

        global $wpdb;
        $table = $this->get_votes_table_name();

        if ($post_id) {
            $sql = $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE post_id = %d", $post_id); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        } else {
            $sql = "SELECT COUNT(*) FROM {$table}"; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
        }

        return (int) $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    public function render_contact_shortcode_field() {
        $value = esc_attr($this->get_contact_shortcode());
        ?>
        <input type="text" name="<?php echo esc_attr(self::OPTION_CF7_SHORTCODE); ?>" value="<?php echo $value; ?>" class="regular-text" placeholder="[contact-form-7 id=&quot;123&quot; title=&quot;Feedback&quot;]">
        <p class="description">
            <?php esc_html_e('Example: [contact-form-7 id="123" title="Post feedback"]', 'plusinn-wp-post-rating'); ?>
        </p>
        <?php
    }

    public function render_disabled_categories_field() {
        $selected = $this->get_disabled_categories();
        $categories = get_categories([
            'hide_empty' => false,
        ]);

        if (empty($categories)) {
            ?>
            <p class="description"><?php esc_html_e('No categories found.', 'plusinn-wp-post-rating'); ?></p>
            <?php
            return;
        }

        ?>
        <fieldset>
            <legend class="screen-reader-text">
                <span><?php esc_html_e('Disable on categories', 'plusinn-wp-post-rating'); ?></span>
            </legend>
            <?php foreach ($categories as $category) : ?>
                <?php
                $is_checked = in_array($category->term_id, $selected, true);
                ?>
                <label>
                    <input type="checkbox" name="<?php echo esc_attr(self::OPTION_DISABLED_CATEGORIES); ?>[]" value="<?php echo esc_attr($category->term_id); ?>" <?php checked(true, $is_checked); ?>>
                    <?php echo esc_html($category->name); ?>
                </label>
                <br>
            <?php endforeach; ?>
            <p class="description">
                <?php esc_html_e('The rating widget and votes will be disabled on posts assigned to any selected category.', 'plusinn-wp-post-rating'); ?>
            </p>
        </fieldset>
        <?php
    }

    public function sanitize_shortcode($value) {
        $value = trim(wp_kses_post($value));
        return $value;
    }

    public function sanitize_disabled_categories($value) {
        if (!is_array($value)) {
            $value = [];
        }

        $value = array_filter(array_map('absint', $value));
        return array_values(array_unique($value));
    }

    public function register_shortcodes() {
        add_shortcode('wp_post_rating', [$this, 'shortcode_rating']);
    }

    public function enqueue_assets() {
        if (is_admin()) {
            return;
        }

        $should_load = is_singular('post');
        $target_post_id = 0;

        if (!$should_load) {
            global $post;
            if ($post && class_exists('WP_Post') && $post instanceof WP_Post && function_exists('has_shortcode')) {
                $should_load = has_shortcode($post->post_content, 'wp_post_rating');
                if ($should_load) {
                    $target_post_id = $post->ID;
                }
            }
        } else {
            $target_post_id = get_queried_object_id();
        }

        if ($should_load && $target_post_id && $this->is_post_disabled($target_post_id)) {
            $should_load = false;
        }

        if (!$should_load) {
            return;
        }
        $contact_enabled = $this->has_contact_form();

        wp_enqueue_style(
            'plusinn-wp-post-rating',
            plugin_dir_url(__FILE__) . 'assets/css/wp-post-rating.css',
            [],
            '1.2.0'
        );

        wp_enqueue_script(
            'plusinn-wp-post-rating',
            plugin_dir_url(__FILE__) . 'assets/js/wp-post-rating.js',
            ['jquery'],
            '1.2.0',
            true
        );

        wp_localize_script('plusinn-wp-post-rating', 'wprSettings', [
            'ajaxUrl'        => admin_url('admin-ajax.php'),
            'nonce'          => wp_create_nonce('wpr_vote_nonce'),
            'alreadyVoted'   => __('Thanks! You already voted on this post.', 'plusinn-wp-post-rating'),
            'voteRecorded'   => __('Thanks for your feedback!', 'plusinn-wp-post-rating'),
            'summaryFormat'  => esc_html__('Approval rating: %d%%', 'plusinn-wp-post-rating'),
            'contactEnabled' => $contact_enabled,
        ]);
    }

    public function append_rating_to_content($content) {
        if (!is_singular('post') || !in_the_loop() || !is_main_query()) {
            return $content;
        }

        $post_id = get_the_ID();
        if ($this->is_post_disabled($post_id)) {
            return $content;
        }

        return $content . $this->render_rating_component($post_id);
    }

    public function shortcode_rating($atts = []) {
        $post_id = isset($atts['post_id']) ? absint($atts['post_id']) : get_the_ID();

        if (!$post_id) {
            return '';
        }

        if ($this->is_post_disabled($post_id)) {
            return '';
        }

        return $this->render_rating_component($post_id);
    }

    public function render_contact_modal() {
        if ($this->modal_rendered || !$this->should_render_modal || !$this->has_contact_form()) {
            return;
        }

        $this->modal_rendered = true;
        $shortcode = $this->get_contact_shortcode();
        ?>
        <div class="wpr-modal" id="wpr-contact-modal" aria-hidden="true" role="dialog">
            <div class="wpr-modal__overlay" data-wpr-close></div>
            <div class="wpr-modal__content" role="document">
                <button type="button" class="wpr-modal__close" aria-label="<?php esc_attr_e('Close contact form', 'plusinn-wp-post-rating'); ?>" data-wpr-close>&times;</button>
                <div class="wpr-contact-shortcode">
                    <?php
                    echo do_shortcode($shortcode); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                    ?>
                </div>
            </div>
        </div>
        <?php
    }

    private function render_rating_component($post_id) {
        if ($this->is_post_disabled($post_id)) {
            return '';
        }

        $has_contact = $this->has_contact_form();
        if ($has_contact) {
            $this->should_render_modal = true;
        }

        $up   = (int) get_post_meta($post_id, self::META_UP, true);
        $down = (int) get_post_meta($post_id, self::META_DOWN, true);
        $total = $up + $down;
        $approval = $total > 0 ? round(($up / $total) * 100) : 0;
        $has_voted = $this->has_user_voted($post_id);

        ob_start();
        $post_title = get_the_title($post_id);

        ?>
        <div
            class="wpr-rating"
            data-post-id="<?php echo esc_attr($post_id); ?>"
            data-post-title="<?php echo esc_attr($post_title); ?>"
            data-voted="<?php echo esc_attr($has_voted ? '1' : '0'); ?>"
        >
            <div class="wpr-rating__buttons">
                <button type="button" class="wpr-btn" data-vote="up" <?php disabled($has_voted); ?>>
                    <span class="wpr-icon">&#128077;</span>
                    <span class="wpr-label"><?php esc_html_e('Helpful', 'plusinn-wp-post-rating'); ?></span>
                    <span class="wpr-count" data-count="up"><?php echo esc_html($up); ?></span>
                </button>
                <button type="button" class="wpr-btn" data-vote="down" <?php disabled($has_voted); ?>>
                    <span class="wpr-icon">&#128078;</span>
                    <span class="wpr-label"><?php esc_html_e('Not Helpful', 'plusinn-wp-post-rating'); ?></span>
                    <span class="wpr-count" data-count="down"><?php echo esc_html($down); ?></span>
                </button>
            </div>
            <div class="wpr-rating__summary">
                <?php printf(
                    /* translators: %d: percentage of up votes */
                    esc_html__('Approval rating: %d%%', 'plusinn-wp-post-rating'),
                    esc_html($approval)
                ); ?>
            </div>
            <?php if ($has_contact) : ?>
                <p class="form-submit wpr-contact-submit">
                    <input type="button" class="submit wpr-contact-link" data-post-id="<?php echo esc_attr($post_id); ?>" value="<?php esc_attr_e('Send anonymous recommendation', 'plusinn-wp-post-rating'); ?>">
                </p>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function has_contact_form() {
        return '' !== $this->get_contact_shortcode();
    }

    private function get_contact_shortcode() {
        return trim((string) get_option(self::OPTION_CF7_SHORTCODE, ''));
    }

    private function get_disabled_categories() {
        if (null !== $this->disabled_categories) {
            return $this->disabled_categories;
        }

        $value = get_option(self::OPTION_DISABLED_CATEGORIES, []);
        if (!is_array($value)) {
            $value = [];
        }

        $value = array_values(array_unique(array_filter(array_map('absint', $value))));
        $this->disabled_categories = $value;

        return $this->disabled_categories;
    }

    private function is_post_disabled($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return false;
        }

        $disabled = $this->get_disabled_categories();
        if (empty($disabled)) {
            return false;
        }

        $terms = get_the_terms($post_id, 'category');
        if (is_wp_error($terms) || empty($terms)) {
            return false;
        }

        foreach ($terms as $term) {
            if (in_array($term->term_id, $disabled, true)) {
                return true;
            }
        }

        return false;
    }

    private function get_votes_table_name() {
        return self::get_votes_table_name_static();
    }

    private static function get_votes_table_name_static() {
        global $wpdb;
        return $wpdb->prefix . 'wpr_votes';
    }

    private function votes_table_exists() {
        if (null !== $this->votes_table_exists) {
            return $this->votes_table_exists;
        }

        global $wpdb;
        $table = $this->get_votes_table_name();
        $table_like = $wpdb->esc_like($table);
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_like)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $this->votes_table_exists = ($found === $table);

        return $this->votes_table_exists;
    }

    private function log_vote($post_id, $vote) {
        if (!$this->votes_table_exists()) {
            return;
        }

        global $wpdb;

        $table = $this->get_votes_table_name();
        $user_id = is_user_logged_in() ? get_current_user_id() : null;
        $ip_address = '';
        if (isset($_SERVER['REMOTE_ADDR'])) {
            $raw_ip = wp_unslash($_SERVER['REMOTE_ADDR']);
            $validated_ip = filter_var($raw_ip, FILTER_VALIDATE_IP);
            if ($validated_ip) {
                $ip_address = $validated_ip;
            }
        }
        $ip_hash = $ip_address ? wp_hash($ip_address) : '';
        $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr(wp_strip_all_tags(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 255) : '';

        $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $table,
            [
                'post_id'    => $post_id,
                'user_id'    => $user_id,
                'vote'       => $vote,
                'ip_hash'    => $ip_hash,
                'user_agent' => $user_agent,
                'created_at' => current_time('mysql', true),
            ],
            ['%d', '%d', '%s', '%s', '%s', '%s']
        );
    }

    private static function create_votes_table() {
        global $wpdb;

        $table = self::get_votes_table_name_static();
        $charset_collate = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT(20) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED NULL,
            vote VARCHAR(10) NOT NULL,
            ip_hash VARCHAR(64) NULL,
            user_agent VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY post_vote (post_id, vote),
            KEY created_at (created_at)
        ) {$charset_collate};";

        dbDelta($sql);
    }

    private function has_user_voted($post_id) {
        if (is_user_logged_in()) {
            $voted_posts = get_user_meta(get_current_user_id(), self::USER_META, true);
            if (is_array($voted_posts) && in_array($post_id, array_map('intval', $voted_posts), true)) {
                return true;
            }
        }

        $cookie_name = $this->get_vote_cookie_name($post_id);
        return !empty($_COOKIE[$cookie_name]);
    }

    private function mark_user_as_voted($post_id) {
        if (is_user_logged_in()) {
            $user_id = get_current_user_id();
            $voted_posts = get_user_meta($user_id, self::USER_META, true);
            if (!is_array($voted_posts)) {
                $voted_posts = [];
            }

            if (!in_array($post_id, $voted_posts, true)) {
                $voted_posts[] = $post_id;
                update_user_meta($user_id, self::USER_META, $voted_posts);
            }
        }

        $cookie_name = $this->get_vote_cookie_name($post_id);
        setcookie($cookie_name, '1', time() + YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        $_COOKIE[$cookie_name] = '1';
    }

    private function get_vote_cookie_name($post_id) {
        return 'wpr_vote_' . $post_id;
    }

    public function handle_vote() {
        check_ajax_referer('wpr_vote_nonce', 'security');

        $post_id = isset($_POST['postId']) ? absint(wp_unslash($_POST['postId'])) : 0;
        $vote    = isset($_POST['voteType']) ? sanitize_key(wp_unslash($_POST['voteType'])) : '';

        if (!$post_id || !in_array($vote, ['up', 'down'], true)) {
            wp_send_json_error(['message' => __('Invalid request.', 'plusinn-wp-post-rating')], 400);
        }

        $post = get_post($post_id);
        if (!$post || 'post' !== $post->post_type) {
            wp_send_json_error(['message' => __('Post not found.', 'plusinn-wp-post-rating')], 404);
        }

        if ($this->is_post_disabled($post_id)) {
            wp_send_json_error(['message' => __('Voting is disabled for this post.', 'plusinn-wp-post-rating')], 403);
        }

        if ($this->has_user_voted($post_id)) {
            wp_send_json_error(['message' => __('You already voted on this post.', 'plusinn-wp-post-rating')], 403);
        }

        $meta_key = 'up' === $vote ? self::META_UP : self::META_DOWN;
        $count = (int) get_post_meta($post_id, $meta_key, true);
        $count++;
        update_post_meta($post_id, $meta_key, $count);

        $this->mark_user_as_voted($post_id);
        $this->log_vote($post_id, $vote);

        $up   = (int) get_post_meta($post_id, self::META_UP, true);
        $down = (int) get_post_meta($post_id, self::META_DOWN, true);

        wp_send_json_success([
            'message' => __('Vote recorded. Thank you!', 'plusinn-wp-post-rating'),
            'up'      => $up,
            'down'    => $down,
            'total'   => $up + $down,
        ]);
    }

}

register_activation_hook(__FILE__, ['WP_Post_Rating_Plugin', 'activate']);
WP_Post_Rating_Plugin::init();
