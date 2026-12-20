<?php
/**
 * Plugin Name: EBSİS ETBİS Compliance
 * Version: 0.1.0
 * Requires PHP: 8.1
 * Requires at least: 6.5
 * Requires Plugins: woocommerce
 * Update URI: false
 * Text Domain: ebsis-compliance
 * Domain Path: /languages
 */
namespace Ebsis\Woo;

defined('ABSPATH') || exit;
const FILE = __FILE__;
const VERSION = '0.1.0';

spl_autoload_register(static function ($class) {
    if (str_starts_with($class, __NAMESPACE__ . '\\')) {
        $path = __DIR__.'/includes/'.str_replace('\\','/',substr($class, strlen(__NAMESPACE__)+1)).'.php';
        if (is_file($path)) require_once $path;
    }
});
foreach ([__DIR__.'/vendor/autoload.php', __DIR__.'/vendor/ebsis/core/src/autoload.php', __DIR__.'/ebsis-core/src/autoload.php',
          dirname(__DIR__,3).'/ebsis-core/src/autoload.php'] as $loader) {
    if (interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class)) break;
    if (is_file($loader)) require_once $loader;
}
add_action('before_woocommerce_init', static function () {
    $util = \Automattic\WooCommerce\Utilities\FeaturesUtil::class;
    if (class_exists($util)) $util::declare_compatibility('custom_order_tables', __FILE__, true);
});
register_activation_hook(FILE, [Migrations\Migrator::class,'run']);
register_deactivation_hook(FILE, static function () { delete_site_transient('ebsis_manifest'); });
add_action('plugins_loaded', static function () {
    if (!interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class)) {
        add_action('admin_notices', static function () {
            echo '<div class="notice notice-error"><p>EBSİS Core eksik.</p></div>';
        });
        return;
    }
    (new Updater\WpPluginUpdater())->register();
    if (is_admin() && function_exists('wc_get_orders')) {
        Migrations\Migrator::run();
        (new Admin\AdminController())->register();
    }
});
