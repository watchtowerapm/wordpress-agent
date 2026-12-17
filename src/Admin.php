<?php

namespace Watchtower\WordPress;

/**
 * The settings screen (Settings → Watchtower, or Network Admin → Settings on multisite), its
 * actions, and the Site Health checks.
 */
final class Admin
{
    public const PAGE = 'watchtower-apm';

    private const SOURCES = [
        'default' => 'Default',
        'site' => 'Set here',
        'panel' => 'From the Watchtower panel',
        'constant' => 'From wp-config.php',
    ];

    public static function register(): void
    {
        add_action(is_multisite() ? 'network_admin_menu' : 'admin_menu', [self::class, 'menu']);
        add_action('admin_post_watchtower_apm_save', [self::class, 'save']);
        add_action('admin_post_watchtower_apm_connect', [self::class, 'connect']);
        add_action('admin_init', [self::class, 'repair']);
        add_filter('site_status_tests', [self::class, 'healthTests']);
        add_filter((is_multisite() ? 'network_admin_' : '') . 'plugin_action_links_' . plugin_basename(WATCHTOWER_APM_FILE), [self::class, 'actionLinks']);
    }

    private static function capability(): string
    {
        return is_multisite() ? 'manage_network_options' : 'manage_options';
    }

    private static function url(array $args = []): string
    {
        $base = is_multisite() ? network_admin_url('settings.php') : admin_url('options-general.php');

        return add_query_arg(array_merge(['page' => self::PAGE], $args), $base);
    }

    public static function menu(): void
    {
        add_submenu_page(is_multisite() ? 'settings.php' : 'options-general.php', 'Watchtower APM', 'Watchtower', self::capability(), self::PAGE, [self::class, 'render']);
    }

    /** @param mixed $links */
    public static function actionLinks($links)
    {
        if (is_array($links)) {
            array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Settings', 'watchtower-apm') . '</a>');
        }

        return $links;
    }

    /** Rewrite the loader and the cron event when they went missing or are from an older version. */
    public static function repair(): void
    {
        if (! current_user_can(self::capability()) || wp_doing_ajax()) {
            return;
        }

        if (Lifecycle::loaderStatus() === 'outdated' || (Lifecycle::loaderStatus() === 'missing' && is_writable(WPMU_PLUGIN_DIR))) {
            Lifecycle::writeLoader();
        }

        if (Settings::get('token') !== '' && ! (defined('WATCHTOWER_DISABLED') && WATCHTOWER_DISABLED)) {
            Lifecycle::schedule();
        }
    }

    public static function save(): void
    {
        if (! current_user_can(self::capability())) {
            wp_die(esc_html__('You may not change these settings.', 'watchtower-apm'), 403);
        }

        check_admin_referer('watchtower_apm_save');

        $in = wp_unslash($_POST);
        $local = Settings::local();

        $token = isset($in['token']) ? trim((string) $in['token']) : '';

        if ($token !== '') {
            $local['token'] = sanitize_text_field($token);
            delete_site_option(Settings::OPTION_SESSION);
            Settings::updateState(['unauthorized_until' => null, 'last_error' => null]);
        } elseif (! empty($in['token_clear'])) {
            unset($local['token']);
            delete_site_option(Settings::OPTION_SESSION);
        }

        foreach (['sample_requests', 'sample_exceptions', 'sample_scheduled_tasks'] as $key) {
            if (isset($in[$key]) && is_numeric($in[$key])) {
                $local[$key] = max(0, min(100, (float) $in[$key])) / 100;
            }
        }

        foreach (['ignore_queries', 'ignore_outgoing_requests', 'ignore_warnings', 'ignore_heartbeat', 'request_bodies', 'source_code', 'trace_header', 'browser_script', 'remote_settings'] as $key) {
            $local[$key] = ! empty($in[$key]);
        }

        foreach (['ignore_paths', 'ignore_plugins', 'hidden_fields'] as $key) {
            if (isset($in[$key])) {
                $local[$key] = Settings::cast($key, sanitize_textarea_field((string) $in[$key]));
            }
        }

        foreach (['user_details', 'ip', 'query_limit'] as $key) {
            if (isset($in[$key]) && ($value = Settings::cast($key, $in[$key])) !== null) {
                $local[$key] = $value;
            }
        }

        update_site_option(Settings::OPTION_LOCAL, $local);
        Settings::flush();

        if (Settings::get('token') !== '') {
            Lifecycle::schedule();
        }

        wp_safe_redirect(self::url(['saved' => 1]));
        exit;
    }

    /** "Test connection" and "Sync now": sign in again, which also fetches the panel's settings. */
    public static function connect(): void
    {
        if (! current_user_can(self::capability())) {
            wp_die(esc_html__('You may not change these settings.', 'watchtower-apm'), 403);
        }

        check_admin_referer('watchtower_apm_connect');

        $buffer = Buffer::forSite();
        $result = $buffer !== null ? (new Sender($buffer))->signIn() : 'failed';

        if ($buffer !== null && is_array($result)) {
            (new Sender($buffer))->run(true);
        }

        wp_safe_redirect(self::url(['connected' => is_array($result) ? 'ok' : (string) $result]));
        exit;
    }

    public static function render(): void
    {
        if (! current_user_can(self::capability())) {
            return;
        }

        Settings::flush();
        $s = Settings::all();
        $state = Settings::state();
        $blocked = Plugin::blocked();

        echo '<div class="wrap watchtower-apm"><h1>Watchtower APM</h1>';
        echo '<style>.watchtower-apm .wt-source{color:#646970;font-size:12px;margin-left:8px}.watchtower-apm .wt-status{max-width:780px;padding:12px 16px;background:#fff;border:1px solid #dcdcde;border-radius:4px;margin:16px 0}.watchtower-apm .description{max-width:640px}</style>';

        if (isset($_GET['saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved.', 'watchtower-apm') . '</p></div>';
        }

        if (isset($_GET['connected'])) {
            $messages = [
                'ok' => __('Connected. Settings from the panel are up to date.', 'watchtower-apm'),
                'unauthorized' => __('Watchtower did not accept this token. Copy it again from the panel.', 'watchtower-apm'),
                'paused' => __('Collection is paused for this environment in the panel.', 'watchtower-apm'),
                'no-token' => __('Enter a token first.', 'watchtower-apm'),
                'failed' => __('Could not reach Watchtower. Your host may block outgoing connections.', 'watchtower-apm'),
            ];
            $key = sanitize_key((string) $_GET['connected']);
            $class = $key === 'ok' ? 'notice-success' : 'notice-warning';
            echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($messages[$key] ?? $messages['failed']) . '</p></div>';
        }

        self::renderStatus($blocked, $state);

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('watchtower_apm_save');
        echo '<input type="hidden" name="action" value="watchtower_apm_save">';

        echo '<h2>' . esc_html__('Connection', 'watchtower-apm') . '</h2><table class="form-table" role="presentation">';
        self::row('token', __('Environment token', 'watchtower-apm'), Settings::source('token') === 'constant'
            ? '<code>WATCHTOWER_TOKEN</code>'
            : '<input type="password" name="token" class="regular-text" autocomplete="off" placeholder="' . esc_attr($s['token'] !== '' ? __('Saved. Enter a new one to replace it.', 'watchtower-apm') : '') . '">'
                . ($s['token'] !== '' ? ' <label><input type="checkbox" name="token_clear" value="1"> ' . esc_html__('Remove', 'watchtower-apm') . '</label>' : '')
                . '<p class="description">' . esc_html__('From the Watchtower panel: your application, then its environment. Nothing is sent before a token is set.', 'watchtower-apm') . '</p>');
        self::row('remote_settings', __('Settings from the panel', 'watchtower-apm'), self::checkbox('remote_settings', $s['remote_settings'], __('Let the Watchtower panel change these settings', 'watchtower-apm'))
            . '<p class="description">' . esc_html__('The panel can only make privacy settings stricter than what you choose here.', 'watchtower-apm') . '</p>');
        echo '</table>';

        echo '<h2>' . esc_html__('Sampling', 'watchtower-apm') . '</h2>';
        echo '<p class="description">' . esc_html__('Each recorded event counts toward your plan. With everything on, a WooCommerce page uses about 60 to 130 events, mostly its queries.', 'watchtower-apm') . '</p>';
        echo '<table class="form-table" role="presentation">';
        self::row('sample_requests', __('Requests', 'watchtower-apm'), self::percent('sample_requests', $s['sample_requests']));
        self::row('sample_exceptions', __('Errors on requests left out', 'watchtower-apm'), self::percent('sample_exceptions', $s['sample_exceptions']));
        self::row('sample_scheduled_tasks', __('Cron runs', 'watchtower-apm'), self::percent('sample_scheduled_tasks', $s['sample_scheduled_tasks']));
        echo '</table>';

        echo '<h2>' . esc_html__('Leave out', 'watchtower-apm') . '</h2><table class="form-table" role="presentation">';
        self::row('ignore_queries', __('Database queries', 'watchtower-apm'), self::checkbox('ignore_queries', $s['ignore_queries'], __('Leave out queries', 'watchtower-apm')));
        self::row('ignore_outgoing_requests', __('Outgoing HTTP', 'watchtower-apm'), self::checkbox('ignore_outgoing_requests', $s['ignore_outgoing_requests'], __('Leave out outgoing calls', 'watchtower-apm')));
        self::row('ignore_warnings', __('PHP warnings', 'watchtower-apm'), self::checkbox('ignore_warnings', $s['ignore_warnings'], __('Leave out warnings, notices and deprecations', 'watchtower-apm')));
        self::row('ignore_heartbeat', __('Heartbeat', 'watchtower-apm'), self::checkbox('ignore_heartbeat', $s['ignore_heartbeat'], __('Leave out wp-admin heartbeat calls', 'watchtower-apm')));
        self::row('ignore_paths', __('Paths', 'watchtower-apm'), self::textarea('ignore_paths', $s['ignore_paths'], __('One per line. Requests whose path starts with one are not recorded at all, e.g. /wp-json/my-plugin/ping', 'watchtower-apm')));
        self::row('ignore_plugins', __('Plugins and themes', 'watchtower-apm'), self::textarea('ignore_plugins', $s['ignore_plugins'], __('One folder name per line, e.g. wordfence. Their queries, calls and errors are not recorded.', 'watchtower-apm')));
        self::row('query_limit', __('Queries kept per request', 'watchtower-apm'), '<input type="number" min="0" max="100000" name="query_limit" value="' . esc_attr((string) $s['query_limit']) . '" class="small-text"><p class="description">' . esc_html__('Past this, queries are only counted.', 'watchtower-apm') . '</p>');
        echo '</table>';

        echo '<h2>' . esc_html__('Privacy', 'watchtower-apm') . '</h2>';
        echo '<p class="description">' . esc_html__('Values in SQL, URL query strings, emails, phone and card numbers are removed on this site, before anything is sent.', 'watchtower-apm') . '</p>';
        echo '<table class="form-table" role="presentation">';
        self::row('user_details', __('Logged-in users', 'watchtower-apm'), self::select('user_details', $s['user_details'], [
            'none' => __('Nothing', 'watchtower-apm'),
            'id' => __('ID only', 'watchtower-apm'),
            'id_role' => __('ID and role', 'watchtower-apm'),
            'name' => __('ID and display name', 'watchtower-apm'),
            'full' => __('ID, display name and username', 'watchtower-apm'),
        ]));
        self::row('ip', __('Visitor IP address', 'watchtower-apm'), self::select('ip', $s['ip'], [
            'none' => __('Not sent', 'watchtower-apm'),
            'network' => __('Network only (last part removed)', 'watchtower-apm'),
            'full' => __('Full address', 'watchtower-apm'),
        ]));
        self::row('request_bodies', __('Form data', 'watchtower-apm'), self::checkbox('request_bodies', $s['request_bodies'], __('Send submitted form fields, with sensitive fields hidden', 'watchtower-apm')));
        self::row('hidden_fields', __('Hidden fields', 'watchtower-apm'), self::textarea('hidden_fields', $s['hidden_fields'], __('Form fields whose names contain one of these are never sent.', 'watchtower-apm')));
        self::row('source_code', __('Code around errors', 'watchtower-apm'), self::checkbox('source_code', $s['source_code'], __('Send a few lines of plugin and theme code around each error', 'watchtower-apm')));
        echo '</table>';

        echo '<h2>' . esc_html__('Tracing', 'watchtower-apm') . '</h2><table class="form-table" role="presentation">';
        self::row('trace_header', __('Trace header', 'watchtower-apm'), self::checkbox('trace_header', $s['trace_header'], __('Join the trace of the page that made the call (traceparent)', 'watchtower-apm')));
        self::row('browser_script', __('Browser script', 'watchtower-apm'), self::checkbox('browser_script', $s['browser_script'], __('Add the Watchtower browser script: page views, load times and JavaScript errors, cached pages included', 'watchtower-apm')));
        echo '</table>';

        submit_button();
        echo '</form></div>';
    }

    /** @param array<string, mixed> $state */
    private static function renderStatus(?string $blocked, array $state): void
    {
        $lines = [
            'no-token' => __('Not connected. Enter the environment token from the Watchtower panel.', 'watchtower-apm'),
            'paused' => sprintf(__('Paused by Watchtower: %s', 'watchtower-apm'), (string) ($state['paused_message'] ?? '')),
            'unauthorized' => __('Watchtower did not accept the token. Nothing is collected until it is replaced.', 'watchtower-apm'),
            'self-disabled' => __('Switched off for an hour after repeated internal errors, so your site is not affected.', 'watchtower-apm'),
            'disabled' => __('Switched off by WATCHTOWER_DISABLED in wp-config.php.', 'watchtower-apm'),
        ];

        echo '<div class="wt-status"><p><strong>';

        if ($blocked !== null) {
            echo esc_html($lines[$blocked]);
        } elseif (! empty($state['connected_at'])) {
            echo esc_html(sprintf(__('Connected. Last sign-in %s ago.', 'watchtower-apm'), human_time_diff((int) $state['connected_at'])));
        } else {
            echo esc_html__('Collecting. The first sign-in happens with the first data sent.', 'watchtower-apm');
        }

        echo '</strong></p>';

        $notes = [];

        if (Sensors\Queries::savedQueriesOff()) {
            $notes[] = __('SAVEQUERIES is set to false in wp-config.php, so queries are not recorded.', 'watchtower-apm');
        }

        if (Lifecycle::loaderStatus() !== 'ok') {
            $notes[] = __('The early loader is missing (wp-content/mu-plugins is not writable), so queries and errors from plugins that load before this one are not seen.', 'watchtower-apm');
        }

        if (! function_exists('fastcgi_finish_request') && ! function_exists('litespeed_finish_request')) {
            $notes[] = __('This server can\'t send after the response, so data is sent by WP-Cron, about once a minute.', 'watchtower-apm');
        }

        foreach ($notes as $note) {
            echo '<p>' . esc_html($note) . '</p>';
        }

        if ((string) Settings::get('token') !== '') {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('watchtower_apm_connect');
            echo '<input type="hidden" name="action" value="watchtower_apm_connect">';
            submit_button(__('Test connection and sync settings', 'watchtower-apm'), 'secondary', 'submit', false);
            echo '</form>';
        }

        echo '</div>';
    }

    private static function row(string $key, string $label, string $field): void
    {
        $source = Settings::source($key);
        $badge = $source !== 'default' ? '<span class="wt-source">' . esc_html(self::SOURCES[$source]) . '</span>' : '';
        $locked = $source === 'constant' || $source === 'panel';

        if ($locked && $key !== 'token') {
            $field = '<fieldset disabled>' . $field . '</fieldset>';
        }

        echo '<tr><th scope="row"><label for="wt-' . esc_attr($key) . '">' . esc_html($label) . '</label>' . $badge . '</th><td>' . $field . '</td></tr>';
    }

    /** @param mixed $value */
    private static function checkbox(string $key, $value, string $label): string
    {
        return '<label><input type="checkbox" id="wt-' . esc_attr($key) . '" name="' . esc_attr($key) . '" value="1"' . checked((bool) $value, true, false) . '> ' . esc_html($label) . '</label>';
    }

    /** @param mixed $value */
    private static function percent(string $key, $value): string
    {
        return '<input type="number" id="wt-' . esc_attr($key) . '" name="' . esc_attr($key) . '" min="0" max="100" step="0.1" value="' . esc_attr((string) round((float) $value * 100, 2)) . '" class="small-text"> %';
    }

    /** @param mixed $value */
    private static function textarea(string $key, $value, string $help): string
    {
        return '<textarea id="wt-' . esc_attr($key) . '" name="' . esc_attr($key) . '" rows="3" class="large-text code">' . esc_textarea(implode("\n", (array) $value)) . '</textarea><p class="description">' . esc_html($help) . '</p>';
    }

    /**
     * @param mixed $value
     * @param array<string, string> $options
     */
    private static function select(string $key, $value, array $options): string
    {
        $html = '<select id="wt-' . esc_attr($key) . '" name="' . esc_attr($key) . '">';

        foreach ($options as $option => $label) {
            $html .= '<option value="' . esc_attr($option) . '"' . selected((string) $value, $option, false) . '>' . esc_html($label) . '</option>';
        }

        return $html . '</select>';
    }

    /** @param mixed $tests */
    public static function healthTests($tests)
    {
        if (is_array($tests)) {
            $tests['direct']['watchtower_apm'] = ['label' => 'Watchtower APM', 'test' => [self::class, 'healthTest']];
        }

        return $tests;
    }

    /** @return array<string, mixed> */
    public static function healthTest(): array
    {
        $blocked = Plugin::blocked();
        $state = Settings::state();
        $buffer = Buffer::forSite();
        $result = [
            'label' => __('Watchtower APM is collecting', 'watchtower-apm'),
            'status' => 'good',
            'badge' => ['label' => __('Performance', 'watchtower-apm'), 'color' => 'blue'],
            'description' => '<p>' . esc_html__('Requests, queries, errors, outgoing calls and cron runs are sent to Watchtower.', 'watchtower-apm') . '</p>',
            'actions' => '<a href="' . esc_url(self::url()) . '">' . esc_html__('Watchtower settings', 'watchtower-apm') . '</a>',
            'test' => 'watchtower_apm',
        ];

        if ($blocked === 'no-token') {
            return ['label' => __('Watchtower APM is not connected', 'watchtower-apm'), 'status' => 'recommended', 'description' => '<p>' . esc_html__('Enter the environment token to start monitoring.', 'watchtower-apm') . '</p>'] + $result;
        }

        if ($blocked === 'unauthorized') {
            return ['label' => __('Watchtower APM token was refused', 'watchtower-apm'), 'status' => 'critical'] + $result;
        }

        if ($blocked !== null) {
            return ['label' => __('Watchtower APM is paused', 'watchtower-apm'), 'status' => 'recommended', 'description' => '<p>' . esc_html((string) ($state['paused_message'] ?? $blocked)) . '</p>'] + $result;
        }

        if ($buffer === null || ! $buffer->prepare()) {
            return ['label' => __('Watchtower APM cannot write its buffer', 'watchtower-apm'), 'status' => 'critical', 'description' => '<p>' . esc_html__('The uploads folder is not writable, so nothing can be collected. Set WATCHTOWER_BUFFER_PATH to a writable folder.', 'watchtower-apm') . '</p>'] + $result;
        }

        if (($state['last_error'] ?? '') === 'network' && (int) ($state['last_error_at'] ?? 0) > time() - 3600) {
            return ['label' => __('Watchtower APM cannot reach Watchtower', 'watchtower-apm'), 'status' => 'recommended', 'description' => '<p>' . esc_html__('Data is kept for up to 6 hours and sent once the connection works. Your host may block outgoing connections.', 'watchtower-apm') . '</p>'] + $result;
        }

        if (Sensors\Queries::savedQueriesOff() || Lifecycle::loaderStatus() !== 'ok') {
            return ['label' => __('Watchtower APM misses some data', 'watchtower-apm'), 'status' => 'recommended', 'description' => '<p>' . esc_html__('Open the Watchtower settings to see what is missing and why.', 'watchtower-apm') . '</p>'] + $result;
        }

        return $result;
    }
}
