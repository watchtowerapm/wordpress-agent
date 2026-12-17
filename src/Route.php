<?php

namespace Watchtower\WordPress;

/**
 * Readable route names, few per site, because the panel groups requests and thresholds by them:
 * `/product/{product}`, `/wp-json/wc/v3/products/{id}`, `/wp-admin/edit.php?post_type=shop_order`.
 * A request that can't be named from WordPress's own state gets a generic name, never its raw URL,
 * so bots can't create endless routes.
 */
final class Route
{
    /** Admin query keys kept in the route; their values come from plugin code, not visitors. */
    private const ADMIN_KEYS = ['page', 'post_type', 'taxonomy', 'action', 'tab'];

    private const LOGIN_ACTIONS = ['login', 'logout', 'lostpassword', 'retrievepassword', 'resetpass', 'rp', 'register', 'postpass', 'confirmaction', 'confirm_admin_email'];

    /** @var string|null set by the REST dispatch filter */
    public static $restPattern;

    /** @var string|null set by template_include */
    public static $template;

    /** @var string|null REST handler, for route_action */
    public static $restHandler;

    /** @return array{path: string, action: string, kind: string} */
    public static function current(): array
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));

        if (self::$restPattern !== null || (defined('REST_REQUEST') && REST_REQUEST)) {
            return [
                'path' => '/wp-json' . (self::$restPattern !== null ? self::restPattern(self::$restPattern) : '/{unknown}'),
                'action' => (string) self::$restHandler,
                'kind' => 'rest',
            ];
        }

        if (isset($_GET['wc-ajax']) && is_string($_GET['wc-ajax'])) {
            $action = self::slug($_GET['wc-ajax']);
            $known = $action !== '' && function_exists('has_action') && has_action('wc_ajax_' . $action);

            return ['path' => '/?wc-ajax=' . ($known ? $action : 'unknown'), 'action' => '', 'kind' => 'ajax'];
        }

        if (defined('DOING_AJAX') && DOING_AJAX) {
            $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? self::slug($_REQUEST['action']) : '';
            $known = $action !== '' && function_exists('has_action') && (has_action('wp_ajax_' . $action) || has_action('wp_ajax_nopriv_' . $action));

            return ['path' => '/wp-admin/admin-ajax.php?action=' . ($known ? $action : 'unknown'), 'action' => '', 'kind' => 'ajax'];
        }

        if (function_exists('is_admin') && is_admin()) {
            global $pagenow;
            $page = is_string($pagenow) && $pagenow !== '' ? $pagenow : ($script ?: 'index.php');
            $keys = [];

            foreach (self::ADMIN_KEYS as $key) {
                if (isset($_GET[$key]) && is_string($_GET[$key]) && preg_match('/^[A-Za-z0-9_\-]{1,60}$/', $_GET[$key])) {
                    $keys[] = $key . '=' . $_GET[$key];
                }
            }

            $prefix = is_network_admin() ? '/wp-admin/network/' : (is_user_admin() ? '/wp-admin/user/' : '/wp-admin/');

            return ['path' => $prefix . $page . ($keys ? '?' . implode('&', $keys) : ''), 'action' => $page, 'kind' => 'admin'];
        }

        if ($script === 'wp-login.php') {
            $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) && in_array($_REQUEST['action'], self::LOGIN_ACTIONS, true) ? $_REQUEST['action'] : '';

            return ['path' => '/wp-login.php' . ($action !== '' && $action !== 'login' ? '?action=' . $action : ''), 'action' => '', 'kind' => 'login'];
        }

        if ($script === 'xmlrpc.php' || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return ['path' => '/xmlrpc.php', 'action' => '', 'kind' => 'xmlrpc'];
        }

        if ($script !== '' && $script !== 'index.php' && substr($script, -4) === '.php') {
            return ['path' => '/' . self::slug(substr($script, 0, -4)) . '.php', 'action' => '', 'kind' => 'script'];
        }

        return ['path' => self::frontPath($path), 'action' => self::$template !== null ? Attribution::relative(self::$template) : '', 'kind' => 'front'];
    }

    /** A front-end route from WordPress's main query. */
    private static function frontPath(string $path): string
    {
        global $wp_query;

        if (! $wp_query instanceof \WP_Query || ! did_action('wp')) {
            return '/{unknown}';
        }

        $page = $wp_query->is_paged() ? '/page/{page}' : '';

        if ($wp_query->is_robots()) {
            return '/robots.txt';
        }

        if ($wp_query->is_favicon()) {
            return '/favicon.ico';
        }

        if ($wp_query->is_404()) {
            return '/{not-found}';
        }

        if ($wp_query->is_feed()) {
            return '/feed';
        }

        if ($wp_query->is_search()) {
            return '/search' . $page;
        }

        if ($wp_query->is_front_page()) {
            return '/' . ltrim($page, '/');
        }

        if ($wp_query->is_home()) {
            return self::pagePath((int) get_option('page_for_posts')) . $page;
        }

        if ($wp_query->is_page()) {
            $object = $wp_query->get_queried_object();
            $base = $object instanceof \WP_Post ? self::pagePath($object->ID) : '/{page}';

            // Endpoints under a page, such as WooCommerce's /my-account/view-order/123.
            $extra = '';

            if (function_exists('WC') && isset(WC()->query) && is_object(WC()->query) && method_exists(WC()->query, 'get_current_endpoint')) {
                $endpoint = (string) WC()->query->get_current_endpoint();
                $extra = $endpoint !== '' ? '/' . self::slug($endpoint) . ((string) get_query_var($endpoint) !== '' ? '/{value}' : '') : '';
            }

            return $base . $extra . $page;
        }

        if ($wp_query->is_attachment()) {
            return '/{attachment}';
        }

        if ($wp_query->is_singular()) {
            $object = $wp_query->get_queried_object();
            $type = $object instanceof \WP_Post ? $object->post_type : 'post';

            return self::postTypeBase($type) . '/{' . self::slug($type) . '}' . $page;
        }

        if ($wp_query->is_post_type_archive()) {
            $type = $wp_query->get('post_type');
            $type = is_array($type) ? (string) reset($type) : (string) $type;
            $object = get_post_type_object($type);
            $slug = $object && $object->has_archive ? (is_string($object->has_archive) ? $object->has_archive : ($object->rewrite['slug'] ?? $type)) : $type;

            // WooCommerce's shop is a page standing in for the product archive.
            if ($type === 'product' && function_exists('wc_get_page_id') && wc_get_page_id('shop') > 0) {
                return self::pagePath(wc_get_page_id('shop')) . $page;
            }

            return '/' . trim(self::slug((string) $slug, '/'), '/') . $page;
        }

        if ($wp_query->is_category() || $wp_query->is_tag() || $wp_query->is_tax()) {
            $object = $wp_query->get_queried_object();
            $taxonomy = $object instanceof \WP_Term ? get_taxonomy($object->taxonomy) : null;
            $base = $taxonomy && ! empty($taxonomy->rewrite['slug']) ? $taxonomy->rewrite['slug'] : ($object instanceof \WP_Term ? $object->taxonomy : 'term');

            return '/' . trim(self::slug((string) $base, '/'), '/') . '/{term}' . $page;
        }

        if ($wp_query->is_author()) {
            return '/author/{author}' . $page;
        }

        if ($wp_query->is_date()) {
            return '/{date}' . $page;
        }

        return '/{unknown}';
    }

    /** A page's path from its ancestors' slugs, e.g. /shop or /about/team. */
    private static function pagePath(int $id): string
    {
        $post = $id > 0 ? get_post($id) : null;

        if (! $post instanceof \WP_Post) {
            return '/{page}';
        }

        $uri = get_page_uri($post);

        // Slugs in other scripts stay percent-encoded, as WordPress stores them.
        return $uri ? '/' . trim(strtolower(self::slug((string) $uri, '/%')), '/') : '/{page}';
    }

    private static function postTypeBase(string $type): string
    {
        if ($type === 'post') {
            $structure = (string) get_option('permalink_structure');
            $front = $structure === '' ? '' : (string) preg_replace('#/%[a-z_]+%.*$#', '', $structure);

            return rtrim(self::slug($front, '/'), '/');
        }

        $object = get_post_type_object($type);
        $slug = $object && ! empty($object->rewrite['slug']) ? $object->rewrite['slug'] : $type;

        return '/' . trim(self::slug((string) $slug, '/'), '/');
    }

    /**
     * A REST route pattern with its named groups as placeholders:
     * `/wc/v3/products/(?P<id>[\d]+)` → `/wc/v3/products/{id}`.
     */
    public static function restPattern(string $pattern): string
    {
        $out = '';
        $length = strlen($pattern);

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $out .= $pattern[++$i];
                continue;
            }

            if ($char !== '(') {
                $out .= $char;
                continue;
            }

            $name = preg_match('/\G\(\?P?<([A-Za-z0-9_]+)>/', $pattern, $m, 0, $i) ? $m[1] : 'param';
            $depth = 0;

            for (; $i < $length; $i++) {
                if ($pattern[$i] === '\\') {
                    $i++;
                } elseif ($pattern[$i] === '(') {
                    $depth++;
                } elseif ($pattern[$i] === ')' && --$depth === 0) {
                    break;
                }
            }

            $out .= '{' . $name . '}';
        }

        $out = (string) preg_replace(['#[\^$?+*]#', '#/{2,}#'], ['', '/'], $out);

        return '/' . ltrim(substr($out, 0, 200), '/');
    }

    private static function slug(string $value, string $keep = ''): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_\-.' . preg_quote($keep, '/') . ']/', '', $value), 0, 100);
    }
}
