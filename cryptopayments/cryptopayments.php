<?php
/**
 * Crypto payments through StegoPay. Customers see the title you set ("Cryptocurrency" by default) and are sent to
 * the hosted checkout; nothing they see at your shop names a payment company.
 *
 * @author    StegoPay
 * @license   AFL-3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/core/Money.php';
require_once __DIR__ . '/classes/core/Client.php';
require_once __DIR__ . '/classes/core/Store.php';
require_once __DIR__ . '/classes/core/Logic.php';
require_once __DIR__ . '/classes/PrestaShopStore.php';

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;
use StegoPay\PrestaShop\Client;
use StegoPay\PrestaShop\Logic;
use StegoPay\PrestaShop\Money;
use StegoPay\PrestaShop\PrestaShopStore;

class Cryptopayments extends PaymentModule
{
    /** Configuration key => Logic option name. */
    const FIELDS = [
        'STEGOPAY_LIVE_API_KEY' => 'live_api_key',
        'STEGOPAY_LIVE_WEBHOOK_SECRET' => 'live_webhook_secret',
        'STEGOPAY_TEST_MODE' => 'test_mode',
        'STEGOPAY_TEST_API_KEY' => 'test_api_key',
        'STEGOPAY_TEST_WEBHOOK_SECRET' => 'test_webhook_secret',
        'STEGOPAY_ACCEPT_LATE' => 'accept_late',
        'STEGOPAY_API_BASE' => 'api_base',
    ];
    const SECRETS = ['STEGOPAY_LIVE_API_KEY', 'STEGOPAY_LIVE_WEBHOOK_SECRET', 'STEGOPAY_TEST_API_KEY', 'STEGOPAY_TEST_WEBHOOK_SECRET'];

    public function __construct()
    {
        $this->name = 'cryptopayments';
        $this->tab = 'payments_gateways';
        $this->version = Logic::VERSION;
        $this->author = 'StegoPay';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.99.99'];
        $this->controllers = ['validation', 'pay', 'webhook'];
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->bootstrap = true;
        parent::__construct();

        $this->displayName = 'StegoPay crypto payments';
        $this->description = 'Take USDT, USDC, Bitcoin and other coins through StegoPay. The money goes to wallets whose keys are on your own server.';
        $this->confirmUninstall = 'Remove crypto payments? Orders keep their payments and notes.';
    }

    // ------------------------------------------------------------------ install

    public function install()
    {
        if (!parent::install() || !$this->registerHook('paymentOptions') || !$this->registerHook('displayPaymentReturn')) {
            return false;
        }
        foreach (PrestaShopStore::schema() as $sql) {
            if (!Db::getInstance()->execute($sql)) {
                return false;
            }
        }
        Configuration::updateValue('STEGOPAY_TITLE', 'Cryptocurrency');
        Configuration::updateValue('STEGOPAY_DESCRIPTION', 'Pay with USDT, USDC, Bitcoin and other coins.');
        Configuration::updateValue('STEGOPAY_TEST_MODE', '0');
        Configuration::updateValue('STEGOPAY_ACCEPT_LATE', '1');
        Configuration::updateValue('STEGOPAY_POWERED_BY', '1');
        return $this->addState('STEGOPAY_OS_AWAITING', 'Awaiting crypto payment', '#4169E1')
            && $this->addState('STEGOPAY_OS_REVIEW', 'Crypto payment: check needed', '#FF8C00');
    }

    /** Keeps the order states and tables: past orders still point at them. */
    public function uninstall()
    {
        foreach (array_merge(array_keys(self::FIELDS), ['STEGOPAY_TITLE', 'STEGOPAY_DESCRIPTION', 'STEGOPAY_POWERED_BY']) as $k) {
            Configuration::deleteByName($k);
        }
        return parent::uninstall();
    }

    private function addState(string $key, string $name, string $color): bool
    {
        $id = (int) Configuration::getGlobalValue($key);
        $existing = $id ? new OrderState($id) : null;
        if ($existing && Validate::isLoadedObject($existing) && !$existing->deleted) {
            return true;
        }
        $s = new OrderState();
        $s->name = [];
        foreach (Language::getLanguages(false) as $l) {
            $s->name[(int) $l['id_lang']] = $name;
        }
        $s->module_name = $this->name;
        $s->color = $color;
        $s->send_email = false;
        $s->logable = false;
        $s->paid = false;
        $s->invoice = false;
        $s->shipped = false;
        $s->delivery = false;
        $s->hidden = false;
        $s->unremovable = true;
        if (!$s->add()) {
            return false;
        }
        return Configuration::updateGlobalValue($key, (int) $s->id);
    }

    // ------------------------------------------------------------------ settings

    /** The Logic options from the shop's configuration. */
    public function options(): array
    {
        return PrestaShopStore::options(self::FIELDS, function ($k) {
            return Configuration::get($k);
        });
    }

    public function activeSettings(): array
    {
        return Logic::settings($this->options());
    }

    public function title(): string
    {
        return (string) (Configuration::get('STEGOPAY_TITLE') ?: 'Cryptocurrency');
    }

    public function store(): PrestaShopStore
    {
        return new PrestaShopStore($this->name, $this->title());
    }

    public function client(array $s): Client
    {
        return new Client($s['api'], $s['key']);
    }

    public function isReady(): bool
    {
        $s = $this->activeSettings();
        return $this->active && $s['key'] !== '' && $s['secret'] !== '';
    }

    /** Back to the order confirmation page, where an unpaid order shows its pay button. */
    public function confirmationUrl(Order $order): string
    {
        return $this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => (int) $order->id_cart, 'id_module' => (int) $this->id, 'id_order' => (int) $order->id, 'key' => $order->secure_key,
        ]);
    }

    public function payUrl(Order $order): string
    {
        return $this->context->link->getModuleLink($this->name, 'pay', ['id_order' => (int) $order->id, 'key' => $order->secure_key], true);
    }

    /** Starts (or reuses) the order's checkout. Throws \RuntimeException with a customer-safe message. */
    public function checkoutUrl(Order $order): string
    {
        $s = $this->activeSettings();
        return Logic::startPayment((int) $order->id, ['success' => $this->confirmationUrl($order), 'cancel' => $this->confirmationUrl($order)],
            $s, $this->client($s), $this->store(), time());
    }

    public function getContent()
    {
        $out = '';
        if (Tools::isSubmit('submitCryptopayments')) {
            foreach (array_keys(self::FIELDS) as $k) {
                if ($k === 'STEGOPAY_API_BASE') {
                    continue;
                }
                $v = trim((string) Tools::getValue($k));
                if (in_array($k, self::SECRETS, true) && $v === '') {
                    continue;   // password boxes come back empty: keep what's saved
                }
                Configuration::updateValue($k, $v);
            }
            $title = trim((string) Tools::getValue('STEGOPAY_TITLE'));
            Configuration::updateValue('STEGOPAY_TITLE', $title !== '' ? $title : 'Cryptocurrency');
            Configuration::updateValue('STEGOPAY_DESCRIPTION', trim((string) Tools::getValue('STEGOPAY_DESCRIPTION')));
            Configuration::updateValue('STEGOPAY_POWERED_BY', (int) Tools::getValue('STEGOPAY_POWERED_BY') ? '1' : '0');
            $out .= $this->displayConfirmation('Settings saved.');
        }
        return $out . $this->renderForm();
    }

    private function renderForm(): string
    {
        $hook = $this->context->link->getModuleLink($this->name, 'webhook', [], true);
        $saved = function ($k) {
            return Configuration::get($k) ? ' (saved; leave empty to keep it)' : '';
        };
        $switch = function ($name, $label, $desc) {
            return ['type' => 'switch', 'name' => $name, 'label' => $label, 'desc' => $desc, 'is_bool' => true,
                    'values' => [['id' => $name . '_on', 'value' => 1, 'label' => 'Yes'], ['id' => $name . '_off', 'value' => 0, 'label' => 'No']]];
        };
        $form = ['form' => [
            'legend' => ['title' => 'Crypto payments (StegoPay)', 'icon' => 'icon-cogs'],
            'description' => 'Webhook URL for the StegoPay dashboard (live and test): ' . $hook
                . ' — Prices are charged in US dollars: other shop currencies are converted with the European Central Bank\'s daily rate (frankfurter.dev), cached for an hour. Refunds are not automatic: send them from your own wallet.',
            'input' => [
                ['type' => 'text', 'name' => 'STEGOPAY_TITLE', 'label' => 'Title', 'desc' => 'What customers see at checkout.'],
                ['type' => 'textarea', 'name' => 'STEGOPAY_DESCRIPTION', 'label' => 'Description'],
                ['type' => 'password', 'name' => 'STEGOPAY_LIVE_API_KEY', 'label' => 'Live API key', 'desc' => 'Starts with stego_live_.' . $saved('STEGOPAY_LIVE_API_KEY')],
                ['type' => 'password', 'name' => 'STEGOPAY_LIVE_WEBHOOK_SECRET', 'label' => 'Live webhook secret', 'desc' => 'Set the webhook URL above in the dashboard and paste its secret.' . $saved('STEGOPAY_LIVE_WEBHOOK_SECRET')],
                $switch('STEGOPAY_TEST_MODE', 'Test mode', 'Use the test keys (no real coins).'),
                ['type' => 'password', 'name' => 'STEGOPAY_TEST_API_KEY', 'label' => 'Test API key', 'desc' => 'Starts with stego_test_.' . $saved('STEGOPAY_TEST_API_KEY')],
                ['type' => 'password', 'name' => 'STEGOPAY_TEST_WEBHOOK_SECRET', 'label' => 'Test webhook secret', 'desc' => 'Same webhook URL.' . $saved('STEGOPAY_TEST_WEBHOOK_SECRET')],
                $switch('STEGOPAY_ACCEPT_LATE', 'Late payments', 'Mark orders paid when paid in full after the 30-minute price window. Off: such orders wait in "Crypto payment: check needed".'),
                $switch('STEGOPAY_POWERED_BY', 'Powered by', 'Show a small "Powered by StegoPay" line under the payment option at checkout.'),
            ],
            'submit' => ['title' => 'Save'],
        ]];
        $h = new HelperForm();
        $h->module = $this;
        $h->name_controller = $this->name;
        $h->token = Tools::getAdminTokenLite('AdminModules');
        $h->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $h->submit_action = 'submitCryptopayments';
        $h->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $h->fields_value = [
            'STEGOPAY_TITLE' => $this->title(),
            'STEGOPAY_DESCRIPTION' => (string) Configuration::get('STEGOPAY_DESCRIPTION'),
            'STEGOPAY_TEST_MODE' => (int) Configuration::get('STEGOPAY_TEST_MODE'),
            'STEGOPAY_ACCEPT_LATE' => (int) Configuration::get('STEGOPAY_ACCEPT_LATE'),
            'STEGOPAY_POWERED_BY' => PrestaShopStore::poweredBySwitch(Configuration::get('STEGOPAY_POWERED_BY')),
        ];
        foreach (self::SECRETS as $k) {
            $h->fields_value[$k] = '';
        }
        return $h->generateForm([$form]);
    }

    // ------------------------------------------------------------------ hooks

    public function hookPaymentOptions($params)
    {
        if (!$this->isReady() || empty($params['cart']) || !$this->checkCurrency($params['cart'])) {
            return [];
        }
        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($this->title())
            ->setAction($this->context->link->getModuleLink($this->name, 'validation', [], true));
        $desc = (string) Configuration::get('STEGOPAY_DESCRIPTION');
        $info = ($desc !== '' ? '<p>' . htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') . '</p>' : '')
            . Logic::poweredBy($this->activeSettings());   // the small "Powered by StegoPay" line (fixed HTML), or ''
        if ($info !== '') {
            $option->setAdditionalInformation($info);
        }
        return [$option];
    }

    public function hookDisplayPaymentReturn($params)
    {
        $order = $params['order'] ?? null;
        if (!$this->active || !$order instanceof Order || $order->module !== $this->name) {
            return '';
        }
        $waiting = in_array((int) $order->current_state, [PrestaShopStore::awaitingState(), PrestaShopStore::reviewState()], true);
        $this->context->smarty->assign([
            'cp_waiting' => $waiting,
            'cp_paid' => (bool) (new OrderState((int) $order->current_state))->paid,
            'cp_pay_url' => $this->payUrl($order),
            'cp_reference' => $order->reference,
        ]);
        return $this->fetch('module:cryptopayments/views/templates/hook/payment_return.tpl');
    }

    public function checkCurrency($cart): bool
    {
        $mine = $this->getCurrency((int) $cart->id_currency);
        if (is_array($mine)) {
            foreach ($mine as $c) {
                if ((int) $c['id_currency'] === (int) $cart->id_currency) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Pre-checks before an order is created: set up, convertible to US dollars, not too small. */
    public function precheck(string $total, string $currency): void
    {
        $s = $this->activeSettings();
        if ($s['key'] === '' || $s['secret'] === '') {
            throw new \RuntimeException('This payment method is not set up yet. Please choose another one.');
        }
        $usd = Logic::toUsd(Money::norm($total), $currency, $this->store());
        if (Money::cmp($usd, Logic::MIN_USD) < 0) {
            throw new \RuntimeException('This amount is too small to pay in crypto.');
        }
    }
}
