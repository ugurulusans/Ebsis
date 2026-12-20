<?php
namespace Ebsis\Woo\Updater;

use Ebsis\Woo\Adapters\WpUpdateFeedClient;
use const Ebsis\Woo\{FILE,VERSION};

final class WpPluginUpdater
{
    public function manifest(bool $refresh = false): array
    {
        $data = get_site_transient('ebsis_manifest');
        if ($refresh || !$data) {
            $data = (new WpUpdateFeedClient())->fetchManifest();
            set_site_transient('ebsis_manifest',$data,6*HOUR_IN_SECONDS);
        }
        $core = defined('EBSIS_CORE_VERSION') ? EBSIS_CORE_VERSION : '0';
        if (class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('ebsis/core')) {
            $core = \Composer\InstalledVersions::getVersion('ebsis/core') ?: $core;
        }
        if (!defined('WC_VERSION') || version_compare(WC_VERSION,$data['min_platform_version'],'<')
            || version_compare(PHP_VERSION,$data['min_php'],'<') || version_compare($core,$data['min_core_version'],'<')) {
            throw new \RuntimeException('PHP, WooCommerce veya Core sürümü yetersiz.');
        }
        return $data;
    }

    public function register(): void
    {
        $plugin = plugin_basename(FILE);
        add_filter('pre_set_site_transient_update_plugins',function ($state) use ($plugin) {
            if (empty($state->checked[$plugin])) return $state;
            unset($state->response[$plugin]);
            try {
                $m = $this->manifest();
                if (version_compare($m['version'],VERSION,'>')) {
                    $state->response[$plugin] = (object)[
                        'slug'=>'ebsis-compliance','plugin'=>$plugin,'new_version'=>$m['version'],
                        'package'=>$m['download_url'],'url'=>esc_url_raw($m['changelog_url']),
                        'requires_php'=>$m['min_php']
                    ];
                }
            } catch (\Throwable $e) { /* Manual check shows errors. */ }
            return $state;
        });
        add_filter('plugins_api',function ($info,$action,$args) {
            if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'ebsis-compliance') return $info;
            try {
                $m = $this->manifest();
                return (object)['name'=>'EBSİS','slug'=>$args->slug,'version'=>$m['version'],
                    'sections'=>['changelog'=>esc_html($m['notes'])]];
            } catch (\Throwable $e) { return new \WP_Error('ebsis',$e->getMessage()); }
        },10,3);
        add_filter('upgrader_pre_download',function ($reply,$url,$upgrader,$extra) use ($plugin) {
            if (($extra['plugin'] ?? '') !== $plugin) return $reply;
            try {
                $m = $this->manifest();
                if ($url === $m['download_url']) {
                    $file = download_url($url);
                    if (is_wp_error($file)) return $file;
                    if (hash_equals($m['sha256'],hash_file('sha256',$file))) return $file;
                    wp_delete_file($file);
                }
            } catch (\Throwable $e) { return new \WP_Error('ebsis',$e->getMessage()); }
            return new \WP_Error('ebsis','Paket doğrulanamadı.');
        },99,4);
    }
}
