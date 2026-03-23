<?php
/**
 * Plugin Name: Poll Plugin
 * Plugin URI: https://triii.org/plugins/wp-poll-plugin
 * Description: Create and manage customizable polls with real-time results
 * Version: 1.1.7
 * Author: Triii Technologies LLC
 * License: GPL v2 or later
 */

if (!defined('ABSPATH')) exit;

define('WP_POLL_PLUGIN_VERSION', '1.1.4');
define('WP_POLL_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WP_POLL_PLUGIN_BASENAME', plugin_basename(__FILE__));

class WP_Poll_Plugin
{

    private $db_version = '1.1.4';

    public function __construct()
    {

        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);
        register_uninstall_hook(__FILE__, ['WP_Poll_Plugin', 'uninstall']);

        add_action('init', [$this, 'register_poll_post_type']);

        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('add_meta_boxes', [$this, 'add_poll_options_meta_box']);
        add_action('save_post', [$this, 'save_poll_options'], 10, 2);

        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
        add_action('admin_enqueue_scripts', [$this, 'admin_enqueue_scripts']);

        add_action('wp_ajax_submit_poll', [$this, 'submit_poll']);
        add_action('wp_ajax_nopriv_submit_poll', [$this, 'submit_poll']);

        add_action('wp_ajax_get_poll_results', [$this, 'get_poll_results']);
        add_action('wp_ajax_nopriv_get_poll_results', [$this, 'get_poll_results']);

        add_shortcode('wp_poll', [$this, 'display_poll_shortcode']);
        add_shortcode('wp_poll_results', [$this, 'display_poll_results_shortcode']);

    }

    /* ----------------------- ACTIVATION ----------------------- */

    public static function uninstall()
    {

        global $wpdb;

        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}polls");
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}poll_votes");
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}poll_rate_limit");

    }

    public function activate()
    {

        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();

        $polls_sql = "CREATE TABLE {$wpdb->prefix}polls (
id mediumint(9) NOT NULL AUTO_INCREMENT,
poll_id bigint(20) NOT NULL UNIQUE,
question longtext NOT NULL,
options longtext NOT NULL,
active tinyint(1) DEFAULT 1,
created_at datetime DEFAULT CURRENT_TIMESTAMP,
updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (id),
KEY poll_id_idx (poll_id)
) $charset;";

        $votes_sql = "CREATE TABLE {$wpdb->prefix}poll_votes (
id mediumint(9) NOT NULL AUTO_INCREMENT,
poll_id bigint(20) NOT NULL,
option_id int(11) NOT NULL,
user_id bigint(20) NULL,
ip_address varchar(45) NOT NULL,
created_at datetime DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY (id),
KEY poll_id_idx (poll_id),
KEY option_id_idx (option_id)
) $charset;";

        $rate_sql = "CREATE TABLE {$wpdb->prefix}poll_rate_limit (
id mediumint(9) NOT NULL AUTO_INCREMENT,
user_identifier varchar(64) NOT NULL,
poll_id bigint(20) NOT NULL,
votes_count int(11) DEFAULT 0,
last_vote_at datetime DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY (id),
KEY user_identifier_idx (user_identifier),
KEY poll_id_idx (poll_id)
) $charset;";

        dbDelta($polls_sql);
        dbDelta($votes_sql);
        dbDelta($rate_sql);

        flush_rewrite_rules();

    }

    public function deactivate()
    {
        flush_rewrite_rules();
    }

    /* ----------------------- POST TYPE ----------------------- */

    public function register_poll_post_type()
    {

        register_post_type('poll', [
            'labels' => [
                'name' => 'Polls',
                'singular_name' => 'Poll'
            ],
            'public' => true,
            'show_ui' => true,
            'menu_icon' => 'dashicons-chart-bar',
            'supports' => ['title', 'editor', 'thumbnail', 'excerpt'],
            'show_in_rest' => true
        ]);

    }

    /* ----------------------- SETTINGS PAGE ----------------------- */

    public function add_admin_menu()
    {

        add_submenu_page(
            'edit.php?post_type=poll',
            'Poll Settings',
            'Settings',
            'manage_options',
            'poll-settings',
            [$this, 'settings_page']
        );

    }

    public function settings_page()
    {

        if (!current_user_can('manage_options')) {
            wp_die('Permission denied');
        }

        if (isset($_POST['submit']) && check_admin_referer('poll_settings', 'poll_settings_nonce')) {

            update_option('poll_multiple_votes', isset($_POST['poll_multiple_votes']) ? 1 : 0);
            update_option('poll_hide_results', isset($_POST['poll_hide_results']) ? 1 : 0);
            update_option('poll_anonymous_voting', isset($_POST['poll_anonymous_voting']) ? 1 : 0);
            update_option('poll_max_votes_per_ip', absint($_POST['poll_max_votes_per_ip'] ?? 5));

            echo '<div class="updated"><p>Settings saved.</p></div>';

        }

        ?>

        <div class="wrap">

            <h1>WP Poll Plugin Settings</h1>

            <form method="post">

                <?php wp_nonce_field('poll_settings', 'poll_settings_nonce'); ?>

                <table class="form-table">

                    <tr>
                        <th>Allow Multiple Votes</th>
                        <td>
                            <input type="checkbox" name="poll_multiple_votes" value="1"
                                <?php checked(get_option('poll_multiple_votes', 0), 1); ?>>
                        </td>
                    </tr>

                    <tr>
                        <th>Hide Results Until Voting</th>
                        <td>
                            <input type="checkbox" name="poll_hide_results" value="1"
                                <?php checked(get_option('poll_hide_results', 0), 1); ?>>
                        </td>
                    </tr>

                    <tr>
                        <th>Allow Anonymous Voting</th>
                        <td>
                            <input type="checkbox" name="poll_anonymous_voting" value="1"
                                <?php checked(get_option('poll_anonymous_voting', 1), 1); ?>>
                        </td>
                    </tr>

                    <tr>
                        <th>Votes per IP</th>
                        <td>
                            <input type="number" name="poll_max_votes_per_ip"
                                   value="<?php echo esc_attr(get_option('poll_max_votes_per_ip', 5)); ?>">
                        </td>
                    </tr>

                </table>

                <?php submit_button(); ?>

            </form>

        </div>

        <?php

    }

    /* ----------------------- ADMIN META BOX ----------------------- */

    public function add_poll_options_meta_box()
    {

        add_meta_box(
            'poll-options',
            'Poll Options',
            [$this, 'poll_options_meta_box_callback'],
            'poll',
            'normal',
            'high'
        );

    }

    public function poll_options_meta_box_callback($post)
    {

        $options = get_post_meta($post->ID, 'poll_options', true);

        if (!is_array($options) || empty($options)) {
            $options = ['', ''];
        }

        ?>

        <div class="options-wrapper">

            <?php foreach ($options as $opt): ?>

                <p>
                    <input type="text" name="poll_options[]" value="<?php echo esc_attr($opt); ?>" class="widefat">
                </p>

            <?php endforeach; ?>

        </div>

        <button type="button" id="add-poll-option" class="button">Add Option</button>

        <?php wp_nonce_field('save_poll_options', 'poll_options_nonce'); ?>

        <?php

    }

    public function admin_enqueue_scripts()
    {

        wp_register_script('wp-poll-admin', false, ['jquery'], WP_POLL_PLUGIN_VERSION, true);
        wp_enqueue_script('wp-poll-admin');

        wp_add_inline_script('wp-poll-admin', "

jQuery(function($){

$('#add-poll-option').on('click',function(){

$('.options-wrapper').append('<p><input type=\"text\" name=\"poll_options[]\" class=\"widefat\"></p>');

});

});

");

    }

    /* ----------------------- SAVE POLL ----------------------- */

    public function save_poll_options($post_id, $post)
    {

        if (!isset($_POST['poll_options_nonce'])) return;
        if (!wp_verify_nonce($_POST['poll_options_nonce'], 'save_poll_options')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if ($post->post_type !== 'poll') return;

        if (!empty($_POST['poll_options'])) {

            $options = array_values(array_filter(array_map('sanitize_text_field', $_POST['poll_options'])));

            if (count($options) >= 2) {

                update_post_meta($post_id, 'poll_options', $options);

                $this->save_poll_to_db($post_id, $options);

            }

        }

    }

    private function save_poll_to_db($post_id, $options)
    {

        global $wpdb;

        $table = $wpdb->prefix . 'polls';

        $data = [
            'poll_id' => $post_id,
            'question' => get_the_title($post_id),
            'options' => wp_json_encode($options),
            'active' => get_post_status($post_id) === 'publish' ? 1 : 0
        ];

        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE poll_id=%d",
            $post_id
        ));

        if ($exists)
            $wpdb->update($table, $data, ['poll_id' => $post_id]);
        else
            $wpdb->insert($table, $data);

    }

    /* ----------------------- FRONTEND ----------------------- */

    public function enqueue_scripts()
    {

        wp_register_script('wp-poll-script', false, ['jquery'], WP_POLL_PLUGIN_VERSION, true);
        wp_enqueue_script('wp-poll-script');

        wp_register_style('wp-poll-style', false);
        wp_enqueue_style('wp-poll-style');

        wp_add_inline_script('wp-poll-script', $this->get_poll_js());
        wp_add_inline_style('wp-poll-style', $this->get_poll_css());

        wp_localize_script('wp-poll-script', 'poll_ajax_object', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('poll_nonce')
        ]);

    }

    /* ----------------------- CSS FIXED ----------------------- */

    private function get_poll_js()
    {

        return "
jQuery(function($){

$('.poll-form').on('submit',function(e){

e.preventDefault();

var form=$(this);
var poll=form.find('[name=poll_id]').val();
var option=form.find('[name=poll_option]:checked').val();

if(!option){
alert('Select an option');
return;
}

$.post(poll_ajax_object.ajax_url,{
action:'submit_poll',
nonce:poll_ajax_object.nonce,
poll_id:poll,
option_id:option
},function(){
loadResults(poll);
});

});

function loadResults(id){

$.post(poll_ajax_object.ajax_url,{
action:'get_poll_results',
nonce:poll_ajax_object.nonce,
poll_id:id
},function(resp){

if(!resp.success) return;

var html='';

resp.data.results.forEach(function(r){

html+='<p>'+r.option+' — '+r.votes+' votes ('+r.percentage+'%)</p>';

});

$('.wp-poll-container[data-poll-id=\"'+id+'\"]').html(html);

});

}

});
";

    }

    /* ----------------------- JS ----------------------- */

    private function get_poll_css()
    {

        return "
.wp-poll-bar {
    height: 12px;
    background: #0073aa;
    margin: 4px 0;
}
.wp-poll-result {
    margin-bottom: 8px;
}
.wp-poll-count {
    margin-left: 8px;
    color: #555;
}
.wp-poll-container{max-width:600px;margin:20px auto;padding:20px;border:1px solid #ddd;border-radius:6px}
.poll-option{padding:10px;margin:5px 0}
.poll-submit{margin-top:10px}
";

    }
    private function sanitize_single_ip($input) {
        // Sanitize to remove any surrounding characters
        $ip = sanitize_text_field(trim($input));

        // Validate IP format (Prevents SQL injection or invalid data)
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }

        return false;
    }

    private function get_client_ip() {
        // Priority order for proxy headers.
        // If running behind a proxy, ensure your server strips these headers
        // from untrusted connections to prevent spoofing.

        // 1. Check X-Real-IP (Common with Nginx/HAProxy)
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $ip = $this->sanitize_single_ip($_SERVER['HTTP_X_REAL_IP']);
            if ($ip) {
                return $ip;
            }
        }

        // 2. Check X-Forwarded-For (Can contain a list: "client, proxy1, proxy2")
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            // Get the first IP in the chain (the original client)
            $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $client_ip = trim($ips[0]);
            $ip = $this->sanitize_single_ip($client_ip);
            if ($ip) {
                return $ip;
            }
        }

        // 3. Check Client-IP (Some older proxies/load balancers)
        if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
            $ip = $this->sanitize_single_ip($_SERVER['HTTP_CLIENT_IP']);
            if ($ip) {
                return $ip;
            }
        }

        // 4. Fallback to REMOTE_ADDR (Direct connection or fallback)
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = $this->sanitize_single_ip($_SERVER['REMOTE_ADDR']);
            if ($ip) {
                return $ip;
            }
        }

        // Default fallback
        return '127.0.0.1';
    }

    /**
     * Handles an AJAX poll submission.
     *
     * @return void
     */
    public function submit_poll()
    {
        // 1. Verify nonce – protects against CSRF.
        check_ajax_referer('poll_nonce', 'nonce');

        global $wpdb;

        // 2. Sanitize the incoming data.
        $poll_id = absint($_POST['poll_id'] ?? 0);
        $option_id = absint($_POST['option_id'] ?? 0);

        // Basic sanity check – you can add more validation if you like.
        if ($poll_id <= 0 || $option_id < 0) {
            wp_send_json_error(__('Invalid poll or option ID.', 'your-textdomain'));
        }

        // 3. Get the visitor's IP address.
        $ip_address = sanitize_text_field($this->get_client_ip());

        // 4. Check if this IP has already voted on this poll.
        $existing_vote = $wpdb->get_var(
            $wpdb->prepare(
                "
            SELECT COUNT(*) FROM {$wpdb->prefix}poll_votes
            WHERE poll_id = %d
              AND ip_address = %s
            ",
                $poll_id,
                $ip_address
            )
        );

        if ($existing_vote) {
            // IP has already voted – return an error.
            wp_send_json_success(__('You cannot vote in this poll, your vote has been cast.', 'your-textdomain'));
        }

        // 5. Insert the new vote.
        $wpdb->insert(
            $wpdb->prefix . 'poll_votes',
            [
                'poll_id' => $poll_id,
                'option_id' => $option_id,
                'user_id' => is_user_logged_in() ? get_current_user_id() : null,
                'ip_address' => $ip_address,
                'created_at' => current_time('mysql', 1), // optional timestamp
            ],
            [
                '%d',   // poll_id
                '%d',   // option_id
                '%d',   // user_id (nullable)
                '%s',   // ip_address
                '%s',   // created_at
            ]
        );

        // 6. Return success.
        wp_send_json_success(__('Your vote has been recorded.', 'your-textdomain'));
    }

    /* ----------------------- OPTIMIZED RESULTS ----------------------- */

    public function get_poll_results()
    {

        check_ajax_referer('poll_nonce', 'nonce');

        global $wpdb;

        $poll_id = absint($_POST['poll_id']);

        $poll = $wpdb->get_row($wpdb->prepare(
            "SELECT options FROM {$wpdb->prefix}polls WHERE poll_id=%d",
            $poll_id
        ));

        if (!$poll) wp_send_json_error();

        $options = json_decode($poll->options, true);

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_id, COUNT(*) votes
FROM {$wpdb->prefix}poll_votes
WHERE poll_id=%d
GROUP BY option_id",
            $poll_id
        ), ARRAY_A);

        $map = [];

        foreach ($rows as $r) {
            $map[$r['option_id']] = $r['votes'];
        }

        $results = [];
        $total = 0;

        foreach ($options as $i => $opt) {

            $votes = $map[$i] ?? 0;

            $results[$i] = [
                'option' => $opt,
                'votes' => $votes
            ];

            $total += $votes;

        }

        foreach ($results as &$r) {
            $r['percentage'] = $total ? round(($r['votes'] / $total) * 100, 2) : 0;
        }

        wp_send_json_success([
            'results' => $results,
            'total_votes' => $total
        ]);

    }

    public function display_poll_results_shortcode($atts)
    {
        $atts = shortcode_atts(['id' => 0], $atts);
        $poll = get_post($atts['id']);

        if (!$poll) {
            return '';
        }

        $options = get_post_meta($poll->ID, 'poll_options', true);
        if (!is_array($options)) {
            return '';
        }

        // Grab the visitor's IP (the same logic you use in submit_poll()).
        $ip_address = sanitize_text_field($this->get_client_ip());

        global $wpdb;

        // 1️⃣  Does this visitor already have a vote for this poll?
        $has_voted = $wpdb->get_var(
            $wpdb->prepare(
                "
            SELECT COUNT(*) FROM {$wpdb->prefix}poll_votes
            WHERE poll_id = %d
              AND (ip_address = %s OR user_id = %d)
            ",
                $poll->ID,
                $ip_address,
                is_user_logged_in() ? get_current_user_id() : 0
            )
        );

        ob_start();

        echo '<div class="wp-poll-container" data-poll-id="' . esc_attr($poll->ID) . '">';
            $votes = $wpdb->get_results(
                $wpdb->prepare(
                    "
                SELECT option_id, COUNT(*) AS cnt
                FROM {$wpdb->prefix}poll_votes
                WHERE poll_id = %d
                GROUP BY option_id
                ",
                    $poll->ID
                ),
                ARRAY_A
            );

            // Convert to an easy‑to‑read map: option_id => count.
            $vote_counts = [];
            foreach ($votes as $row) {
                $vote_counts[(int)$row['option_id']] = (int)$row['cnt'];
            }

            // Total votes – used for percentages.
            $total_votes = array_sum($vote_counts);

            echo '<div class="wp-poll-results">';
            echo '<h4>' . esc_html__('Poll results', 'your-textdomain') . '</h4>';

            foreach ($options as $i => $opt) {
                $cnt = $vote_counts[$i] ?? 0;
                $pct = $total_votes ? round(($cnt / $total_votes) * 100, 1) : 0;
                $bar = esc_attr($pct); // percentage for the CSS bar

                echo '<div class="wp-poll-result">';
                echo '<span class="wp-poll-option">' . esc_html($opt) . '</span>';

                // Simple horizontal bar.
                echo '<div class="wp-poll-bar" style="width:' . $bar . '%;"></div>';

                // Optional: show numbers.
                echo '<span class="wp-poll-count">' . esc_html($cnt) . ' (' . esc_html($pct) . '%)</span>';
                echo '</div>';
            }

            echo '</div>'; // .wp-poll-results

        echo '</div>'; // .wp-poll-container

        return ob_get_clean();
    }

    /**
     * Render a poll – form or results depending on whether the visitor has voted.
     *
     * @param array $atts Shortcode attributes. Expected: id (post ID of the poll).
     * @return string HTML markup.
     */
    public function display_poll_shortcode($atts)
    {
        $atts = shortcode_atts(['id' => 0], $atts);
        $poll = get_post($atts['id']);

        if (!$poll) {
            return '';
        }

        $options = get_post_meta($poll->ID, 'poll_options', true);
        if (!is_array($options)) {
            return '';
        }

        // Grab the visitor's IP (the same logic you use in submit_poll()).
        $ip_address = sanitize_text_field($this->get_client_ip());

        global $wpdb;

        // 1️⃣  Does this visitor already have a vote for this poll?
        $has_voted = $wpdb->get_var(
            $wpdb->prepare(
                "
            SELECT COUNT(*) FROM {$wpdb->prefix}poll_votes
            WHERE poll_id = %d
              AND (ip_address = %s OR user_id = %d)
            ",
                $poll->ID,
                $ip_address,
                is_user_logged_in() ? get_current_user_id() : 0
            )
        );

        ob_start();

        echo '<div class="wp-poll-container" data-poll-id="' . esc_attr($poll->ID) . '">';

        /* ────────────────────────────────────────
           2️⃣  Show the form if the user hasn't voted
        ──────────────────────────────────────── */
        if (!$has_voted) {

            echo '<form class="poll-form">';
            echo '<input type="hidden" name="poll_id" value="' . esc_attr($poll->ID) . '">';

            foreach ($options as $i => $opt) {
                echo '<div class="poll-option"><label>';
                echo '<input type="radio" name="poll_option" value="' . esc_attr($i) . '"> ';
                echo esc_html($opt);
                echo '</label></div>';
            }

            echo '<button type="submit" class="wp-poll-submit">' . esc_html__('Vote', 'your-textdomain') . '</button>';
            echo '</form>';

            /* ────────────────────────────────────────
               3️⃣  Show results if the user has voted
            ──────────────────────────────────────── */
        } else {

            // Grab all votes for this poll.
            $votes = $wpdb->get_results(
                $wpdb->prepare(
                    "
                SELECT option_id, COUNT(*) AS cnt
                FROM {$wpdb->prefix}poll_votes
                WHERE poll_id = %d
                GROUP BY option_id
                ",
                    $poll->ID
                ),
                ARRAY_A
            );

            // Convert to an easy‑to‑read map: option_id => count.
            $vote_counts = [];
            foreach ($votes as $row) {
                $vote_counts[(int)$row['option_id']] = (int)$row['cnt'];
            }

            // Total votes – used for percentages.
            $total_votes = array_sum($vote_counts);

            echo '<div class="wp-poll-results">';
            echo '<h4>' . esc_html__('Poll results', 'your-textdomain') . '</h4>';

            foreach ($options as $i => $opt) {
                $cnt = $vote_counts[$i] ?? 0;
                $pct = $total_votes ? round(($cnt / $total_votes) * 100, 1) : 0;
                $bar = esc_attr($pct); // percentage for the CSS bar

                echo '<div class="wp-poll-result">';
                echo '<span class="wp-poll-option">' . esc_html($opt) . '</span>';

                // Simple horizontal bar.
                echo '<div class="wp-poll-bar" style="width:' . $bar . '%;"></div>';

                // Optional: show numbers.
                echo '<span class="wp-poll-count">' . esc_html($cnt) . ' (' . esc_html($pct) . '%)</span>';
                echo '</div>';
            }

            echo '</div>'; // .wp-poll-results
        }

        echo '</div>'; // .wp-poll-container

        return ob_get_clean();
    }

}

new WP_Poll_Plugin();