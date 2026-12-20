<?php
namespace Ebsis\Woo\Admin;

use Ebsis\Woo\Adapters\{WpStoreRepository,WpConfigStorage};
use Ebsis\Woo\Updater\WpPluginUpdater;
use Ebsis\Core\Models\ConfigSnapshot;


final class AdminController
{
    private const FIELDS = ['vkn'=>'VKN/TCKN','mersis'=>'MERSİS','kep'=>'KEP','databaseCountry'=>'Veritabanının barındığı ülke',
        'infrastructureProvider'=>'Altyapı sağlayıcı','mobileApps'=>'Mobil uygulamalar (virgülle ayırın)','extra'=>'Ek bilgiler','payment'=>'Ödeme','shipping'=>'Kargo','domain'=>'Alan adı'];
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
                    $settings = ['export'=>!empty($post['export']),'vendors'=>!empty($post['vendors'])];
                    $settings['role'] = !empty($post['infrastructure']) ? 'infrastructure'
                        : ($settings['vendors'] ? 'ahs' : ($settings['export'] ? 'hs_export' : 'hs'));
                    $defaults = WpStoreRepository::defaults();
                    foreach (self::FIELDS as $field=>$label) {
                        $value = sanitize_text_field($post[$field] ?? '');
                        $settings[$field] = match ($field) {
                            'mobileApps'=>array_values(array_filter(array_map('trim',explode(',',$value)))),
                            'extra'=>['notes'=>$value],
                            'infrastructureProvider'=>$value ?: $defaults[$field],
                            default=>$value
                        };
                        if ($old && $settings[$field] !== ($old[$field] ?? $defaults[$field] ?? '') && $field !== 'extra') {
                            $settings['due'][$field] = current_datetime()->modify('+30 days')->format('Y-m-d');
                        }
                    }
                    if (empty($post['reported'])) $settings['due'] = ($old['due'] ?? []) + ($settings['due'] ?? []);
                    $db->saveSnapshot(new ConfigSnapshot($key,current_datetime(),$settings['domain'],
                        $settings['vkn'],$settings['mersis'],$settings['kep'],$settings['role'],
                        array_values(WpStoreRepository::mappings($settings['payment'])),array_values(WpStoreRepository::mappings($settings['shipping'])),
                        $settings['infrastructureProvider'],$settings['mobileApps'],
                        extra: $settings['extra'] + ['databaseCountry'=>$settings['databaseCountry']],
                        databaseCountry: $settings['databaseCountry']));
                    $db->set($key,'settings',$settings);
                    $this->notice = 'Kaydedildi.';
                    break;
                case 'update':
                    $manifest = (new WpPluginUpdater())->manifest(true);
                    $this->notice = 'Yayın sürümü '.$manifest['version'].' '.$manifest['notes'];
                    break;
                case 'scan':
                    $this->notice = (new QrReview())->run();
                    break;
                case 'import':
                case 'download':
                case 'validate':
                    $role = $old['role'] ?? 'hs';
                    if (!empty($old['export']) && !empty($post['annual'])) $role = 'hs_export';
                    $this->notice = (new Reports())->process($key,$role,$post);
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
        $role = $settings['role'] ?? 'hs';
        echo '<h2>'.esc_html__('Uyum Durumu','ebsis-compliance').'</h2><div style="display:flex;gap:12px;flex-wrap:wrap">';
        $missing = [];
        foreach (['vkn','mersis','kep','databaseCountry'] as $field) {
            if (empty($settings[$field])) $missing[] = self::FIELDS[$field];
        }
        $due = $settings['due'] ?? [];
        $cards = [
            $missing ? '❌ Eksik kayıtlar — '.implode(', ',$missing) : '✅ İşletme bilgileri kayıtlı',
            !$due ? '✅ Açık değişiklik uyarısı yok' : ((min($due)<current_datetime()->format('Y-m-d') ? '❌ Süre geçti' : '⚠️ Bildirim bekliyor').' — '.min($due)),
            $settings ? '✅ Profil kaydedildi — '.(['hs'=>'Mağaza','hs_export'=>'Yurt dışı satış','ahs'=>'Pazaryeri','infrastructure'=>'Altyapı sağlayıcı'][$role] ?? '') : '⚠️ Kurulumu kaydedin'
        ];
        foreach ($cards as $card) echo '<div class="card">'.esc_html($card).'</div>';
        echo '</div><h2>'.esc_html__('3 Adımda Hızlı Kurulum','ebsis-compliance').'</h2>';
        foreach (['export'=>esc_html__('1. Yurt dışı satış var mı?','ebsis-compliance'),
                  'vendors'=>esc_html__('2. Başka satıcı satış yapıyor mu?','ebsis-compliance')] as $name=>$question) {
            $yes = $settings[$name] ?? ($role === ($name==='export' ? 'hs_export' : 'ahs'));
            echo '<p><label>'.$question.' <select name="'.$name.'"><option value="0">Hayır</option><option value="1" '.selected($yes,true,false).'>Evet</option></select></label></p>';
        }
        echo '<label><input type="checkbox" name="infrastructure" '.checked($role,'infrastructure',false).'>Başka işletmelere e-ticaret altyapısı sağlıyorum</label>';
        echo '<h3>'.esc_html__('3. İşletme bilgilerini doğrulayın','ebsis-compliance').'</h3>';
        echo '<p>Veritabanı ülkesini bilmiyorsanız barındırma sağlayıcınıza sorun.</p>';
        $settings += WpStoreRepository::defaults();
        $settings['mobileApps'] = implode(', ',$settings['mobileApps']);
        $settings['extra'] = $settings['extra']['notes'] ?? '';
        foreach (self::FIELDS as $field=>$label) {
            printf('<p><label>%s <input name="%s" value="%s"></label></p>',$label,$field,esc_attr($settings[$field] ?? ''));
        }
        try {
            $guide = Reports::headerGuide($role,!empty($settings['export']));
        } catch (\Throwable $error) {
            do_action('ebsis_error',$error);
            $guide = 'Şablon başlıkları okunamadı. Kurulum paketini kontrol edin.';
        }
        echo '<label><input type="checkbox" name="reported">Önceki değişiklikleri bildirdim</label>
            <button name="op" value="save">'.esc_html__('Kaydet','ebsis-compliance').'</button>
            <p>HS kaydı e-Devlet üzerinden yapılır. İhracat raporu ertesi yıl 31 Mart, aylık rapor izleyen ay sonunda bildirilir.</p>
            <p><label><input type="checkbox" name="annual">Pazaryeri profilinde yıllık yurt dışı satış raporunu kullan</label></p>
            <p>Kaydedilen rol için dönem (ihracatta yalnız yıl kullanılır)
            <label><input name="metrics" type="checkbox">AHS metrikleri</label><input name="period" type="month" value="'.esc_attr(current_datetime()->modify('first day of last month')->format('Y-m')).'">
            <button name="op" value="download">'.esc_html__('CSV indir','ebsis-compliance').'</button></p>
            <input type="file" name="csv" accept=".csv"><button name="op" value="validate">'.esc_html__('CSV doğrula','ebsis-compliance').'</button>
            <h3>'.esc_html__('e-Devlet’ten indirdiğiniz boş CSV şablonunu yükleyin','ebsis-compliance').'</h3>
            <p>Yukarıdan rapor türünü seçin. Dosya sadece başlık satırını içermelidir. Sütunlar soldan sağa eşleştirilir.</p>
            <p>'.esc_html($guide).'</p>
            <input type="file" name="template_csv"  accept=".csv">
            <button name="op" value="import">'.esc_html__('Şablonu yükle ve eşleştir','ebsis-compliance').'</button>
            <p><button name="op" value="scan">'.esc_html__('Eski karekodları tara','ebsis-compliance').'</button>
            <button name="op" value="update">'.esc_html__('Güncelleme kontrolü','ebsis-compliance').'</button></p></form></div>';
    }
}
