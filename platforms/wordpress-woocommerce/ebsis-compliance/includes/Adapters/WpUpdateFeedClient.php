<?php
namespace Ebsis\Woo\Adapters;

final class WpUpdateFeedClient implements \Ebsis\Core\Contracts\UpdateFeedClientInterface
{
    public function fetchManifest(string $channel = 'stable'): array
    {
        $url = defined('EBSIS_MANIFEST_URL') ? EBSIS_MANIFEST_URL : '';
        if (!str_starts_with($url,'https://')) throw new \RuntimeException('EBSIS_MANIFEST_URL gerekli.');
        $result = wp_remote_get($url,['timeout'=>8,'reject_unsafe_urls'=>true,'limit_response_size'=>65536]);
        if (is_wp_error($result) || wp_remote_retrieve_response_code($result) !== 200) {
            throw new \RuntimeException('Manifest indirilemedi.');
        }
        $data = json_decode(wp_remote_retrieve_body($result),true);
        if (isset($data['packages'])) {
            $packages = $data['packages'];
            $data = null;
            foreach (is_array($packages) ? $packages : [] as $entry) {
                if (!is_array($entry) || ($entry['channel'] ?? null) !== $channel) continue;
                if (($entry['platform'] ?? null) === 'wordpress-woocommerce'
                    || ($entry['package'] ?? null) === 'ebsis/woocommerce-compliance') {
                    $data = $entry + ['platform'=>'wordpress-woocommerce','package'=>'ebsis/woocommerce-compliance'];
                    break;
                }
            }
            if (!$data) throw new \RuntimeException('WooCommerce paketi bulunamadı.');
        }
        foreach (explode(' ','package platform version min_php min_platform_version min_core_version released_at channel download_url sha256 changelog_url notes') as $key) {
            if (!is_string($data[$key] ?? null)) throw new \RuntimeException("Manifest alanı geçersiz: $key");
        }
        if ($data['package'] !== 'ebsis/woocommerce-compliance' || $data['platform'] !== 'wordpress-woocommerce'
            || $data['channel'] !== $channel || !is_bool($data['requires_migration'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D',$data['sha256'])
            || ($data['changelog_url'] !== '' && (!str_starts_with($data['changelog_url'],'https://')
                || !wp_http_validate_url($data['changelog_url'])))
            || !str_starts_with($data['download_url'],'https://') || !wp_http_validate_url($data['download_url'])) {
            throw new \RuntimeException('Manifest doğrulanamadı.');
        }
        return $data;
    }
}
