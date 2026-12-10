<?php

namespace WicketAcc;

use WicketAcc\Admin\AdminSettings;
use WicketAcc\Admin\HFMigration;
use WicketAcc\Admin\RequiredPagesNotice;
use WicketAcc\Admin\Safeguards;
use WicketAcc\Admin\Tweaks;
use WicketAcc\Mdp\Init as Mdp;
use WicketAcc\Services\Notification;
use WicketORM\OrgMan;

/*
 * @package  wicket-wp-account-centre
 * @author  Wicket Inc.
 *
 * Plugin Name:       Wicket Account Centre
 * Plugin URI:        https://wicket.io
 * Description:       Custom account management system for Wicket. Provides user account features, organization management, and additional blocks and pages. Integrates with WooCommerce when available.
 * Version:           1.14.2
 * Author:            Wicket Inc.
 * Developed By:      Wicket Inc.
 * Author URI:        https://wicket.io
 * Support:           https://wicket.io
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Requires Plugins: wicket-wp-base-plugin, advanced-custom-fields-pro
 * Domain Path:       /languages
 * Text Domain:       wicket-acc
 */

if (!defined('ABSPATH')) {
    exit(); // Exit if accessed directly.
}

// Constants
define(
    'WICKET_ACC_VERSION',
    get_file_data(__FILE__, ['Version' => 'Version'], false)['Version'],
);
define('WICKET_ACC_PATH', plugin_dir_path(__FILE__));
define('WICKET_ACC_URL', plugin_dir_url(__FILE__));
define('WICKET_ACC_BASENAME', plugin_basename(__FILE__));
define(
    'WICKET_ACC_UPLOADS_PATH',
    wp_get_upload_dir()['basedir'] . '/wicket-account-center/',
);
define(
    'WICKET_ACC_UPLOADS_URL',
    wp_get_upload_dir()['baseurl'] . '/wicket-account-center/',
);
define(
    'WICKET_ACC_PLUGIN_TEMPLATE_PATH',
    WICKET_ACC_PATH . 'templates-wicket/',
);
define('WICKET_ACC_PLUGIN_TEMPLATE_URL', WICKET_ACC_URL . 'templates-wicket/');
define(
    'WICKET_ACC_USER_TEMPLATE_PATH',
    get_stylesheet_directory() . '/templates-wicket/',
);
define(
    'WICKET_ACC_USER_TEMPLATE_URL',
    get_stylesheet_directory_uri() . '/templates-wicket/',
);
define('WICKET_ACC_TEMPLATES_FOLDER', 'account-centre');

// Composer Autoloader
if (file_exists(WICKET_ACC_PATH . 'vendor/autoload.php')) {
    require_once WICKET_ACC_PATH . 'vendor/autoload.php';
}

// Fatal error handler is now registered by wicket-wp-base-plugin (WicketWP\Log)
// in its main wicket.php file before plugins_loaded. WicketAcc\Log::registerFatalErrorHandler()
// is retained as a no-op for backward compatibility only.

// HyperFields + HyperBlocks register their bootstrap.php in the "files"
// autoload of their own composer.json. The Composer autoloader required
// above (vendor/autoload.php) runs those files at plugin-load time, so each
// library self-registers its after_setup_theme (priority 0) initializer.
//
// Do NOT call the libraries' init functions directly: their internal
// first-to-boot guard / version election must own initialization so the
// correct copy wins. Calling init here would pass WICKET_ACC_VERSION into
// the version-aware guard instead of the library's own version.

// Initialize the plugin when all plugins are loaded
add_action('plugins_loaded', [WicketAcc::get_instance(), 'plugin_setup']);

// Flush rewrite rules on (de)activation so vendored WicketORM\ REST routes register.
// Guarded so the file can load outside WordPress (e.g. unit tests).
if (function_exists('register_activation_hook')) {
    register_activation_hook(__FILE__, static function (): void {
        flush_rewrite_rules();
    });
    register_deactivation_hook(__FILE__, static function (): void {
        flush_rewrite_rules();
    });
}

/**
 * The main Wicket Account Centre class.
 *
 * Provides method-based access to all services:
 * - WACC()->Mdp() - MDP integration service
 * - WACC()->Profile() - User profile management
 * - WACC()->OrganizationManagement() - Organization management
 * - WACC()->OrganizationProfile() - Organization profile management
 * - WACC()->OrganizationRoster() - Organization roster management
 * - WACC()->Blocks() - Custom blocks
 * - WACC()->User() - User management
 * - WACC()->Log() - Logging service
 * - WACC()->Language() - Language/localization
 * - WACC()->Notification() - Notification service
 * - WACC()->Settings() - Plugin settings
 * - WACC()->WooCommerce() - WooCommerce integration (if active)
 *
 * @method Mdp Mdp() Get MDP integration service
 * @method Profile Profile() Get user profile management service
 * @method OrganizationManagement OrganizationManagement() Get organization management service
 * @method OrganizationProfile OrganizationProfile() Get organization profile service
 * @method OrganizationRoster OrganizationRoster() Get organization roster service
 * @method Blocks Blocks() Get custom blocks service
 * @method User User() Get user management service
 * @method Log Log() Get logging service
 * @method Language Language() Get language/localization service
 * @method Notification Notification() Get notification service
 * @method Settings Settings() Get plugin settings service
 * @method WooCommerce WooCommerce() Get WooCommerce integration service
 * @method JobManager JobManager() Get WP Job Manager integration service (if active)
 * @method Helpers Helpers() Get helpers service
 */
class WicketAcc
{
    /**
     * Plugin instance.
     *
     * @see get_instance()
     * @type object
     */
    protected static $instance = null;

    /**
     * URL to this plugin's directory.
     *
     * @type string
     */
    public $plugin_url = '';

    /**
     * Path to this plugin's directory.
     *
     * @type string
     */
    public $plugin_path = '';

    /**
     * Component instances.
     *
     * @var array
     */
    private array $instances = [];

    /**
     * Helpers instance.
     *
     * @var Helpers
     */
    private Helpers $helpersInstance;

    protected string $acc_post_type = 'my-account';

    protected array $acc_index_slugs = [
        'en' => 'my-account',
        'fr' => 'mon-compte',
        'es' => 'mi-cuenta',
    ];

    protected array $acc_wc_index_slugs = [
        'en' => 'my-account',
        'fr' => 'mon-compte',
        'es' => 'mi-cuenta',
    ];

    protected array $acc_pages_map = [
        // Wicket pages
        'edit-profile' => 'Edit Profile',
        'events' => 'My Events',
        'jobs' => 'My Jobs',
        'job-post' => 'Post a Job',
        'change-password' => 'Change Password',
        'organization-management' => 'Organization Management',
        'organization-profile' => 'Organization Profile',
        'organization-members' => 'Organization Members',
        'organization-members-bulk' => 'Bulk Upload Members',
        'acc_global-headerbanner' => 'Global Header-Banner',
        // WooCommerce endpoints https://developer.woocommerce.com/docs/woocommerce-endpoints/
        //'order-pay'                      => 'Order Pay', // Handled by checkout, not account
        //'order-received'                 => 'Order Received',
        'add-payment-method' => 'Add Payment Method',
        'set-default-payment-method' => 'Set Default Payment Method',
        'orders' => 'Orders',
        'view-order' => 'View Order',
        'downloads' => 'Downloads',
        'edit-account' => 'Edit Account',
        'edit-address' => 'Edit Address',
        'payment-methods' => 'Payment Methods',
        //'customer-logout'                => 'Logout',
        // WooCommerce subscription endpoints
        'subscriptions' => 'Subscriptions',
        'view-subscription' => 'View Subscription',
        'subscription-payment-method' => 'Subscription Payment Method',
    ];

    protected array $acc_pages_map_auto_create = [
        'dashboard',
        'edit-profile',
        'change-password',
        'organization-management',
        'organization-profile',
        'organization-members',
        'organization-members-bulk',
        'acc_global-headerbanner',
        'add-payment-method',
        'set-default-payment-method',
        'orders',
        'view-order',
        'downloads',
        'payment-methods',
        'subscriptions',
        'view-subscription',
        'subscription-payment-method',
    ];

    /**
     * WooCommerce endpoints with their translations.
     * Keys are the canonical endpoint names, values are arrays of translations by language code.
     * This is the centralized source of truth for all WooCommerce endpoints in the ACC plugin.
     *
     * @var array
     */
    protected array $acc_wc_endpoints = [
        'add-payment-method' => [
            'en' => 'add-payment-method',
            'fr' => 'add-payment-method',
            'es' => 'agregar-medio-pago',
        ],
        'set-default-payment-method' => [
            'en' => 'set-default-payment-method',
            'fr' => 'definir-mode-paiement-defaut',
            'es' => 'establecer-medio-pago-principal',
        ],
        'delete-payment-method' => [
            'en' => 'delete-payment-method',
            'fr' => 'supprimer-mode-paiement',
            'es' => 'eliminar-medio-pago',
        ],
        'orders' => [
            'en' => 'orders',
            'fr' => 'commandes',
            'es' => 'ordenes',
        ],
        'view-order' => [
            'en' => 'view-order',
            'fr' => 'afficher-commande',
            'es' => 'ver-orden',
        ],
        'view-subscription' => [
            'en' => 'view-subscription',
            'fr' => 'voir-abonnement',
            'es' => 'ver-suscripcion',
        ],
        'subscription-payment-method' => [
            'en' => 'subscription-payment-method',
            'fr' => 'abonnement-mode-de-paiement',
            'es' => 'suscripcion-metodo-de-pago',
        ],
        'downloads' => [
            'en' => 'downloads',
            'fr' => 'telechargements',
            'es' => 'descargas',
        ],
        'edit-account' => [
            'en' => 'edit-account',
            'fr' => 'editer-compte',
            'es' => 'editar-cuenta',
        ],
        'edit-address' => [
            'en' => 'edit-address',
            'fr' => 'editer-adresse',
            'es' => 'editar-direccion',
        ],
        'payment-methods' => [
            'en' => 'payment-methods',
            'fr' => 'modes-de-paiement',
            'es' => 'metodos-de-pago',
        ],
        'customer-logout' => [
            'en' => 'customer-logout',
            'fr' => 'deconnexion',
            'es' => 'cerrar-sesion',
        ],
        'subscriptions' => [
            'en' => 'subscriptions',
            'fr' => 'souscriptions',
            'es' => 'suscripciones',
        ],
    ];

    /**
     * Translated ACC page titles, keyed by the same slugs as $acc_pages_map.
     *
     * Built at runtime (never at file-load time) so translations are available.
     * $acc_pages_map keeps the English source titles for non-display lookups.
     *
     * @return array<string, string>
     */
    protected function getAccPageTitles(): array
    {
        return [
            // Wicket pages
            'edit-profile' => _x('Edit Profile', 'label', 'wicket-acc'),
            'events' => _x('My Events', 'label', 'wicket-acc'),
            'jobs' => _x('My Jobs', 'label', 'wicket-acc'),
            'job-post' => _x('Post a Job', 'label', 'wicket-acc'),
            'change-password' => _x('Change Password', 'label', 'wicket-acc'),
            'organization-management' => _x('Organization Management', 'label', 'wicket-acc'),
            'organization-profile' => _x('Organization Profile', 'label', 'wicket-acc'),
            'organization-members' => _x('Organization Members', 'label', 'wicket-acc'),
            'organization-members-bulk' => _x('Bulk Upload Members', 'label', 'wicket-acc'),
            'acc_global-headerbanner' => _x('Global Header-Banner', 'label', 'wicket-acc'),
            // WooCommerce endpoints
            'add-payment-method' => _x('Add Payment Method', 'label', 'wicket-acc'),
            'set-default-payment-method' => __('Set Default Payment Method', 'wicket-acc'),
            /* translators: My Account menu item: the user's WooCommerce orders. */
            'orders' => _x('Orders', 'label', 'wicket-acc'),
            'view-order' => _x('View Order', 'label', 'wicket-acc'),
            /* translators: My Account menu item: the user's downloadable purchases. */
            'downloads' => _x('Downloads', 'label', 'wicket-acc'),
            'edit-account' => _x('Edit Account', 'label', 'wicket-acc'),
            'edit-address' => _x('Edit Address', 'label', 'wicket-acc'),
            'payment-methods' => _x('Payment Methods', 'label', 'wicket-acc'),
            // WooCommerce subscription endpoints
            'subscriptions' => _x('Subscriptions', 'label', 'wicket-acc'),
            'view-subscription' => _x('View Subscription', 'label', 'wicket-acc'),
            'subscription-payment-method' => _x('Subscription Payment Method', 'label', 'wicket-acc'),
        ];
    }

    /**
     * Access this plugin's working instance.
     *
     * @wp-hook plugins_loaded
     * @return  object of this class
     */
    public static function get_instance()
    {
        null === self::$instance and (self::$instance = new self());

        return self::$instance;
    }

    /**
     * Constructor. Intentionally left empty and public.
     *
     * @see plugin_setup()
     */
    public function __construct() {}

    /**
     * Magic method to provide method-based access to service instances and helper methods.
     *
     * Supports two patterns:
     * 1. Service access: WACC()->ServiceName() returns the service instance
     * 2. Helper methods: WACC()->helperMethod() calls methods from the Helpers class
     *
     * @param string $name Method name (service name or helper method)
     * @param array $arguments Method arguments
     *
     * @return object|mixed Service instance or helper method result
     * @throws \Exception When method/service doesn't exist
     */
    public function __call($name, $arguments)
    {
        $helpers = $this->getHelpers();

        // Handle Helpers class methods directly
        if (method_exists($helpers, $name)) {
            return call_user_func_array([$helpers, $name], $arguments);
        }

        // Handle MdpApi alias for backward compatibility
        if ($name === 'MdpApi') {
            $name = 'Mdp';
        }

        // Handle Helpers alias for backward compatibility
        if ($name === 'Helpers') {
            return $this->getHelpers();
        }

        // Handle service instance access via method calls
        if (isset($this->instances[$name])) {
            return $this->instances[$name];
        }

        throw new \Exception(
            "Method or service '$name' does not exist. Available services: "
                . implode(', ', array_keys($this->instances)),
        );
    }

    /**
     * Get the Helpers instance (lazy initialization).
     *
     * @return Helpers
     */
    private function getHelpers(): Helpers
    {
        if (!isset($this->helpersInstance)) {
            $this->helpersInstance = new Helpers();
        }

        return $this->helpersInstance;
    }

    /**
     * Used for regular plugin work.
     *
     * @wp-hook plugins_loaded
     * @since   2012.09.10
     * @return  void
     */
    public function plugin_setup()
    {
        $this->plugin_url = WICKET_ACC_URL;
        $this->plugin_path = WICKET_ACC_PATH;

        add_filter(
            'wp_dropdown_pages',
            'wicket_acc_alter_wp_job_manager_pages',
            10,
            3,
        );

        // Load global helper files
        $includes_global = ['includes/helpers.php', 'includes/legacy.php'];
        foreach ($includes_global as $global_file_path) {
            if (file_exists($this->plugin_path . $global_file_path)) {
                include_once $this->plugin_path . $global_file_path;
            }
        }

        // Instantiate services
        $this->instances = [
            'Mdp' => new Mdp(),
            'Profile' => new Profile(),
            'ProfilePictureFallback' => new ProfilePictureFallback(),
            'OrganizationManagement' => new OrganizationManagement(),
            'OrganizationProfile' => new OrganizationProfile(),
            'OrganizationRoster' => new OrganizationRoster(),
            'Blocks' => new Blocks(),
            'User' => new User(),
            'Log' => new Log(),
            'Language' => new Language(),
            'Notification' => new Notification(),
            'Settings' => new Settings(),
        ];

        // Instantiate classes for their hooks
        new InitOptions(); // Options always should be first, it bootstraps the options pages
        new InitBlocks();
        new Router();
        new Shortcodes();
        new Registers();
        new Assets();
        new ProfileImageMdpFieldSettings();

        if (is_admin() || (defined("\WP_CLI") && \WP_CLI)) {
            new HFMigration(); // Migrate CF -> HF options before any HF read
            new AdminSettings();
            new Tweaks();
            new Safeguards(); // Initialize the safeguard class for admin tasks and CLI
            new RequiredPagesNotice(); // Warn when org-roster account pages are missing (WWID-1919)
        }

        // Load WooCommerce integration if active
        if ($this->isWooCommerceActive()) {
            $this->instances['WooCommerce'] = new WooCommerce();
        }

        // Load Job Manager integration if active
        if (class_exists('WP_Job_Manager')) {
            $this->instances['JobManager'] = new JobManager();
        }

        // Boot the WicketORM\OrgMan orchestrator (org-roster code, integrated at
        // src/WicketORM/). OrgMan reads the `wicket/org-roster/config` filter in
        // its constructor, so it must boot AFTER theme config filters are registered
        // (after_setup_theme priority 20).
        //
        // Kill switch: themes can return false on the `wicket/org-roster/enabled`
        // filter to stop the orchestrator from booting at all (no hooks, no
        // template redirects). Use this when a client fully replaces the roster
        // surface. WicketORM classes stay autoloadable, so plugins that call
        // WicketORM\Services\* directly keep working. Default: true.
        add_action(
            'after_setup_theme',
            static function (): void {
                if (!apply_filters('wicket/org-roster/enabled', true)) {
                    return;
                }
                if (class_exists(OrgMan::class)) {
                    OrgMan::getInstance();
                }
            },
            20,
        );
    }
} // end Class.
