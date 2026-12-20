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
$_['text_core_missing_title']       = 'Kurulum Eksik';
$_['text_core_missing_body']        = 'Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum ZIP dosyasını (ebsis-opencart-3x.ocmod.zip) tekrar yükleyin.';
$_['text_core_missing_help']        = 'Tam paket yüklendiğinde bu sayfa otomatik olarak çalışacaktır. Eklenti kurulumu için Eklentiler → Eklenti Yükleyici adımını kullanın.';
$_['text_regulatory_notice_title']  = 'ETBİS Mevzuat Bilgilendirmesi';
$_['text_regulatory_notice_body']   = 'Standart Hizmet Sağlayıcı (HS) için açık ETBİS API bulunmamaktadır; kayıt ve bildirimler e-Devlet/ETBİS portalı üzerinden CSV yüklenerek yapılır. Ondalık ayracı nokta (.) kullanılır ve boş dönemlerde başlıklı tek satır CSV üretilir.';
$_['text_30day_rule']               = 'KEP adresi, alan adı, ödeme kuruluşları, kargo firmaları, veritabanı ülkesi, altyapı, mobil uygulama veya şirket bilgilerindeki değişiklikler 30 gün içinde e-Devlet / ETBİS üzerinden bildirilmelidir.';
$_['text_qr_deprecated_title']      = 'ETBİS Karekod (QR) Uygulaması Sona Erdi';
$_['text_qr_deprecation_notice']    = 'ETBİS karekod uygulaması Ağustos/Eylül 2025 itibarıyla sonlandırılmıştır. Bu modül karekod üretmez; tema, HTML modülü, bilgi sayfaları ve ayarlarda kalan eski ETBİS karekod kalıntılarını tarayıp temizlemenize yardımcı olur.';
$_['text_empty_period_csv']         = 'Seçilen dönemde işlem bulunmadı. ETBİS kuralı gereği yalnızca başlık satırını içeren geçerli tek satırlık CSV oluşturuldu.';
$_['text_refund_calculation_note']  = 'İptal edilen siparişler rapordan çıkarılır. Tam iade statüsündeki siparişler tüm tutar kadar iade düşülür; ayrıca oc_order_total negatif iade satırları, tamamlanmış oc_return kayıtları ve varsa kısmi iade ayarları otomatik olarak düşülür.';
$_['text_custom_template_title']    = 'e-Devlet Özel Boş CSV Şablonu Yükle ve Eşleştir';
$_['text_custom_template_desc']     = 'e-Devlet ETBİS ekranından indirdiğiniz güncel boş .csv şablonunu yükleyin veya başlık satırını yapıştırın. Noktalı virgül (;) veya virgül (,) ayracı otomatik algılanır ve dışa aktarımda korunur.';
$_['text_scope_store']              = 'Yalnızca Bu Mağaza';
$_['text_scope_global']             = 'Tüm Mağazalar (Global)';
$_['text_template_import_success']  = 'Özel e-Devlet CSV başlık şablonu başarıyla içe aktarıldı.';
$_['text_template_reset_success']   = 'Şablon yerleşik varsayılan ayarlara sıfırlandı.';

// 3-Step Quick Setup Wizard & Checklist
$_['tab_wizard']                    = '3 Adımda Hızlı Kurulum';
$_['wizard_step1_title']            = 'Adım 1 — İş Modeliniz';
$_['wizard_step1_desc']             = 'Teknik terim ezberlemenize gerek yok; aşağıdaki 3 sade soruyu işaretleyin, doğru ETBİS rolünüz otomatik seçilsin.';
$_['wizard_q_cross_border']         = 'Yurt dışına satış (e-ihracat) yapıyor musunuz?';
$_['wizard_q_other_sellers']        = 'Sitenizde başka satıcılar da ürün satıyor mu (pazaryeri)?';
$_['wizard_q_infra_provider']       = 'Başka e-ticaret sitelerine altyapı hizmeti sağlıyor musunuz?';
$_['wizard_detected_role']          = 'Önerilen ETBİS Rolünüz';
$_['wizard_step2_title']            = 'Adım 2 — İşletme & Teknik Bilgiler';
$_['wizard_step2_desc']             = 'Mevcut OpenCart mağaza ayarlarınızdan ön doldurulmuştur. Eksik bilgileri Mağaza Profili sekmesinden tamamlayıp kaydedin.';
$_['wizard_btn_edit_profile']       = 'Bilgileri Düzenle ve Kaydet';
$_['wizard_step3_title']            = 'Adım 3 — Uyum Kontrol Listesi';
$_['wizard_step3_desc']             = 'Mağazanızın ETBİS bildirimlerine hazır olup olmadığını buradan anlık takip edebilirsiniz.';
$_['checklist_identity']            = 'İşletme Kimlik Bilgileri';
$_['checklist_identity_ok']         = 'VKN/TCKN, KEP ve alan adı tanımlı.';
$_['checklist_identity_missing']    = 'VKN/TCKN, KEP adresi veya alan adı eksik — Adım 2 üzerinden doldurun.';
$_['checklist_infra']               = 'Veritabanı Ülkesi & Altyapı';
$_['checklist_providers']           = 'Ödeme & Kargo Firmaları';
$_['checklist_providers_ok']        = 'Aktif ödeme/kargo sağlayıcıları kayıtlı.';
$_['checklist_providers_missing']   = 'Ödeme veya kargo firması bilgisini kontrol edin.';
$_['checklist_alerts']              = '30 Günlük Değişiklik Uyarıları';
$_['checklist_alerts_ok']           = 'Bekleyen değişiklik bildirimi yok.';
$_['checklist_alerts_pending']      = '%d adet bekleyen değişiklik bildirimi var.';
$_['checklist_snapshot']            = 'İlk Yapılandırma Kaydı';
$_['checklist_snapshot_ok']         = '%d adet yapılandırma kaydı (snapshot) alındı.';
$_['checklist_snapshot_missing']    = 'Henüz kaydedilmedi; ilk kez Kaydet butonuna tıklayın.';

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
$_['entry_database_country']        = 'Veritabanı Barındırma Ülkesi (ISO2)';
$_['entry_infrastructure_provider'] = 'Altyapı Sağlayıcısı';
$_['entry_mobile_apps']             = 'Mobil Uygulamalar (iOS / Android)';
$_['entry_payment_providers']       = 'Ödeme Kuruluşları / Sanal POS';
$_['entry_cargo_providers']         = 'Kargo / Lojistik Firmaları';
$_['entry_warehouse_addresses']     = 'Depo / Sevkiyat Adresleri';
$_['entry_bank_accounts']           = 'Banka / Ödeme Hesapları';
$_['entry_included_order_statuses'] = 'Tamamlanmış Sipariş Durumları';
$_['entry_cancelled_order_statuses']= 'İptal Durumları';
$_['entry_refunded_order_statuses'] = 'Tam İade Durumları';
$_['entry_exchange_rate_overrides'] = 'Manuel Kur Geçersiz Kılma (TRY)';
$_['entry_update_channel']          = 'Güncelleme Kanalı';
$_['entry_update_feed_url']         = 'Güncelleme Manifest URL (HTTPS)';
$_['entry_report_type']             = 'Rapor Türü';
$_['entry_report_year']             = 'Yıl (E-İhracat)';
$_['entry_report_month']            = 'Dönem Ayı (YYYY-AA)';
$_['entry_template_id']             = 'Şablon Türü';
$_['entry_template_scope']          = 'Kapsam';
$_['entry_template_file']           = 'Boş e-Devlet .csv Dosyası';
$_['entry_template_paste']          = 'veya Başlık Satırını Yapıştırın';

// Help
$_['help_database_country']         = 'Veritabanınızın barındırıldığı ülkenin 2 harfli kodu (ör. TR, DE, NL, US).';
$_['help_mobile_apps']              = 'Varsa mobil uygulama adlarını veya App Store / Google Play bağlantılarını her satıra bir tane olacak şekilde yazın.';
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
$_['button_import_template']        = 'Şablonu İçe Aktar';
$_['button_reset_template']         = 'Varsayılana Sıfırla';
$_['button_scan_legacy_qr']         = 'Eski ETBİS Karekod Kalıntılarını Tara';
$_['button_check_update']           = 'Güncelleme Kontrol Et';
$_['button_run_migrations']         = 'Bekleyen Migration Çalıştır';

// Errors
$_['error_permission']              = 'Uyarı: EBSIS ETBİS Uyum Modülünü değiştirme izniniz yok!';
$_['error_archive_not_found']       = 'Seçili mağaza için CSV arşivi bulunamadı.';
$_['error_invalid_event']           = 'Geçersiz değişiklik uyarısı kimliği.';
$_['error_update_feed_missing']     = 'Önce HTTPS güncelleme manifest URL adresini tanımlayın.';
$_['error_invalid_template']        = 'Geçersiz CSV şablon türü seçildi.';
$_['error_template_csv_only']       = 'Yalnızca .csv uzantılı şablon dosyaları yüklenebilir.';
$_['error_template_too_large']      = 'Yüklenen şablon dosyası 512 KB sınırını aşıyor.';
$_['error_template_empty']          = 'Lütfen boş bir e-Devlet .csv dosyası yükleyin veya başlık satırını yapıştırın.';
