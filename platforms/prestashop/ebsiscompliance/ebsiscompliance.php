<?php
/**
 * EBSİS ETBİS Compliance module for PrestaShop 8.x and 9.x.
 *
 * No public ETBİS API is called. Bulk notifications are CSV files for e-Devlet.
 * The ETBİS QR programme ended in August/September 2025; this module scans remnants only.
 */
declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/autoload.php';

use Ebsis\PrestaShop\Service\ComplianceManager;
use Ebsis\PrestaShop\Support\CoreLoader;
use Ebsis\PrestaShop\Support\ShopIdentity;
use Ebsis\PrestaShop\Support\ShopKey;

class Ebsiscompliance extends Module
{
    public function __construct()
    {
        $this->name = 'ebsiscompliance';
        $this->tab = 'administration';
        $this->version = '0.1.0';
        $this->author = 'EBSİS';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = [
            'min' => '8.0.0',
            'max' => '9.99.99',
        ];

        parent::__construct();

        $this->displayName = $this->l('EBSİS ETBİS Compliance');
        $this->description = $this->l('ETBİS CSV reporting, 30-day change alerts, and legacy QR cleanup for PrestaShop 8.x/9.x.');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall EBSİS ETBİS Compliance?');

        CoreLoader::boot();
    }

    public function install(): bool
    {
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        if (!parent::install()) {
            return false;
        }

        $hooks = [
            'actionObjectOrderUpdateAfter',
            'actionAdminControllerSetMedia',
            'displayBackOfficeHeader',
            'actionCarrierUpdate',
            'actionObjectShopUpdateAfter',
            'actionModuleInstallAfter',
            'actionModuleUninstallAfter',
        ];
        foreach ($hooks as $hook) {
            if (!$this->registerHook($hook)) {
                return false;
            }
        }

        if (!$this->installSql() || !$this->installTab() || !$this->installDefaults()) {
            return false;
        }

        return true;
    }

    public function uninstall(): bool
    {
        $this->uninstallTab();
        $this->uninstallSql();
        $this->uninstallDefaults();

        return parent::uninstall();
    }

    public function getContent(): string
    {
        $output = '';

        if (!CoreLoader::isAvailable()) {
            return $this->displayError(CoreLoader::missingPackageMessage());
        }

        if (Tools::isSubmit('submitEbsisCompliance')) {
            $output .= $this->processConfiguration();
        }

        $dashboardUrl = $this->context->link->getAdminLink('AdminEbsisCompliance');
        $output .= $this->renderForm();
        $output .= '<div class="panel"><p><a class="btn btn-primary" href="' . htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') . '">'
            . $this->l('Open ETBİS dashboard') . '</a></p>'
            . '<p>' . $this->l('There is no public ETBİS API. Export CSV files and upload them on e-Devlet.') . '</p>'
            . '<p>' . $this->l('The ETBİS QR programme ended in 2025. Use the dashboard scanner to find leftover QR remnants.') . '</p>'
            . '</div>';

        return $output;
    }

    public function hookActionAdminControllerSetMedia(): void
    {
        if (!isset($this->context->controller)) {
            return;
        }

        $controller = (string) Tools::getValue('controller');
        if ($controller !== 'AdminEbsisCompliance' && $controller !== 'AdminModules') {
            return;
        }

        $this->context->controller->addCSS($this->_path . 'views/css/admin.css');
        $this->context->controller->addJS($this->_path . 'views/js/admin.js');
    }

    public function hookDisplayBackOfficeHeader(): string
    {
        if (!CoreLoader::isAvailable()) {
            return '';
        }

        try {
            $manager = ComplianceManager::createDefault();
            $alerts = [];
            foreach ($manager->contextStoreKeys() as $storeKey) {
                $rows = Db::getInstance()->executeS(
                    'SELECT `store_key`, `field_name`, `deadline_at` FROM `' . _DB_PREFIX_ . 'ebsis_change_event`
                     WHERE `store_key` = \'' . pSQL($storeKey) . '\' AND `acknowledged` = 0
                     ORDER BY `deadline_at` ASC'
                );
                if (is_array($rows)) {
                    $alerts = array_merge($alerts, $rows);
                }
            }
            if ($alerts === []) {
                return '';
            }
            $this->context->smarty->assign([
                'ebsis_alerts' => $alerts,
                'ebsis_dashboard_url' => $this->context->link->getAdminLink('AdminEbsisCompliance'),
            ]);

            return $this->display(__FILE__, 'views/templates/hook/warning.tpl');
        } catch (Throwable $e) {
            return '';
        }
    }

    public function hookActionObjectOrderUpdateAfter(array $params): void
    {
        $this->safeDetectChanges();
    }

    public function hookActionCarrierUpdate(array $params): void
    {
        $this->safeDetectChanges();
    }

    public function hookActionObjectShopUpdateAfter(array $params): void
    {
        $this->safeDetectChanges();
    }

    public function hookActionModuleInstallAfter(array $params): void
    {
        $this->safeDetectChanges();
    }

    public function hookActionModuleUninstallAfter(array $params): void
    {
        $this->safeDetectChanges();
    }

    private function processConfiguration(): string
    {
        $role = (string) Tools::getValue('EBSIS_ROLE', 'hs');
        if (!in_array($role, ComplianceManager::ROLES, true)) {
            $role = 'hs';
        }

        $values = [
            'EBSIS_ROLE' => $role,
            'EBSIS_KEP' => (string) Tools::getValue('EBSIS_KEP', ''),
            'EBSIS_VKN_TCKN' => (string) Tools::getValue('EBSIS_VKN_TCKN', ''),
            'EBSIS_MERSIS' => (string) Tools::getValue('EBSIS_MERSIS', ''),
            'EBSIS_UPDATE_FEED_URL' => (string) Tools::getValue('EBSIS_UPDATE_FEED_URL', ''),
            'EBSIS_INFRASTRUCTURE_PROVIDER' => (string) Tools::getValue('EBSIS_INFRASTRUCTURE_PROVIDER', ''),
            'EBSIS_DATABASE_COUNTRY' => strtoupper(substr(trim((string) Tools::getValue('EBSIS_DATABASE_COUNTRY', '')), 0, 2)),
        ];

        $shopIds = ShopKey::shopIdsInContext();
        if ($shopIds === []) {
            $shopIds = [(int) $this->context->shop->id];
        }

        foreach ($shopIds as $shopId) {
            $scope = ShopKey::scopeFromShopId($shopId);
            foreach ($values as $key => $value) {
                Configuration::updateValue($key, $value, false, $scope['id_shop_group'], $scope['id_shop']);
            }
        }

        $this->safeDetectChanges();

        return $this->displayConfirmation($this->l('Settings saved. Change detection ran for the current multistore context.'));
    }

    private function renderForm(): string
    {
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitEbsisCompliance';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value' => [
                'EBSIS_ROLE' => Configuration::get('EBSIS_ROLE') ?: 'hs',
                'EBSIS_KEP' => Configuration::get('EBSIS_KEP') ?: '',
                'EBSIS_VKN_TCKN' => Configuration::get('EBSIS_VKN_TCKN') ?: '',
                'EBSIS_MERSIS' => Configuration::get('EBSIS_MERSIS') ?: '',
                'EBSIS_UPDATE_FEED_URL' => Configuration::get('EBSIS_UPDATE_FEED_URL') ?: '',
                'EBSIS_INFRASTRUCTURE_PROVIDER' => Configuration::get('EBSIS_INFRASTRUCTURE_PROVIDER') ?: '',
                'EBSIS_DATABASE_COUNTRY' => Configuration::get('EBSIS_DATABASE_COUNTRY') ?: ShopIdentity::countryIso((int) $this->context->shop->id),
            ],
        ];

        $identity = ShopIdentity::forShop((int) $this->context->shop->id);

        $fieldsForm = [
            'form' => [
                'legend' => [
                    'title' => $this->l('ETBİS settings') . ' (' . ShopKey::contextLabel() . ')',
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('ETBİS role'),
                        'name' => 'EBSIS_ROLE',
                        'options' => [
                            'query' => [
                                ['id' => 'hs', 'name' => $this->l('Service provider (HS)')],
                                ['id' => 'hs_export', 'name' => $this->l('Cross-border HS (annual, 31 March)')],
                                ['id' => 'ahs', 'name' => $this->l('Intermediary service provider (AHS, monthly CSV)')],
                                ['id' => 'infrastructure', 'name' => $this->l('Infrastructure provider (monthly CSV)')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    ['type' => 'text', 'label' => $this->l('KEP address'), 'name' => 'EBSIS_KEP'],
                    ['type' => 'text', 'label' => $this->l('VKN / TCKN'), 'name' => 'EBSIS_VKN_TCKN'],
                    ['type' => 'text', 'label' => $this->l('MERSIS'), 'name' => 'EBSIS_MERSIS'],
                    ['type' => 'text', 'label' => $this->l('Infrastructure provider'), 'name' => 'EBSIS_INFRASTRUCTURE_PROVIDER'],
                    [
                        'type' => 'text',
                        'label' => $this->l('Database country'),
                        'name' => 'EBSIS_DATABASE_COUNTRY',
                        'desc' => $this->l('ISO 2-letter country from the shop default country. Prefills the ETBİS snapshot.'),
                    ],
                    [
                        'type' => 'html',
                        'name' => 'EBSIS_SHOP_PREFILL',
                        'html_content' => '<p class="help-block">'
                            . $this->l('Shop name') . ': ' . htmlspecialchars($identity['shop_name'], ENT_QUOTES, 'UTF-8') . '<br>'
                            . $this->l('Domain') . ': ' . htmlspecialchars($identity['domain'], ENT_QUOTES, 'UTF-8') . '<br>'
                            . $this->l('Shop email') . ': ' . htmlspecialchars($identity['shop_email'], ENT_QUOTES, 'UTF-8') . '<br>'
                            . $this->l('Shop details') . ': ' . htmlspecialchars($identity['shop_details'], ENT_QUOTES, 'UTF-8')
                            . '</p>',
                    ],
                    ['type' => 'text', 'label' => $this->l('Update feed URL'), 'name' => 'EBSIS_UPDATE_FEED_URL'],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];

        return $helper->generateForm([$fieldsForm]);
    }

    private function installSql(): bool
    {
        return (bool) include __DIR__ . '/sql/install.php';
    }

    private function uninstallSql(): bool
    {
        return (bool) include __DIR__ . '/sql/uninstall.php';
    }

    private function installTab(): bool
    {
        $tab = new Tab();
        $tab->active = 1;
        $tab->class_name = 'AdminEbsisCompliance';
        $tab->name = [];
        foreach (Language::getLanguages(true) as $lang) {
            $tab->name[(int) $lang['id_lang']] = 'EBSİS ETBİS';
        }
        $tab->id_parent = (int) Tab::getIdFromClassName('IMPROVE');
        if ($tab->id_parent <= 0) {
            $tab->id_parent = (int) Tab::getIdFromClassName('AdminParentModulesSf');
        }
        $tab->module = $this->name;

        return (bool) $tab->add();
    }

    private function uninstallTab(): void
    {
        $idTab = (int) Tab::getIdFromClassName('AdminEbsisCompliance');
        if ($idTab > 0) {
            $tab = new Tab($idTab);
            $tab->delete();
        }
    }

    private function installDefaults(): bool
    {
        $defaults = [
            'EBSIS_ROLE' => 'hs',
            'EBSIS_KEP' => '',
            'EBSIS_VKN_TCKN' => '',
            'EBSIS_MERSIS' => '',
            'EBSIS_UPDATE_FEED_URL' => 'https://releases.ebsis.org/prestashop/manifest.json',
            'EBSIS_INFRASTRUCTURE_PROVIDER' => '',
            'EBSIS_DATABASE_COUNTRY' => '',
            'EBSIS_SCHEMA_VERSION' => '0.1.0',
        ];

        $shops = Shop::getShops(false);
        if (!is_array($shops) || $shops === []) {
            foreach ($defaults as $key => $value) {
                Configuration::updateValue($key, $value);
            }
            ShopIdentity::prefillDatabaseCountry((int) $this->context->shop->id);

            return true;
        }

        foreach ($shops as $shop) {
            $shopId = (int) $shop['id_shop'];
            $groupId = (int) $shop['id_shop_group'];
            foreach ($defaults as $key => $value) {
                Configuration::updateValue($key, $value, false, $groupId, $shopId);
            }
            ShopIdentity::prefillDatabaseCountry($shopId);
        }

        return true;
    }

    private function uninstallDefaults(): void
    {
        $keys = [
            'EBSIS_ROLE',
            'EBSIS_KEP',
            'EBSIS_VKN_TCKN',
            'EBSIS_MERSIS',
            'EBSIS_UPDATE_FEED_URL',
            'EBSIS_INFRASTRUCTURE_PROVIDER',
            'EBSIS_DATABASE_COUNTRY',
            'EBSIS_SCHEMA_VERSION',
        ];
        foreach ($keys as $key) {
            Configuration::deleteByName($key);
        }
    }

    private function safeDetectChanges(): void
    {
        if (!CoreLoader::isAvailable()) {
            return;
        }

        try {
            ComplianceManager::createDefault()->detectChanges();
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('EBSİS change detection failed: ' . $e->getMessage(), 2);
        }
    }
}
