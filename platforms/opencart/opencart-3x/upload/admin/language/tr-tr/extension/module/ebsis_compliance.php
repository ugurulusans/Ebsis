<?php

declare(strict_types=1);

// Heading & Menu
$_['heading_title']                 = 'EBSIS ETBİS Uyum ve Bildirim Modülü';
$_['menu_ebsis_compliance']         = 'ETBİS Uyum (EBSIS)';

// Text
$_['text_extension']                = 'Eklentiler';
$_['text_edit']                     = 'ETBİS Mağaza Uyum Paneli';
$_['text_success']                  = 'ETBİS mağaza ayarları kaydedildi ve değişiklik taraması tamamlandı.';
$_['text_enabled']                  = 'Etkin';
$_['text_disabled']                 = 'Devre Dışı';
$_['text_no_results']               = 'Kayıt bulunamadı.';
$_['text_no_alerts']                = 'Bu mağaza için bekleyen 30 günlük değişiklik uyarısı yok.';
$_['text_pending_alerts']           = 'Bekleyen Uyarı';
$_['text_status_pending']           = 'Bildirim Bekliyor';
$_['text_status_acknowledged']      = 'Bildirildi';
$_['text_alert_acknowledged']       = 'Değişiklik uyarısı bildirildi olarak işaretlendi.';
$_['text_migration_success']        = 'Bekleyen veritabanı migration işlemleri tamamlandı.';
$_['text_snapshot_history']         = 'Ayar Anlık Görüntü (Snapshot) Geçmişi';
$_['text_csv_archives']             = 'CSV Bildirim Arşivi';
$_['text_migration_history']        = 'Veritabanı Migration Geçmişi';
$_['text_core_missing_title']       = 'ebsis-core Kütüphanesi Bulunamadı';
$_['text_regulatory_notice_title']  = 'ETBİS Mevzuat Bilgilendirmesi';
$_['text_regulatory_notice_body']   = 'Standart Hizmet Sağlayıcı (HS) için açık ETBİS API bulunmamaktadır; kayıt ve bildirimler e-Devlet/ETBİS portalı üzerinden CSV yüklenerek yapılır. Ondalık ayracı nokta (.) kullanılır ve boş dönemlerde başlıklı tek satır CSV üretilir.';
$_['text_30day_rule']               = 'KEP adresi, alan adı, ödeme kuruluşları, kargo firmaları, depo veya şirket bilgilerindeki değişiklikler 30 gün içinde e-Devlet / ETBİS üzerinden bildirilmelidir.';
$_['text_qr_deprecated_title']      = 'ETBİS Karekod (QR) Uygulaması Sona Erdi';
$_['text_qr_deprecation_notice']    = 'ETBİS karekod uygulaması Ağustos/Eylül 2025 itibarıyla sonlandırılmıştır. Bu modül karekod üretmez; tema, HTML modülü, bilgi sayfaları ve ayarlarda kalan eski ETBİS karekod kalıntılarını tarayıp temizlemenize yardımcı olur.';
$_['text_empty_period_csv']         = 'Seçilen dönemde işlem bulunmadı. ETBİS kuralı gereği yalnızca başlık satırını içeren geçerli tek satırlık CSV oluşturuldu.';

// Roles
$_['role_hs']                       = 'HS — Hizmet Sağlayıcı (Standart E-Ticaret)';
$_['role_hs_export']                = 'HS Export — Sınır Ötesi / E-İhracat (31 Mart Yıllık CSV)';
$_['role_ahs']                      = 'AHS — Aracı Hizmet Sağlayıcı / Pazaryeri (Aylık CSV)';
$_['role_infrastructure']           = 'Infrastructure — Altyapı Sağlayıcısı (Aylık CSV)';

// Reports
$_['report_hs_export_annual']       = 'Yıllık E-İhracat Bildirimi (Ülke × Ödeme Yöntemi — 31 Mart)';
$_['report_ahs_monthly']            = 'Aylık AHS Satıcı Özeti CSV';
$_['report_infrastructure_monthly'] = 'Aylık Altyapı Sağlayıcı CSV';

// Tabs
$_['tab_profile']                   = 'Mağaza Profili & Ayarlar';
$_['tab_alerts']                    = '30 Günlük Uyarılar';
$_['tab_reports']                   = 'Raporlar & CSV';
$_['tab_legacy_qr']                 = 'Eski Karekod Tarayıcı';
$_['tab_calendar']                  = 'Uyum Takvimi';
$_['tab_updates']                   = 'Güncelleme & Migration';

// Entries
$_['entry_store_selector']          = 'Aktif Mağaza (Multistore store_id)';
$_['entry_status']                  = 'Modül Durumu';
$_['entry_role']                    = 'ETBİS Yükümlü Rolü';
$_['entry_company_title']           = 'Ticaret Unvanı';
$_['entry_vkn_tckn']                = 'VKN / TCKN';
$_['entry_mersis_no']               = 'MERSİS No';
$_['entry_kep_address']             = 'KEP Adresi';
$_['entry_store_domain']            = 'Alan Adı (Domain)';
$_['entry_payment_providers']       = 'Ödeme Kuruluşları / Sanal POS';
$_['entry_cargo_providers']         = 'Kargo / Lojistik Firmaları';
$_['entry_warehouse_addresses']     = 'Depo / Sevkiyat Adresleri';
$_['entry_bank_accounts']           = 'Banka / Ödeme Hesapları';
$_['entry_included_order_statuses'] = 'Rapora Dahil Sipariş Durumları';
$_['entry_exchange_rate_overrides'] = 'Manuel Kur Geçersiz Kılma (TRY)';
$_['entry_update_channel']          = 'Güncelleme Kanalı';
$_['entry_update_feed_url']         = 'Güncelleme Manifest URL (HTTPS)';
$_['entry_report_type']             = 'Rapor Türü';
$_['entry_report_year']             = 'Yıl (E-İhracat)';
$_['entry_report_month']            = 'Dönem Ayı (YYYY-AA)';

// Help
$_['help_exchange_rate_overrides']  = 'Her satıra KOD=KUR veya KOD:YYYY-AA-GG=KUR biçiminde TRY karşılığı yazabilirsiniz (ondalık ayracı nokta).';

// Columns
$_['column_role']                   = 'Rol';
$_['column_hash']                   = 'Snapshot Özeti (SHA-256)';
$_['column_captured_at']            = 'Kayıt Zamanı';
$_['column_actor']                  = 'Kaydeden';
$_['column_field']                  = 'Alan';
$_['column_category']               = 'Kategori';
$_['column_old_value']              = 'Eski Değer';
$_['column_new_value']              = 'Yeni Değer';
$_['column_detected_at']            = 'Tespit Tarihi';
$_['column_due_at']                 = 'Son Bildirim Tarihi';
$_['column_status']                 = 'Durum';
$_['column_action']                 = 'İşlem';
$_['column_report_type']            = 'Rapor Türü';
$_['column_period']                 = 'Dönem';
$_['column_filename']               = 'Dosya Adı';
$_['column_rows']                   = 'Satır';
$_['column_validation']             = 'Doğrulama';
$_['column_created_at']             = 'Oluşturulma';
$_['column_title']                  = 'Yükümlülük';
$_['column_description']            = 'Açıklama';
$_['column_version']                = 'Sürüm';
$_['column_executed_at']            = 'Uygulama Zamanı';

// Buttons
$_['button_save']                   = 'Kaydet';
$_['button_cancel']                 = 'İptal';
$_['button_acknowledge']            = 'Bildirildi İşaretle';
$_['button_generate_csv']           = 'CSV Üret & Doğrula';
$_['button_scan_legacy_qr']         = 'Eski ETBİS Karekod Kalıntılarını Tara';
$_['button_check_update']           = 'Güncelleme Kontrol Et';
$_['button_run_migrations']         = 'Bekleyen Migration Çalıştır';

// Errors
$_['error_permission']              = 'Uyarı: EBSIS ETBİS Uyum Modülünü değiştirme izniniz yok!';
$_['error_archive_not_found']       = 'Seçili mağaza için CSV arşivi bulunamadı.';
$_['error_invalid_event']           = 'Geçersiz değişiklik uyarısı kimliği.';
$_['error_update_feed_missing']     = 'Önce HTTPS güncelleme manifest URL adresini tanımlayın.';
