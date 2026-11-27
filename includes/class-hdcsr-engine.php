<?php

namespace htrxuan\hdcsr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Applies the enabled rules to the shipping rates WooCommerce calculated for a package.
 *
 * Everything is decided on the server from the cart WooCommerce itself built (product ids,
 * quantities, line totals) and the logged-in user -- never from anything the browser sends.
 * Works for the classic and the block-based cart/checkout, which both read
 * `woocommerce_package_rates`.
 */
final class HDCSR_Engine
{

    private static $instance = null;

    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        add_filter('woocommerce_package_rates', array($this, 'filter_rates'), 100, 2);
        add_filter('woocommerce_cart_shipping_packages', array($this, 'add_cache_key'));
    }

    /**
     * WooCommerce caches rates per package hash. Adding the rules version, the customer's
     * role and the weekday to the package makes it recalculate whenever any of them change.
     */
    public function add_cache_key($packages)
    {
        $key = array(HDCSR_Rules::version(), implode(',', self::current_roles()), current_time('N'));
        foreach ($packages as $i => $package) {
            $packages[$i]['hdcsr'] = $key;
        }
        return $packages;
    }

    public static function current_roles()
    {
        $user = wp_get_current_user();
        return ($user && $user->exists()) ? array_values((array) $user->roles) : array('guest');
    }

    /**
     * Facts about one package that rules are checked against.
     */
    public static function context($package)
    {
        $incl_tax   = 'incl' === get_option('woocommerce_tax_display_cart');
        $subtotal   = 0.0;
        $weight     = 0.0;
        $qty        = 0;
        $categories = array();
        $classes    = array();

        foreach ((array) ($package['contents'] ?? array()) as $item) {
            $product = isset($item['data']) ? $item['data'] : null;
            if (!$product instanceof \WC_Product) {
                continue;
            }
            $q         = (int) ($item['quantity'] ?? 0);
            $qty      += $q;
            $subtotal += (float) ($item['line_total'] ?? 0) + ($incl_tax ? (float) ($item['line_tax'] ?? 0) : 0);
            $weight   += (float) $product->get_weight() * $q;

            $parent_id  = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
            $categories = array_merge($categories, wc_get_product_term_ids($parent_id, 'product_cat'));
            $class_id   = (int) $product->get_shipping_class_id();
            if ($class_id) {
                $classes[] = $class_id;
            }
        }

        $coupons = isset($package['applied_coupons']) ? (array) $package['applied_coupons'] : (WC()->cart ? WC()->cart->get_applied_coupons() : array());

        return array(
            'coupons'    => array_values(array_map('wc_format_coupon_code', $coupons)),
            'subtotal'   => $subtotal,
            'weight'     => $weight,
            'qty'        => $qty,
            'categories' => array_values(array_unique(array_map('intval', $categories))),
            'classes'    => array_values(array_unique($classes)),
            'roles'      => self::current_roles(),
            'country'    => (string) ($package['destination']['country'] ?? ''),
            'day'        => (int) current_time('N'),
        );
    }

    private static function in_range($value, $min, $max)
    {
        if ('' !== $min && $value < (float) $min) {
            return false;
        }
        if ('' !== $max && $value > (float) $max) {
            return false;
        }
        return true;
    }

    private static function list_matches($have, $wanted, $mode)
    {
        if (!$wanted) {
            return true;
        }
        $hit = (bool) array_intersect($have, $wanted);
        return 'none' === $mode ? !$hit : $hit;
    }

    /** True when every condition the rule sets is met (unset conditions are skipped). */
    public static function rule_matches($rule, $ctx)
    {
        return self::in_range($ctx['subtotal'], $rule['subtotal_min'], $rule['subtotal_max'])
            && self::in_range($ctx['weight'], $rule['weight_min'], $rule['weight_max'])
            && self::in_range($ctx['qty'], $rule['qty_min'], $rule['qty_max'])
            && self::list_matches($ctx['categories'], $rule['categories'], $rule['category_match'])
            && self::list_matches($ctx['classes'], $rule['classes'], $rule['class_match'])
            && self::list_matches($ctx['coupons'], $rule['coupons'], $rule['coupon_match'])
            && (!$rule['roles'] || array_intersect($ctx['roles'], $rule['roles']))
            && (!$rule['countries'] || in_array($ctx['country'], $rule['countries'], true))
            && (!$rule['days'] || in_array($ctx['day'], $rule['days'], true));
    }

    /** Does a rate belong to the rule's chosen methods? */
    public static function rate_selected($rate, $methods)
    {
        return in_array($rate->get_id(), $methods, true)
            || in_array('type:' . $rate->get_method_id(), $methods, true);
    }

    public function filter_rates($rates, $package)
    {
        $rules = array_filter(HDCSR_Rules::all(), function ($r) {
            return $r['enabled'];
        });
        if (!$rules || !is_array($rates)) {
            return $rates;
        }
        $ctx = self::context($package);
        foreach ($rules as $rule) {
            if (self::rule_matches($rule, $ctx)) {
                $rates = self::apply($rule, $rates);
            }
        }
        return $rates;
    }

    /**
     * @param array                $rule
     * @param \WC_Shipping_Rate[] $rates
     */
    public static function apply($rule, $rates)
    {
        foreach ($rates as $key => $rate) {
            $selected = self::rate_selected($rate, $rule['methods']);
            switch ($rule['action']) {
                case 'hide':
                    if ($selected) {
                        unset($rates[$key]);
                    }
                    break;
                case 'only':
                    if (!$selected) {
                        unset($rates[$key]);
                    }
                    break;
                case 'surcharge_fixed':
                case 'surcharge_percent':
                case 'set_cost':
                    if ($selected) {
                        self::change_cost($rate, $rule['action'], (float) $rule['amount']);
                    }
                    break;
                case 'limit_cost':
                    if ($selected) {
                        self::limit_cost($rate, $rule['cost_min'], $rule['cost_max']);
                    }
                    break;
            }
        }
        return $rates;
    }

    /** Keeps a rate's cost inside [min, max]; either bound may be empty. Free rates stay free. */
    private static function limit_cost($rate, $min, $max)
    {
        $cost = (float) $rate->get_cost();
        $new  = $cost;
        if ('' !== $min && $new < (float) $min && $cost > 0) {
            $new = (float) $min;
        }
        if ('' !== $max && $new > (float) $max) {
            $new = (float) $max;
        }
        if ($new !== $cost) {
            self::change_cost($rate, 'set_cost', $new);
        }
    }

    private static function change_cost($rate, $action, $amount)
    {
        $cost = (float) $rate->get_cost();
        if ('surcharge_fixed' === $action) {
            $cost += $amount;
        } elseif ('surcharge_percent' === $action) {
            $cost += $cost * $amount / 100;
        } else {
            $cost = $amount;
        }
        $cost = max(0, round($cost, wc_get_price_decimals()));
        $rate->set_cost($cost);

        // Recalculate tax the same way WooCommerce does for a taxable method.
        $taxable = !empty($rate->get_taxes());
        $instance_id = $rate->get_instance_id();
        if ($instance_id) {
            $method = \WC_Shipping_Zones::get_shipping_method($instance_id);
            if ($method) {
                $taxable = $method->is_taxable();
            }
        }
        $rate->set_taxes($taxable && wc_tax_enabled() ? \WC_Tax::calc_shipping_tax($cost, \WC_Tax::get_shipping_tax_rates()) : array());
    }
}
