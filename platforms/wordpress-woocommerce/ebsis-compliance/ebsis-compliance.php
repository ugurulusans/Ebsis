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
    if (is_readable($loader)) {
        try {
            if (interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class)) break;
            require_once $loader;
        } catch (\Throwable $error) {
            do_action('ebsis_error',$error);
        }
    }
}
add_action('before_woocommerce_init', static function () {
    $util = \Automattic\WooCommerce\Utilities\FeaturesUtil::class;
    if (class_exists($util)) $util::declare_compatibility('custom_order_tables', __FILE__, true);
});
register_activation_hook(FILE, [Migrations\Migrator::class,'run']);
register_deactivation_hook(FILE, static function () { delete_site_transient('ebsis_manifest'); });
add_action('plugins_loaded', static function () {
    try {
        $ready = interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class)
            && interface_exists(\Ebsis\Core\Contracts\ConfigStorageInterface::class)
            && interface_exists(\Ebsis\Core\Contracts\UpdateFeedClientInterface::class)
            && interface_exists(\Ebsis\Core\Contracts\OrderProviderInterface::class)
            && interface_exists(\Ebsis\Core\Contracts\ExchangeRateProviderInterface::class)
            && interface_exists(\Ebsis\Core\Contracts\VendorProviderInterface::class)
            && class_exists(\Ebsis\Core\Services\TemplateRegistry::class);
    } catch (\Throwable $error) {
        do_action('ebsis_error',$error);
        $ready = false;
    }
    if (!$ready) {
        add_action('admin_notices', static function () {
            echo '<div class="notice notice-error"><p>'.esc_html__('Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum ZIP dosyasını (ebsis-woocommerce.zip) tekrar yükleyin.','ebsis-compliance').'</p></div>';
        });
        return;
    }
    (new Updater\WpPluginUpdater())->register();
    if (is_admin() && function_exists('wc_get_orders')) {
        Migrations\Migrator::run();
        (new Admin\AdminController())->register();
    }
});
