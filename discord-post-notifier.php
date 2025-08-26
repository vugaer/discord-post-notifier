<?php
/**
 * Plugin Name: Discord Post Notifier
 * Description: Sends Discord embeds when posts or docs are published/updated (debounced to avoid duplicates). Includes test webhook + inline debug output.
 * Version: 0.1
 * Author: @vugaer
 */

if (!defined('ABSPATH')) {
    exit;
}

class DiscordPostNotifier {

    private $option_name = 'discord_post_notifier_settings';
    private $transient_key = 'discord_post_notifier_last_send';

    private $colors = array(
        3447003,   // Blue
        3066993,   // Green
        15105570,  // Orange
        15158332,  // Red
        10181046,  // Purple
        1752220    // Teal
    );

    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'settings_init'));
        add_action('transition_post_status', array($this, 'handle_post_status_change'), 10, 3);
        add_action('wp_ajax_test_discord_webhook', array($this, 'test_webhook'));
    }

    public function add_admin_menu() {
        add_options_page(
            'Discord Post Notifier',
            'Discord Notifier',
            'manage_options',
            'discord-post-notifier',
            array($this, 'options_page')
        );
    }

    public function settings_init() {
        register_setting('discord_post_notifier', $this->option_name);

        add_settings_section(
            'discord_post_notifier_section',
            __('Discord Webhook Settings', 'wordpress'),
            '__return_false',
            'discord_post_notifier'
        );

        add_settings_field(
            'webhook_url',
            __('Discord Webhook URL', 'wordpress'),
            array($this, 'webhook_url_render'),
            'discord_post_notifier',
            'discord_post_notifier_section'
        );

        add_settings_field(
            'thumbnail_url',
            __('Thumbnail Image URL', 'wordpress'),
            array($this, 'thumbnail_url_render'),
            'discord_post_notifier',
            'discord_post_notifier_section'
        );
    }

    public function webhook_url_render() {
        $options = get_option($this->option_name);
        $webhook_url = isset($options['webhook_url']) ? $options['webhook_url'] : '';
        ?>
        <input type='url' id='webhook_url' name='<?php echo $this->option_name; ?>[webhook_url]' value='<?php echo esc_attr($webhook_url); ?>' style='width: 100%; max-width: 500px;'>
        <p class="description">Enter your Discord webhook URL</p>
        <?php
    }

    public function thumbnail_url_render() {
        $options = get_option($this->option_name);
        $thumbnail_url = isset($options['thumbnail_url']) ? $options['thumbnail_url'] : '';
        ?>
        <input type='url' id='thumbnail_url' name='<?php echo $this->option_name; ?>[thumbnail_url]' value='<?php echo esc_attr($thumbnail_url); ?>' style='width: 100%; max-width: 500px;'>
        <p class="description">Enter an image URL to be used as the embed thumbnail</p>
        <?php
    }

    public function options_page() {
        $options = get_option($this->option_name);
        ?>
        <form action='options.php' method='post'>
            <h2>Discord Post Notifier Settings</h2>
            <?php
            settings_fields('discord_post_notifier');
            do_settings_sections('discord_post_notifier');
            submit_button();
            ?>
        </form>

        <?php if (!empty($options['webhook_url'])): ?>
            <button id="test-discord-webhook" class="button button-primary">Send Test Webhook</button>
            <pre id="discord-json-output" style="background:#111;color:#0f0;padding:10px;max-height:300px;overflow:auto;"></pre>

            <script type="text/javascript">
                jQuery(document).ready(function($) {
                    $('#test-discord-webhook').on('click', function(e) {
                        e.preventDefault();
                        $('#discord-json-output').text("Sending test...");
                        $.post(ajaxurl, {
                            action: 'test_discord_webhook',
                            webhook_url: $('#webhook_url').val(),
                            thumbnail_url: $('#thumbnail_url').val()
                        }, function(response) {
                            if (response.success && response.data.json) {
                                $('#discord-json-output').text(JSON.stringify(response.data.json, null, 2));
                            } else {
                                $('#discord-json-output').text("Error: " + response.data);
                            }
                        });
                    });
                });
            </script>
        <?php endif; ?>
        <?php
    }

    public function handle_post_status_change($new_status, $old_status, $post) {
        if (!in_array($post->post_type, array('post', 'docs'))) {
            return;
        }

        if (in_array($post->post_status, array('auto-draft', 'inherit')) || wp_is_post_revision($post)) {
            return;
        }

        $options = get_option($this->option_name);
        if (empty($options['webhook_url'])) {
            return;
        }

        $is_new_post = ($old_status !== 'publish' && $new_status === 'publish');
        $is_updated_post = ($old_status === 'publish' && $new_status === 'publish');

        if ($is_new_post || $is_updated_post) {
            $this->debounced_send($post, $options);
        }
    }

    private function debounced_send($post, $options) {
        if (get_transient($this->transient_key)) {
            return;
        }
        $this->send_discord_embed($post, $options['webhook_url'], false, $options['thumbnail_url']);
        set_transient($this->transient_key, 1, 3);
    }

    public function send_discord_embed($post, $webhook_url, $is_test = false, $thumbnail_url = '') {
        $post_title = $is_test ? 'Test Post Title' : get_the_title($post);
        $post_url   = $is_test ? home_url('/test-post/') : get_permalink($post);
        $post_date  = $is_test ? current_time('F j, Y \a\t g:i A') : get_the_date('F j, Y \a\t g:i A', $post);

        $post_excerpt = $is_test
            ? 'This is a test excerpt.'
            : (!empty($post->post_excerpt)
                ? strip_tags($post->post_excerpt)
                : wp_trim_words(strip_tags($post->post_content), 30, '...'));

        $color = $this->colors[array_rand($this->colors)];

        $embed = array(
            'embeds' => array(
                array(
                    'title' => $post_title,
                    'description' => $post_excerpt,
                    'color' => $color,
                    'url'   => $post_url,
                    'fields' => array(
                        array(
                            'name' => 'Post URL:',
                            'value' => '[Click here to access](' . $post_url . ')',
                            'inline' => true
                        ),
                        array(
                            'name' => 'Publication Date:',
                            'value' => $post_date,
                            'inline' => false
                        )
                    ),
                    'thumbnail' => array(
                        'url' => !empty($thumbnail_url) ? $thumbnail_url : ''
                    ),
                    'footer' => array(
                        'text' => 'Drillica by @vugaer'
                    )
                )
            )
        );

        wp_remote_post($webhook_url, array(
            'body'    => json_encode($embed),
            'headers' => array('Content-Type' => 'application/json'),
            'timeout' => 15
        ));

        // For test, return JSON payload so UI can display it
        if ($is_test) {
            return $embed;
        }
    }

    public function test_webhook() {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        $webhook_url   = sanitize_url($_POST['webhook_url']);
        $thumbnail_url = sanitize_url($_POST['thumbnail_url']);
        $embed = $this->send_discord_embed(null, $webhook_url, true, $thumbnail_url);
        wp_send_json_success(array(
            'message' => 'Test embed sent!',
            'json'    => $embed
        ));
    }
}

new DiscordPostNotifier();
