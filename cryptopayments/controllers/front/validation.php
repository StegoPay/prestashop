<?php
/**
 * "Place order" with crypto: creates the order in "Awaiting crypto payment" and sends the customer to the checkout.
 *
 * @license AFL-3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CryptopaymentsValidationModuleFrontController extends ModuleFrontController
{
    /** @var Cryptopayments */
    public $module;

    public function postProcess()
    {
        $cart = $this->context->cart;
        if (!$cart || !$cart->id || $cart->id_customer == 0 || $cart->id_address_delivery == 0 || $cart->id_address_invoice == 0
            || !$this->module->isReady()) {
            Tools::redirect($this->context->link->getPageLink('order', true, null, ['step' => 1]));
        }
        // still offered? (the customer may have changed address or currency just before)
        $offered = false;
        foreach (Module::getPaymentModules() as $m) {
            if ($m['name'] === $this->module->name) {
                $offered = true;
            }
        }
        $customer = new Customer((int) $cart->id_customer);
        if (!$offered || !Validate::isLoadedObject($customer) || !$this->module->checkCurrency($cart)) {
            $this->errors[] = 'This payment method is not available.';
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
        }

        $currency = new Currency((int) $cart->id_currency);
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        try {
            $this->module->precheck(number_format($total, 2, '.', ''), (string) $currency->iso_code);
        } catch (\RuntimeException $e) {
            $this->errors[] = $e->getMessage();
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
        }

        $this->module->validateOrder((int) $cart->id, \StegoPay\PrestaShop\PrestaShopStore::awaitingState(),
            $total, $this->module->title(), null, [], (int) $currency->id, false, $customer->secure_key);
        $order = new Order((int) $this->module->currentOrder);
        try {
            Tools::redirect($this->module->checkoutUrl($order));
        } catch (\RuntimeException $e) {
            // the order exists: its confirmation page has a pay button to try again
            $this->errors[] = $e->getMessage();
            $this->redirectWithNotifications($this->module->confirmationUrl($order));
        }
    }
}
