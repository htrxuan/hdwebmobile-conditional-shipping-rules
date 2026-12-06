<?php

namespace htrxuan\hdcsr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * This plugin's own copy of the shared WooCommerce > HDWebmobile hub page (page=hdwebmobile).
 *
 * Every HDWebmobile plugin ships its own uniquely named, uniquely namespaced copy of this class,
 * so there is never a redeclaration and no class_exists()/function_exists() guard is needed.
 * Coordination happens at runtime instead:
 *
 *  - Core version negotiation: each copy offers itself (class => CORE_VERSION) through the
 *    shared `hdwebmobile_hub_core_candidates` filter. On admin_menu every copy asks the same
 *    filter, the highest version_compare() wins (ties: first offered), and only that winner
 *    registers the page and enqueues the hub assets. It registers on admin_menu priority 11
 *    (after WooCommerce's menu at 9); if an older 1.x copy already registered the page at 10,
 *    the winner takes over its render callback. No global constant is defined: any copy can ask
 *    HDCSR_Hub::core() which class and version won.
 *  - Plugins add themselves through the shared `hdwebmobile_hub_tabs` filter with 'label',
 *    'render' and 'order', plus optional 'description', 'icon' (24x24 stroke SVG markup),
 *    'group' and 'assets' (a callback that enqueues that panel's CSS/JS).
 *
 * The page shows a card grid (filterable, searchable) and one plugin at a time in a single view
 * (&view=<key>; the old &tab=<key> URLs keep working as an alias). Hub CSS/JS is inline and only
 * enqueued on this page; a panel's own 'assets' callback only runs in its single view.
 *
 * Hub strings are deliberately not passed through __(): this file is duplicated into every
 * plugin with per-plugin naming and belongs to no single text domain. Each panel's own content
 * stays translatable in its plugin's text domain.
 */
final class HDCSR_Hub
{

    const CORE_VERSION = '2.2.0';

    /** Option ('yes'/'no'): the admin allowed the WordPress.org lookup below. Shared by every copy. */
    const LOOKUP_OPTION = 'hdwm_wporg_lookup';

    /** Site transient caching the slugs WordPress.org lists for the author. */
    const LOOKUP_CACHE = 'hdwm_wporg_slugs';
    const PAGE         = 'hdwebmobile';

    /** @var bool|null */
    private static $is_core = null;

    /** @var array{class: string, version: string}|null */
    private static $core = null;

    /** @var string */
    private static $hook = '';

    public static function init()
    {
        // Offered immediately (not on a later hook) so the candidate list is complete by
        // admin_menu however late this plugin loads its files.
        add_filter('hdwebmobile_hub_core_candidates', array(__CLASS__, 'offer')); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- shared across the suite on purpose.
        // 11: after WooCommerce builds its menu (9) and after any older 1.x hub copy (10).
        add_action('admin_menu', array(__CLASS__, 'maybe_register'), 11);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        add_action('admin_post_hdwm_wporg_lookup', array(__CLASS__, 'save_lookup'));
    }

    /* ---------- optional WordPress.org lookup (opt-in) ---------- */

    /**
     * Turns the WordPress.org lookup on or off. Every active copy hooks this; only the winning
     * copy handles it, and it exits with a redirect.
     */
    public static function save_lookup()
    {
        if (!self::is_core()) {
            return;
        }
        check_admin_referer('hdwm_wporg_lookup');
        if (!current_user_can('install_plugins')) {
            wp_die(esc_html('Sorry, you are not allowed to do that.'), 403);
        }
        $enable = isset($_POST['hdwm_lookup']) && 'yes' === sanitize_key(wp_unslash($_POST['hdwm_lookup']));
        update_option(self::LOOKUP_OPTION, $enable ? 'yes' : 'no', false);
        delete_site_transient(self::LOOKUP_CACHE);
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE . '#hdwm-more'));
        exit;
    }

    /**
     * Slugs of the author's plugins that WordPress.org currently lists. Empty unless an admin
     * turned the lookup on. At most one small request to api.wordpress.org per 12 hours,
     * made only while someone who can install plugins views this page.
     *
     * @return string[]
     */
    private static function wporg_slugs()
    {
        if ('yes' !== get_option(self::LOOKUP_OPTION, 'no')) {
            return array();
        }
        $cached = get_site_transient(self::LOOKUP_CACHE);
        if (is_array($cached)) {
            return $cached;
        }
        if (!current_user_can('install_plugins')) {
            return array();
        }
        $url      = add_query_arg(
            array(
                'action'  => 'query_plugins',
                'request' => array(
                    'author'   => 'htrxuan',
                    'per_page' => 100,
                    'fields'   => array('description' => false, 'sections' => false, 'icons' => false, 'banners' => false, 'tags' => false),
                ),
            ),
            'https://api.wordpress.org/plugins/info/1.2/'
        );
        $response = wp_safe_remote_get($url, array('timeout' => 3));
        $slugs    = array();
        $ok       = !is_wp_error($response) && 200 === (int) wp_remote_retrieve_response_code($response);
        if ($ok) {
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($data) && isset($data['plugins']) && is_array($data['plugins'])) {
                foreach ($data['plugins'] as $plugin) {
                    if (is_array($plugin) && isset($plugin['slug']) && is_string($plugin['slug']) && preg_match('/^hdwebmobile-[a-z0-9-]+$/', $plugin['slug'])) {
                        $slugs[] = $plugin['slug'];
                    }
                }
            } else {
                $ok = false;
            }
        }
        // Failures are cached briefly so a blocked or offline site is not slowed down on every view.
        set_site_transient(self::LOOKUP_CACHE, $slugs, $ok ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
        return $slugs;
    }

    private static function render_lookup_form()
    {
        if (!current_user_can('install_plugins')) {
            return;
        }
        $on = ('yes' === get_option(self::LOOKUP_OPTION, 'no'));
        echo '<form class="hdwm-lookup" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="hdwm_wporg_lookup">';
        wp_nonce_field('hdwm_wporg_lookup');
        if ($on) {
            echo '<input type="hidden" name="hdwm_lookup" value="no">';
            echo '<span>Newly released plugins are looked up on WordPress.org (twice a day at most).</span> ';
            echo '<button type="submit" class="button-link">Stop looking up</button>';
        } else {
            echo '<input type="hidden" name="hdwm_lookup" value="yes">';
            echo '<span>Optional: look up which HDWebmobile plugins are on WordPress.org, so newly released ones can be installed from here. Only the author name is sent to api.wordpress.org.</span> ';
            echo '<button type="submit" class="button button-small">Look up on WordPress.org</button>';
        }
        echo '</form>';
    }

    public static function offer($candidates)
    {
        $candidates = is_array($candidates) ? $candidates : array();
        $candidates[__CLASS__] = self::CORE_VERSION;
        return $candidates;
    }

    /**
     * The hub copy that won the version negotiation on this request. Call it on admin_menu or
     * later, once every active plugin has loaded its copy and offered itself.
     *
     * @return array{class: string, version: string}
     */
    public static function core()
    {
        if (null === self::$core) {
            $candidates = apply_filters('hdwebmobile_hub_core_candidates', array()); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $winner     = '';
            $best       = '';
            foreach ((array) $candidates as $class => $version) {
                if (!is_string($class) || !is_string($version)) {
                    continue;
                }
                if ('' === $winner || version_compare($version, $best, '>')) {
                    $winner = $class;
                    $best   = $version;
                }
            }
            self::$core = array('class' => $winner, 'version' => $best);
        }
        return self::$core;
    }

    /** True when this copy is the one that owns the page on this request. */
    private static function is_core()
    {
        if (null === self::$is_core) {
            $core          = self::core();
            self::$is_core = (__CLASS__ === $core['class']);
        }
        return self::$is_core;
    }

    public static function maybe_register()
    {
        if (!self::is_core()) {
            return;
        }
        global $submenu;
        $items    = isset($submenu['woocommerce']) ? array_values($submenu['woocommerce']) : array();
        $position = null;
        foreach ($items as $i => $item) {
            if (self::PAGE === $item[2]) {
                // An older 1.x hub copy registered the page first: keep its menu item, take over
                // what it renders.
                $hook = get_plugin_page_hookname(self::PAGE, 'woocommerce');
                remove_all_actions($hook);
                add_action($hook, array(__CLASS__, 'render'));
                self::$hook = $hook;
                return;
            }
            if ('wc-orders' === $item[2] || 'edit.php?post_type=shop_order' === $item[2]) {
                $position = $i + 1; // Right after Orders, where the hub has always been.
            }
        }
        $hook       = add_submenu_page('woocommerce', 'HDWebmobile', 'HDWebmobile', 'manage_woocommerce', self::PAGE, array(__CLASS__, 'render'), $position);
        self::$hook = is_string($hook) ? $hook : '';
    }

    /* ---------- data ---------- */

    /** Registered panels, sorted, with every optional key filled in. */
    private static function panels()
    {
        $tabs    = apply_filters('hdwebmobile_hub_tabs', array()); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        $catalog = self::catalog_by_tab();
        $parents = array(); // secondary panel key => its plugin's main panel key
        foreach ($catalog as $main => $plugin) {
            if (!empty($plugin['subtabs'])) {
                foreach (explode(' ', $plugin['subtabs']) as $sub) {
                    $parents[$sub] = $main;
                }
            }
        }
        $out = array();
        foreach ((array) $tabs as $key => $tab) {
            $key = sanitize_key((string) $key);
            if ('' === $key || 'overview' === $key || !is_array($tab) || empty($tab['label'])) {
                continue;
            }
            $known = isset($catalog[$key]) ? $catalog[$key] : array();
            $out[$key] = array(
                'label'       => (string) $tab['label'],
                'render'      => isset($tab['render']) ? $tab['render'] : null,
                'assets'      => isset($tab['assets']) ? $tab['assets'] : null,
                'order'       => isset($tab['order']) ? (int) $tab['order'] : 10,
                'description' => isset($tab['description']) ? (string) $tab['description'] : (isset($known['description']) ? $known['description'] : ''),
                'icon'        => isset($tab['icon']) ? (string) $tab['icon'] : (isset($known['icon']) ? $known['icon'] : ''),
                'group'       => isset($tab['group']) ? sanitize_key((string) $tab['group']) : (isset($known['group']) ? $known['group'] : 'other'),
                'parent'      => isset($tab['parent']) ? sanitize_key((string) $tab['parent']) : (isset($parents[$key]) ? $parents[$key] : ''),
            );
        }
        // A secondary panel whose main panel is not registered stands on its own.
        foreach ($out as $key => $panel) {
            if ('' !== $panel['parent'] && !isset($out[$panel['parent']])) {
                $out[$key]['parent'] = '';
            }
        }
        uasort($out, function ($a, $b) {
            return strcasecmp($a['label'], $b['label']);
        });
        return $out;
    }

    /** Requested panel key (&view=, or the legacy &tab=), '' for the grid. */
    private static function current_view($panels)
    {
        // Read-only navigation, no state change: nonce verification does not apply.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $view = '';
        if (isset($_GET['view'])) {
            $view = sanitize_key(wp_unslash($_GET['view']));
        } elseif (isset($_GET['tab'])) {
            $view = sanitize_key(wp_unslash($_GET['tab']));
        }
        // phpcs:enable
        return isset($panels[$view]) ? $view : '';
    }

    private static function view_url($key)
    {
        return admin_url('admin.php?page=' . self::PAGE . '&view=' . rawurlencode($key));
    }

    private static function groups()
    {
        return array(
            'product'    => 'Product pages',
            'cart'       => 'Cart & checkout',
            'orders'     => 'Orders & fulfilment',
            'marketing'  => 'Marketing & sales',
            'b2b'        => 'B2B & wholesale',
            'accounts'   => 'Customer accounts',
            'compliance' => 'Compliance',
            'other'      => 'Other',
        );
    }

    /* ---------- assets (hub page only) ---------- */

    public static function enqueue($hook_suffix)
    {
        if (!self::is_core() || '' === self::$hook || $hook_suffix !== self::$hook) {
            return;
        }
        wp_register_style('hdwm-hub', false, array(), self::CORE_VERSION);
        wp_enqueue_style('hdwm-hub');
        wp_add_inline_style('hdwm-hub', self::css());
        wp_register_script('hdwm-hub', false, array(), self::CORE_VERSION, true);
        wp_enqueue_script('hdwm-hub');
        wp_add_inline_script('hdwm-hub', self::js());
        if (current_user_can('install_plugins')) {
            // Core's own "plugin details" modal, with its Install Now button, for catalog
            // plugins that are on WordPress.org.
            add_thickbox();
            wp_enqueue_script('plugin-install');
        }

        $panels = self::panels();
        $view   = self::current_view($panels);
        if ('' !== $view && is_callable($panels[$view]['assets'])) {
            call_user_func($panels[$view]['assets']);
        }
    }

    private static function css()
    {
        return '
.hdwm-hub{max-width:1280px}
.hdwm-hub .hdwm-intro{max-width:760px;color:#50575e;margin:.25em 0 1.25em}
.hdwm-toolbar{display:flex;flex-wrap:wrap;gap:.5em;align-items:center;margin:0 0 1em}
.hdwm-toolbar[hidden]{display:none}
.hdwm-chip{border:1px solid #c3c4c7;background:#fff;border-radius:999px;padding:.3em .9em;cursor:pointer;font-size:13px;line-height:1.6;color:#1d2327}
.hdwm-chip[aria-pressed="true"]{background:#1d2327;border-color:#1d2327;color:#fff}
.hdwm-chip:focus-visible,.hdwm-card:focus-visible,.hdwm-search:focus-visible{outline:2px solid var(--wp-admin-theme-color,#2271b1);outline-offset:2px}
.hdwm-search{margin-left:auto;min-width:220px}
.hdwm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px;margin:0 0 2em;padding:0;list-style:none}
.hdwm-grid>li{margin:0;display:flex}
.hdwm-grid>li[hidden]{display:none}
.hdwm-card{display:flex;flex-direction:column;gap:.5em;width:100%;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;text-decoration:none;color:#1d2327;transition:border-color .15s,box-shadow .15s}
a.hdwm-card:hover{border-color:var(--wp-admin-theme-color,#2271b1);box-shadow:0 2px 8px rgba(0,0,0,.06);color:#1d2327}
.hdwm-card-head{display:flex;align-items:center;gap:12px}
.hdwm-icon{flex:none;width:40px;height:40px;border-radius:50%;background:#1b5e42;color:#fff;display:flex;align-items:center;justify-content:center}
.hdwm-icon svg{width:20px;height:20px}
.hdwm-card h3{margin:0;font-size:14px;line-height:1.35}
.hdwm-card p{margin:0;color:#50575e;font-size:13px;line-height:1.5;flex:1}
.hdwm-meta{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:12px}
.hdwm-badge{display:inline-block;padding:1px 8px;border-radius:999px;background:#f0f0f1;color:#50575e}
.hdwm-badge.is-active{background:#e6f4ea;color:#1a7f37}
.hdwm-open{margin-left:auto;color:var(--wp-admin-theme-color,#2271b1);font-weight:600}
.hdwm-card.is-muted{background:#fbfbfb}
.hdwm-card.is-muted .hdwm-icon{background:#8c8f94}
.hdwm-empty{color:#50575e}
.hdwm-crumb{margin:.75em 0 0;font-size:13px}
.hdwm-crumb a{text-decoration:none}
.hdwm-back{margin:2em 0 0}
.hdwm-lookup{margin:-.25em 0 1em;color:#50575e;font-size:13px;max-width:760px}
.hdwm-lookup .button-link{vertical-align:baseline}
.hdwm-promo{margin:0 0 1.5em;padding:1em 1.25em;background:#fff;border:1px solid #dcdcde;border-left:4px solid #1a7f37;border-radius:4px;max-width:760px}
.hdwm-promo p{margin:0 0 .5em}
@media (max-width:600px){.hdwm-search{margin-left:0;width:100%}}
';
    }

    private static function js()
    {
        return '(function(){var hub=document.querySelector(".hdwm-hub");if(!hub){return;}
var bar=hub.querySelector(".hdwm-toolbar");if(!bar){return;}bar.hidden=false;
var chips=bar.querySelectorAll(".hdwm-chip"),search=bar.querySelector(".hdwm-search"),items=hub.querySelectorAll(".hdwm-grid>li"),group="all";
function apply(){var q=(search.value||"").toLowerCase().trim();
items.forEach(function(li){var okG=group==="all"||li.getAttribute("data-group")===group,okQ=!q||li.textContent.toLowerCase().indexOf(q)>-1;li.hidden=!(okG&&okQ);});
hub.querySelectorAll(".hdwm-section").forEach(function(s){var any=s.querySelector(".hdwm-grid>li:not([hidden])");var e=s.querySelector(".hdwm-empty");if(e){e.hidden=!!any;}});}
chips.forEach(function(c){c.addEventListener("click",function(){group=c.getAttribute("data-group");chips.forEach(function(o){o.setAttribute("aria-pressed",o===c?"true":"false");});apply();});});
search.addEventListener("input",apply);})();';
    }

    /* ---------- output ---------- */

    private static function icon_markup($icon)
    {
        if ('' === $icon) {
            $icon = '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>';
        }
        if (0 !== strpos(ltrim($icon), '<svg')) {
            $icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $icon . '</svg>';
        }
        $shape   = array('d' => true, 'x' => true, 'y' => true, 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'cx' => true, 'cy' => true, 'r' => true, 'rx' => true, 'ry' => true, 'width' => true, 'height' => true, 'points' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'transform' => true);
        $allowed = array(
            'svg'      => array('xmlns' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true, 'width' => true, 'height' => true),
            'g'        => $shape,
            'path'     => $shape,
            'circle'   => $shape,
            'ellipse'  => $shape,
            'rect'     => $shape,
            'line'     => $shape,
            'polyline' => $shape,
            'polygon'  => $shape,
        );
        return '<span class="hdwm-icon" aria-hidden="true">' . wp_kses($icon, $allowed) . '</span>';
    }

    public static function render()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.')); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core string.
        }
        $panels = self::panels();
        $view   = self::current_view($panels);

        echo '<div class="wrap hdwm-hub">';
        if ('' !== $view) {
            self::render_single($view, $panels);
        } else {
            self::render_grid($panels);
        }
        echo '</div>';
    }

    private static function render_single($key, $panels)
    {
        $panel  = $panels[$key];
        $main   = '' !== $panel['parent'] ? $panel['parent'] : $key;
        $family = array($main => $panels[$main]);
        foreach ($panels as $k => $p) {
            if ($p['parent'] === $main) {
                $family[$k] = $p;
            }
        }
        printf(
            '<nav class="hdwm-crumb" aria-label="Breadcrumb"><a href="%1$s">HDWebmobile</a> &rsaquo; <span aria-current="page">%2$s</span></nav>',
            esc_url(admin_url('admin.php?page=' . self::PAGE)),
            esc_html($panels[$main]['label'])
        );
        printf('<h1 class="wp-heading-inline">%s</h1><hr class="wp-header-end">', esc_html($panels[$main]['label']));
        if (count($family) > 1) {
            echo '<nav class="nav-tab-wrapper" aria-label="Sections">';
            foreach ($family as $k => $p) {
                printf(
                    '<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
                    esc_url(self::view_url($k)),
                    $k === $key ? ' nav-tab-active' : '',
                    $k === $key ? ' aria-current="page"' : '',
                    esc_html($p['label'])
                );
            }
            echo '</nav>';
        }
        if (is_callable($panel['render'])) {
            call_user_func($panel['render']);
        }
        printf('<p class="hdwm-back"><a href="%s">&larr; Back to all HDWebmobile plugins</a></p>', esc_url(admin_url('admin.php?page=' . self::PAGE)));
    }

    private static function render_grid($panels)
    {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $groups = self::groups();

        // Catalog plugins that are not active here (installed-but-inactive first).
        $active_tabs = array_keys($panels);
        $more        = array();
        foreach (self::catalog() as $plugin) {
            if (!empty($plugin['tab']) && in_array($plugin['tab'], $active_tabs, true)) {
                continue;
            }
            if (is_plugin_active($plugin['file'])) {
                continue;
            }
            $plugin['installed'] = file_exists(WP_PLUGIN_DIR . '/' . $plugin['file']);
            $more[]              = $plugin;
        }
        usort($more, function ($a, $b) {
            return ((int) $b['installed'] - (int) $a['installed']) ?: strcasecmp($a['name'], $b['name']);
        });

        // Only offer filter chips for groups that actually have cards.
        $used = array();
        foreach ($panels as $p) {
            if ('' === $p['parent']) {
                $used[$p['group']] = true;
            }
        }
        foreach ($more as $p) {
            $used[isset($p['group']) ? $p['group'] : 'other'] = true;
        }

        echo '<h1>HDWebmobile</h1>';
        echo '<p class="hdwm-intro">Focused WooCommerce plugins that each do one job well. Open a plugin to change its settings, or find more below.</p>';

        // Shown by JS; without JS every card is simply listed.
        echo '<div class="hdwm-toolbar" role="toolbar" aria-label="Filter plugins" hidden>';
        echo '<button type="button" class="hdwm-chip" data-group="all" aria-pressed="true">All</button>';
        foreach ($groups as $slug => $label) {
            if (isset($used[$slug])) {
                printf('<button type="button" class="hdwm-chip" data-group="%1$s" aria-pressed="false">%2$s</button>', esc_attr($slug), esc_html($label));
            }
        }
        echo '<label class="screen-reader-text" for="hdwm-search">Search plugins</label><input type="search" id="hdwm-search" class="hdwm-search" placeholder="Search plugins&hellip;">';
        echo '</div>';

        echo '<section class="hdwm-section" aria-labelledby="hdwm-installed"><h2 id="hdwm-installed">Your plugins</h2>';
        if (!$panels) {
            echo '<p class="hdwm-empty">No HDWebmobile plugin with settings is active yet.</p>';
        } else {
            echo '<p class="hdwm-empty" hidden>No plugin matches.</p><ul class="hdwm-grid">';
            foreach ($panels as $key => $p) {
                if ('' !== $p['parent']) {
                    continue; // Reached through its plugin's card.
                }
                printf(
                    '<li data-group="%1$s"><a class="hdwm-card" href="%2$s"><span class="hdwm-card-head">%3$s<h3>%4$s</h3></span><p>%5$s</p><span class="hdwm-meta"><span class="hdwm-badge is-active">Active</span><span class="hdwm-badge">%6$s</span><span class="hdwm-open" aria-hidden="true">Open &rarr;</span></span></a></li>',
                    esc_attr($p['group']),
                    esc_url(self::view_url($key)),
                    self::icon_markup($p['icon']), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses()'d SVG.
                    esc_html($p['label']),
                    esc_html($p['description']),
                    esc_html(isset($groups[$p['group']]) ? $groups[$p['group']] : $groups['other'])
                );
            }
            echo '</ul>';
        }
        echo '</section>';

        if (!is_plugin_active('hdwebmobile-store-guardian/hdwebmobile-store-guardian.php')) {
            echo '<div class="hdwm-promo"><p><strong>Store Guardian: know within minutes when your checkout breaks</strong></p>';
            echo '<p>A paid HDWebmobile plugin that places a real test order every hour and right after every update, alerts you by email, Slack or Telegram when checkout fails, names the update that caused it, and rolls that plugin back in one click.</p>';
            printf('<p><a href="%s" target="_blank" rel="noopener noreferrer" class="button">Learn more</a></p></div>', esc_url('https://hdwebmobile.com/plugins/hdwebmobile-store-guardian/?utm_source=wp-admin&utm_medium=hub&utm_campaign=store-guardian'));
        }

        if ($more) {
            $live = self::wporg_slugs();
            echo '<section class="hdwm-section" aria-labelledby="hdwm-more"><h2 id="hdwm-more">More from HDWebmobile</h2>';
            self::render_lookup_form();
            echo '<p class="hdwm-empty" hidden>No plugin matches.</p><ul class="hdwm-grid">';
            foreach ($more as $p) {
                $group = isset($p['group']) ? $p['group'] : 'other';
                $file  = $p['file'];
                $slug  = dirname($file);
                $class = '';
                $attrs = '';
                if ($p['installed'] && current_user_can('activate_plugin', $file)) {
                    $url    = wp_nonce_url(self_admin_url('plugins.php?action=activate&plugin=' . rawurlencode($file)), 'activate-plugin_' . $file);
                    $action = 'Installed &middot; Activate &rarr;';
                } elseif ($p['installed']) {
                    $url    = admin_url('plugins.php?plugin_status=inactive');
                    $action = 'Installed &rarr;';
                } elseif ((!empty($p['wporg']) || in_array($slug, $live, true)) && current_user_can('install_plugins')) {
                    $url    = self_admin_url('plugin-install.php?tab=plugin-information&plugin=' . rawurlencode($slug) . '&TB_iframe=true&width=772&height=600');
                    $action = 'Install from WordPress.org &rarr;';
                    $class  = ' thickbox open-plugin-details-modal';
                } else {
                    $url    = 'https://hdwebmobile.com/plugins/' . $slug . '/?utm_source=wp-admin&utm_medium=hub';
                    $action = 'Learn more &rarr;';
                    $attrs  = ' target="_blank" rel="noopener noreferrer"';
                }
                printf(
                    '<li data-group="%1$s"><a class="hdwm-card is-muted%9$s" href="%2$s"%3$s><span class="hdwm-card-head">%4$s<h3>%5$s</h3></span><p>%6$s</p><span class="hdwm-meta"><span class="hdwm-badge">%7$s</span><span class="hdwm-open">%8$s</span></span></a></li>',
                    esc_attr($group),
                    esc_url($url),
                    $attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal.
                    self::icon_markup(isset($p['icon']) ? $p['icon'] : ''), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses()'d SVG.
                    esc_html($p['name']),
                    esc_html($p['description']),
                    esc_html(isset($groups[$group]) ? $groups[$group] : $groups['other']),
                    $action, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal.
                    esc_attr($class)
                );
            }
            echo '</ul></section>';
        }
    }

    /* ---------- catalog of every HDWebmobile plugin ---------- */

    private static function catalog_by_tab()
    {
        $out = array();
        foreach (self::catalog() as $plugin) {
            if (!empty($plugin['tab'])) {
                $out[$plugin['tab']] = $plugin;
            }
        }
        return $out;
    }

    /**
     * One entry per line, `array('name' => ...` first (dev-tools/bin/sync-overview.py inserts
     * new plugins here). Optional keys: 'wporg' (true when it is on WordPress.org), 'tab' (its hub key), 'group', 'icon' (SVG inner markup).
     */
    private static function catalog()
    {
        return array(
            array('name' => 'Abandoned Cart Recovery', 'file' => 'hdwebmobile-abandoned-cart-recovery/hdwebmobile-abandoned-cart-recovery.php', 'description' => 'Recover lost sales for WooCommerce.', 'wporg' => true, 'tab' => 'abandoned-carts', 'subtabs' => 'cart-recovery', 'group' => 'marketing', 'icon' => '<path d="M3 4h2l2.2 11h9.6L19 8H6.4"></path><circle cx="9" cy="19" r="1.3" fill="white" stroke="none"></circle><circle cx="16" cy="19" r="1.3" fill="white" stroke="none"></circle><path d="M16.3 3.6a4 4 0 0 1 0 5.6"></path>'),
            array('name' => 'Affiliate & Referral Program', 'file' => 'hdwebmobile-affiliate-program/hdwebmobile-affiliate-program.php', 'description' => 'Payouts are always admin-approved. Self-referral is blocked.', 'tab' => 'affiliate-program', 'group' => 'marketing', 'icon' => '<circle cx="8" cy="8" r="4"></circle><circle cx="17" cy="15" r="4"></circle><path d="M11 10l3 3"></path>'),
            array('name' => 'Age Verification Gate', 'file' => 'hdwebmobile-age-verification/hdwebmobile-age-verification.php', 'description' => 'Checked on the server and again at checkout.', 'tab' => 'age-verification', 'group' => 'compliance', 'icon' => '<circle cx="12" cy="8" r="4"></circle><path d="M4 21v-1a8 8 0 0 1 16 0v1"></path><path d="M9 12l2 2 4-4"></path>'),
            array('name' => 'Back In Stock & Waitlist', 'file' => 'hdwebmobile-back-in-stock-waitlist/hdwebmobile-back-in-stock-waitlist.php', 'description' => 'Reliable restock alerts for WooCommerce.', 'wporg' => true, 'tab' => 'waitlist', 'group' => 'product', 'icon' => '<path d="M12 3a5 5 0 0 0-5 5v3.5c0 1-.4 2-1.2 2.7L5 15h14l-.8-.8c-.8-.7-1.2-1.7-1.2-2.7V8a5 5 0 0 0-5-5z"></path><path d="M10 18a2 2 0 0 0 4 0"></path>'),
            array('name' => 'Booking & Appointments', 'file' => 'hdwebmobile-booking-appointments/hdwebmobile-booking-appointments.php', 'description' => 'The booking\'s owner is set once, server-side, at purchase.', 'wporg' => true, 'tab' => 'booking-appointments', 'group' => 'product', 'icon' => '<rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="3" y1="9" x2="21" y2="9"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="16" y1="2" x2="16" y2="6"></line><path d="M9 15l2 2 4-4"></path>'),
            array('name' => 'Bulk Pricing', 'file' => 'hdwebmobile-bulk-pricing/hdwebmobile-bulk-pricing.php', 'description' => 'Buy more, save more, computed fresh every time.', 'tab' => 'bulk-pricing', 'group' => 'b2b', 'icon' => '<rect x="3" y="7" width="18" height="5" rx="1"></rect><rect x="3" y="15" width="18" height="5" rx="1"></rect><path d="M3 7l3-4h12l3 4"></path>'),
            array('name' => 'Buy Now Button', 'file' => 'hdwebmobile-buy-now/hdwebmobile-buy-now.php', 'description' => 'One click to checkout, priced on the server.', 'tab' => 'buy-now', 'group' => 'cart', 'icon' => '<circle cx="9" cy="21" r="1"></circle><circle cx="19" cy="21" r="1"></circle><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"></path>'),
            array('name' => 'Checkout Delivery Scheduler', 'file' => 'hdwebmobile-checkout-delivery-scheduler/hdwebmobile-checkout-delivery-scheduler.php', 'description' => 'Let customers pick when their order arrives.', 'wporg' => true, 'tab' => 'checkout-delivery-scheduler', 'group' => 'cart', 'icon' => '<rect x="3" y="5" width="18" height="16" rx="2"></rect><line x1="3" y1="10" x2="21" y2="10"></line><line x1="8" y1="3" x2="8" y2="7"></line><line x1="16" y1="3" x2="16" y2="7"></line><circle cx="12" cy="15.5" r="3"></circle><path d="M12 14v1.5l1 0.8"></path>'),
            array('name' => 'Checkout Fields', 'file' => 'hdwebmobile-checkout-fields/hdwebmobile-checkout-fields.php', 'description' => 'Extra fields at checkout, validated server-side every time.', 'tab' => 'checkout-fields', 'group' => 'cart', 'icon' => '<rect x="3" y="4" width="18" height="17" rx="2"></rect><line x1="7" y1="9" x2="17" y2="9"></line><line x1="7" y1="13" x2="14" y2="13"></line><rect x="7" y="16.5" width="3" height="2.5" rx="0.5"></rect>'),
            array('name' => 'Conditional Shipping Rules', 'file' => 'hdwebmobile-conditional-shipping-rules/hdwebmobile-conditional-shipping-rules.php', 'description' => 'Hide or re-price shipping methods with simple rules.', 'wporg' => true, 'tab' => 'conditional-shipping-rules', 'group' => 'cart', 'icon' => '<path d="M3 7h11v9H3z"></path><path d="M14 10h4l3 3v3h-7z"></path><circle cx="7" cy="18" r="2"></circle><circle cx="17" cy="18" r="2"></circle>'),
            array('name' => 'Coupon Links & Conditions', 'file' => 'hdwebmobile-coupon-links/hdwebmobile-coupon-links.php', 'description' => 'Coupons applied by link, with cart conditions you control.', 'wporg' => true, 'tab' => 'coupon-links', 'group' => 'marketing', 'icon' => '<path d="M20.6 13.4 12 22l-9-9L11.6 1H20a2 2 0 0 1 2 2z"></path><circle cx="7.5" cy="7.5" r="1.6"></circle>'),
            array('name' => 'Currency Switcher', 'file' => 'hdwebmobile-currency-switcher/hdwebmobile-currency-switcher.php', 'description' => 'Browse the store in your own currency, converted everywhere.', 'tab' => 'currency-switcher', 'group' => 'cart', 'icon' => '<circle cx="12" cy="12" r="9"></circle><path d="M8 12h8"></path><path d="M10 9l-2 3 2 3"></path><path d="M14 9l2 3-2 3"></path>'),
            array('name' => 'Custom Order Numbers', 'file' => 'hdwebmobile-custom-order-numbers/hdwebmobile-custom-order-numbers.php', 'description' => 'The real order id always determines access.', 'tab' => 'custom-order-numbers', 'group' => 'orders', 'icon' => '<line x1="9" y1="3" x2="7" y2="21"></line><line x1="17" y1="3" x2="15" y2="21"></line><line x1="4" y1="9" x2="20" y2="9"></line><line x1="3" y1="15" x2="19" y2="15"></line>'),
            array('name' => 'Data Privacy Requests', 'file' => 'hdwebmobile-data-privacy-requests/hdwebmobile-data-privacy-requests.php', 'description' => 'Every request scoped to the requester\'s own account.', 'tab' => 'data-privacy-requests', 'group' => 'compliance', 'icon' => '<rect x="4" y="11" width="16" height="10" rx="2"></rect><path d="M8 11V7a4 4 0 0 1 8 0v4"></path>'),
            array('name' => 'EU Compliance', 'file' => 'hdwebmobile-eu-compliance/hdwebmobile-eu-compliance.php', 'description' => 'Lowest 30-day price, product safety and guarantee notices.', 'wporg' => true, 'tab' => 'eu-compliance', 'group' => 'compliance', 'icon' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"></path><path d="M9 12l2 2 4-4"></path>'),
            array('name' => 'Formula Pricing', 'file' => 'hdwebmobile-formula-pricing/hdwebmobile-formula-pricing.php', 'description' => 'Safe, eval()-free custom pricing for WooCommerce.', 'wporg' => true, 'tab' => 'formula-pricing', 'group' => 'product', 'icon' => '<rect x="4" y="2" width="16" height="20" rx="2"></rect><line x1="8" y1="6" x2="16" y2="6"></line><line x1="7" y1="11" x2="7" y2="11.01"></line><line x1="12" y1="11" x2="12" y2="11.01"></line><line x1="17" y1="11" x2="17" y2="11.01"></line><line x1="7" y1="15" x2="7" y2="15.01"></line><line x1="12" y1="15" x2="12" y2="15.01"></line><line x1="17" y1="15" x2="17" y2="15.01"></line><line x1="7" y1="19" x2="7" y2="19.01"></line><line x1="12" y1="19" x2="12" y2="19.01"></line><line x1="17" y1="19" x2="17" y2="19.01"></line>'),
            array('name' => 'Frequently Bought Together', 'file' => 'hdwebmobile-frequently-bought-together/hdwebmobile-frequently-bought-together.php', 'description' => 'One-click bundles for related products.', 'wporg' => true, 'tab' => 'frequently-bought-together', 'group' => 'product', 'icon' => '<circle cx="9" cy="12" r="6"></circle><circle cx="15" cy="12" r="6"></circle>'),
            array('name' => 'Gift Cards', 'file' => 'hdwebmobile-gift-cards/hdwebmobile-gift-cards.php', 'description' => 'Sell gift cards redeemed at checkout.', 'wporg' => true, 'tab' => 'gift-cards', 'subtabs' => 'gift-cards-settings', 'group' => 'marketing', 'icon' => '<rect x="4" y="9" width="16" height="10" rx="1.5"></rect><line x1="4" y1="13" x2="20" y2="13"></line><line x1="12" y1="9" x2="12" y2="19"></line><path d="M12 9c-1.5-3-5-3.5-5-1 0 1.5 2 1.5 5 1z"></path><path d="M12 9c1.5-3 5-3.5 5-1 0 1.5-2 1.5-5 1z"></path>'),
            array('name' => 'Invoices & Packing Slips', 'file' => 'hdwebmobile-invoices-packing-slips/hdwebmobile-invoices-packing-slips.php', 'description' => 'On-demand PDF documents for every order.', 'wporg' => true, 'tab' => 'invoices-packing-slips', 'group' => 'orders', 'icon' => '<path d="M6 2h9l4 4v16H6z"></path><path d="M15 2v4h4"></path><path d="M9 12h6M9 16h6M9 8h3"></path>'),
            array('name' => 'License Key Delivery', 'file' => 'hdwebmobile-license-key-delivery/hdwebmobile-license-key-delivery.php', 'description' => 'Keys pasted or generated in wp-admin.', 'wporg' => true, 'tab' => 'license-key-delivery', 'group' => 'orders', 'icon' => '<circle cx="7.5" cy="15.5" r="5.5"></circle><path d="M21 2l-9.6 9.6"></path><path d="M15.5 7.5l3 3L22 7l-3-3"></path>'),
            array('name' => 'Live Shopping with Agora', 'file' => 'hdwebmobile-live-shopping-with-agora/hdwebmobile-live-shopping-with-agora.php', 'description' => 'Stream, sell and chat live. For WooCommerce.', 'wporg' => true, 'group' => 'marketing', 'icon' => '<rect x="2" y="6" width="14" height="12" rx="2"></rect><path d="M16 10l6-3v10l-6-3z"></path>'),
            array('name' => 'Local Pickup & Delivery Zones', 'file' => 'hdwebmobile-delivery-zones/hdwebmobile-delivery-zones.php', 'description' => 'Fees resolved server-side from the shopper\'s own address.', 'wporg' => true, 'tab' => 'delivery-zones', 'group' => 'cart', 'icon' => '<path d="M12 21s-7-6.5-7-11a7 7 0 0 1 14 0c0 4.5-7 11-7 11z"></path><circle cx="12" cy="10" r="2.5"></circle>'),
            array('name' => 'Loyalty Points & Store Credit', 'file' => 'hdwebmobile-loyalty-points-store-credit/hdwebmobile-loyalty-points-store-credit.php', 'description' => 'Ledger-based rewards: never a balance that can be forged.', 'wporg' => true, 'tab' => 'loyalty-points', 'group' => 'marketing', 'icon' => '<path d="M12 2 L14.5 8.5 L21.5 9 L16 13.5 L17.8 20.5 L12 16.5 L6.2 20.5 L8 13.5 L2.5 9 L9.5 8.5 Z"></path>'),
            array('name' => 'Media Folder Roles', 'file' => 'hdwebmobile-media-folder-roles/hd-media-folder-roles.php', 'description' => 'Organize and restrict your media library.', 'wporg' => true, 'group' => 'other', 'icon' => '<path d="M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>'),
            array('name' => 'Mix & Match Bundles', 'file' => 'hdwebmobile-mix-match-bundles/hdwebmobile-mix-match-bundles.php', 'description' => 'Build-a-box bundles for WooCommerce.', 'wporg' => true, 'tab' => 'mix-match-bundles', 'group' => 'product', 'icon' => '<path d="M12 3 L21 8 L12 13 L3 8 Z"></path><path d="M3 12 L12 17 L21 12"></path><path d="M3 16 L12 21 L21 16"></path>'),
            array('name' => 'Mix & Match Bundles Pro', 'file' => 'hdwebmobile-mix-match-bundles-pro/hdwebmobile-mix-match-bundles-pro.php', 'description' => 'Ranged and discounted build-a-box bundles: the paid add-on to Mix & Match Bundles.', 'tab' => 'mix-match-pro', 'group' => 'product'),
            array('name' => 'Order Bump', 'file' => 'hdwebmobile-order-bump/hdwebmobile-order-bump.php', 'description' => 'The price charged is always the admin\'s own configured price.', 'tab' => 'order-bump', 'group' => 'cart', 'icon' => '<circle cx="9" cy="21" r="1"></circle><circle cx="19" cy="21" r="1"></circle><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"></path><path d="M15 8h4M17 6v4"></path>'),
            array('name' => 'Order Export', 'file' => 'hdwebmobile-order-export/hdwebmobile-order-export.php', 'description' => 'Export WooCommerce orders to CSV in one click.', 'wporg' => true, 'tab' => 'order-export', 'group' => 'orders', 'icon' => '<path d="M12 3v10m0 0-3.5-3.5M12 13l3.5-3.5"></path><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"></path>'),
            array('name' => 'Order Quantity Rules', 'file' => 'hdwebmobile-order-quantity-rules/hdwebmobile-order-quantity-rules.php', 'description' => 'Enforced server-side on every checkout path, not just cart JS.', 'tab' => 'order-quantity-rules', 'group' => 'cart', 'icon' => '<rect x="3" y="7" width="7" height="7" rx="1"></rect><rect x="14" y="7" width="7" height="7" rx="1"></rect><rect x="8.5" y="15" width="7" height="6" rx="1"></rect>'),
            array('name' => 'Order Status Manager', 'file' => 'hdwebmobile-order-status-manager/hdwebmobile-order-status-manager.php', 'description' => 'Your own order statuses, colours and customer emails.', 'tab' => 'order-status-manager', 'group' => 'orders', 'icon' => '<path d="M9 6h11"></path><path d="M9 12h11"></path><path d="M9 18h11"></path><path d="M4 6l1 1 2-2"></path><path d="M4 12l1 1 2-2"></path><path d="M4 18l1 1 2-2"></path>'),
            array('name' => 'OTP Login', 'file' => 'hdwebmobile-otp-login/hdwebmobile-otp-login.php', 'description' => 'A session only exists after the code is verified.', 'wporg' => true, 'tab' => 'otp-login', 'group' => 'accounts', 'icon' => '<rect x="5" y="11" width="14" height="10" rx="2"></rect><path d="M8 11V7a4 4 0 0 1 8 0v4"></path><circle cx="12" cy="15.5" r="1.5" fill="white" stroke="none"></circle><path d="M12 17v2"></path>'),
            array('name' => 'Payment Gateway Fees', 'file' => 'hdwebmobile-payment-gateway-fees/hdwebmobile-payment-gateway-fees.php', 'description' => 'Fees, discounts or hiding for each payment method.', 'wporg' => true, 'tab' => 'payment-gateway-fees', 'group' => 'cart', 'icon' => '<rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="M3 10h18"></path><path d="M7 15h3"></path>'),
            array('name' => 'PDF Product Catalog', 'file' => 'hdwebmobile-pdf-product-catalog/hdwebmobile-pdf-product-catalog.php', 'description' => 'Printable catalogs and price lists, saved as PDF.', 'tab' => 'pdf-catalogs', 'group' => 'marketing', 'icon' => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path><path d="M14 3v6h6"></path><path d="M8 13h8"></path><path d="M8 17h5"></path>'),
            array('name' => 'Photo & Video Reviews', 'file' => 'hdwebmobile-photo-video-reviews/hdwebmobile-photo-video-reviews.php', 'description' => 'Uploads only go through WordPress\'s own comment pipeline.', 'wporg' => true, 'tab' => 'photo-video-reviews', 'group' => 'product', 'icon' => '<path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle>'),
            array('name' => 'Post-Purchase Upsell', 'file' => 'hdwebmobile-post-purchase-upsell/hdwebmobile-post-purchase-upsell.php', 'description' => 'The original order is always verified by its real key.', 'tab' => 'post-purchase-upsell', 'group' => 'marketing', 'icon' => '<path d="M3 3h2l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 8H7"></path><path d="M12 18a2 2 0 1 0 0 4 2 2 0 0 0 0-4z"></path>'),
            array('name' => 'Pre-Orders', 'file' => 'hdwebmobile-pre-orders/hdwebmobile-pre-orders.php', 'description' => 'Status derived from the order, never from a request.', 'tab' => 'pre-orders', 'group' => 'product', 'icon' => '<circle cx="12" cy="13" r="8.5"></circle><path d="M12 8.5v5l3.2 2"></path><path d="M9 1.5h6"></path>'),
            array('name' => 'Product Comparison', 'file' => 'hdwebmobile-product-comparison/hdwebmobile-product-comparison.php', 'description' => 'Only real, published, publicly visible products are ever shown.', 'tab' => 'product-comparison', 'group' => 'product', 'icon' => '<rect x="3" y="4" width="7" height="16" rx="1"></rect><rect x="14" y="4" width="7" height="16" rx="1"></rect><path d="M6.5 9v2M17.5 9v2"></path>'),
            array('name' => 'Product Enquiry', 'file' => 'hdwebmobile-product-enquiry/hdwebmobile-product-enquiry.php', 'description' => 'Ask-a-question forms, escaped at output, every time.', 'wporg' => true, 'tab' => 'product-enquiry', 'group' => 'product', 'icon' => '<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path>'),
            array('name' => 'Product File Upload', 'file' => 'hdwebmobile-product-file-upload/hdwebmobile-product-file-upload.php', 'description' => 'A hardcoded safe file-type list, never "accept all".', 'tab' => 'product-file-upload', 'group' => 'product', 'icon' => '<path d="M12 3v12m0-12 4 4m-4-4-4 4"></path><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"></path>'),
            array('name' => 'Product Filters', 'file' => 'hdwebmobile-product-filters/hdwebmobile-product-filters.php', 'description' => 'Every filter runs through WordPress\'s own query API.', 'tab' => 'product-filters', 'group' => 'product', 'icon' => '<line x1="4" y1="6" x2="20" y2="6"></line><circle cx="9" cy="6" r="2"></circle><line x1="4" y1="12" x2="20" y2="12"></line><circle cx="15" cy="12" r="2"></circle><line x1="4" y1="18" x2="20" y2="18"></line><circle cx="7" cy="18" r="2"></circle>'),
            array('name' => 'Product Labels', 'file' => 'hdwebmobile-product-labels/hdwebmobile-product-labels.php', 'description' => 'Sale, new and bestseller labels, kept up to date.', 'tab' => 'product-labels', 'group' => 'product', 'icon' => '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z"></path><circle cx="7.5" cy="7.5" r="1.5"></circle>'),
            array('name' => 'Product Options & Add-ons', 'file' => 'hdwebmobile-product-options-add-ons/hdwebmobile-product-options-add-ons.php', 'description' => 'Paid extras and choices for any product.', 'wporg' => true, 'tab' => 'product-options', 'group' => 'product', 'icon' => '<line x1="4" y1="6" x2="20" y2="6"></line><circle cx="9" cy="6" r="2" fill="white" stroke="none"></circle><line x1="4" y1="12" x2="20" y2="12"></line><circle cx="15" cy="12" r="2" fill="white" stroke="none"></circle><line x1="4" y1="18" x2="20" y2="18"></line><circle cx="7" cy="18" r="2" fill="white" stroke="none"></circle>'),
            array('name' => 'Product Specifications', 'file' => 'hdwebmobile-product-specifications/hdwebmobile-product-specifications.php', 'description' => 'A clean Specifications tab on every WooCommerce product.', 'wporg' => true, 'tab' => 'product-specifications', 'group' => 'product', 'icon' => '<rect x="3" y="4" width="18" height="16" rx="2"></rect><line x1="3" y1="10" x2="21" y2="10"></line><line x1="9" y1="10" x2="9" y2="20"></line>'),
            array('name' => 'Quick Reorder', 'file' => 'hdwebmobile-quick-reorder/hdwebmobile-quick-reorder.php', 'description' => 'One-click reorder, purchase lists and add by SKU.', 'tab' => 'quick-reorder', 'group' => 'orders', 'icon' => '<path d="M21 12a9 9 0 1 1-3-6.7"></path><path d="M21 4v5h-5"></path>'),
            array('name' => 'Recent Sales Notifications', 'file' => 'hdwebmobile-recent-sales-notifications/hdwebmobile-recent-sales-notifications.php', 'description' => 'Social proof from non-identifying, aggregated data.', 'tab' => 'recent-sales-notifications', 'group' => 'marketing', 'icon' => '<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path>'),
            array('name' => 'Request a Quote', 'file' => 'hdwebmobile-request-a-quote/hdwebmobile-request-a-quote.php', 'description' => 'Only your signed-off quote can become a cart price.', 'tab' => 'request-a-quote', 'group' => 'b2b', 'icon' => '<path d="M7 3h10a2 2 0 0 1 2 2v16l-3-2-2 2-2-2-2 2-2-2-3 2V5a2 2 0 0 1 2-2z"></path><path d="M9 9h6M9 13h4"></path>'),
            array('name' => 'Return & Refund Requests', 'file' => 'hdwebmobile-return-refund-requests/hdwebmobile-return-refund-requests.php', 'description' => 'Every request scoped to the order\'s real customer.', 'tab' => 'return-refund-requests', 'group' => 'orders', 'icon' => '<path d="M3 9l9-6 9 6v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><path d="M9 15l-2.5-2.5L9 10"></path><path d="M6.5 12.5H13a3 3 0 0 1 0 6h-1"></path>'),
            array('name' => 'Sales Countdown', 'file' => 'hdwebmobile-sales-countdown/hdwebmobile-sales-countdown.php', 'description' => 'Real stock counts shown live. No fake urgency.', 'tab' => 'sales-countdown', 'group' => 'product', 'icon' => '<circle cx="12" cy="13" r="9"></circle><path d="M12 7.5v6l4 2.2"></path>'),
            array('name' => 'Secure Downloads', 'file' => 'hdwebmobile-secure-downloads/hdwebmobile-secure-downloads.php', 'description' => 'No file path is ever read from a request.', 'tab' => 'secure-downloads', 'group' => 'orders', 'icon' => '<path d="M12 3v12"></path><path d="M7 10l5 5 5-5"></path><path d="M4 19h16"></path>'),
            array('name' => 'Shipment Tracking', 'file' => 'hdwebmobile-shipment-tracking/hdwebmobile-shipment-tracking.php', 'description' => 'Tracking numbers customers can follow.', 'wporg' => true, 'tab' => 'shipment-tracking', 'group' => 'orders', 'icon' => '<rect x="1" y="7" width="13" height="9" rx="1"></rect><path d="M14 10h4l3 3v3h-7z"></path><circle cx="6" cy="18.3" r="1.6"></circle><circle cx="17" cy="18.3" r="1.6"></circle>'),
            array('name' => 'Simple Subscriptions', 'file' => 'hdwebmobile-simple-subscriptions/hdwebmobile-simple-subscriptions.php', 'description' => 'Recurring orders on schedule, no card data ever stored.', 'tab' => 'subscriptions', 'group' => 'orders', 'icon' => '<path d="M3 12a9 9 0 0 1 15-6.7L21 8"></path><path d="M21 3v5h-5"></path><path d="M21 12a9 9 0 0 1-15 6.7L3 16"></path><path d="M3 21v-5h5"></path>'),
            array('name' => 'Size Charts', 'file' => 'hdwebmobile-size-charts/hdwebmobile-size-charts.php', 'description' => 'Edited only through a capability- and nonce-checked admin form.', 'tab' => 'size-charts', 'group' => 'product', 'icon' => '<rect x="2" y="8" width="20" height="8" rx="1"></rect><line x1="6" y1="8" x2="6" y2="12"></line><line x1="10" y1="8" x2="10" y2="12"></line><line x1="14" y1="8" x2="14" y2="12"></line><line x1="18" y1="8" x2="18" y2="12"></line>'),
            array('name' => 'Social Login', 'file' => 'hdwebmobile-social-login/hdwebmobile-social-login.php', 'description' => 'Every token verified against Google\'s current public keys.', 'tab' => 'social-login', 'group' => 'accounts', 'icon' => '<circle cx="12" cy="8" r="4"></circle><path d="M4 21v-1a7 7 0 0 1 12-4.9"></path><circle cx="18" cy="17" r="4"></circle><path d="M18 15.5v3M16.5 17h3"></path>'),
            array('name' => 'Socials Floating', 'file' => 'hdwebmobile-socials-floating/hdwebmobile-socials-floating.php', 'description' => 'Contact buttons that know when you are open.', 'wporg' => true, 'group' => 'marketing', 'icon' => '<circle cx="6" cy="12" r="2.3"></circle><circle cx="18" cy="5" r="2.3"></circle><circle cx="18" cy="19" r="2.3"></circle><path d="M8 10.8l8-4.4M8 13.2l8 4.4"></path>'),
            array('name' => 'Spin & Win', 'file' => 'hdwebmobile-spin-and-win/hdwebmobile-spin-and-win.php', 'description' => 'Gamified popup discounts for WooCommerce.', 'wporg' => true, 'tab' => 'spin-and-win', 'group' => 'marketing', 'icon' => '<circle cx="12" cy="12" r="9"></circle><circle cx="12" cy="12" r="3.2"></circle><path d="M12 3v4.2M12 16.8V21M3 12h4.2M16.8 12H21"></path>'),
            array('name' => 'Vendor Marketplace', 'file' => 'hdwebmobile-vendor-marketplace/hdwebmobile-vendor-marketplace.php', 'description' => 'Vendors only touch their own products, orders and earnings.', 'tab' => 'vendor-marketplace', 'group' => 'b2b', 'icon' => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path><path d="M3 6h18"></path><path d="M16 10a4 4 0 0 1-8 0"></path>'),
            array('name' => 'Wholesale Pricing', 'file' => 'hdwebmobile-wholesale-pricing/hdwebmobile-wholesale-pricing.php', 'description' => 'Role-based prices, gated by admin approval only.', 'tab' => 'wholesale-pricing', 'group' => 'b2b', 'icon' => '<circle cx="12" cy="12" r="9.5"></circle><line x1="8" y1="16" x2="16" y2="8"></line><circle cx="9" cy="9" r="1.3"></circle><circle cx="15" cy="15" r="1.3"></circle>'),
            array('name' => 'Wishlist', 'file' => 'hdwebmobile-wishlist/hdwebmobile-wishlist.php', 'description' => 'Save-for-later that works on every page.', 'wporg' => true, 'tab' => 'wishlist', 'group' => 'product', 'icon' => '<path d="M12 20s-7-4.35-9.5-9C1 7.5 3 4 6.5 4c2 0 3.5 1.5 4.5 3 1-1.5 2.5-3 4.5-3C19 4 21 7.5 19.5 11 17 15.65 12 20 12 20z"></path>'),
        );
    }
}

HDCSR_Hub::init();
