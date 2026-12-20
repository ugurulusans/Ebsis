<?php

declare(strict_types=1);

// Heading & Menu
$_['heading_title']                 = 'EBSIS ETBIS Compliance Module';
$_['menu_ebsis_compliance']         = 'ETBIS Compliance (EBSIS)';

// Text
$_['text_extension']                = 'Extensions';
$_['text_edit']                     = 'ETBIS Store Compliance Dashboard';
$_['text_success']                  = 'ETBIS store settings saved and change detection completed.';
$_['text_enabled']                  = 'Enabled';
$_['text_disabled']                 = 'Disabled';
$_['text_no_results']               = 'No records found.';
$_['text_no_alerts']                = 'No pending 30-day change alerts for this store.';
$_['text_pending_alerts']           = 'Pending Alerts';
$_['text_status_pending']           = 'Pending Notification';
$_['text_status_acknowledged']      = 'Acknowledged';
$_['text_alert_acknowledged']       = 'Change alert marked as notified on e-Devlet.';
$_['text_migration_success']        = 'Pending database migrations completed successfully.';
$_['text_snapshot_history']         = 'Configuration Snapshot History';
$_['text_csv_archives']             = 'CSV Export Archive';
$_['text_migration_history']        = 'Database Migration Log';
$_['text_core_missing_title']       = 'Incomplete Installation';
$_['text_core_missing_body']        = 'Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum ZIP dosyasını (ebsis-opencart-3x.ocmod.zip) tekrar yükleyin.';
$_['text_core_missing_help']        = 'Please re-upload the complete extension ZIP package via Extensions → Installer so the bundled core library is installed.';
$_['text_regulatory_notice_title']  = 'ETBIS Regulatory Notice';
$_['text_regulatory_notice_body']   = 'There is no open ETBIS API for standard Service Providers (HS). Registration and bulk CSV uploads are submitted via e-Devlet/ETBIS. CSV files use dot (.) decimal separators and emit a header-only single line for empty periods.';
$_['text_30day_rule']               = 'Changes to KEP address, domain name, payment service providers, cargo providers, database hosting country, infrastructure, mobile apps, or company info must be reported to ETBIS via e-Devlet within 30 days.';
$_['text_qr_deprecated_title']      = 'ETBIS QR Code Program Discontinued';
$_['text_qr_deprecation_notice']    = 'The ETBIS QR code program ended in August/September 2025. This module does NOT generate QR codes; instead it scans templates, HTML modules, information pages, and settings for legacy ETBIS QR remnants to help you remove them.';
$_['text_empty_period_csv']         = 'No transactions found for the selected period. A valid header-only single-row CSV was generated per ETBIS rules.';
$_['text_refund_calculation_note']  = 'Cancelled orders are excluded. Fully refunded status orders deduct the full total; negative refund lines in oc_order_total, completed oc_return records, and optional partial refund overrides are also deducted automatically.';
$_['text_custom_template_title']    = 'Import Custom e-Devlet Empty CSV Header Template';
$_['text_custom_template_desc']     = 'Upload the latest empty .csv sample downloaded from e-Devlet ETBIS or paste its header line. Semicolon (;) or comma (,) delimiters are detected automatically and preserved on export.';
$_['text_scope_store']              = 'This Store Only';
$_['text_scope_global']             = 'All Stores (Global)';
$_['text_template_import_success']  = 'Custom e-Devlet CSV header template imported successfully.';
$_['text_template_reset_success']   = 'Template reset to built-in defaults.';

// 3-Step Quick Setup Wizard & Checklist
$_['tab_wizard']                    = '3-Step Quick Setup';
$_['wizard_step1_title']            = 'Step 1 — Your Business Model';
$_['wizard_step1_desc']             = 'Answer 3 simple questions without legal jargon; your recommended ETBIS role is selected automatically.';
$_['wizard_q_cross_border']         = 'Do you sell abroad (cross-border / e-export)?';
$_['wizard_q_other_sellers']        = 'Do other third-party sellers sell on your site (marketplace)?';
$_['wizard_q_infra_provider']       = 'Do you provide e-commerce infrastructure to other stores?';
$_['wizard_detected_role']          = 'Recommended ETBIS Role';
$_['wizard_step2_title']            = 'Step 2 — Business & Technical Details';
$_['wizard_step2_desc']             = 'Pre-filled from your existing OpenCart store settings. Review and complete missing fields in Store Profile & Settings.';
$_['wizard_btn_edit_profile']       = 'Edit & Save Details';
$_['wizard_step3_title']            = 'Step 3 — Compliance Checklist';
$_['wizard_step3_desc']             = 'Track your store readiness for ETBIS reporting at a glance.';
$_['checklist_identity']            = 'Company Identity Details';
$_['checklist_identity_ok']         = 'Tax ID (VKN/TCKN), KEP, and domain are configured.';
$_['checklist_identity_missing']    = 'Missing VKN/TCKN, KEP address, or store domain — complete in Step 2.';
$_['checklist_infra']               = 'Database Country & Infrastructure';
$_['checklist_providers']           = 'Payment & Cargo Providers';
$_['checklist_providers_ok']        = 'Active payment/shipping providers recorded.';
$_['checklist_providers_missing']   = 'Please review your payment or shipping providers.';
$_['checklist_alerts']              = '30-Day Change Alerts';
$_['checklist_alerts_ok']           = 'No pending change notifications.';
$_['checklist_alerts_pending']      = '%d pending change notification(s) require action.';
$_['checklist_snapshot']            = 'Initial Configuration Snapshot';
$_['checklist_snapshot_ok']         = '%d configuration snapshot(s) captured.';
$_['checklist_snapshot_missing']    = 'Not saved yet; click Save to capture initial snapshot.';

// Roles
$_['role_hs']                       = 'HS — Service Provider (Standard E-Commerce)';
$_['role_hs_export']                = 'HS Export — Cross-Border E-Export (Annual March 31 CSV)';
$_['role_ahs']                      = 'AHS — Intermediary / Marketplace (Monthly CSV)';
$_['role_infrastructure']           = 'Infrastructure — E-Commerce Infrastructure Provider (Monthly CSV)';

// Reports
$_['report_hs_export_annual']       = 'Annual Cross-Border E-Export Report (Country × Payment — March 31)';
$_['report_ahs_monthly']            = 'Monthly AHS Vendor Summary CSV';
$_['report_infrastructure_monthly'] = 'Monthly Infrastructure Provider CSV';

// Tabs
$_['tab_profile']                   = 'Store Profile & Settings';
$_['tab_alerts']                    = '30-Day Alerts';
$_['tab_reports']                   = 'Reports & CSV';
$_['tab_legacy_qr']                 = 'Legacy QR Scanner';
$_['tab_calendar']                  = 'Compliance Calendar';
$_['tab_updates']                   = 'Updates & Migrations';

// Entries
$_['entry_store_selector']          = 'Active Store (Multistore store_id)';
$_['entry_status']                  = 'Module Status';
$_['entry_role']                    = 'ETBIS Compliance Role';
$_['entry_company_title']           = 'Legal Company Title';
$_['entry_vkn_tckn']                = 'Tax ID (VKN / TCKN)';
$_['entry_mersis_no']               = 'MERSIS Number';
$_['entry_kep_address']             = 'KEP Address';
$_['entry_store_domain']            = 'Store Domain';
$_['entry_database_country']        = 'Database Hosting Country (ISO2)';
$_['entry_infrastructure_provider'] = 'Infrastructure Provider';
$_['entry_mobile_apps']             = 'Mobile Apps (iOS / Android)';
$_['entry_payment_providers']       = 'Payment Service Providers';
$_['entry_cargo_providers']         = 'Cargo / Logistics Providers';
$_['entry_warehouse_addresses']     = 'Warehouse / Fulfillment Addresses';
$_['entry_bank_accounts']           = 'Bank / Settlement Accounts';
$_['entry_included_order_statuses'] = 'Completed Order Statuses';
$_['entry_cancelled_order_statuses']= 'Cancelled Statuses';
$_['entry_refunded_order_statuses'] = 'Refunded Statuses';
$_['entry_exchange_rate_overrides'] = 'Manual Exchange Rate Overrides (to TRY)';
$_['entry_update_channel']          = 'Update Channel';
$_['entry_update_feed_url']         = 'Update Manifest URL (HTTPS)';
$_['entry_report_type']             = 'Report Type';
$_['entry_report_year']             = 'Year (E-Export)';
$_['entry_report_month']            = 'Period Month (YYYY-MM)';
$_['entry_template_id']             = 'Template';
$_['entry_template_scope']          = 'Scope';
$_['entry_template_file']           = 'Empty e-Devlet .csv File';
$_['entry_template_paste']          = 'or Paste Header Line';

// Help
$_['help_database_country']         = '2-letter ISO country code where your database is hosted (e.g. TR, DE, NL, US).';
$_['help_mobile_apps']              = 'Enter mobile app names or App Store / Google Play URLs (one per line) if applicable.';
$_['help_exchange_rate_overrides']  = 'One per line as CODE=RATE or CODE:YYYY-MM-DD=RATE in TRY (dot decimal separator).';

// Columns
$_['column_role']                   = 'Role';
$_['column_hash']                   = 'Snapshot Hash (SHA-256)';
$_['column_captured_at']            = 'Captured At';
$_['column_actor']                  = 'Actor';
$_['column_field']                  = 'Field';
$_['column_category']               = 'Category';
$_['column_old_value']              = 'Old Value';
$_['column_new_value']              = 'New Value';
$_['column_detected_at']            = 'Detected At';
$_['column_due_at']                 = 'Due Date (30d)';
$_['column_status']                 = 'Status';
$_['column_action']                 = 'Action';
$_['column_report_type']            = 'Report Type';
$_['column_period']                 = 'Period';
$_['column_filename']               = 'Filename';
$_['column_rows']                   = 'Rows';
$_['column_validation']             = 'Validation';
$_['column_created_at']             = 'Created At';
$_['column_title']                  = 'Obligation';
$_['column_description']            = 'Description';
$_['column_version']                = 'Version';
$_['column_executed_at']            = 'Executed At';

// Buttons
$_['button_save']                   = 'Save';
$_['button_cancel']                 = 'Cancel';
$_['button_acknowledge']            = 'Mark Notified';
$_['button_generate_csv']           = 'Generate & Validate CSV';
$_['button_import_template']        = 'Import Template';
$_['button_reset_template']         = 'Reset to Default';
$_['button_scan_legacy_qr']         = 'Scan Legacy ETBIS QR Remnants';
$_['button_check_update']           = 'Check for Updates';
$_['button_run_migrations']         = 'Run Pending Migrations';

// Errors
$_['error_permission']              = 'Warning: You do not have permission to modify the EBSIS ETBIS Compliance module!';
$_['error_archive_not_found']       = 'CSV archive not found for the selected store.';
$_['error_invalid_event']           = 'Invalid change alert ID.';
$_['error_update_feed_missing']     = 'Please configure an HTTPS update manifest URL first.';
$_['error_invalid_template']        = 'Invalid CSV template ID selected.';
$_['error_template_csv_only']       = 'Only .csv template files may be uploaded.';
$_['error_template_too_large']      = 'Uploaded template file exceeds the 512 KB limit.';
$_['error_template_empty']          = 'Please upload an empty e-Devlet .csv file or paste the header line.';
