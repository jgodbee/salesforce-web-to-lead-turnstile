<?php
/**
 * Plugin Name: Salesforce Web-to-Lead Turnstile
 * Description: Adds Cloudflare Turnstile protection to Brilliant Web-to-Lead for Salesforce forms.
 * Version: 0.1.0
 * Author: Joe Godbee
 * Text Domain: sf-w2l-turnstile
 */

if (!defined('ABSPATH')) {
    exit;
}

class SF_W2L_Turnstile {
    const OPTION_NAME = 'sf_w2l_turnstile_options';
    const SCRIPT_HANDLE = 'cloudflare-turnstile';

    public function __construct() {
        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_turnstile_script']);

        /**
         * Brilliant Web-to-Lead for Salesforce hook.
         * Injects the Turnstile widget into the rendered form markup.
         */
        add_filter('salesforce_w2l_form_html', [$this, 'inject_turnstile_widget'], 20, 1);

        /**
         * Brilliant Web-to-Lead for Salesforce hook.
         * Runs before the final Salesforce post data is submitted.
         */
        add_filter('salesforce_w2l_post_data', [$this, 'validate_turnstile_before_salesforce'], 5, 3);
    }

    public function add_settings_page() {
        add_options_page(
            'Salesforce Turnstile',
            'Salesforce Turnstile',
            'manage_options',
            'sf-w2l-turnstile',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings() {
        register_setting(
            'sf_w2l_turnstile_settings',
            self::OPTION_NAME,
            [$this, 'sanitize_options']
        );

        add_settings_section(
            'sf_w2l_turnstile_main',
            'Cloudflare Turnstile Settings',
            function () {
                echo '<p>Enter the Turnstile keys from the Cloudflare dashboard. The Site Key is public. The Secret Key is used server-side only.</p>';
            },
            'sf-w2l-turnstile'
        );

        add_settings_field(
            'site_key',
            'Site Key',
            [$this, 'render_site_key_field'],
            'sf-w2l-turnstile',
            'sf_w2l_turnstile_main'
        );

        add_settings_field(
            'secret_key',
            'Secret Key',
            [$this, 'render_secret_key_field'],
            'sf-w2l-turnstile',
            'sf_w2l_turnstile_main'
        );

        add_settings_field(
            'theme',
            'Theme',
            [$this, 'render_theme_field'],
            'sf-w2l-turnstile',
            'sf_w2l_turnstile_main'
        );
    }

    public function sanitize_options($input) {
        $existing = $this->get_options();

        $output = [];
        $output['site_key'] = isset($input['site_key']) ? sanitize_text_field($input['site_key']) : '';

        /**
         * Preserve the existing secret when the masked placeholder is submitted empty.
         */
        if (!empty($input['secret_key'])) {
            $output['secret_key'] = sanitize_text_field($input['secret_key']);
        } else {
            $output['secret_key'] = $existing['secret_key'] ?? '';
        }

        $allowed_themes = ['auto', 'light', 'dark'];
        $output['theme'] = isset($input['theme']) && in_array($input['theme'], $allowed_themes, true)
            ? $input['theme']
            : 'auto';

        return $output;
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1>Salesforce Web-to-Lead Turnstile</h1>
            <form method="post" action="options.php">
                <?php
                settings_fields('sf_w2l_turnstile_settings');
                do_settings_sections('sf-w2l-turnstile');
                submit_button();
                ?>
            </form>
        </div>
        <?php
    }

    public function render_site_key_field() {
        $options = $this->get_options();
        ?>
        <input
            type="text"
            name="<?php echo esc_attr(self::OPTION_NAME); ?>[site_key]"
            value="<?php echo esc_attr($options['site_key']); ?>"
            class="regular-text"
            autocomplete="off"
        />
        <?php
    }

    public function render_secret_key_field() {
        ?>
        <input
            type="password"
            name="<?php echo esc_attr(self::OPTION_NAME); ?>[secret_key]"
            value=""
            class="regular-text"
            autocomplete="new-password"
            placeholder="Leave blank to keep current secret"
        />
        <?php
    }

    public function render_theme_field() {
        $options = $this->get_options();
        $theme = $options['theme'] ?? 'auto';
        ?>
        <select name="<?php echo esc_attr(self::OPTION_NAME); ?>[theme]">
            <option value="auto" <?php selected($theme, 'auto'); ?>>Auto</option>
            <option value="light" <?php selected($theme, 'light'); ?>>Light</option>
            <option value="dark" <?php selected($theme, 'dark'); ?>>Dark</option>
        </select>
        <?php
    }

    public function enqueue_turnstile_script() {
        if (!$this->has_required_keys()) {
            return;
        }

        wp_enqueue_script(
            self::SCRIPT_HANDLE,
            'https://challenges.cloudflare.com/turnstile/v0/api.js',
            [],
            null,
            true
        );
    }

    public function inject_turnstile_widget($html) {
        if (!$this->has_required_keys()) {
            return $html;
        }

        /**
         * Prevent duplicate injection if the hook runs more than once.
         */
        if (strpos($html, 'cf-turnstile') !== false) {
            return $html;
        }

        $options = $this->get_options();

        $widget = sprintf(
            '<div class="sf_field sf_field_turnstile sf-w2l-turnstile-field"><div class="cf-turnstile" data-sitekey="%s" data-theme="%s"></div></div>',
            esc_attr($options['site_key']),
            esc_attr($options['theme'])
        );

        /**
         * Preferred placement: directly before the Brilliant plugin submit wrapper.
         */
        if (strpos($html, '<div class="w2lsubmit">') !== false) {
            return str_replace('<div class="w2lsubmit">', $widget . '<div class="w2lsubmit">', $html);
        }

        /**
         * Fallback placement: directly before the closing form tag.
         */
        if (strpos($html, '</form>') !== false) {
            return str_replace('</form>', $widget . '</form>', $html);
        }

        return $html . $widget;
    }

    public function validate_turnstile_before_salesforce($post, $form_id = null, $form_type = null) {
        if (!$this->has_required_keys()) {
            return $post;
        }

        /**
         * Only validate actual front-end POST submissions.
         */
        if (is_admin() || strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return $post;
        }

        $token = isset($_POST['cf-turnstile-response'])
            ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response']))
            : '';

        if (!$token) {
            $this->block_submission('Turnstile verification was missing. Please go back and try again.');
        }

        $verification = $this->verify_token($token);

        if (!$verification['success']) {
            $this->block_submission('Turnstile verification failed. Please go back and try again.');
        }

        /**
         * Do not send Cloudflare's token to Salesforce.
         */
        if (is_array($post)) {
            unset($post['cf-turnstile-response']);
        }

        return $post;
    }

    private function verify_token($token) {
        $options = $this->get_options();

        error_log('Turnstile saved site key preview: ' . substr($options['site_key'], 0, 6) . '...' . substr($options['site_key'], -4));
        error_log('Turnstile saved secret length: ' . strlen($options['secret_key']));
        error_log('Turnstile saved secret contains double dash: ' . (strpos($options['secret_key'], '--') !== false ? 'yes' : 'no'));

        $response = wp_remote_post(
            'https://challenges.cloudflare.com/turnstile/v0/siteverify',
            [
                'timeout' => 10,
                'body' => [
                    'secret'   => $options['secret_key'],
                    'response' => $token,
                    'remoteip' => $this->get_user_ip(),
                ],
            ]
        );

        if (is_wp_error($response)) {
            return [
                'success' => false,
                'error'   => $response->get_error_message(),
            ];
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        error_log('Turnstile Siteverify response: ' . print_r($body, true));

        if (!is_array($body)) {
            return [
                'success' => false,
                'error'   => 'Invalid Cloudflare response.',
            ];
        }

        return [
            'success' => !empty($body['success']),
            'error'   => $body['error-codes'] ?? [],
        ];
    }

    private function block_submission($message) {
        wp_die(
            esc_html($message),
            esc_html__('Security verification failed', 'sf-w2l-turnstile'),
            [
                'response'  => 403,
                'back_link' => true,
            ]
        );
    }

    private function get_options() {
        $defaults = [
            'site_key'   => '',
            'secret_key' => '',
            'theme'      => 'auto',
        ];

        $options = get_option(self::OPTION_NAME, []);

        return wp_parse_args(is_array($options) ? $options : [], $defaults);
    }

    private function has_required_keys() {
        $options = $this->get_options();

        return !empty($options['site_key']) && !empty($options['secret_key']);
    }

    private function get_user_ip() {
        /**
         * Prefer REMOTE_ADDR here. Avoid trusting spoofable forwarded headers by default.
         */
        return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    }
}

new SF_W2L_Turnstile();
