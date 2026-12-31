<?php
/**
 * The pay button of an unpaid order (order confirmation page): back to its open checkout, or a new one.
 *
 * @license AFL-3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CryptopaymentsPayModuleFrontController extends ModuleFrontController
{
    /** @var Cryptopayments */
    public $module;

    public function postProcess()
    {
        $order = new Order((int) Tools::getValue('id_order'));
        $key = (string) Tools::getValue('key');
        if (!Validate::isLoadedObject($order) || $order->module !== $this->module->name || $key === ''
            || !hash_equals((string) $order->secure_key, $key)) {
            Tools::redirect($this->context->link->getPageLink('index', true));
        }
        try {
            Tools::redirect($this->module->checkoutUrl($order));
        } catch (\RuntimeException $e) {
            $this->errors[] = $e->getMessage();
            $this->redirectWithNotifications($this->module->confirmationUrl($order));
        }
    }
}
