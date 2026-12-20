<?php
namespace Ebsis\Woo\Admin;

use Ebsis\Woo\Adapters\{WpStoreRepository,WpConfigStorage};
use Ebsis\Woo\Updater\WpPluginUpdater;
use Ebsis\Core\Models\ConfigSnapshot;
use Ebsis\Core\Services\LegacyQrScanner;

final class AdminController
{
    private const FIELDS = ['vkn'=>'VKN/TCKN','mersis'=>'MERSİS','kep'=>'KEP','payment'=>'Ödeme','shipping'=>'Kargo','domain'=>'Alan adı'];
    private const ROLES = ['hs','hs_export','ahs','infrastructure'];

    public function register(): void
    {
        add_action('admin_menu',function () {
            $hook = add_submenu_page('woocommerce','ETBİS','ETBİS','manage_woocommerce','ebsis',[$this,'render']);
            if ($hook) add_action("load-$hook",[$this,'handle']);
        });
    }

    private string $notice = '';

    private function slug(): string
    {
        $slug = sanitize_key($_GET['profile'] ?? 'default');
        if (!isset(WpStoreRepository::profiles()[$slug])) wp_die('Profil yok.');
        return $slug;
    }

    private function key(): string
    {
        return 'wp:'.get_current_blog_id().':'.$this->slug();
    }

    public function handle(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_die('Yetki gerekli.');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
        $key = $this->key();
        check_admin_referer('ebsis_'.$key);
        $db = new WpConfigStorage();
        $old = $db->get($key,'settings',[]);
        $post = wp_unslash($_POST);
        try {
            switch ($post['op'] ?? '') {
                case 'profile':
                    $slug = sanitize_key($post['new_profile']);
                    if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/D',$slug) || isset(WpStoreRepository::profiles()[$slug])) {
                        throw new \RuntimeException('Benzersiz profil adı girin.');
                    }
                    update_option('ebsis_profiles',get_option('ebsis_profiles',[])+[$slug=>$slug],false);
                    $this->notice = 'Profil eklendi.';
                    break;
                case 'save':
                    $settings = ['role'=>in_array($post['role'],self::ROLES,true) ? $post['role'] : 'hs'];
                    foreach (self::FIELDS as $field=>$label) {
                        $settings[$field] = sanitize_text_field($post[$field]);
                        if ($old && $settings[$field] !== $old[$field]) {
                            $settings['due'][$field] = current_datetime()->modify('+30 days')->format('Y-m-d');
                        }
                    }
                    if (empty($post['reported'])) $settings['due'] = ($old['due'] ?? []) + ($settings['due'] ?? []);
                    $db->saveSnapshot(new ConfigSnapshot($key,current_datetime(),$settings['domain'],
                        $settings['vkn'],$settings['mersis'],$settings['kep'],$settings['role'],
                        array_values(WpStoreRepository::mappings($settings['payment'])),array_values(WpStoreRepository::mappings($settings['shipping']))));
                    $db->set($key,'settings',$settings);
                    $this->notice = 'Kaydedildi.';
                    break;
                case 'update':
                    $manifest = (new WpPluginUpdater())->manifest(true);
                    $this->notice = 'Yayın sürümü '.$manifest['version'].' '.$manifest['notes'];
                    break;
                case 'scan':
                    $html = wp_safe_remote_get(home_url('/'),['limit_response_size'=>2097152]);
                    if (is_wp_error($html) || wp_remote_retrieve_response_code($html)!==200) {
                        throw new \RuntimeException('Ana sayfa okunamadı.');
                    }
                    $source = wp_remote_retrieve_body($html);
                    $hits = (new LegacyQrScanner())->scanHtml($source,home_url('/'));
                    $this->notice = 'Eski QR bulguları '.wp_json_encode($hits,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
                    break;
                case 'download':
                case 'validate':
                    $this->notice = (new Reports())->process($key,$old['role'] ?? 'hs',$post);
                    break;
            }
        } catch (\Throwable $error) {
            $this->notice = $error instanceof \RuntimeException ? $error->getMessage() : 'İşlem başarısız. Core sürümünü ve verileri kontrol edin.';
            do_action('ebsis_error',$error);
        }
    }

    public function render(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_die('Yetki gerekli.');
        $settings = (new WpConfigStorage())->get($this->key(),'settings',[]);
        echo '<div class="wrap"><h1>ETBİS</h1><p>'.esc_html($this->notice).'</p>';
        echo '<form method="get"><input type="hidden" name="page" value="ebsis"><select name="profile">';
        foreach (WpStoreRepository::profiles() as $slug=>$name) {
            printf('<option value="%s" %s>%s</option>',esc_attr($slug),selected($slug,$this->slug(),false),esc_html($name));
        }
        echo '</select><button>'.esc_html__('Mağaza seç','ebsis-compliance').'</button></form><form method="post" enctype="multipart/form-data">';
        wp_nonce_field('ebsis_'.$this->key());
        echo '<p><input name="new_profile"><button name="op" value="profile">Profil ekle</button></p>';
        foreach ($settings['due'] ?? [] as $field=>$date) {
            echo '<p><strong>'.esc_html(self::FIELDS[$field].' değişikliği için 30 günlük bildirim son tarihi '.$date).'</strong></p>';
        }
        echo '<select name="role">';
        foreach (self::ROLES as $role) {
            printf('<option %s>%s</option>',selected($role,$settings['role'] ?? 'hs',false),esc_html($role));
        }
        echo '</select>';
        foreach (self::FIELDS as $field=>$label) {
            printf('<p><label>%s <input name="%s" value="%s"></label></p>',$label,$field,esc_attr($settings[$field] ?? ''));
        }
        echo '<label><input type="checkbox" name="reported">Önceki değişiklikleri bildirdim</label>
            <button name="op" value="save">'.esc_html__('Kaydet','ebsis-compliance').'</button>
            <p>HS kaydı e-Devlet üzerinden yapılır. İhracat raporu ertesi yıl 31 Mart, aylık rapor izleyen ay sonunda bildirilir.</p>
            <p>Kaydedilen rol için dönem (ihracatta yalnız yıl kullanılır)
            <label><input name="metrics" type="checkbox">AHS metrikleri</label><input name="period" type="month" value="'.esc_attr(current_datetime()->modify('first day of last month')->format('Y-m')).'">
            <button name="op" value="download">'.esc_html__('CSV indir','ebsis-compliance').'</button></p>
            <input type="file" name="csv" accept=".csv"><button name="op" value="validate">'.esc_html__('CSV doğrula','ebsis-compliance').'</button>
            <p><button name="op" value="scan">Ana sayfada eski QR tara</button>
            <button name="op" value="update">'.esc_html__('Güncelleme kontrolü','ebsis-compliance').'</button></p></form></div>';
    }
}
