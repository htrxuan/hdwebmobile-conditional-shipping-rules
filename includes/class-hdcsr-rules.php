<?php

namespace htrxuan\hdcsr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Storage and validation for shipping rules -- the only place rules are written.
 *
 * Rules live in one option (`hdcsr_rules`) as an ordered list. Every field is validated
 * against a fixed shape on save: numbers are cast and range-checked, every id (category,
 * shipping class, role, country, shipping method) must exist on this site, and action
 * types come from an allowlist. Nothing stored here is ever evaluated as code.
 */
class HDCSR_Rules
{

    const OPTION         = 'hdcsr_rules';
    const VERSION_OPTION = 'hdcsr_rules_version';
    const MAX_RULES      = 100;

    const ACTIONS = array('hide', 'only', 'surcharge_fixed', 'surcharge_percent', 'set_cost', 'limit_cost');

    public static function defaults()
    {
        return array(
            'id'          => '',
            'name'        => '',
            'enabled'     => true,
            // Conditions (empty = not checked).
            'subtotal_min' => '',
            'subtotal_max' => '',
            'weight_min'   => '',
            'weight_max'   => '',
            'qty_min'      => '',
            'qty_max'      => '',
            'categories'   => array(),
            'category_match' => 'any', // any | none
            'classes'      => array(),
            'class_match'  => 'any',   // any | none
            'coupons'      => array(), // coupon codes
            'coupon_match' => 'any',   // any | none
            'roles'        => array(), // includes the pseudo-role "guest"
            'countries'    => array(),
            'days'         => array(), // 1 (Mon) .. 7 (Sun)
            // Action.
            'action'       => 'hide',
            'methods'      => array(), // rate ids such as "flat_rate:3", or "type:free_shipping"
            'amount'       => '',
            'cost_min'     => '', // limit_cost only
            'cost_max'     => '',
        );
    }

    /** @return array<int, array> */
    public static function all()
    {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored)) {
            return array();
        }
        $out = array();
        foreach ($stored as $rule) {
            if (is_array($rule) && !empty($rule['id'])) {
                $out[] = array_merge(self::defaults(), array_intersect_key($rule, self::defaults()));
            }
        }
        return $out;
    }

    public static function get($id)
    {
        foreach (self::all() as $rule) {
            if ($rule['id'] === $id) {
                return $rule;
            }
        }
        return null;
    }

    /** Changes whenever rules change, so WooCommerce recalculates cached shipping rates. */
    public static function version()
    {
        return (string) get_option(self::VERSION_OPTION, '1');
    }

    private static function store($rules)
    {
        update_option(self::OPTION, array_values($rules), true);
        update_option(self::VERSION_OPTION, (string) time(), true);
    }

    /* ---------- choices offered in the editor (and the allowlists save() checks) ---------- */

    public static function category_choices()
    {
        $terms = get_terms(array('taxonomy' => 'product_cat', 'hide_empty' => false));
        $out   = array();
        if (!is_wp_error($terms)) {
            foreach ($terms as $t) {
                $out[(int) $t->term_id] = $t->name;
            }
        }
        return $out;
    }

    public static function class_choices()
    {
        $out = array();
        foreach (WC()->shipping()->get_shipping_classes() as $t) {
            $out[(int) $t->term_id] = $t->name;
        }
        return $out;
    }

    /** Published coupons, code => code (capped so the editor stays fast). */
    public static function coupon_choices()
    {
        $out = array();
        $ids = get_posts(array('post_type' => 'shop_coupon', 'post_status' => 'publish', 'numberposts' => 500, 'fields' => 'ids', 'orderby' => 'title', 'order' => 'ASC'));
        foreach ($ids as $id) {
            $code = wc_format_coupon_code(get_the_title($id));
            if ('' !== $code) {
                $out[$code] = $code;
            }
        }
        return $out;
    }

    public static function role_choices()
    {
        $out = array('guest' => __('Guest (not logged in)', 'hdwebmobile-conditional-shipping-rules'));
        foreach (wp_roles()->get_names() as $key => $name) {
            $out[$key] = translate_user_role($name);
        }
        return $out;
    }

    public static function country_choices()
    {
        return WC()->countries->get_countries();
    }

    public static function day_choices()
    {
        global $wp_locale;
        $out = array();
        for ($d = 1; $d <= 7; $d++) {
            $out[$d] = $wp_locale->get_weekday($d % 7); // WP_Locale: 0 = Sunday
        }
        return $out;
    }

    /**
     * Every shipping method instance in every zone, plus "any method of this type".
     *
     * @return array<string, string> rate id => label
     */
    public static function method_choices()
    {
        $out   = array();
        $zones = \WC_Shipping_Zones::get_zones();
        $zones[] = array('zone_id' => 0, 'zone_name' => __('Locations not covered by your other zones', 'hdwebmobile-conditional-shipping-rules'));
        $types = array();
        foreach ($zones as $z) {
            $zone = new \WC_Shipping_Zone((int) $z['zone_id']);
            foreach ($zone->get_shipping_methods() as $instance_id => $method) {
                $out[$method->id . ':' . $instance_id] = $zone->get_zone_name() . ' — ' . $method->get_title();
                $types[$method->id] = $method->get_method_title();
            }
        }
        foreach ($types as $id => $title) {
            /* translators: %s: shipping method type, e.g. Flat rate */
            $out['type:' . $id] = sprintf(__('Any "%s" method', 'hdwebmobile-conditional-shipping-rules'), $title);
        }
        return $out;
    }

    /* ---------- write paths ---------- */

    private static function number_or_blank($value, $max = 1000000000)
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ('' === $value) {
            return '';
        }
        $value = wc_format_decimal($value);
        if ('' === $value || !is_numeric($value)) {
            return '';
        }
        $value = (float) $value;
        return ($value < 0 || $value > $max) ? '' : (string) $value;
    }

    private static function pick($values, $allowed, $cast_int = false)
    {
        $out = array();
        foreach ((array) $values as $v) {
            if (!is_scalar($v)) {
                continue;
            }
            $v = $cast_int ? (int) $v : (string) $v;
            if (array_key_exists($v, $allowed)) {
                $out[] = $v;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Validates and stores one rule. $input must already be unslashed.
     *
     * @return string|\WP_Error The rule id.
     */
    public static function save($input, $id = '')
    {
        $rules = self::all();
        $index = null;
        if ('' !== $id) {
            foreach ($rules as $i => $r) {
                if ($r['id'] === $id) {
                    $index = $i;
                }
            }
            if (null === $index) {
                return new \WP_Error('hdcsr_missing', __('That rule no longer exists.', 'hdwebmobile-conditional-shipping-rules'));
            }
        } elseif (count($rules) >= self::MAX_RULES) {
            return new \WP_Error('hdcsr_limit', __('You have reached the maximum number of rules.', 'hdwebmobile-conditional-shipping-rules'));
        }

        $name = isset($input['name']) ? sanitize_text_field($input['name']) : '';
        if ('' === $name || mb_strlen($name) > 80) {
            return new \WP_Error('hdcsr_name', __('Enter a rule name of 1 to 80 characters.', 'hdwebmobile-conditional-shipping-rules'));
        }

        $action = isset($input['action']) && in_array($input['action'], self::ACTIONS, true) ? $input['action'] : '';
        if ('' === $action) {
            return new \WP_Error('hdcsr_action', __('Choose what the rule should do.', 'hdwebmobile-conditional-shipping-rules'));
        }

        $methods = self::pick($input['methods'] ?? array(), self::method_choices());
        if (!$methods) {
            return new \WP_Error('hdcsr_methods', __('Choose at least one shipping method for the rule to act on.', 'hdwebmobile-conditional-shipping-rules'));
        }

        $amount = '';
        if (in_array($action, array('surcharge_fixed', 'surcharge_percent', 'set_cost'), true)) {
            $amount = self::number_or_blank($input['amount'] ?? '', 'surcharge_percent' === $action ? 1000 : 1000000);
            if ('' === $amount) {
                return new \WP_Error('hdcsr_amount', __('Enter a valid amount (0 or more).', 'hdwebmobile-conditional-shipping-rules'));
            }
        }

        $cost_min = '';
        $cost_max = '';
        if ('limit_cost' === $action) {
            $cost_min = self::number_or_blank($input['cost_min'] ?? '', 1000000);
            $cost_max = self::number_or_blank($input['cost_max'] ?? '', 1000000);
            if ('' === $cost_min && '' === $cost_max) {
                return new \WP_Error('hdcsr_limit_empty', __('Enter a minimum cost, a maximum cost, or both.', 'hdwebmobile-conditional-shipping-rules'));
            }
            if ('' !== $cost_min && '' !== $cost_max && (float) $cost_min > (float) $cost_max) {
                return new \WP_Error('hdcsr_limit_order', __('The minimum cost cannot be higher than the maximum cost.', 'hdwebmobile-conditional-shipping-rules'));
            }
        }

        $rule = array(
            'id'             => '' !== $id ? $id : 'r' . strtolower(wp_generate_password(10, false, false)),
            'name'           => $name,
            'enabled'        => !empty($input['enabled']),
            'subtotal_min'   => self::number_or_blank($input['subtotal_min'] ?? ''),
            'subtotal_max'   => self::number_or_blank($input['subtotal_max'] ?? ''),
            'weight_min'     => self::number_or_blank($input['weight_min'] ?? ''),
            'weight_max'     => self::number_or_blank($input['weight_max'] ?? ''),
            'qty_min'        => self::number_or_blank($input['qty_min'] ?? ''),
            'qty_max'        => self::number_or_blank($input['qty_max'] ?? ''),
            'categories'     => self::pick($input['categories'] ?? array(), self::category_choices(), true),
            'category_match' => (isset($input['category_match']) && 'none' === $input['category_match']) ? 'none' : 'any',
            'classes'        => self::pick($input['classes'] ?? array(), self::class_choices(), true),
            'class_match'    => (isset($input['class_match']) && 'none' === $input['class_match']) ? 'none' : 'any',
            'coupons'        => self::pick(array_map('wc_format_coupon_code', (array) ($input['coupons'] ?? array())), self::coupon_choices()),
            'coupon_match'   => (isset($input['coupon_match']) && 'none' === $input['coupon_match']) ? 'none' : 'any',
            'roles'          => self::pick($input['roles'] ?? array(), self::role_choices()),
            'countries'      => self::pick($input['countries'] ?? array(), self::country_choices()),
            'days'           => self::pick($input['days'] ?? array(), self::day_choices(), true),
            'action'         => $action,
            'methods'        => $methods,
            'amount'         => $amount,
            'cost_min'       => $cost_min,
            'cost_max'       => $cost_max,
        );

        if (null === $index) {
            $rules[] = $rule;
        } else {
            $rules[$index] = $rule;
        }
        self::store($rules);
        return $rule['id'];
    }

    public static function delete($id)
    {
        $rules = array_filter(self::all(), function ($r) use ($id) {
            return $r['id'] !== $id;
        });
        self::store($rules);
    }

    public static function toggle($id)
    {
        $rules = self::all();
        foreach ($rules as $i => $r) {
            if ($r['id'] === $id) {
                $rules[$i]['enabled'] = !$r['enabled'];
            }
        }
        self::store($rules);
    }

    /** Moves a rule one place up (-1) or down (+1); rules run top to bottom. */
    public static function move($id, $direction)
    {
        $rules = self::all();
        foreach ($rules as $i => $r) {
            if ($r['id'] === $id) {
                $j = $i + ($direction < 0 ? -1 : 1);
                if (isset($rules[$j])) {
                    $tmp         = $rules[$j];
                    $rules[$j]   = $rules[$i];
                    $rules[$i]   = $tmp;
                    self::store($rules);
                }
                return;
            }
        }
    }
}
