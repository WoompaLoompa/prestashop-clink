<?php
/**
 * PrestaShop CLINK Payment Module
 *
 * Accept Bitcoin Lightning payments via the CLINK protocol (clinkme.dev).
 *
 * @author      WoompaLoompa
 * @copyright   2026 WoompaLoompa
 * @license     AFL-3.0 (https://opensource.org/licenses/AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/PrestaShopCLINKHelper.php';
require_once dirname(__FILE__) . '/classes/ClinkSubscription.php';

class Prestashop_Clink extends PaymentModule
{
    const CONFIG_KEYS = [
        'CLINK_ENABLED',
        'CLINK_NOFFER',
        'CLINK_TITLE',
        'CLINK_DESCRIPTION',
        'CLINK_CURRENCY_DISPLAY',
        'CLINK_FIXED_BTC_RATE',
        'CLINK_INVOICE_TIMEOUT',
        'CLINK_POLL_INTERVAL',
    ];

    public function __construct()
    {
        $this->name = 'prestashop_clink';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.0';
        $this->author = 'WoompaLoompa';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => _PS_VERSION_];
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Bitcoin Lightning (via CLINK)');
        $this->description = $this->l('Accept Bitcoin Lightning payments via the CLINK protocol (clinkme.dev). Customers pay with ShockWallet, ZEUS, Amethyst, or any CLINK-compatible wallet.');
        $this->confirm_uninstall = $this->l('Are you sure you want to uninstall this module?');

        if (!Configuration::get('CLINK_TITLE')) {
            $this->warning = $this->l('No CLINK offer string configured.');
        }
    }

    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        if (!$this->registerHook('paymentOptions') || !$this->registerHook('paymentReturn')) {
            return false;
        }

        $defaults = [
            'CLINK_ENABLED' => '0',
            'CLINK_NOFFER' => '',
            'CLINK_TITLE' => 'Bitcoin Lightning (via CLINK)',
            'CLINK_DESCRIPTION' => 'Pay with your Lightning wallet via the CLINK protocol.',
            'CLINK_CURRENCY_DISPLAY' => 'sats',
            'CLINK_FIXED_BTC_RATE' => '',
            'CLINK_INVOICE_TIMEOUT' => '600',
            'CLINK_POLL_INTERVAL' => '5000',
        ];

        foreach ($defaults as $key => $value) {
            if (!Configuration::get($key)) {
                Configuration::updateValue($key, $value);
            }
        }

        // Create subscription table
        if (!$this->installDb()) {
            return false;
        }

        return true;
    }

    /**
     * Install database tables for CLINK subscriptions.
     */
    private function installDb()
    {
        $sql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'clink_subscription` (
            `id_clink_subscription` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_order` INT(11) UNSIGNED NOT NULL,
            `id_customer` INT(11) UNSIGNED NOT NULL,
            `id_product` INT(11) UNSIGNED NOT NULL,
            `ndebit` VARCHAR(512) NOT NULL,
            `amount_sats` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `amount_fiat` DECIMAL(20,6) NOT NULL DEFAULT 0,
            `currency` VARCHAR(3) NOT NULL,
            `interval_type` VARCHAR(20) NOT NULL DEFAULT \'month\',
            `interval_count` INT(11) UNSIGNED NOT NULL DEFAULT 1,
            `next_billing_date` DATETIME NOT NULL,
            `last_billing_date` DATETIME DEFAULT NULL,
            `status` TINYINT(1) NOT NULL DEFAULT 1,
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            PRIMARY KEY (`id_clink_subscription`),
            KEY `id_order` (`id_order`),
            KEY `id_customer` (`id_customer`),
            KEY `next_billing_date` (`next_billing_date`),
            KEY `status` (`status`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

        return Db::getInstance()->execute($sql);
    }

    public function uninstall()
    {
        // Drop subscription table
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'clink_subscription`');

        foreach (self::CONFIG_KEYS as $key) {
            Configuration::deleteByName($key);
        }

        return parent::uninstall();
    }

    /**
     * Admin configuration page.
     */
    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submit' . $this->name)) {
            $noffer = Tools::getValue('CLINK_NOFFER');

            if (!empty($noffer) && !PrestaShopCLINKHelper::validateNoffer($noffer)) {
                $output .= $this->displayError($this->l('Invalid CLINK offer string. It must start with "noffer1" and be at least 60 characters.'));
            } else {
                $fields = [
                    'CLINK_ENABLED',
                    'CLINK_NOFFER',
                    'CLINK_TITLE',
                    'CLINK_DESCRIPTION',
                    'CLINK_CURRENCY_DISPLAY',
                    'CLINK_FIXED_BTC_RATE',
                    'CLINK_INVOICE_TIMEOUT',
                    'CLINK_POLL_INTERVAL',
                ];

                foreach ($fields as $field) {
                    $value = Tools::getValue($field);
                    if ($field === 'CLINK_INVOICE_TIMEOUT' || $field === 'CLINK_POLL_INTERVAL') {
                        $value = (int) $value;
                    }
                    Configuration::updateValue($field, $value);
                }

                $output .= $this->displayConfirmation($this->l('Settings updated.'));
            }
        }

        return $output . $this->displayForm();
    }

    /**
     * Build admin configuration form.
     */
    private function displayForm()
    {
        $fields_form = [
            'form' => [
                'legend' => [
                    'title' => $this->l('CLINK Payment Settings'),
                    'icon' => 'icon-gear',
                ],
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Enable/Disable'),
                        'name' => 'CLINK_ENABLED',
                        'values' => [
                            ['id' => 'enabled_on', 'value' => 1, 'label' => $this->l('Enabled')],
                            ['id' => 'enabled_off', 'value' => 0, 'label' => $this->l('Disabled')],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('CLINK Offer String (noffer)'),
                        'name' => 'CLINK_NOFFER',
                        'desc' => $this->l('Your noffer1... string from ShockWallet, Lightning.Pub, or any CLINK-compatible wallet.'),
                        'placeholder' => 'noffer1...',
                        'required' => true,
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Title'),
                        'name' => 'CLINK_TITLE',
                        'desc' => $this->l('Payment method title shown at checkout.'),
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Description'),
                        'name' => 'CLINK_DESCRIPTION',
                        'desc' => $this->l('Payment method description shown at checkout.'),
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Display Amount As'),
                        'name' => 'CLINK_CURRENCY_DISPLAY',
                        'desc' => $this->l('How prices appear on the frontend.'),
                        'options' => [
                            'query' => [
                                ['id' => 'sats', 'name' => 'Satoshis (e.g. 10,000 sats)'],
                                ['id' => 'btc', 'name' => 'BTC (e.g. 0.0001 BTC)'],
                                ['id' => 'bip0177', 'name' => '₿ (bip-0177, e.g. ₿ 0.0001)'],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Fixed BTC Rate (optional)'),
                        'name' => 'CLINK_FIXED_BTC_RATE',
                        'desc' => $this->l('Fixed BTC price in your store currency. Leave empty for live CoinGecko rate.'),
                        'placeholder' => $this->l('Live rate'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Invoice Timeout (seconds)'),
                        'name' => 'CLINK_INVOICE_TIMEOUT',
                        'desc' => $this->l('How long the customer has to pay before the invoice expires.'),
                        'cast' => 'intval',
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Poll Interval (ms)'),
                        'name' => 'CLINK_POLL_INTERVAL',
                        'desc' => $this->l('How often to check for payment confirmation (milliseconds).'),
                        'cast' => 'intval',
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                    'class' => 'btn btn-default pull-right',
                ],
            ],
        ];

        $default_lang = (int) Configuration::get('PS_LANG_DEFAULT');

        $helper = new HelperForm();
        $helper->submit_action = 'submit' . $this->name;
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->fields_value = [];

        foreach (self::CONFIG_KEYS as $key) {
            $helper->fields_value[$key] = Tools::getValue($key, Configuration::get($key));
        }

        return $helper->generateForm([$fields_form]);
    }

    /**
     * Hook: Register CLINK as a payment option.
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return false;
        }

        if (!Configuration::get('CLINK_ENABLED')) {
            return false;
        }

        $noffer = Configuration::get('CLINK_NOFFER');
        if (empty($noffer) || !PrestaShopCLINKHelper::validateNoffer($noffer)) {
            return false;
        }

        $this->context->controller->addJS($this->_path . 'assets/js/clink-checkout.min.js');
        $this->context->controller->addCSS($this->_path . 'views/css/clink-checkout.css');

        $option = new PaymentOption();
        $option->setModuleName($this->name);
        $option->setCallToActionText($this->l('Bitcoin Lightning (via CLINK)'));
        $option->setAction($this->context->link->getModuleLink($this->name, 'payment', [], true));
        $option->setAdditionalInformation(
            $this->context->smarty->fetch('module:prestashop_clink/views/templates/front/payment_form.tpl')
        );
        $option->setLogo(Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . '/views/img/lightning-icon.svg'));

        return [$option];
    }

    /**
     * Hook: Display order confirmation after CLINK payment.
     */
    public function hookPaymentReturn($params)
    {
        if (!$this->active) {
            return;
        }

        $order = $params['objOrder'];

        if ($order->payment_method !== $this->displayName) {
            return;
        }

        $this->context->smarty->assign([
            'clink_order_id' => $order->id,
            'clink_status' => $order->getCurrentState(),
        ]);

        return $this->fetch('module:prestashop_clink/views/templates/front/confirmation.tpl');
    }
}
