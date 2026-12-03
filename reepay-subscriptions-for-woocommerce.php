<?php

/*
 * Plugin Name: Frisbii Billing
 * Description: Get all the advanced subscription features from Frisbii Billing while still keeping your usual WooCommerce tools. The Frisbii Billing for WooCommerce plugins gives you the best prerequisites to succeed with your subscription business.
 * Author: Frisbii
 * Author URI: https://frisbii.com
 * Version: 1.3.14.1
 * Text Domain: reepay-subscriptions-for-woocommerce
 * Domain Path: /languages
 * WC requires at least: 3.0.0
 * WC tested up to: 9.8.1
 */

if ( ! defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Internal\Utilities\HtmlSanitizer;

const REEPAY_PLUGIN_FILE = __FILE__;

class WooCommerce_Reepay_Subscriptions
{
    /**
     * @var WooCommerce_Reepay_Subscriptions
     */
    private static $instance;

    /**
     * @var WC_Reepay_Subscription_API
     */
    private $api;

    /**
     * @var WC_RS_Log
     */
    private $log;

    /**
     * @var WC_Reepay_Subscription_Plan_Simple
     */
    private $plan_simple;

    /**
     * @var WC_Reepay_Subscription_Plan_Variable
     */
    private $plan_variable;

    /**
     * @var array<string, mixed>
     */
    private static $settings;

    /**
     * @var string
     */
    public static $version = '1.3.14.1';

    /**
     * @var string
     */
    public static $rest_api_namespace = 'reepay_subscription';

    /**
     * @var <string, string>
     */
    public static $compensation_methods = [];

    /**
     * Webhook event types this plugin's own sync/renewal handlers act on with
     * a real effect (subscription/customer state changes) — excluding the 7
     * events already owned and activated by the Frisbii Pay plugin
     * (Reepay\Checkout\Gateways\ReepayGateway::IMPLEMENTED_WEBHOOK_EVENT_TYPES
     * in reepay-woocommerce-payment). Keep this list in sync with that
     * constant by hand if it ever changes — no shared package between the
     * two repos.
     *
     * @var <string>
     */
    const IMPLEMENTED_WEBHOOK_EVENT_TYPES = [
        'subscription_renewal',
        'subscription_on_hold',
        'subscription_cancelled',
        'subscription_uncancelled',
        'subscription_expired',
        'subscription_created',
        'customer_changed',
        'customer_deleted',
    ];

    public static string $db_version = '1.0.2';

    /**
     * @var <string, string>
     */
    public static $page_subscription_terms_options = [];

    /**
     * Constructor
     */
    private function __construct()
    {
        // Check if WooCommerce is active
        include_once(ABSPATH.'wp-admin/includes/plugin.php');
        if ( ! is_plugin_active_for_network('woocommerce/woocommerce.php') && ! is_plugin_active('woocommerce/woocommerce.php')) {
            return;
        }

        $settings = get_option('woocommerce_reepay_checkout_settings');

        self::$settings = [
            'plugin_url'                                 => plugin_dir_url(__FILE__),
            'plugin_path'                                => plugin_dir_path(__FILE__),
            'version'                                    => static::$version,
            'rest_api_namespace'                         => static::$rest_api_namespace,
            'debug'                                      => get_option('_reepay_debug') === 'yes',
            'test_mode'                                  => ! empty($settings['test_mode']) && $settings['test_mode'] === 'yes',
            'api_private_key'                            => ! empty($settings['private_key']) ? $settings['private_key'] : '',
            'api_private_key_test'                       => ! empty($settings['private_key_test']) ? $settings['private_key_test'] : '',
            '_reepay_enable_downgrade'                   => get_option('_reepay_enable_downgrade') === 'yes',
            '_reepay_downgrade_compensation_method'      => get_option('_reepay_downgrade_compensation_method'),
            '_reepay_enable_upgrade'                     => get_option('_reepay_enable_upgrade') === 'yes',
            '_reepay_upgrade_compensation_method'        => get_option('_reepay_upgrade_compensation_method'),
            '_reepay_enable_on_hold'                     => get_option('_reepay_enable_on_hold') === 'yes',
            '_reepay_on_hold_compensation_method'        => get_option('_reepay_on_hold_compensation_method'),
            '_reepay_enable_cancel'                      => get_option('_reepay_enable_cancel') === 'yes',
            '_reepay_suborders_default_renew_status'     => get_option('_reepay_suborders_default_renew_status') ?: 'wc-completed',
            '_reepay_orders_default_subscription_status' => get_option('_reepay_orders_default_subscription_status') ?: 'wc-processing',
            '_reepay_manual_start_date'                  => get_option('_reepay_manual_start_date') === 'yes',
            '_reepay_manual_start_date_status'           => get_option('_reepay_manual_start_date_status') ?: 'wc-completed',
            '_reepay_disable_sub_mails'                  => get_option('_reepay_disable_sub_mails') === 'yes',
            '_reepay_disable_sub_mails_renewals'         => get_option('_reepay_disable_sub_mails_renewals') === 'yes',
            'query_string' => !empty(get_option( 'permalink_structure' )) ? '?' : '&',
        ];

        // Translation-dependent arrays will be initialized in init() method after load_plugin_textdomain()

        $this->includes();
        // init_classes() moved to init() method to ensure translations are loaded first

        register_activation_hook(REEPAY_PLUGIN_FILE, __CLASS__.'::install');
        register_deactivation_hook(REEPAY_PLUGIN_FILE, __CLASS__.'::deactivate');
        add_action('admin_enqueue_scripts', [$this, 'admin_enqueue_scripts']);
        add_action('admin_enqueue_scripts', [$this, 'admin_customer_report']);
        add_filter('plugin_action_links_'.plugin_basename(__FILE__), [$this, 'plugin_action_links']);
        add_filter('woocommerce_settings_tabs_array', [$this, 'add_settings_tab'], 50);
        add_action('woocommerce_settings_tabs_reepay_subscriptions', [$this, 'settings_tab']);
        add_action('woocommerce_update_options_reepay_subscriptions', [$this, 'update_settings']);
        add_filter('plugin_row_meta', [$this, 'plugin_row_meta'], 10, 2);
        add_action('admin_init', [$this, 'reepay_admin_notices']);
        add_action('init', [$this, 'init']);

        add_filter('woocommerce_email_recipient_customer_on_hold_order', [$this, 'disable_emails'], 9999, 2);
        add_filter('woocommerce_email_recipient_customer_processing_order', [$this, 'disable_emails'], 9999, 2);
        add_filter('woocommerce_email_recipient_customer_completed_order', [$this, 'disable_emails'], 9999, 2);
        add_filter('woocommerce_email_recipient_new_order', [$this, 'disable_emails'], 9999, 2);
        add_action('before_woocommerce_init', [$this, 'support_HPOS']);

        if ( ! has_action('woocommerce_admin_field_hr')) {
            add_action('woocommerce_admin_field_hr', [$this, 'hr_field']);
        }

        /**
         * Frisbii Billing check out page terms and condtion checkbox hook
         */
        add_action('wp_enqueue_scripts', [$this, 'subscription_terms_checkbox_script'], 10);
        add_action('woocommerce_review_order_before_submit', [$this, 'subscription_terms_checkbox'], 10);
        add_action('woocommerce_checkout_process', [$this, 'subscription_terms_checkbox_process'], 10);
        add_action('woocommerce_checkout_update_order_meta', [$this, 'subscription_terms_checkbox_order_meta'], 10);
        add_action('woocommerce_admin_order_data_after_billing_address', [$this, 'subscription_terms_display_admin_order_meta'], 10, 1);
        add_action('reepay_subscriptions_orders_created', [$this, 'subscription_terms_checkbox_to_reepay_suborder'], 10, 2);
        
        // Order Pay page hooks
        add_action('woocommerce_pay_order_before_submit', [$this, 'subscription_terms_checkbox_order_pay'], 10);
        add_action('woocommerce_before_pay_action', [$this, 'subscription_terms_checkbox_process_order_pay'], 10, 1);

        add_action('woocommerce_blocks_enqueue_checkout_block_scripts_after', [$this, 'subscription_terms_blocks_checkout_script']);
    }

    public function support_HPOS()
    {
        if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables',
                __FILE__, true);
        }
    }
	
	/**
	 * @param $recipient string
	 * @param $order WC_Order
	 *
	 * @return string
	 */
    public function disable_emails(string $recipient, $order): string
    {
        /*
	    $page = $_GET['page'] = $_GET['page'] ?? '';
	    if ( 'wc-settings' === $page || ! is_a( 'WC_Order', $order ) ) {
		    return $recipient;
	    }
        */
        if($order){
            $parent_id = $order->get_parent_id();
            $is_sub_order = $parent_id != 0;
            if ( self::$settings['_reepay_disable_sub_mails'] ) {
                if ( ! $is_sub_order ) {
                    $is_subscription = $order->get_meta('_reepay_is_subscription');
                    if ( ! empty($is_subscription) ) {
                        $recipient = '';
                    }
                }
            }
            if ( self::$settings['_reepay_disable_sub_mails_renewals'] ) {
                if ( $is_sub_order ) {
                    $parent_order = wc_get_order($parent_id);
                    $is_subscription_parent_order = $parent_order->get_meta('_reepay_is_subscription');
                    if ( ! empty($is_subscription_parent_order) ) {
                        $recipient = '';
                    }
                }
            }
        }
        return $recipient;
    }

    public function hr_field()
    {
        ?>
        <tr valign="top" class="" style="border-top: 1px solid #c3c4c7">
        </tr>
        <?php
    }

    public static function install()
    {
        flush_rewrite_rules();

        if ( ! get_option('woocommerce_reepay_subscriptions_version')) {
            add_option('woocommerce_reepay_subscriptions_version', self::$db_version);
        }

        set_transient('woocommerce_reepay_subscriptions_activated', true, 60 * 60);
    }

    public static function deactivate()
    {
        flush_rewrite_rules();
    }

    public function init()
    {
        load_plugin_textdomain('reepay-subscriptions-for-woocommerce', false,
            dirname(plugin_basename(__FILE__)).'/languages');

        // Initialize translation-dependent arrays after load_plugin_textdomain()
        self::$compensation_methods = [
            'none'            => __('None', 'reepay-subscriptions-for-woocommerce'),
            'full_refund'     => __('Full refund', 'reepay-subscriptions-for-woocommerce'),
            'prorated_refund' => __('Prorated refund', 'reepay-subscriptions-for-woocommerce'),
            'full_credit'     => __('Full credit', 'reepay-subscriptions-for-woocommerce'),
            'prorated_credit' => __('Prorated credit', 'reepay-subscriptions-for-woocommerce'),
        ];

        $list_page = get_pages(
            array(
                'post_status' => array( 'draft', 'publish' ),
            )
        );

        $list_page_array = array();
        if( $list_page ){
            $list_page_array[0] = __('— Select —', 'reepay-subscriptions-for-woocommerce');
            foreach( $list_page as $page ){
                $list_page_array[$page->ID] = $page->post_title;
            }
        }
        self::$page_subscription_terms_options = $list_page_array;

        // Initialize classes after translations are loaded
        $this->init_classes();

        new WC_Reepay_Subscriptions_Update(self::$db_version);
    }

    public function reepay_admin_notices()
    {
        if ( ! class_exists('WC_ReepayCheckout', false)) {
            WC_Reepay_Subscription_Admin_Notice::add_activation_notice(
                sprintf(
                    wp_kses(
                        __('The plugin Frisbii Pay is required for Frisbii Billing for WooCommerce. <a target="_blank" href="%s">Please install and activate the plugin.</a>',
                            'reepay-subscriptions-for-woocommerce'
                        ), [
                            'a' => [
                                'href'   => true,
                                'target' => true
                            ]
                        ]
                    ),
                    'https://wordpress.org/plugins/reepay-checkout-gateway/'
                )
            );
        }
    }

    /**
     * Show row meta on the plugin screen.
     *
     * @param  mixed  $links  Plugin Row Meta.
     * @param  mixed  $file  Plugin Base file.
     *
     * @return array
     */
    public function plugin_row_meta($links, $file)
    {
        if (plugin_basename(__FILE__) !== $file) {
            return $links;
        }

        $row_meta = [
            'account' => '<a target="_blank" href="https://signup.billwerk.plus/?_gl=1*1iccm28*_gcl_aw*R0NMLjE2NTY1ODI3MTQuQ2p3S0NBandrX1dWQmhCWkVpd0FVSFFDbVJaNDJmVmVQWFc4LUlpVDRndE83bWRmaW5NNG5wZDhkaG12dVJFOEZkbDR4eXVMNlZpMTRSb0N1b2NRQXZEX0J3RQ..*_ga*MjA3MDA3MTk4LjE2NTM2MzgwNjY.*_ga_F82PFFEF3F*MTY2Mjk2NTEwNS4xOS4xLjE2NjI5NjUxODkuMC4wLjA.&_ga=2.98685660.319325710.1662963483-207007198.1653638066#/en">'.__('Get free test account',
                    'reepay-subscriptions-for-woocommerce').'</a>',
            'pricing' => '<a target="_blank" href="https://billwerk.plus/pricing/">'.__('Pricing',
                    'reepay-subscriptions-for-woocommerce').'</a>',
        ];


        return array_merge($links, $row_meta);
    }

    public function admin_customer_report()
    {
        // Security: Sanitize path parameter
        $path = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : '';
        
        if ( $path === '/customers' ) {
            $script_path       = 'assets/js/analytics/build/index.js';
            $script_asset_path = $this->settings('plugin_url').'assets/js/analytics/build/index.asset.php';
            $script_asset      = file_exists($script_asset_path)
                ? require($script_asset_path)
                : ['dependencies' => [], 'version' => filemtime($this->settings('plugin_path').$script_path)];
            $script_url        = $this->settings('plugin_url').$script_path;

            wp_register_script(
                'reepay-customer-extends',
                $script_url,
                $script_asset['dependencies'],
                $script_asset['version'],
                true
            );

            wp_register_style(
                'reepay-customer-extends',
                $this->settings('plugin_url').'assets/js/analytics/build/index.css',
                // Add any dependencies styles may have, such as wp-components.
                [],
                filemtime($this->settings('plugin_path').'assets/js/analytics/build/index.css')
            );

            wp_enqueue_script('reepay-customer-extends');
            wp_enqueue_style('reepay-customer-extends');
        }
    }

    /**
     * Add relevant links to plugins page
     *
     * @param  array  $links
     *
     * @return array
     */
    public function plugin_action_links($links)
    {
        $plugin_links = [
            '<a href="'.admin_url('admin.php?page=wc-settings&tab=reepay_subscriptions').'">'.__('Settings',
                'reepay-subscriptions-for-woocommerce').'</a>'
        ];

        return array_merge($plugin_links, $links);
    }

    public function add_settings_tab($settings_tabs)
    {
        $settings_tabs['reepay_subscriptions'] = __('Frisbii Billing',
            'reepay-subscriptions-for-woocommerce');

        return $settings_tabs;
    }

    public function settings_tab()
    {
        wc_get_template(
            'admin-list-menu.php',
            [
                'active_item' => 0,
            ],
            '',
            reepay_s()->settings('plugin_path').'templates/'
        );

        woocommerce_admin_fields(static::get_settings());
    }

    public function update_settings()
    {
        woocommerce_update_options(static::get_settings());

        $this->enable_all_webhook_event_types();
    }

    /**
     * Decide whether this plugin's implemented webhook event types need to be
     * activated on the Frisbii account.
     *
     * Only activates them when NONE of the implemented event types are
     * currently enabled — if even one is already enabled, the merchant's
     * configuration is assumed deliberate and is left untouched. Existing
     * event types (ours, the payment plugin's, or third-party) are always
     * preserved, never removed.
     *
     * @param array $existing_event_types Event types currently enabled on the Frisbii account.
     *
     * @return array{needs_update: bool, event_types: array} needs_update is true when
     *               none of the implemented event types were present; event_types is
     *               the full array to send on the next PUT either way.
     */
    public function resolve_webhook_event_types(array $existing_event_types): array
    {
        $needs_update = empty(array_intersect($existing_event_types, static::IMPLEMENTED_WEBHOOK_EVENT_TYPES));

        $event_types = $needs_update
            ? array_values(array_unique(array_merge($existing_event_types, static::IMPLEMENTED_WEBHOOK_EVENT_TYPES)))
            : array_values(array_unique($existing_event_types));

        return [
            'needs_update' => $needs_update,
            'event_types'  => $event_types,
        ];
    }

    public function enable_all_webhook_event_types()
    {
        try {
            $webhook_settings = reepay_s()->api()->request('account/webhook_settings');
        } catch (Exception $e) {
            reepay_s()->log()->log([
                'source'  => 'WooCommerce_Reepay_Subscriptions::enable_all_webhook_event_types',
                'message' => 'Fetching webhook settings',
                'error'   => $e
            ], 'error');

            return;
        }

        $existing_event_types = $webhook_settings['event_types'] ?? [];
        $resolution = $this->resolve_webhook_event_types($existing_event_types);

        reepay_s()->log()->log([
            'source'               => 'WooCommerce_Reepay_Subscriptions::enable_all_webhook_event_types',
            'message'              => 'Resolved webhook event_types',
            'existing_event_types' => $existing_event_types,
            'needs_update'         => $resolution['needs_update'],
            'resolved_event_types' => $resolution['event_types'],
        ]);

        if (!$resolution['needs_update']) {
            reepay_s()->log()->log([
                'source'  => 'WooCommerce_Reepay_Subscriptions::enable_all_webhook_event_types',
                'message' => 'At least one implemented event type already active, no update needed',
            ]);

            return;
        }

        $webhook_settings['event_types'] = $resolution['event_types'];

        try {
            reepay_s()->api()->request('account/webhook_settings', 'PUT', $webhook_settings);

            reepay_s()->log()->log([
                'source'      => 'WooCommerce_Reepay_Subscriptions::enable_all_webhook_event_types',
                'message'     => 'Webhook event_types successfully updated',
                'event_types' => $resolution['event_types'],
            ]);
        } catch (Exception $e) {
            reepay_s()->log()->log([
                'source'  => 'WooCommerce_Reepay_Subscriptions::update_settings',
                'message' => 'Updating webhook settings',
                'request' => $webhook_settings,
                'error'   => $e
            ], 'error');
        }
    }

    public function get_settings()
    {
        $settings = [
            'section_title'                              => [
                'name' => __('Frisbii Billing', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'title',
                'desc' => '',
                'id'   => 'reepay_section_title'
            ],
            'debug'                                      => [
                'name' => __('Enable logging', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Enable API logging. Logs can be seen in WooCommerce > Status > Logs',
                    'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_debug'
            ],
            'statistics'                                 => [
                'name' => __('Share usage statistics', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Send the plugin version, site URL and an activation/deactivation/update event to Frisbii. No API keys or customer data are sent.',
                    'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_statistics',
                'default' => 'no',
            ],
            'hr_subscriptions'                           => [
                'type' => 'hr',
                'id'   => 'hr_subscriptions',
            ],
            '_reepay_enable_on_hold'                     => [
                'name' => __('Enable On Hold', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Enable On Hold', 'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_enable_on_hold'
            ],
            '_reepay_on_hold_compensation_method'        => [
                'name'    => __('Compensation method for On Hold', 'reepay-subscriptions-for-woocommerce'),
                'type'    => 'select',
                'options' => static::$compensation_methods,
                'desc'    => __('Compensation method when setting a subscription to On Hold.',
                    'reepay-subscriptions-for-woocommerce'),
                'id'      => '_reepay_on_hold_compensation_method'
            ],
            '_reepay_enable_cancel'                      => [
                'name' => __('Enable Cancel', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Enable Cancel', 'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_enable_cancel'
            ],
            '_reepay_cancel_compensation_method'         => [
                'name'    => __('Compensation method for Cancel', 'reepay-subscriptions-for-woocommerce'),
                'type'    => 'select',
                'options' => static::$compensation_methods,
                'desc'    => __('Compensation method when cancelling a subscription.',
                    'reepay-subscriptions-for-woocommerce'),
                'id'      => '_reepay_cancel_compensation_method'
            ],
            'hr_suborders'                               => [
                'type' => 'hr',
                'id'   => 'hr_suborders',
            ],
            '_reepay_orders_default_subscription_status' => [
                'name'    => __('Subscription order default status after creation',
                    'reepay-subscriptions-for-woocommerce'),
                'type'    => 'select',
                'options' => wc_get_order_statuses(),
                'desc'    => __('Setting to control witch status the Frisbii Billing order in WooCommerce gets.',
                    'reepay-subscriptions-for-woocommerce'),
                'id'      => '_reepay_orders_default_subscription_status'
            ],
            '_reepay_suborders_default_renew_status'     => [
                'name'    => __('Renewal order default status after creation',
                    'reepay-subscriptions-for-woocommerce'),
                'type'    => 'select',
                'options' => wc_get_order_statuses(),
                'desc'    => __('Setting to control witch status the Frisbii Billing renewal order in WooCommerce gets.',
                    'reepay-subscriptions-for-woocommerce'),
                'id'      => '_reepay_suborders_default_renew_status'
            ],
            'hr_date'                                    => [
                'type' => 'hr',
                'id'   => 'hr_date',
            ],
            '_reepay_manual_start_date'                  => [
                'name' => __('Enable manual subscription start date', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Enable manual subscription start date <p class="description">This will set a temporary start date for the subscription that is far in the future. We recommend removing the start date tag from your sign up emails in Frisbii Billing.</p>',
                    'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_manual_start_date'
            ],
            '_reepay_manual_start_date_status'           => [
                'name'    => __('Manual start date order status', 'reepay-subscriptions-for-woocommerce'),
                'type'    => 'select',
                'options' => wc_get_order_statuses(),
                'desc'    => __('Subscription will start when parent order get changed to this order status.',
                    'reepay-subscriptions-for-woocommerce'),
                'id'      => '_reepay_manual_start_date_status'
            ],
            '_reepay_disable_sub_mails'                  => [
                'name' => __('Disable Subscription order mails', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Disable Subscription order mails <p class="description">This option will disable order mails for subscriptions</p>',
                    'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_disable_sub_mails'
            ],
            '_reepay_disable_sub_mails_renewals'         => [
                'name' => __('Disable Renewals order mails', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Disable Renewals order mails <p class="description">This option will disable order mails for renewals</p>',
                    'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_disable_sub_mails_renewals'
            ],
            '_reepay_enable_subscription_terms'         => [
                'name' => __('Enable Terms and Conditions', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Enable Frisbii Billing Terms and Conditions', 'reepay-subscriptions-for-woocommerce').'<br>'.__('If you use WC "Blocks" for checkout please unlock in the front end and adjust the position and save and lock it again.', 'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_enable_subscription_terms'
            ],
            '_reepay_page_subscription_terms'         => [
                'name' => __('Page Terms and Conditions', 'reepay-subscriptions-for-woocommerce'),
                'type'    => 'select',
                'options' => static::$page_subscription_terms_options,
                'desc' => sprintf(__('Select the page for Frisbii Billing terms and conditions.<br><a href="%1$s">Check out our privacy policy guide</a> for recommendations on what content to include.', 'reepay-subscriptions-for-woocommerce'),
                    esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ) 
                ),
                'id'   => '_reepay_page_subscription_terms'
            ],
            '_reepay_subscription_terms'                => [
                'name' => __('Checkout Frisbii Billing Terms and Conditions', 'reepay-subscriptions-for-woocommerce'),
                'type' => 'textarea',
                'placeholder' => __('I have read and agree to the [frisbii_billing_terms]', 'reepay-subscriptions-for-woocommerce'),
                'desc' => __('<p class="description">Use this shortcode to automatically link to the Frisbii Billing terms and conditions page : [frisbii_billing_terms]', 'reepay-subscriptions-for-woocommerce'),
                'id'   => '_reepay_subscription_terms',
                'css' => "min-width: 50%; height: 75px;",
            ],
            'section_end'                               => [
                'type' => 'sectionend',
                'id'   => 'reepay_section_end'
            ],
        ];

        return apply_filters('wc_settings_tab_reepay_subscriptions', $settings);
    }

    /**
     * @return WooCommerce_Reepay_Subscriptions
     */
    public static function get_instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * @return WC_Reepay_Subscription_API
     */
    public function api()
    {
        return $this->api;
    }

    /**
     * @return WC_RS_Log
     */
    public function log()
    {
        return $this->log;
    }

    /**
     * @param  mixed|null  $product  Current product
     *
     * @return WC_Reepay_Subscription_Plan_Simple
     */
    public function plan($product = null)
    {
        if (is_null($product)) {
            return $this->plan_simple;
        }

        $product = wc_get_product($product);

        if ($product->is_type('variation')) {
            $product = wc_get_product($product->get_parent_id());
        }

        if ($product->is_type('reepay_variable_subscriptions')) {
            return $this->plan_variable;
        }

        return $this->plan_simple;
    }

    /**
     * Return plugin settings
     *
     * @param  string  $property_name
     *
     * @return mixed
     */
    public static function settings($property_name = null)
    {
        return isset($property_name) ? (self::$settings[$property_name] ?? null) : self::$settings;
    }

    public function admin_enqueue_scripts()
    {
        $product = wc_get_product();

        $i18n = [
            'request_error' => __('Request error. Try again', 'reepay-subscriptions-for-woocommerce'),
        ];

        if (WC_Reepay_Import_Menu::is_current_page()) {
            wp_enqueue_script(
                'admin-reepay-subscription-import',
                $this->settings('plugin_url').'assets/js/admin_import.js',
                ['jquery'],
                $this->settings('version'),
                true
            );

            wp_localize_script(
                'admin-reepay-subscription-import',
                WC_Reepay_Import_AJAX::$js_object_name,
                WC_Reepay_Import_AJAX::get_localize_data(
                    [
                        'i18n' => $i18n
                    ]
                )
            );
        }

        wp_enqueue_style('admin-reepay-subscription', $this->settings('plugin_url').'assets/css/admin.css');

        wp_enqueue_script('admin-reepay-subscription', $this->settings('plugin_url').'assets/js/admin.js', [
            'jquery',
            'jquery-blockui',
            'wp-util'
        ], $this->settings('version'), true);
        wp_localize_script('admin-reepay-subscription', 'reepay', [
            'amountPercentageLabel' => __('Percentage', 'reepay-subscriptions-for-woocommerce'),
            'product'               => [
                'id'          => empty($product) ? 0 : $product->get_id(),
                'is_variable' => empty($product) ? false : $product->is_type('reepay_variable_subscriptions'),
                'status'      => empty($product) ? '' : $product->get_status('')
            ],
            'rest_urls'             => [
                'get_plan'     => get_rest_url(0, reepay_s()->settings('rest_api_namespace')."/plan_simple/"),
                'get_coupon'   => get_rest_url(0, reepay_s()->settings('rest_api_namespace')."/coupon/"),
                'get_discount' => get_rest_url(0, reepay_s()->settings('rest_api_namespace')."/discount/"),
                'get_addon'    => get_rest_url(0, reepay_s()->settings('rest_api_namespace')."/addon/"),
            ],
            'query_string' => !empty(get_option( 'permalink_structure' )) ? '?' : '&',
            'nonce'                 => wp_create_nonce( 'wp_rest' ),
            'i18n'                  => $i18n
        ]);
    }

    public function includes()
    {
        include_once($this->settings('plugin_path').'/vendor/autoload.php');
    }

    public function init_classes()
    {
        $this->api = WC_Reepay_Subscription_API::get_instance();
        $this->log = WC_RS_Log::get_instance();

        $this->plan_simple   = new WC_Reepay_Subscription_Plan_Simple;
        $this->plan_variable = new WC_Reepay_Subscription_Plan_Variable();

        new WC_Reepay_Subscription_Addons();
        new WC_Reepay_My_Account();
        new WC_Reepay_Checkout();
        new WC_Reepay_Discounts_And_Coupons();
        new WC_Reepay_Renewals();
        new WC_Reepay_Statistics();
        new WC_Reepay_Subscription_Addons_Rest();
        new WC_Reepay_Subscription_Addons_Shipping();
        new WC_Reepay_Subscription_Admin_Notice();
        new WC_Reepay_Subscription_Coupons_Rest();
        new WC_Reepay_Subscription_Discounts_Rest();
        new WC_Reepay_Subscription_Plan_Simple_Rest();
        new WC_Reepay_Subscriptions_List();
        new WC_Reepay_Import();
        new WC_Reepay_Sync();
        new WC_Reepay_Woocommerce_Subscription_Extension();
        new WC_Reepay_Memberships_Integrations();
        new WC_Reepay_Woo_Blocks();
        new WC_Reepay_Subscription_Currency();
        new WC_Reepay_Woo_Blocks_Terms();
        new WC_Reepay_Admin_Frontend();
        if ( class_exists( 'WC_Abstract_Privacy' ) ) {
            new WC_Reepay_Subscription_Privacy();
        }
    }

    /**
     * Wrapper of wc_get_template function
     *
     * @param  string  $template  Template name.
     * @param array $args  Arguments.
     * @param bool $return  Return or echo template.
     */
    public function get_template(string $template, array $args = array(), bool $return = false)
    {
        if ($return) {
            ob_start();
        }

        wc_get_template(
            $template,
            $args,
            '',
            reepay_s()->settings('plugin_path').'templates/'
        );

        if ($return) {
            return ob_get_clean();
        }

        return true;
    }

    public function subscription_terms_checkbox_script(){
        if ( is_checkout() || is_wc_endpoint_url('order-pay') ) {
            wp_register_script(
                'subscription-terms-conditions', 
                $this->settings('plugin_url').'assets/js/subscription-terms-conditions.js',
                ['jquery'],
                $this->settings('version'),
                true
            );

            wp_enqueue_script( 'subscription-terms-conditions' );
        }
    }

    public function subscription_terms_blocks_checkout_script() {
        if ( get_option( '_reepay_enable_subscription_terms' ) !== 'yes' ) {
            return;
        }

        if ( ! WC_Reepay_Checkout::is_reepay_product_in_cart() ) {
            return;
        }

        $terms_html = '';
        $page_subscription_terms = get_option( '_reepay_page_subscription_terms' );
        if ( $page_subscription_terms !== '0' ) {
            $sanitizer = wc_get_container()->get( HtmlSanitizer::class );
            $page      = get_post( $page_subscription_terms );

            if ( $page && 'publish' === $page->post_status && $page->post_content && ! has_shortcode( $page->post_content, 'woocommerce_checkout' ) ) {
                $terms_html = wc_format_content( $sanitizer->styled_post_content( $page->post_content ) );
            }
        }

        $label = self::subscription_terms_checkbox_label();

        wp_enqueue_script(
            'subscription-terms-blocks',
            $this->settings( 'plugin_url' ) . 'assets/js/subscription-terms-blocks.js',
            array( 'jquery', 'wp-data', 'wp-api-fetch' ),
            $this->settings( 'version' ),
            true
        );

        wp_localize_script( 'subscription-terms-blocks', 'reepayBlocksTermsData', array(
            'label'        => $label,
            'termsHtml'    => $terms_html,
            'errorMessage' => __( 'Please read and accept the subscription terms to proceed', 'reepay-subscriptions-for-woocommerce' ),
        ) );

    }

    /**
     * Add subscription terms checkbox support with checkout page short code
     */
    public function subscription_terms_checkbox(){
        if(get_option('_reepay_enable_subscription_terms') === 'yes'){
             // Check if cart has subscription product
            $has_reepay_product = false;

            foreach (WC()->cart->get_cart() as $cart_item) {
                // Check for subscription product
                if (WC_Reepay_Checkout::is_reepay_product($cart_item['data'])) {
                    $has_reepay_product= true;
                    break;
                }
            }

            // If the cart has the specific product type, display the checkbox
            if ($has_reepay_product) {
                echo '<div class="billwerk-optimize-terms-and-conditions-wrapper">';

                $page_subscription_terms = get_option('_reepay_page_subscription_terms');
                if($page_subscription_terms !== '0'){
                    $sanitizer = wc_get_container()->get( HtmlSanitizer::class );
                    $page      = get_post( $page_subscription_terms );

                    if ( $page && 'publish' === $page->post_status && $page->post_content && ! has_shortcode( $page->post_content, 'woocommerce_checkout' ) ) {
                        echo '<div class="billwerk-optimize-terms-and-conditions" style="display: none; max-height: 200px; overflow: auto; padding: 1em; box-shadow: inset 0 1px 3px rgba(0, 0, 0, .2); margin-bottom: 16px;background-color: rgba(0, 0, 0, .05);">' . wc_format_content( $sanitizer->styled_post_content( $page->post_content ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                    }
                }

                $label = $this->subscription_terms_checkbox_label();

                woocommerce_form_field('subscription_terms', array(
                    'type'      => 'checkbox',
                    'class'     => array('form-row', 'custom-checkbox'),
                    'label_class' => array('woocommerce-form__label', 'woocommerce-form__label-for-checkbox', 'checkbox'),
                    'input_class' => array('woocommerce-form__input-checkbox'),
                    'label'     => $label,
                    'required'  => true,
                ));
                echo '<div>';
            }
        }
    }

    public static function subscription_terms_checkbox_label(){
        $label = get_option('_reepay_subscription_terms') ? get_option('_reepay_subscription_terms') : __('I have read and agree to the subscription terms', 'reepay-subscriptions-for-woocommerce');
        $page_subscription_terms = get_option('_reepay_page_subscription_terms');
        if($page_subscription_terms !== '0'){
            $billwerk_billing_terms = '<a href="' . esc_url( get_permalink( $page_subscription_terms ) ) . '" class="billwerk-optimize-terms-and-conditions-link" target="_blank">'.__('subscription terms', 'reepay-subscriptions-for-woocommerce').'</a>';
        } else {
            $billwerk_billing_terms = __('subscription terms', 'reepay-subscriptions-for-woocommerce');
        }
        $find_replace = array(
            '[billwerk_optimize_terms]' => $billwerk_billing_terms,
            '[frisbii_billing_terms]' => $billwerk_billing_terms,
        );
        $label = str_replace( array_keys( $find_replace ), array_values( $find_replace ), $label );

        return $label;
    }

    /**
     * Check empty value subscription terms checkbox
     */
    public function subscription_terms_checkbox_process(){
        if(get_option('_reepay_enable_subscription_terms') === 'yes'){
            // Check if cart has subscription product
            $has_reepay_product = false;

            foreach (WC()->cart->get_cart() as $cart_item) {
                // Check for subscription product
                if (WC_Reepay_Checkout::is_reepay_product($cart_item['data'])) {
                    $has_reepay_product= true;
                    break;
                }
            }

            // If the cart has the subscription product and the checkbox is not checked, throw an error
            if ($has_reepay_product && !isset($_POST['subscription_terms'])) {
                wc_add_notice(__('Please read and accept the subscription terms to proceed', 'reepay-subscriptions-for-woocommerce'), 'error');
            }
        }
    }

    /**
     * Add subscripton terms value to meta data
     */
    public function subscription_terms_checkbox_order_meta($order_id){
        // Security: Verify nonce (WooCommerce checkout process already validates this)
        if ( ! isset( $_POST['woocommerce-process-checkout-nonce'] ) || 
             ! wp_verify_nonce( $_POST['woocommerce-process-checkout-nonce'], 'woocommerce-process_checkout' ) ) {
            return;
        }
        
        if (isset($_POST['subscription_terms'])) {
            $order = wc_get_order( $order_id );
            $order->update_meta_data( '_subscription_terms', sanitize_text_field($_POST['subscription_terms']) );
            $order->save_meta_data();
            $order->save();
        }
    }

    /**
     * Add subscription terms meta to Frisbii Billing suborder
     */
    public function subscription_terms_checkbox_to_reepay_suborder($created_reepay_order_ids, $main_order){
        if($created_reepay_order_ids){
            $subscription_terms = get_post_meta($main_order->get_id(), '_subscription_terms', true);
            foreach($created_reepay_order_ids as $created_reepay_order_id){
                $order = new WC_Order( $created_reepay_order_id );
                $order->add_meta_data( '_subscription_terms', $subscription_terms );
                $order->save();
            }
        }
    }

    /**
     * Dispay subscripton terms value at order description
     */
    public function subscription_terms_display_admin_order_meta($order){
        $has_reepay_product = false;
        $subscription_terms = get_post_meta($order->get_id(), '_subscription_terms', true);
        $parent_id = $order->get_parent_id();
        if($parent_id !== 0){
            $subscription_terms = get_post_meta($parent_id, '_subscription_terms', true);
            $order_parent = wc_get_order( $parent_id );
            foreach ( $order_parent->get_items() as $parent_item ) {
                $product_id = $parent_item->get_product_id();
            }

            if (WC_Reepay_Checkout::is_reepay_product($product_id)) {
                $has_reepay_product= true;
            }
        }else{
            foreach ( $order->get_items() as $item ) {
                $product_id = $item->get_product_id();
                if ($product_id === 0) {
                    $parent_id = $order->get_parent_id();
                    if ( $parent_id !== 0 ) {
                        $order_parent = wc_get_order( $parent_id );
                        foreach ( $order_parent->get_items() as $parent_item ) {
                            $product_id = $parent_item->get_product_id();
                        }
                    }
                }
                
                if (WC_Reepay_Checkout::is_reepay_product($product_id)) {
                    $has_reepay_product= true;
                    break;
                }
            }
        }
        if ($has_reepay_product){
            if ($subscription_terms) {
                echo '<p><strong>' . __('Subscription Terms Accepted') . ' :</strong> ' . __('Yes') . '</p>';
            } else {
                echo '<p><strong>' . __('Subscription Terms Accepted') . ' :</strong> ' . __('No') . '</p>';
            }
        }
    }

    /**
     * Add subscription terms checkbox to Order Pay page
     * Hooked to woocommerce_pay_order_before_submit
     */
    public function subscription_terms_checkbox_order_pay(){
        if(get_option('_reepay_enable_subscription_terms') !== 'yes'){
            return;
        }

        global $wp;
        $order_id = absint( $wp->query_vars['order-pay'] );
        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            return;
        }

        // Check if order has subscription product
        $has_reepay_product = false;
        foreach ( $order->get_items() as $item ) {
            $product_id = $item->get_product_id();
            if ( WC_Reepay_Checkout::is_reepay_product($product_id) ) {
                $has_reepay_product = true;
                break;
            }
        }

        // If the order has subscription product, display the checkbox
        if ( $has_reepay_product ) {
            echo "<style>
            .woocommerce-terms-and-conditions-wrapper .form-row{margin-bottom:0;}
            #subscription_terms_field{padding-top:0 !important;}
            </style>";
            echo '<div class="billwerk-optimize-terms-and-conditions-wrapper">';

            $page_subscription_terms = get_option('_reepay_page_subscription_terms');
            if($page_subscription_terms !== '0'){
                $sanitizer = wc_get_container()->get( HtmlSanitizer::class );
                $page      = get_post( $page_subscription_terms );

                if ( $page && 'publish' === $page->post_status && $page->post_content && ! has_shortcode( $page->post_content, 'woocommerce_checkout' ) ) {
                    echo '<div class="billwerk-optimize-terms-and-conditions" style="display: none; max-height: 200px; overflow: auto; padding: 1em; box-shadow: inset 0 1px 3px rgba(0, 0, 0, .2); margin-bottom: 16px;background-color: rgba(0, 0, 0, .05);">' . wc_kses_post( $sanitizer->styled_post_content( $page->post_content ) ) . '</div>';
                }
            }

            $label = $this->subscription_terms_checkbox_label();

            woocommerce_form_field('subscription_terms', array(
                'type'      => 'checkbox',
                'class'     => array('form-row', 'custom-checkbox'),
                'label_class' => array('woocommerce-form__label', 'woocommerce-form__label-for-checkbox', 'checkbox'),
                'input_class' => array('woocommerce-form__input-checkbox'),
                'label'     => $label,
                'required'  => true,
            ));
            echo '</div>';
        }
    }

    /**
     * Validate subscription terms checkbox on Order Pay page
     * Hooked to woocommerce_before_pay_action
     */
    public function subscription_terms_checkbox_process_order_pay($order){
        if(get_option('_reepay_enable_subscription_terms') !== 'yes'){
            return;
        }

        // Check if order has subscription product
        $has_reepay_product = false;
        foreach ( $order->get_items() as $item ) {
            $product_id = $item->get_product_id();
            if ( WC_Reepay_Checkout::is_reepay_product($product_id) ) {
                $has_reepay_product = true;
                break;
            }
        }

        // If the order has subscription product and the checkbox is not checked, throw an error
        if ( $has_reepay_product && !isset($_POST['subscription_terms']) ) {
            wc_add_notice(__('Please read and accept the subscription terms to proceed', 'reepay-subscriptions-for-woocommerce'), 'error');
        } else if ( $has_reepay_product && isset($_POST['subscription_terms']) ) {
            // Security: Nonce verification (already done by WooCommerce for checkout process)
            // Save the subscription terms acceptance to order meta
            $order->update_meta_data( '_subscription_terms', sanitize_text_field($_POST['subscription_terms']) );
            $order->save();
        }
    }
}

/**
 * @return WooCommerce_Reepay_Subscriptions
 */
function reepay_s()
{
    return WooCommerce_Reepay_Subscriptions::get_instance();
}

reepay_s();

do_action('reepay_subscriptions_init');
