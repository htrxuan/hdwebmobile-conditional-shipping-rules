<?php

namespace htrxuan\hdcsr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "Conditional Shipping Rules" hub tab. The two admin_post handlers are the only write
 * paths; each checks manage_woocommerce and a nonce before reading input, and every value
 * is then validated by HDCSR_Rules.
 */
class HDCSR_Admin
{

    const NONCE_SAVE = 'hdcsr_save_rule';
    const NONCE_OP   = 'hdcsr_rule_op';
    const TAB        = 'conditional-shipping-rules';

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
        require_once HDCSR_PLUGIN_DIR . 'includes/class-hdcsr-hub.php';
        add_filter('hdwebmobile_hub_tabs', array($this, 'register_hub_tabs'));
        add_action('admin_post_hdcsr_save_rule', array($this, 'handle_save'));
        add_action('admin_post_hdcsr_rule_op', array($this, 'handle_op'));
    }

    public function register_hub_tabs($tabs)
    {
        $tabs[self::TAB] = array(
            'label'  => __('Shipping Rules', 'hdwebmobile-conditional-shipping-rules'),
            'order'  => 167,
            'render' => array($this, 'render_page'),
        );
        return $tabs;
    }

    private static function page_url($args = array())
    {
        return add_query_arg($args, admin_url('admin.php?page=hdwebmobile&tab=' . self::TAB));
    }

    private static function finish($type, $message, $args = array())
    {
        set_transient('hdcsr_notice_' . get_current_user_id(), array('type' => $type, 'message' => $message), 60);
        wp_safe_redirect(self::page_url($args));
        exit;
    }

    private static function deny($message)
    {
        wp_die(esc_html($message));
    }

    public function handle_save()
    {
        if (!current_user_can('manage_woocommerce')) {
            self::deny(__('You do not have permission to do this.', 'hdwebmobile-conditional-shipping-rules'));
        }
        if (!isset($_POST['hdcsr_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hdcsr_nonce'])), self::NONCE_SAVE)) {
            self::deny(__('Security check failed. Please try again.', 'hdwebmobile-conditional-shipping-rules'));
        }

        $id    = isset($_POST['rule_id']) ? sanitize_key(wp_unslash($_POST['rule_id'])) : '';
        $input = array('enabled' => !empty($_POST['enabled']));
        foreach (array('name', 'amount', 'cost_min', 'cost_max', 'subtotal_min', 'subtotal_max', 'weight_min', 'weight_max', 'qty_min', 'qty_max', 'category_match', 'class_match', 'coupon_match') as $key) {
            $input[$key] = isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
        }
        $input['action'] = isset($_POST['rule_action']) ? sanitize_key(wp_unslash($_POST['rule_action'])) : '';
        foreach (array('methods', 'categories', 'classes', 'coupons', 'roles', 'countries', 'days') as $key) {
            $input[$key] = isset($_POST[$key]) && is_array($_POST[$key])
                ? array_map('sanitize_text_field', wp_unslash($_POST[$key]))
                : array();
        }

        $result = HDCSR_Rules::save($input, $id);
        if (is_wp_error($result)) {
            self::finish('error', $result->get_error_message(), '' !== $id ? array('edit' => $id) : array('add' => 1));
        }
        self::finish('success', __('Rule saved.', 'hdwebmobile-conditional-shipping-rules'));
    }

    public function handle_op()
    {
        if (!current_user_can('manage_woocommerce')) {
            self::deny(__('You do not have permission to do this.', 'hdwebmobile-conditional-shipping-rules'));
        }
        if (!isset($_POST['hdcsr_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hdcsr_nonce'])), self::NONCE_OP)) {
            self::deny(__('Security check failed. Please try again.', 'hdwebmobile-conditional-shipping-rules'));
        }
        $id = isset($_POST['rule_id']) ? sanitize_key(wp_unslash($_POST['rule_id'])) : '';
        $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        if (!HDCSR_Rules::get($id)) {
            self::finish('error', __('That rule no longer exists.', 'hdwebmobile-conditional-shipping-rules'));
        }
        switch ($op) {
            case 'delete':
                HDCSR_Rules::delete($id);
                self::finish('success', __('Rule deleted.', 'hdwebmobile-conditional-shipping-rules'));
                break;
            case 'toggle':
                HDCSR_Rules::toggle($id);
                break;
            case 'up':
                HDCSR_Rules::move($id, -1);
                break;
            case 'down':
                HDCSR_Rules::move($id, 1);
                break;
        }
        wp_safe_redirect(self::page_url());
        exit;
    }

    /* ---------- screens ---------- */

    public function render_page()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'hdwebmobile-conditional-shipping-rules'));
        }

        $notice = get_transient('hdcsr_notice_' . get_current_user_id());
        if ($notice) {
            delete_transient('hdcsr_notice_' . get_current_user_id());
            printf(
                '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
                'error' === $notice['type'] ? 'error' : 'success',
                esc_html($notice['message'])
            );
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen switches; every write goes through a nonce-checked admin_post handler.
        $edit = isset($_GET['edit']) ? sanitize_key(wp_unslash($_GET['edit'])) : '';
        $add  = !empty($_GET['add']);
        // phpcs:enable

        if ($add || ('' !== $edit && HDCSR_Rules::get($edit))) {
            $this->render_form($add ? null : HDCSR_Rules::get($edit));
            return;
        }
        $this->render_list();
    }

    private function op_button($rule_id, $op, $label, $class = 'button button-small', $confirm = '')
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;" <?php echo $confirm ? 'onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ');"' : ''; ?>>
            <input type="hidden" name="action" value="hdcsr_rule_op" />
            <input type="hidden" name="rule_id" value="<?php echo esc_attr($rule_id); ?>" />
            <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>" />
            <?php wp_nonce_field(self::NONCE_OP, 'hdcsr_nonce', false); ?>
            <button type="submit" class="<?php echo esc_attr($class); ?>"><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    private static function summary($rule)
    {
        $parts = array();
        $cur   = get_woocommerce_currency_symbol();
        $unit  = get_option('woocommerce_weight_unit');
        $range = function ($min, $max, $what, $suffix = '', $prefix = '') {
            if ('' !== $min && '' !== $max) {
                return sprintf('%s %s%s–%s%s', $what, $prefix, $min, $max, $suffix);
            }
            if ('' !== $min) {
                return sprintf('%s ≥ %s%s%s', $what, $prefix, $min, $suffix);
            }
            if ('' !== $max) {
                return sprintf('%s ≤ %s%s%s', $what, $prefix, $max, $suffix);
            }
            return '';
        };
        $parts[] = $range($rule['subtotal_min'], $rule['subtotal_max'], __('Subtotal', 'hdwebmobile-conditional-shipping-rules'), '', $cur);
        $parts[] = $range($rule['weight_min'], $rule['weight_max'], __('Weight', 'hdwebmobile-conditional-shipping-rules'), ' ' . $unit);
        $parts[] = $range($rule['qty_min'], $rule['qty_max'], __('Items', 'hdwebmobile-conditional-shipping-rules'));
        $lists = array(
            'categories' => array(HDCSR_Rules::category_choices(), __('Categories', 'hdwebmobile-conditional-shipping-rules'), $rule['category_match']),
            'classes'    => array(HDCSR_Rules::class_choices(), __('Shipping classes', 'hdwebmobile-conditional-shipping-rules'), $rule['class_match']),
            'coupons'    => array(HDCSR_Rules::coupon_choices(), __('Coupons', 'hdwebmobile-conditional-shipping-rules'), $rule['coupon_match']),
            'roles'      => array(HDCSR_Rules::role_choices(), __('Roles', 'hdwebmobile-conditional-shipping-rules'), 'any'),
            'countries'  => array(HDCSR_Rules::country_choices(), __('Countries', 'hdwebmobile-conditional-shipping-rules'), 'any'),
            'days'       => array(HDCSR_Rules::day_choices(), __('Days', 'hdwebmobile-conditional-shipping-rules'), 'any'),
        );
        foreach ($lists as $key => $def) {
            if ($rule[$key]) {
                $names = array_intersect_key($def[0], array_flip($rule[$key]));
                $parts[] = $def[1] . ('none' === $def[2] ? ' ' . __('(none of)', 'hdwebmobile-conditional-shipping-rules') : '') . ': ' . implode(', ', $names);
            }
        }
        $parts = array_filter($parts);
        return $parts ? implode(' · ', $parts) : __('Always', 'hdwebmobile-conditional-shipping-rules');
    }

    private static function action_labels()
    {
        return array(
            'hide'              => __('Hide these methods', 'hdwebmobile-conditional-shipping-rules'),
            'only'              => __('Show only these methods', 'hdwebmobile-conditional-shipping-rules'),
            'surcharge_fixed'   => __('Add a fixed amount to their cost', 'hdwebmobile-conditional-shipping-rules'),
            'surcharge_percent' => __('Add a percentage to their cost', 'hdwebmobile-conditional-shipping-rules'),
            'set_cost'          => __('Set their cost to a fixed amount', 'hdwebmobile-conditional-shipping-rules'),
            'limit_cost'        => __('Keep their cost between a minimum and maximum', 'hdwebmobile-conditional-shipping-rules'),
        );
    }

    private function render_list()
    {
        $rules   = HDCSR_Rules::all();
        $methods = HDCSR_Rules::method_choices();
        $actions = self::action_labels();
        ?>
        <p><?php esc_html_e('Rules adjust the shipping methods your customers see at checkout. When every condition of an enabled rule matches the cart, its action is applied. Rules run from top to bottom, so a later rule works on the result of an earlier one.', 'hdwebmobile-conditional-shipping-rules'); ?></p>
        <?php if (!$methods) : ?>
            <div class="notice notice-warning inline"><p><?php esc_html_e('You have no shipping methods yet. Add them under WooCommerce > Settings > Shipping first.', 'hdwebmobile-conditional-shipping-rules'); ?></p></div>
        <?php endif; ?>
        <p><a class="button button-primary" href="<?php echo esc_url(self::page_url(array('add' => 1))); ?>"><?php esc_html_e('Add rule', 'hdwebmobile-conditional-shipping-rules'); ?></a></p>

        <table class="widefat striped" style="max-width:1100px;">
            <thead>
                <tr>
                    <th style="width:22%;"><?php esc_html_e('Rule', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <th><?php esc_html_e('When', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <th><?php esc_html_e('Then', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <th style="width:90px;"><?php esc_html_e('Status', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rules) : ?>
                <tr><td colspan="5"><?php esc_html_e('No rules yet.', 'hdwebmobile-conditional-shipping-rules'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($rules as $i => $rule) : ?>
                <tr>
                    <td><strong><?php echo esc_html($rule['name']); ?></strong></td>
                    <td><?php echo esc_html(self::summary($rule)); ?></td>
                    <td>
                        <?php
                        $then = $actions[$rule['action']];
                        if ('' !== $rule['amount']) {
                            $then .= ' (' . ('surcharge_percent' === $rule['action'] ? $rule['amount'] . '%' : wp_strip_all_tags(wc_price($rule['amount']))) . ')';
                        }
                        if ('limit_cost' === $rule['action']) {
                            $then .= ' (' . ('' !== $rule['cost_min'] ? wp_strip_all_tags(wc_price($rule['cost_min'])) : '0') . ' – ' . ('' !== $rule['cost_max'] ? wp_strip_all_tags(wc_price($rule['cost_max'])) : '∞') . ')';
                        }
                        echo esc_html($then . ': ' . implode(', ', array_intersect_key($methods, array_flip($rule['methods']))));
                        ?>
                    </td>
                    <td><?php $this->op_button($rule['id'], 'toggle', $rule['enabled'] ? __('Enabled', 'hdwebmobile-conditional-shipping-rules') : __('Disabled', 'hdwebmobile-conditional-shipping-rules'), $rule['enabled'] ? 'button button-small button-primary' : 'button button-small'); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php if ($i > 0) {
                            $this->op_button($rule['id'], 'up', '↑');
                        } ?>
                        <?php if ($i < count($rules) - 1) {
                            $this->op_button($rule['id'], 'down', '↓');
                        } ?>
                        <a class="button button-small" href="<?php echo esc_url(self::page_url(array('edit' => $rule['id']))); ?>"><?php esc_html_e('Edit', 'hdwebmobile-conditional-shipping-rules'); ?></a>
                        <?php $this->op_button($rule['id'], 'delete', __('Delete', 'hdwebmobile-conditional-shipping-rules'), 'button button-small', __('Delete this rule?', 'hdwebmobile-conditional-shipping-rules')); ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private function checkboxes($name, $choices, $selected)
    {
        echo '<div style="display:flex;flex-wrap:wrap;gap:4px 16px;max-width:760px;">';
        foreach ($choices as $value => $label) {
            printf(
                '<label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label>',
                esc_attr($name),
                esc_attr($value),
                checked(in_array((string) $value, array_map('strval', $selected), true), true, false),
                esc_html($label)
            );
        }
        echo '</div>';
    }

    private function multiselect($name, $choices, $selected, $placeholder)
    {
        printf('<select name="%1$s[]" multiple="multiple" class="wc-enhanced-select" style="width:100%%;max-width:520px;" data-placeholder="%2$s">', esc_attr($name), esc_attr($placeholder));
        foreach ($choices as $value => $label) {
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                esc_attr($value),
                selected(in_array((string) $value, array_map('strval', $selected), true), true, false),
                esc_html($label)
            );
        }
        echo '</select>';
    }

    private function range_fields($key, $rule, $step = 'any')
    {
        printf(
            '<input type="number" min="0" step="%3$s" name="%1$s_min" value="%2$s" style="width:110px;" placeholder="%4$s" /> – <input type="number" min="0" step="%3$s" name="%1$s_max" value="%5$s" style="width:110px;" placeholder="%6$s" />',
            esc_attr($key),
            esc_attr($rule[$key . '_min']),
            esc_attr($step),
            esc_attr__('min', 'hdwebmobile-conditional-shipping-rules'),
            esc_attr($rule[$key . '_max']),
            esc_attr__('max', 'hdwebmobile-conditional-shipping-rules')
        );
    }

    private function render_form($rule)
    {
        wp_enqueue_script('wc-enhanced-select');
        wp_enqueue_style('woocommerce_admin_styles');

        $is_new = null === $rule;
        $rule   = $is_new ? HDCSR_Rules::defaults() : $rule;
        $methods = HDCSR_Rules::method_choices();
        ?>
        <h2><?php echo $is_new ? esc_html__('Add rule', 'hdwebmobile-conditional-shipping-rules') : esc_html__('Edit rule', 'hdwebmobile-conditional-shipping-rules'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="hdcsr_save_rule" />
            <input type="hidden" name="rule_id" value="<?php echo esc_attr($rule['id']); ?>" />
            <?php wp_nonce_field(self::NONCE_SAVE, 'hdcsr_nonce'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="hdcsr-name"><?php esc_html_e('Rule name', 'hdwebmobile-conditional-shipping-rules'); ?></label></th>
                    <td>
                        <input type="text" id="hdcsr-name" name="name" class="regular-text" maxlength="80" required value="<?php echo esc_attr($rule['name']); ?>" />
                        <label style="margin-left:12px;"><input type="checkbox" name="enabled" value="1" <?php checked($rule['enabled']); ?> /> <?php esc_html_e('Enabled', 'hdwebmobile-conditional-shipping-rules'); ?></label>
                    </td>
                </tr>
                <tr><th colspan="2"><h3 style="margin:0;"><?php esc_html_e('When the cart matches all of these', 'hdwebmobile-conditional-shipping-rules'); ?></h3><p class="description" style="font-weight:normal;"><?php esc_html_e('Leave a condition empty to ignore it.', 'hdwebmobile-conditional-shipping-rules'); ?></p></th></tr>
                <tr>
                    <th scope="row"><?php
                        /* translators: %s: currency symbol */
                        echo esc_html(sprintf(__('Cart subtotal (%s)', 'hdwebmobile-conditional-shipping-rules'), html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')));
                    ?></th>
                    <td><?php $this->range_fields('subtotal', $rule); ?><p class="description"><?php esc_html_e('After coupons, before shipping.', 'hdwebmobile-conditional-shipping-rules'); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><?php
                        /* translators: %s: weight unit */
                        echo esc_html(sprintf(__('Total weight (%s)', 'hdwebmobile-conditional-shipping-rules'), get_option('woocommerce_weight_unit')));
                    ?></th>
                    <td><?php $this->range_fields('weight', $rule); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Number of items', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <td><?php $this->range_fields('qty', $rule, '1'); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Product categories', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <td>
                        <select name="category_match">
                            <option value="any" <?php selected($rule['category_match'], 'any'); ?>><?php esc_html_e('Cart contains any of', 'hdwebmobile-conditional-shipping-rules'); ?></option>
                            <option value="none" <?php selected($rule['category_match'], 'none'); ?>><?php esc_html_e('Cart contains none of', 'hdwebmobile-conditional-shipping-rules'); ?></option>
                        </select><br />
                        <?php $this->multiselect('categories', HDCSR_Rules::category_choices(), $rule['categories'], __('Any category', 'hdwebmobile-conditional-shipping-rules')); ?>
                    </td>
                </tr>
                <?php $classes = HDCSR_Rules::class_choices(); ?>
                <?php if ($classes) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Shipping classes', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <td>
                        <select name="class_match">
                            <option value="any" <?php selected($rule['class_match'], 'any'); ?>><?php esc_html_e('Cart contains any of', 'hdwebmobile-conditional-shipping-rules'); ?></option>
                            <option value="none" <?php selected($rule['class_match'], 'none'); ?>><?php esc_html_e('Cart contains none of', 'hdwebmobile-conditional-shipping-rules'); ?></option>
                        </select><br />
                        <?php $this->checkboxes('classes', $classes, $rule['classes']); ?>
                    </td>
                </tr>
                <?php endif; ?>
                <?php $coupons = HDCSR_Rules::coupon_choices(); ?>
                <?php if ($coupons) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Coupons', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <td>
                        <select name="coupon_match">
                            <option value="any" <?php selected($rule['coupon_match'], 'any'); ?>><?php esc_html_e('Cart uses any of', 'hdwebmobile-conditional-shipping-rules'); ?></option>
                            <option value="none" <?php selected($rule['coupon_match'], 'none'); ?>><?php esc_html_e('Cart uses none of', 'hdwebmobile-conditional-shipping-rules'); ?></option>
                        </select><br />
                        <?php $this->multiselect('coupons', $coupons, $rule['coupons'], __('Any coupon', 'hdwebmobile-conditional-shipping-rules')); ?>
                    </td>
                </tr>
                <?php endif; ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Customer role', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <td><?php $this->checkboxes('roles', HDCSR_Rules::role_choices(), $rule['roles']); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Shipping country', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <td><?php $this->multiselect('countries', HDCSR_Rules::country_choices(), $rule['countries'], __('Any country', 'hdwebmobile-conditional-shipping-rules')); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Day of the week', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <td><?php $this->checkboxes('days', HDCSR_Rules::day_choices(), $rule['days']); ?><p class="description"><?php esc_html_e('Uses your site\'s time zone.', 'hdwebmobile-conditional-shipping-rules'); ?></p></td>
                </tr>
                <tr><th colspan="2"><h3 style="margin:0;"><?php esc_html_e('Then', 'hdwebmobile-conditional-shipping-rules'); ?></h3></th></tr>
                <tr>
                    <th scope="row"><label for="hdcsr-action"><?php esc_html_e('Action', 'hdwebmobile-conditional-shipping-rules'); ?></label></th>
                    <td>
                        <select id="hdcsr-action" name="rule_action">
                            <?php foreach (self::action_labels() as $key => $label) : ?>
                                <option value="<?php echo esc_attr($key); ?>" <?php selected($rule['action'], $key); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p>
                            <label><?php esc_html_e('Amount', 'hdwebmobile-conditional-shipping-rules'); ?>
                                <input type="number" min="0" step="any" name="amount" value="<?php echo esc_attr($rule['amount']); ?>" style="width:110px;" />
                            </label>
                            <span class="description"><?php esc_html_e('Only for the cost actions: a currency amount, or a percentage for "Add a percentage".', 'hdwebmobile-conditional-shipping-rules'); ?></span>
                        </p>
                        <p>
                            <label><?php esc_html_e('Minimum cost', 'hdwebmobile-conditional-shipping-rules'); ?>
                                <input type="number" min="0" step="any" name="cost_min" value="<?php echo esc_attr($rule['cost_min']); ?>" style="width:110px;" />
                            </label>
                            <label style="margin-left:12px;"><?php esc_html_e('Maximum cost', 'hdwebmobile-conditional-shipping-rules'); ?>
                                <input type="number" min="0" step="any" name="cost_max" value="<?php echo esc_attr($rule['cost_max']); ?>" style="width:110px;" />
                            </label>
                            <span class="description"><?php esc_html_e('Only for "Keep their cost between a minimum and maximum". Leave one empty for no limit on that side; free methods stay free.', 'hdwebmobile-conditional-shipping-rules'); ?></span>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Shipping methods', 'hdwebmobile-conditional-shipping-rules'); ?></th>
                    <td><?php $this->checkboxes('methods', $methods, $rule['methods']); ?></td>
                </tr>
            </table>
            <p>
                <?php submit_button($is_new ? __('Add rule', 'hdwebmobile-conditional-shipping-rules') : __('Save rule', 'hdwebmobile-conditional-shipping-rules'), 'primary', 'submit', false); ?>
                <a class="button" href="<?php echo esc_url(self::page_url()); ?>"><?php esc_html_e('Cancel', 'hdwebmobile-conditional-shipping-rules'); ?></a>
            </p>
        </form>
        <?php
    }
}
