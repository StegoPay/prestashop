<?php
/**
 * StegoPay's signed webhooks. Set this URL (shown in the module's settings) in the StegoPay dashboard.
 *
 * @license AFL-3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

use StegoPay\PrestaShop\Logic;

class CryptopaymentsWebhookModuleFrontController extends ModuleFrontController
{
    /** @var Cryptopayments */
    public $module;
    public $ajax = true;
    public $auth = false;

    public function postProcess()
    {
        $raw = (string) file_get_contents('php://input');
        $ts = isset($_SERVER['HTTP_X_STEGO_TIMESTAMP']) ? (string) $_SERVER['HTTP_X_STEGO_TIMESTAMP'] : null;
        $sig = isset($_SERVER['HTTP_X_STEGO_SIGNATURE']) ? (string) $_SERVER['HTTP_X_STEGO_SIGNATURE'] : null;
        $now = time();
        $s = Logic::webhookMode($this->module->options(), $raw, $ts, $sig, $now);
        if ($s === null) {
            list($code, $text) = [401, 'bad signature'];
        } else {
            list($code, $text) = Logic::webhook($raw, $ts, $sig, $s, $this->module->client($s), $this->module->store(), $now);
        }
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $text;
        exit;
    }
}
