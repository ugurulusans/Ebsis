<?php
namespace Ebsis\Woo\Adapters;

use Ebsis\Core\Models\ConfigSnapshot;
use Ebsis\Woo\Migrations\Migrator;

final class WpConfigStorage implements \Ebsis\Core\Contracts\ConfigStorageInterface
{
    public function get(string $storeKey, string $key, mixed $default = null): mixed
    {
        if ($storeKey === WpStoreRepository::GLOBAL_SCOPE) {
            return get_site_option('ebsis_global',[])[$key] ?? $default;
        }
        return WpStoreRepository::within($storeKey,fn($slug)=>get_option('ebsis_config',[])[$slug][$key] ?? $default);
    }

    public function set(string $storeKey, string $key, mixed $value): void
    {
        if ($storeKey === WpStoreRepository::GLOBAL_SCOPE) {
            $global = get_site_option('ebsis_global',[]);
            $global[$key] = $value;
            update_site_option('ebsis_global',$global);
            return;
        }
        WpStoreRepository::within($storeKey,static function ($slug) use ($key,$value) {
            $all = get_option('ebsis_config',[]);
            $all[$slug][$key] = $value;
            update_option('ebsis_config',$all,false);
        });
    }

    public function saveSnapshot(ConfigSnapshot $snapshot): void
    {
        $key = $snapshot->storeKey;
        WpStoreRepository::within($key,static function () use ($key,$snapshot) {
            global $wpdb;
            Migrator::run();
            if (!$wpdb->insert($wpdb->prefix.'ebsis_snapshots',['store_key'=>$key,'payload'=>json_encode($snapshot->toArray(),JSON_THROW_ON_ERROR)])) {
                throw new \RuntimeException('Geçmiş kaydedilemedi.');
            }
        });
    }

    private function read(string $key, bool $latest): array
    {
        return WpStoreRepository::within($key,static function () use ($key,$latest) {
            global $wpdb;
            Migrator::run();
            $sql = "SELECT payload FROM {$wpdb->prefix}ebsis_snapshots WHERE store_key=%s ORDER BY id ".($latest?'DESC LIMIT 1':'ASC');
            return array_map(static fn($row): ConfigSnapshot => ConfigSnapshot::fromArray(json_decode($row,true,512,JSON_THROW_ON_ERROR)),$wpdb->get_col($wpdb->prepare($sql,$key)));
        });
    }

    public function getLatestSnapshot(string $storeKey): ?ConfigSnapshot
    {
        return $this->read($storeKey,true)[0] ?? null;
    }

    public function getAllSnapshots(string $storeKey): array
    {
        return $this->read($storeKey,false);
    }
}
