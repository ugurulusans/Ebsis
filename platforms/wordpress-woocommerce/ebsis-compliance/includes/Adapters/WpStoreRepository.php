<?php
namespace Ebsis\Woo\Adapters;

use Ebsis\Core\Models\StoreContext;

final class WpStoreRepository implements \Ebsis\Core\Contracts\StoreRepositoryInterface
{
    public const GLOBAL_SCOPE = '__global__';

    public static function defaults(): array
    {
        $defaults = ['domain'=>wp_parse_url(home_url(),PHP_URL_HOST),
            'infrastructureProvider'=>'WordPress / WooCommerce','mobileApps'=>[],'extra'=>[]];
        foreach (['vkn'=>'vkn','mersis'=>'mersis','kep'=>'kep','databaseCountry'=>'database_country'] as $field=>$option) {
            $value = get_option('woocommerce_store_'.$option,get_option('woocommerce_'.$option,get_option($option,'')));
            $defaults[$field] = is_string($value) ? sanitize_text_field($value) : '';
        }
        return $defaults;
    }

    public static function mappings(string $input): array
    {
        $map = [];
        foreach (array_filter(array_map('trim',explode(',',$input))) as $item) {
            $parts = array_map('trim',explode('=',$item,2));
            $code = $parts[1] ?? $parts[0];
            if ($parts[0] !== '' && $code !== '') $map[$parts[0]] = $code;
        }
        return $map;
    }

    public static function profiles(): array
    {
        return ['default'=>get_bloginfo('name')] + (array)get_option('ebsis_profiles',[]);
    }

    public static function within(string $key, callable $callback): mixed
    {
        // Global snapshots share the network main site's table, scoped by store_key.
        if ($key === self::GLOBAL_SCOPE) {
            $switch = is_multisite() && !is_main_site();
            if ($switch) switch_to_blog(get_main_site_id());
            try {
                return $callback($key);
            } finally {
                if ($switch) restore_current_blog();
            }
        }
        if (!preg_match('/^wp:([1-9]\d*):([a-z0-9_-]{1,64})$/D',$key,$match)) {
            throw new \InvalidArgumentException('Mağaza anahtarı geçersiz.');
        }
        $switch = (int)$match[1] !== get_current_blog_id();
        if ($switch) {
            if (!is_multisite() || !get_site((int)$match[1])) throw new \InvalidArgumentException('Site yok.');
            switch_to_blog((int)$match[1]);
        }
        try {
            if (!isset(self::profiles()[$match[2]])) throw new \InvalidArgumentException('Profil yok.');
            return $callback($match[2]);
        } finally {
            if ($switch) restore_current_blog();
        }
    }

    public function getStores(): array
    {
        $stores = [];
        foreach (is_multisite() ? get_sites(['number'=>0,'fields'=>'ids','deleted'=>0,'spam'=>0,'archived'=>0]) : [get_current_blog_id()] as $id) {
            foreach (self::within("wp:$id:default",[self::class,'profiles']) as $slug=>$name) {
                $stores[] = $this->getStore("wp:$id:$slug");
            }
        }
        return $stores;
    }

    public function getStore(string $storeKey): ?StoreContext
    {
        if ($storeKey === self::GLOBAL_SCOPE) return null;
        try {
            return self::within($storeKey,static function ($slug) use ($storeKey) {
                $config = get_option('ebsis_config',[])[$slug]['settings'] ?? [];
                $config += self::defaults();
                return new StoreContext($storeKey,self::profiles()[$slug],$config['domain'] ?? wp_parse_url(home_url(),PHP_URL_HOST),
                    $config['vkn'] ?? '',$config['mersis'] ?? '',$config['kep'] ?? '',$config['role'] ?? 'hs',
                    get_option('woocommerce_currency','TRY'),self::mappings($config['payment'] ?? ''),
                    self::mappings($config['shipping'] ?? ''),$config['infrastructureProvider'],$config['mobileApps'],
                    metadata:['databaseCountry'=>$config['databaseCountry'],'extra'=>$config['extra']]);
            });
        } catch (\InvalidArgumentException) { return null; }
    }

    public function getActiveStores(): array
    {
        return array_values(array_filter($this->getStores(),fn($store)=>$store && ($store->active ?? true)));
    }
}
