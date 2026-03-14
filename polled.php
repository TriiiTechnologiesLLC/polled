<?php
/**
 * Plugin Name: WP Poll Plugin
 * Plugin URI: https://triii.org/wp-poll-plugin
 * Description: Create and manage customizable polls with real-time results
 * Version: 1.0.0
 * Author: Triii Technologies LLC
 * Author URI: https://triii.org
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-poll-plugin
 * Domain Path: /languages
 * Requires at least: 5.9
 * Requires PHP: 7.4
 */

// Prevent direct file access
if (!defined('ABSPATH')) {
    wp_die(__('Direct access to this file is not permitted.', 'wp-poll-plugin'));
}

/**
 * Define plugin constants
 */
define('WP_POLL_PLUGIN_VERSION', '2.0.0');
define('WP_POLL_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WP_POLL_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WP_POLL_PLUGIN_SLUG', 'wp-poll-plugin');
define('WP_POLL_MAX_VOTES_PER_IP', 5);
define('WP_POLL_RATE_LIMIT_SECONDS', 60);

/**
 * Main Plugin Class
 */
class WP_Poll_Plugin {
    private $db_version = '1.0.0';

    /**
     * Initialize the plugin
     */
    public function __construct() {
        $this->load_textdomain();
        $this->init_hooks();
    }

    /**
     * Load plugin text domain for translations
     */
    private function load_textdomain() {
        load_plugin_textdomain(
            'wp-poll-plugin',
            false,
            dirname(plugin_basename(__FILE__)) . '/languages'
        );
    }

    /**
     * Initialize plugin hooks
     */
    private function init_hooks() {
        // Plugin activation/deactivation
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
        register_uninstall_hook(__FILE__, array($this, 'uninstall'));

        // Post types and admin
        add_action('init', array($this, 'init'), 10);
        add_action('admin_menu', array($this, 'add_admin_menu'), 10);
        add_action('add_meta_boxes', array($this, 'add_poll_options_meta_box'));
        add_action('save_post', array($this, 'save_poll_options'), 10, 2);

        // Assets
        add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('admin_enqueue_scripts', array($this, 'admin_enqueue_scripts'));

        // AJAX handlers
        add_action('wp_ajax_submit_poll', array($this, 'submit_poll'));
        add_action('wp_ajax_nopriv_submit_poll', array($this, 'submit_poll'));
        add_action('wp_ajax_get_poll_results', array($this, 'get_poll_results'));
        add_action('wp_ajax_nopriv_get_poll_results', array($this, 'get_poll_results'));

        // Shortcode
        add_shortcode('wp_poll', array($this, 'display_poll_shortcode'));
    }

    /**
     * Plugin activation hook
     */
    public function activate() {
        $this->create_tables();

        // Register default options
        add_option('poll_multiple_votes', 0, '', 'no');
        add_option('poll_hide_results', 0, '', 'no');
        add_option('poll_anonymous_voting', 1, '', 'no');
        add_option('poll_max_votes_per_ip', 5, '', 'no');
        add_option('poll_plugin_version', $this->db_version, '', 'no');

        $this->update_db_version();
        flush_rewrite_rules();
    }

    /**
     * Plugin deactivation hook
     */
    public function deactivate() {
        flush_rewrite_rules();
    }

    /**
     * Uninstall plugin
     */
    public function uninstall() {
        global $wpdb;

        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wp_polls");
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wp_poll_votes");
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wp_poll_rate_limit");

        delete_option('poll_multiple_votes');
        delete_option('poll_hide_results');
        delete_option('poll_anonymous_voting');
        delete_option('poll_max_votes_per_ip');
        delete_option('poll_plugin_version');

        delete_posts(array('post_type' => 'poll'));
    }

    /**
     * Update database version
     */
    private function update_db_version() {
        $current_version = get_option('poll_plugin_version', '0.0.0');
        if (version_compare($current_version, $this->db_version, '<')) {
            update_option('poll_plugin_version', $this->db_version);
        }
    }

    /**
     * Initialize post types
     */
    public function init() {
        $this->register_poll_post_type();
    }

    /**
     * Register custom post type for polls
     */
    private function register_poll_post_type() {
        $labels = array(
            'name' => _x('Polls', 'Post type general name', 'wp-poll-plugin'),
            'singular_name' => _x('Poll', 'Post type singular name', 'wp-poll-plugin'),
            'menu_name' => _x('Polls', 'Admin Menu text', 'wp-poll-plugin'),
            'add_new' => __('Add New', 'wp-poll-plugin'),
            'add_new_item' => __('Add New Poll', 'wp-poll-plugin'),
            'new_item' => __('New Poll', 'wp-poll-plugin'),
            'edit_item' => __('Edit Poll', 'wp-poll-plugin'),
            'view_item' => __('View Poll', 'wp-poll-plugin'),
            'all_items' => __('All Polls', 'wp-poll-plugin'),
            'search_items' => __('Search Polls', 'wp-poll-plugin'),
            'not_found' => __('No polls found.', 'wp-poll-plugin'),
            'not_found_in_trash' => __('No polls found in Trash.', 'wp-poll-plugin'),
        );

        $args = array(
            'labels' => $labels,
            'public' => true,
            'publicly_queryable' => true,
            'show_ui' => true,
            'show_in_menu' => true,
            'query_var' => true,
            'rewrite' => array('slug' => 'poll'),
            'capability_type' => array('poll', 'polls'),
            'map_meta_cap' => true,
            'has_archive' => true,
            'hierarchical' => false,
            'menu_position' => 25,
            'menu_icon' => 'dashicons-chart-bar',
            'supports' => array('title', 'editor', 'thumbnail', 'excerpt'),
            'show_in_rest' => true,
            'exclude_from_search' => false,
            'taxonomies' => array(),
            'show_in_nav_menus' => true,
        );

        register_post_type('poll', $args);
    }

    /**
     * Create database tables
     */
    public function create_tables() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        $polls_table = $wpdb->prefix . 'wp_polls';
        $votes_table = $wpdb->prefix . 'wp_poll_votes';
        $rate_limit_table = $wpdb->prefix . 'wp_poll_rate_limit';

        $polls_sql = "CREATE TABLE $polls_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            poll_id bigint(20) NOT NULL UNIQUE,
            question longtext NOT NULL,
            options longtext NOT NULL,
            start_date datetime NULL DEFAULT NULL,
            end_date datetime NULL DEFAULT NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY poll_id_idx (poll_id),
            KEY active_idx (active),
            KEY created_at_idx (created_at)
        ) $charset_collate;";

        $votes_sql = "CREATE TABLE $votes_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            poll_id bigint(20) NOT NULL,
            option_id int(11) NOT NULL,
            user_id bigint(20) NULL DEFAULT NULL,
            ip_address varchar(45) NOT NULL,
            user_agent varchar(255) NULL DEFAULT NULL,
            cookie_hash varchar(32) NULL DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY poll_id_idx (poll_id),
            KEY option_id_idx (option_id),
            KEY user_id_idx (user_id),
            KEY ip_address_idx (ip_address),
            KEY created_at_idx (created_at)
        ) $charset_collate;";

        $rate_limit_sql = "CREATE TABLE $rate_limit_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            user_identifier varchar(64) NOT NULL,
            poll_id bigint(20) NOT NULL,
            votes_count int(11) NOT NULL DEFAULT 0,
            last_vote_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY user_identifier_idx (user_identifier),
            KEY poll_id_idx (poll_id),
            KEY last_vote_at_idx (last_vote_at)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        dbDelta($polls_sql);
        dbDelta($votes_sql);
        dbDelta($rate_limit_sql);

        update_option('poll_plugin_version', $this->db_version);
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_submenu_page(
            'edit.php?post_type=poll',
            __('Poll Settings', 'wp-poll-plugin'),
            __('Settings', 'wp-poll-plugin'),
            'manage_options',
            'poll-settings',
            array($this, 'settings_page')
        );
    }

    /**
     * Settings page callback
     */
    public function settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have sufficient permissions to access this page.', 'wp-poll-plugin'));
        }

        // Sanitize and save options
        if (isset($_POST['submit']) && check_admin_referer('poll_settings', 'poll_settings_nonce')) {
            $multiple_votes = isset($_POST['poll_multiple_votes']) ? 1 : 0;
            $hide_results = isset($_POST['poll_hide_results']) ? 1 : 0;
            $anonymous_voting = isset($_POST['poll_anonymous_voting']) ? 1 : 0;
            $max_votes_per_ip = absint($_POST['poll_max_votes_per_ip'] ?? 5);

            update_option('poll_multiple_votes', $multiple_votes);
            update_option('poll_hide_results', $hide_results);
            update_option('poll_anonymous_voting', $anonymous_voting);
            update_option('poll_max_votes_per_ip', $max_votes_per_ip);

            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Settings saved successfully.', 'wp-poll-plugin') . '</p></div>';
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('WP Poll Plugin Settings', 'wp-poll-plugin'); ?></h1>
            <form method="post" action="">
                <?php wp_nonce_field('poll_settings', 'poll_settings_nonce'); ?>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e('Allow Multiple Votes', 'wp-poll-plugin'); ?></th>
                        <td>
                            <input type="checkbox" name="poll_multiple_votes" value="1"
                                <?php checked(1, get_option('poll_multiple_votes', 0)); ?> />
                            <label><?php esc_html_e('Allow users to vote multiple times', 'wp-poll-plugin'); ?></label>
                            <p class="description"><?php esc_html_e('If enabled, users can vote in the same poll multiple times.', 'wp-poll-plugin'); ?></p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e('Hide Results Until Voting', 'wp-poll-plugin'); ?></th>
                        <td>
                            <input type="checkbox" name="poll_hide_results" value="1"
                                <?php checked(1, get_option('poll_hide_results', 0)); ?> />
                            <label><?php esc_html_e('Show results only after voting', 'wp-poll-plugin'); ?></label>
                            <p class="description"><?php esc_html_e('Users must vote before seeing the poll results.', 'wp-poll-plugin'); ?></p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e('Enable Anonymous Voting', 'wp-poll-plugin'); ?></th>
                        <td>
                            <input type="checkbox" name="poll_anonymous_voting" value="1"
                                <?php checked(1, get_option('poll_anonymous_voting', 1)); ?> />
                            <label><?php esc_html_e('Allow anonymous voting (cookie-based tracking)', 'wp-poll-plugin'); ?></label>
                            <p class="description"><?php esc_html_e('Non-logged-in users can vote using cookies for tracking.', 'wp-poll-plugin'); ?></p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e('Votes per IP (Rate Limit)', 'wp-poll-plugin'); ?></th>
                        <td>
                            <input type="number" name="poll_max_votes_per_ip"
                                value="<?php echo esc_attr(get_option('poll_max_votes_per_ip', 5)); ?>"
                                min="1" max="100" />
                            <p class="description"><?php esc_html_e('Maximum votes allowed per IP address per hour.', 'wp-poll-plugin'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e('Plugin Information', 'wp-poll-plugin'); ?></h2>
            <table class="widefat">
                <tr>
                    <th scope="row"><?php esc_html_e('Version', 'wp-poll-plugin'); ?></th>
                    <td><?php echo esc_html(WP_POLL_PLUGIN_VERSION); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Database Version', 'wp-poll-plugin'); ?></th>
                    <td><?php echo esc_html(get_option('poll_plugin_version', 'unknown')); ?></td>
                </tr>
            </table>
        </div>
        <?php
    }

    /**
     * Enqueue frontend scripts and styles (inline)
     */
    public function enqueue_scripts() {
        // Register script handle
        wp_register_script(
            'wp-poll-script',
            false,
            array('jquery'),
            WP_POLL_PLUGIN_VERSION,
            true
        );

        // Add inline CSS
        wp_add_inline_style(
            'wp-poll-script',
            $this->get_poll_css()
        );

        // Add inline JS
        wp_add_inline_script(
            'wp-poll-script',
            $this->get_poll_js(),
            'after'
        );

        // Enqueue the script
        wp_enqueue_script('wp-poll-script');

        // Localize script
        wp_localize_script('wp-poll-script', 'poll_ajax_object', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('poll_nonce'),
            'version' => WP_POLL_PLUGIN_VERSION,
            'text' => array(
                'submitting' => __('Submitting...', 'wp-poll-plugin'),
                'vote_success' => __('Vote recorded successfully!', 'wp-poll-plugin'),
                'vote_error' => __('An error occurred. Please try again.', 'wp-poll-plugin'),
                'loading' => __('Loading results...', 'wp-poll-plugin')
            )
        ));
    }

    /**
     * Get inline CSS
     */
    private function get_poll_css() {
        return <<<CSS
.wp-poll-container {
    max-width: 600px;
    margin: 20px auto;
    padding: 24px;
    background: #fff;
    border: 1px solid #e0e0e0;
    border-radius: 8px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
}
.wp-poll-question {
    font-size: 1.4em;
    color: #23282d;
    margin-top: 0;
    margin-bottom: 20px;
    padding-bottom: 15px;
    border-bottom: 1px solid #e0e0e0;
}
.poll-option {
    padding: 12px;
    margin: 8px 0;
    border-radius: 4px;
    transition: background 0.2s;
}
.poll-option:hover {
    background: #f0f8ff;
}
.poll-option input[type="radio"] {
    margin-right: 10px;
    width: auto;
}
.poll-option-label {
    display: block;
    cursor: pointer;
}
.poll-form {
    margin-top: 20px;
}
.poll-submit {
    background: #2271b1;
    color: #fff;
    border: none;
    padding: 12px 24px;
    border-radius: 4px;
    font-size: 14px;
    cursor: pointer;
    margin-top: 15px;
    transition: background 0.2s;
}
.poll-submit:hover {
    background: #135e96;
}
.poll-submit:disabled {
    background: #a0a5a9;
    cursor: not-allowed;
}
.poll-result-row {
    margin-bottom: 15px;
}
.poll-option-text {
    display: inline-block;
    width: 40%;
    font-weight: 600;
    color: #23282d;
}
.poll-bar-container {
    display: inline-block;
    width: 40%;
    height: 24px;
    background: #e0e0e0;
    border-radius: 12px;
    overflow: hidden;
    margin: 5px 0 0 0;
    vertical-align: middle;
}
.poll-bar {
    height: 100%;
    background: linear-gradient(90deg, #2271b1, #135e96);
    transition: width 0.5s ease;
}
.poll-vote-count {
    display: inline-block;
    width: 15%;
    text-align: right;
    color: #646970;
    font-size: 14px;
}
.poll-total {
    text-align: center;
    margin-top: 20px;
    padding-top: 15px;
    border-top: 1px solid #e0e0e0;
    font-weight: 600;
    color: #23282d;
}
.poll-loading {
    text-align: center;
    padding: 40px 20px;
    color: #646970;
}
.wp-poll-error,
.wp-poll-ended {
    padding: 20px;
    background: #ffcccb;
    border: 1px solid #d42f2f;
    border-radius: 4px;
    color: #d42f2f;
    text-align: center;
}
.poll-options {
    margin-bottom: 20px;
}
@media (max-width: 768px) {
    .wp-poll-container {
        padding: 16px;
        margin: 10px;
    }
    .poll-option-text,
    .poll-vote-count {
        display: block;
        width: 100%;
        margin-bottom: 5px;
        text-align: left;
    }
    .poll-bar-container {
        width: 100%;
        height: 12px;
        margin-top: 5px;
    }
}
CSS;
    }

    /**
     * Get inline JavaScript
     */
    private function get_poll_js() {
        return <<<JS
(function($) {
    $(document).ready(function() {
        // Handle poll submission
        $('.poll-form').on('submit', function(e) {
            e.preventDefault();

            var form = $(this);
            var pollId = form.find('input[name="poll_id"]').val();
            var optionId = form.find('input[name="poll_option"]:checked').val();
            var nonce = form.find('input[name="nonce"]').val();
            var submitBtn = form.find('.poll-submit');

            if (!optionId) {
                alert('Please select an option');
                return;
            }

            submitBtn.prop('disabled', true).text(poll_ajax_object.text.submitting);

            $.ajax({
                url: poll_ajax_object.ajax_url,
                type: 'POST',
                data: {
                    action: 'submit_poll',
                    nonce: nonce,
                    poll_id: pollId,
                    option_id: optionId
                },
                success: function(response) {
                    if (response.success) {
                        loadPollResults(pollId);
                    } else {
                        alert(response.data.message || poll_ajax_object.text.vote_error);
                        submitBtn.prop('disabled', false).text(poll_ajax_object.text.submitting.replace('...', ''));
                    }
                },
                error: function() {
                    alert(poll_ajax_object.text.vote_error);
                    submitBtn.prop('disabled', false).text(poll_ajax_object.text.submitting.replace('...', ''));
                }
            });
        });

        // Load poll results
        function loadPollResults(pollId) {
            $.ajax({
                url: poll_ajax_object.ajax_url,
                type: 'POST',
                data: {
                    action: 'get_poll_results',
                    nonce: poll_ajax_object.nonce,
                    poll_id: pollId
                },
                success: function(response) {
                    if (response.success) {
                        var container = $('.wp-poll-container[data-poll-id="' + pollId + '"]');
                        var html = '<div class="poll-results"><h3 class="wp-poll-question">' + response.data.question + '</h3><div class="poll-results-list">';

                        response.data.results.forEach(function(result) {
                            html += '<div class="poll-result-row">';
                            html += '<div class="poll-option-text">' + result.option + '</div>';
                            html += '<div class="poll-bar-container"><div class="poll-bar" style="width: ' + result.percentage + '%"></div></div>';
                            html += '<div class="poll-vote-count">' + result.votes + ' votes (' + result.percentage + '%)</div>';
                            html += '</div>';
                        });

                        html += '<div class="poll-total">Total Votes: ' + response.data.total_votes + '</div>';
                        html += '</div></div>';

                        container.html(html);
                    } else {
                        alert(response.data.message || poll_ajax_object.text.loading);
                    }
                }
            });
        }

        // Auto-load results for polls that show results by default
        $('.wp-poll-container[data-show-results="true"]').each(function() {
            var pollId = $(this).data('poll-id');
            loadPollResults(pollId);
        });
    });
})(jQuery);
JS;
    }

    /**
     * Enqueue admin scripts (inline)
     */
    public function admin_enqueue_scripts($hook) {
        if ($hook !== 'post.php' && $hook !== 'post-new.php') {
            return;
        }

        if (get_post_type() !== 'poll') {
            return;
        }

        wp_register_script('wp-poll-admin-script', false, array('jquery'), WP_POLL_PLUGIN_VERSION, true);
        wp_add_inline_script('wp-poll-admin-script', $this->get_admin_js(), 'after');
        wp_enqueue_script('wp-poll-admin-script');
    }

    /**
     * Get admin JavaScript
     */
    private function get_admin_js() {
        return <<<JS
(function($) {
    $(document).ready(function() {
        $('#add-poll-option').on('click', function() {
            var container = $(this).closest('.options-container').find('.options-wrapper');
            var newOption = '<div class="option-row"><input type="text" name="poll_options[]" value="" placeholder="Enter option text" class="regular-text" required><button type="button" class="remove-option button button-link">Remove</button></div>';
            container.append(newOption);
        });

        $(document).on('click', '.remove-option', function() {
            var count = $('.options-wrapper .option-row').length;
            if (count > 2) {
                $(this).closest('.option-row').remove();
            } else {
                alert('You must have at least 2 poll options');
            }
        });
    });
})(jQuery);
JS;
    }

    /**
     * Add meta box for poll options
     */
    public function add_poll_options_meta_box() {
        add_meta_box(
            'poll-options',
            __('Poll Options', 'wp-poll-plugin'),
            array($this, 'poll_options_meta_box_callback'),
            'poll',
            'normal',
            'high'
        );
    }

    /**
     * Meta box callback
     */
    public function poll_options_meta_box_callback($post) {
        wp_nonce_field('save_poll_options', 'poll_options_nonce');

        $options = get_post_meta($post->ID, 'poll_options', true);

        if (!$options || !is_array($options)) {
            $options = array('', '');
        }
        ?>
        <div class="options-container">
            <p class="description"><?php esc_html_e('Enter at least 2 poll options below.', 'wp-poll-plugin'); ?></p>

            <div class="options-wrapper">
                <?php foreach ($options as $index => $option): ?>
                    <div class="option-row">
                        <input type="text"
                            name="poll_options[]"
                            value="<?php echo esc_attr($option); ?>"
                            placeholder="<?php esc_attr_e('Enter option text', 'wp-poll-plugin'); ?>"
                            class="regular-text"
                            required>
                        <?php if (count($options) > 2): ?>
                            <button type="button"
                                class="remove-option button button-link"
                                data-index="<?php echo esc_attr($index); ?>">
                                <?php esc_html_e('Remove', 'wp-poll-plugin'); ?>
                            </button>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <button type="button"
                class="add-option button button-secondary"
                id="add-poll-option">
                <span class="dashicons dashicons-plus-alt"></span>
                <?php esc_html_e('Add Option', 'wp-poll-plugin'); ?>
            </button>
        </div>
        <?php
    }

    /**
     * Save poll options
     */
    public function save_poll_options($post_id, $post) {
        if (!isset($_POST['poll_options_nonce']) ||
            !wp_verify_nonce($_POST['poll_options_nonce'], 'save_poll_options')) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (get_post_type($post_id) !== 'poll') {
            return;
        }

        if (isset($_POST['poll_options']) && is_array($_POST['poll_options'])) {
            $options = array_filter(
                array_map('sanitize_text_field', $_POST['poll_options'])
            );

            if (count($options) >= 2) {
                update_post_meta($post_id, 'poll_options', $options);
                $this->save_poll_to_db($post_id);
            } else {
                add_settings_error('poll-options', 'poll-options-error',
                    __('Please add at least 2 poll options.', 'wp-poll-plugin'), 'error'
                );
            }
        }
    }

    /**
     * Save poll data to database
     */
    private function save_poll_to_db($post_id) {
        global $wpdb;

        $poll_table = $wpdb->prefix . 'wp_polls';
        $poll_data = array(
            'poll_id' => $post_id,
            'question' => get_the_title($post_id),
            'options' => json_encode(get_post_meta($post_id, 'poll_options', true)),
            'active' => get_post_status($post_id) === 'publish' ? 1 : 0,
            'updated_at' => current_time('mysql')
        );

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$poll_table} WHERE poll_id = %d",
            $post_id
        ));

        if ($existing) {
            $wpdb->update($poll_table, $poll_data, array('poll_id' => $post_id));
        } else {
            $poll_data['created_at'] = current_time('mysql');
            $wpdb->insert($poll_table, $poll_data);
        }
    }

    /**
     * Submit poll AJAX handler
     */
    public function submit_poll() {
        check_ajax_referer('poll_nonce', 'nonce', true);

        $poll_id = absint($_POST['poll_id'] ?? 0);
        $option_id = absint($_POST['option_id'] ?? 0);

        if ($poll_id <= 0 || $option_id < 0) {
            wp_send_json_error(array(
                'message' => __('Invalid poll or option ID', 'wp-poll-plugin')
            ));
        }

        if (!$this->validate_poll($poll_id)) {
            wp_send_json_error(array(
                'message' => __('Poll not found or inactive', 'wp-poll-plugin')
            ));
        }

        if ($this->is_poll_ended($poll_id)) {
            wp_send_json_error(array(
                'message' => __('This poll has ended', 'wp-poll-plugin')
            ));
        }

        if (!$this->check_rate_limit($poll_id)) {
            wp_send_json_error(array(
                'message' => __('Vote limit exceeded. Please try again later.', 'wp-poll-plugin')
            ));
        }

        if ($this->has_user_voted($poll_id)) {
            $allow_multiple = get_option('poll_multiple_votes', 0);
            if (!$allow_multiple) {
                wp_send_json_error(array(
                    'message' => __('You have already voted in this poll', 'wp-poll-plugin')
                ));
            }
        }

        global $wpdb;
        $votes_table = $wpdb->prefix . 'wp_poll_votes';

        $user_id = is_user_logged_in() ? get_current_user_id() : null;
        $ip_address = sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ?
            sanitize_text_field(substr($_SERVER['HTTP_USER_AGENT'], 0, 255)) : null;

        $cookie_name = 'wp_poll_' . $poll_id . '_' . md5(uniqid());
        setcookie($cookie_name, '1', time() + (30 * DAY_IN_SECONDS), '/', '', true, true);
        $cookie_hash = wp_hash($cookie_name);

        $result = $wpdb->insert(
            $votes_table,
            array(
                'poll_id' => $poll_id,
                'option_id' => $option_id,
                'user_id' => $user_id,
                'ip_address' => $ip_address,
                'user_agent' => $user_agent,
                'cookie_hash' => $cookie_hash
            ),
            array('%d', '%d', '%d', '%s', '%s', '%s')
        );

        if (!$result) {
            wp_send_json_error(array(
                'message' => __('Failed to record vote', 'wp-poll-plugin')
            ));
        }

        $this->update_rate_limit($poll_id, $user_id ?: $ip_address);

        wp_send_json_success(array(
            'message' => __('Vote recorded successfully', 'wp-poll-plugin'),
            'poll_id' => $poll_id
        ));
    }

    /**
     * Get poll results AJAX handler
     */
    public function get_poll_results() {
        check_ajax_referer('poll_nonce', 'nonce', true);

        $poll_id = absint($_POST['poll_id'] ?? 0);

        if ($poll_id <= 0) {
            wp_send_json_error(array(
                'message' => __('Invalid poll ID', 'wp-poll-plugin')
            ));
        }

        if (!$this->validate_poll($poll_id)) {
            wp_send_json_error(array(
                'message' => __('Poll not found', 'wp-poll-plugin')
            ));
        }

        $hide_results = get_option('poll_hide_results', 0);
        if ($hide_results && !$this->has_user_voted($poll_id)) {
            wp_send_json_error(array(
                'message' => __('You must vote before viewing results', 'wp-poll-plugin')
            ));
        }

        global $wpdb;
        $poll_table = $wpdb->prefix . 'wp_polls';

        $poll_data = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$poll_table} WHERE poll_id = %d",
            $poll_id
        ));

        if (!$poll_data) {
            wp_send_json_error(array(
                'message' => __('Poll not found', 'wp-poll-plugin')
            ));
        }

        $options = json_decode($poll_data->options, true);
        if (!$options || !is_array($options)) {
            wp_send_json_error(array(
                'message' => __('No options found', 'wp-poll-plugin')
            ));
        }

        $results = array();
        $total_votes = 0;

        foreach ($options as $index => $option) {
            $vote_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}wp_poll_votes
                 WHERE poll_id = %d AND option_id = %d",
                $poll_id,
                $index
            ));

            $total_votes += $vote_count;

            $percentage = $total_votes > 0 ?
                round(($vote_count / $total_votes) * 100, 2) : 0;

            $results[] = array(
                'option' => sanitize_text_field($option),
                'votes' => (int) $vote_count,
                'percentage' => $percentage
            );
        }

        wp_send_json_success(array(
            'question' => sanitize_text_field($poll_data->question),
            'results' => $results,
            'total_votes' => (int) $total_votes
        ));
    }

    /**
     * Validate poll exists and is accessible
     */
    private function validate_poll($poll_id) {
        global $wpdb;

        $poll_table = $wpdb->prefix . 'wp_polls';
        $poll = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$poll_table} WHERE poll_id = %d AND active = 1",
            $poll_id
        ));

        return !empty($poll);
    }

    /**
     * Check if poll has ended
     */
    private function is_poll_ended($poll_id) {
        global $wpdb;

        $poll_table = $wpdb->prefix . 'wp_polls';
        $poll = $wpdb->get_row($wpdb->prepare(
            "SELECT end_date FROM {$poll_table} WHERE poll_id = %d",
            $poll_id
        ));

        if ($poll && $poll->end_date) {
            return strtotime($poll->end_date) < time();
        }

        return false;
    }

    /**
     * Check if user has voted
     */
    private function has_user_voted($poll_id) {
        global $wpdb;
        $votes_table = $wpdb->prefix . 'wp_poll_votes';

        if (is_user_logged_in()) {
            $user_id = get_current_user_id();
            $vote = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$votes_table} WHERE poll_id = %d AND user_id = %d",
                $poll_id,
                $user_id
            ));
            if ($vote) {
                return true;
            }
        } else {
            $cookie_prefix = 'wp_poll_' . $poll_id . '_';
            foreach ($_COOKIE as $cookie_name => $cookie_value) {
                if (strpos($cookie_name, $cookie_prefix) === 0 && $cookie_value === '1') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check rate limiting
     */
    private function check_rate_limit($poll_id) {
        global $wpdb;
        $rate_table = $wpdb->prefix . 'wp_poll_rate_limit';

        $user_identifier = is_user_logged_in() ?
            'user_' . get_current_user_id() :
            'ip_' . sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

        $rate_limit = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$rate_table}
             WHERE user_identifier = %s AND poll_id = %d
             AND last_vote_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)",
            $user_identifier,
            $poll_id
        ));

        if ($rate_limit) {
            $max_votes = get_option('poll_max_votes_per_ip', 5);
            if ($rate_limit->votes_count >= $max_votes) {
                return false;
            }
        }

        return true;
    }

    /**
     * Update rate limit tracking
     */
    private function update_rate_limit($poll_id, $user_identifier) {
        global $wpdb;
        $rate_table = $wpdb->prefix . 'wp_poll_rate_limit';

        $user_identifier = sanitize_key(str_replace('-', '', $user_identifier));

        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM {$rate_table}
             WHERE user_identifier = %s AND poll_id = %d",
            $user_identifier,
            $poll_id
        ));

        if ($existing) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$rate_table}
                 SET votes_count = votes_count + 1, last_vote_at = NOW()
                 WHERE user_identifier = %s AND poll_id = %d",
                $user_identifier,
                $poll_id
            ));
        } else {
            $wpdb->insert($rate_table, array(
                'user_identifier' => $user_identifier,
                'poll_id' => $poll_id,
                'votes_count' => 1,
                'last_vote_at' => current_time('mysql'),
                'created_at' => current_time('mysql')
            ));
        }
    }

    /**
     * Display poll shortcode
     */
    public function display_poll_shortcode($atts) {
        $atts = shortcode_atts(array(
            'id' => 0,
            'show_results' => false
        ), $atts);

        $poll_id = absint($atts['id']);
        $show_results = (bool) $atts['show_results'];

        if ($poll_id <= 0) {
            return '<p class="wp-poll-error">' .
                esc_html__('Please specify a valid poll ID', 'wp-poll-plugin') .
                '</p>';
        }

        $poll = get_post($poll_id);
        if (!$poll || $poll->post_type !== 'poll' || $poll->post_status !== 'publish') {
            return '<p class="wp-poll-error">' .
                esc_html__('Poll not found', 'wp-poll-plugin') .
                '</p>';
        }

        $options = get_post_meta($poll->ID, 'poll_options', true);
        if (!$options || !is_array($options) || count($options) < 2) {
            return '<p class="wp-poll-error">' .
                esc_html__('Poll has no valid options', 'wp-poll-plugin') .
                '</p>';
        }

        if ($this->is_poll_ended($poll_id)) {
            return '<p class="wp-poll-ended">' .
                esc_html__('This poll has ended', 'wp-poll-plugin') .
                '</p>';
        }

        $has_voted = $this->has_user_voted($poll_id);
        $show_results = $show_results || ($has_voted && get_option('poll_hide_results', 0));

        ob_start();
        ?>
        <div class="wp-poll-container"
            data-poll-id="<?php echo esc_attr($poll_id); ?>"
            data-show-results="<?php echo $show_results ? 'true' : 'false'; ?>">

            <h3 class="wp-poll-question">
                <?php echo esc_html($poll->post_title); ?>
            </h3>

            <?php if (!$show_results): ?>
                <form class="poll-form" novalidate>
                    <input type="hidden" name="poll_id" value="<?php echo esc_attr($poll_id); ?>">
                    <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('poll_nonce')); ?>">

                    <div class="poll-options">
                        <?php foreach ($options as $index => $option): ?>
                            <div class="poll-option">
                                <label class="poll-option-label">
                                    <input type="radio"
                                        name="poll_option"
                                        value="<?php echo esc_attr($index); ?>"
                                        required>
                                    <span class="poll-option-text">
                                        <?php echo esc_html($option); ?>
                                    </span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <button type="submit" class="poll-submit">
                        <?php esc_html_e('Submit Vote', 'wp-poll-plugin'); ?>
                    </button>
                </form>
            <?php else: ?>
                <div class="poll-results">
                    <div class="poll-loading">
                        <?php esc_html_e('Loading results...', 'wp-poll-plugin'); ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}

// Initialize plugin
function wp_poll_init() {
    if (!class_exists('WP_Poll_Plugin')) {
        wp_die(__('Plugin file not found', 'wp-poll-plugin'));
    }
    new WP_Poll_Plugin();
}
add_action('init', 'wp_poll_init', 1);