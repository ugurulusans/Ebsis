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
$_['text_core_missing_title']       = 'ebsis-core Library Not Found';
$_['text_regulatory_notice_title']  = 'ETBIS Regulatory Notice';
$_['text_regulatory_notice_body']   = 'There is no open ETBIS API for standard Service Providers (HS). Registration and bulk CSV uploads are submitted via e-Devlet/ETBIS. CSV files use dot (.) decimal separators and emit a header-only single line for empty periods.';
$_['text_30day_rule']               = 'Changes to KEP address, domain name, payment service providers, cargo providers, warehouses, or company info must be reported to ETBIS via e-Devlet within 30 days.';
$_['text_qr_deprecated_title']      = 'ETBIS QR Code Program Discontinued';
$_['text_qr_deprecation_notice']    = 'The ETBIS QR code program ended in August/September 2025. This module does NOT generate QR codes; instead it scans templates, HTML modules, information pages, and settings for legacy ETBIS QR remnants to help you remove them.';
$_['text_empty_period_csv']         = 'No transactions found for the selected period. A valid header-only single-row CSV was generated per ETBIS rules.';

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
$_['entry_payment_providers']       = 'Payment Service Providers';
$_['entry_cargo_providers']         = 'Cargo / Logistics Providers';
$_['entry_warehouse_addresses']     = 'Warehouse / Fulfillment Addresses';
$_['entry_bank_accounts']           = 'Bank / Settlement Accounts';
$_['entry_included_order_statuses'] = 'Included Order Statuses';
$_['entry_exchange_rate_overrides'] = 'Manual Exchange Rate Overrides (to TRY)';
$_['entry_update_channel']          = 'Update Channel';
$_['entry_update_feed_url']         = 'Update Manifest URL (HTTPS)';
$_['entry_report_type']             = 'Report Type';
$_['entry_report_year']             = 'Year (E-Export)';
$_['entry_report_month']            = 'Period Month (YYYY-MM)';

// Help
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
$_['button_scan_legacy_qr']         = 'Scan Legacy ETBIS QR Remnants';
$_['button_check_update']           = 'Check for Updates';
$_['button_run_migrations']         = 'Run Pending Migrations';

// Errors
$_['error_permission']              = 'Warning: You do not have permission to modify the EBSIS ETBIS Compliance module!';
$_['error_archive_not_found']       = 'CSV archive not found for the selected store.';
$_['error_invalid_event']           = 'Invalid change alert ID.';
$_['error_update_feed_missing']     = 'Please configure an HTTPS update manifest URL first.';
