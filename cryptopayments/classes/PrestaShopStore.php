<?php
/**
 * The Store interface on top of PrestaShop. Orders are only changed through PrestaShop's own classes
 * (Order, OrderHistory, Order::addOrderPayment), the way payment modules shipped with PrestaShop do it.
 *
 * @license AFL-3.0
 */

namespace StegoPay\PrestaShop;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class PrestaShopStore implements Store
{
    const RATES = 'https://api.frankfurter.dev/v1/latest';   // European Central Bank reference rates, daily
    const RATE_TTL = 3600;

    /** @var string the module's technical name: only its own orders are touched */
    private $moduleName;
    /** @var string payment method name written on the order payment */
    private $methodName;
    /** @var callable fn(string $url): ?string  (response body of a 200, or null) */
    private $http;
    /** @var callable fn(): int */
    private $clock;

    public function __construct(string $moduleName, string $methodName, ?callable $http = null, ?callable $clock = null)
    {
        $this->moduleName = $moduleName;
        $this->methodName = $methodName;
        $this->http = $http ?: [self::class, 'httpGet'];
        $this->clock = $clock ?: 'time';
    }

    // ------------------------------------------------------------------ schema and states

    /** The module's two tables (MySQL). */
    public static function schema(): array
    {
        $p = _DB_PREFIX_;
        return [
            "CREATE TABLE IF NOT EXISTS `{$p}stegopay_payment` (
                `id_stegopay_payment` INTEGER PRIMARY KEY AUTO_INCREMENT,
                `payment_id` VARCHAR(64) NOT NULL UNIQUE,
                `id_order` INT NOT NULL,
                `amount_usd` VARCHAR(32) NOT NULL,
                `amount` VARCHAR(32) NOT NULL,
                `currency` VARCHAR(3) NOT NULL,
                `created_at` INT NOT NULL
            ) ENGINE=" . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4',
            "CREATE TABLE IF NOT EXISTS `{$p}stegopay_claim` (
                `payment_id` VARCHAR(64) NOT NULL PRIMARY KEY,
                `created_at` INT NOT NULL
            ) ENGINE=" . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4',
        ];
    }

    public static function awaitingState(): int
    {
        return (int) \Configuration::getGlobalValue('STEGOPAY_OS_AWAITING');
    }

    public static function reviewState(): int
    {
        return (int) \Configuration::getGlobalValue('STEGOPAY_OS_REVIEW');
    }

    // ------------------------------------------------------------------ Store

    public function order(int $id): ?array
    {
        $o = $this->load($id);
        if (!$o) {
            return null;
        }
        $state = new \OrderState((int) $o->current_state, (int) \Configuration::get('PS_LANG_DEFAULT'));
        $currency = new \Currency((int) $o->id_currency);
        $name = is_array($state->name) ? (string) reset($state->name) : (string) $state->name;
        return [
            'id' => (int) $o->id,
            'key' => (string) $o->reference,
            'total' => Money::norm(number_format((float) $o->total_paid, 2, '.', '')),
            'currency' => (string) $currency->iso_code,
            // awaiting payment, or held by this module for a look: a full payment still completes it
            'needs_payment' => in_array((int) $o->current_state, [self::awaitingState(), self::reviewState()], true),
            'paid' => (bool) $state->paid,
            'status' => $name !== '' ? $name : 'state ' . (int) $o->current_state,
        ];
    }

    public function usdRate(string $currency): ?string
    {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }
        $now = (int) call_user_func($this->clock);
        $key = 'STEGOPAY_RATE_' . $currency;
        $cached = json_decode((string) \Configuration::getGlobalValue($key), true);
        if (is_array($cached) && isset($cached['rate'], $cached['at']) && $now - (int) $cached['at'] < self::RATE_TTL
            && preg_match('/^\d+(\.\d+)?$/', (string) $cached['rate'])) {
            return (string) $cached['rate'];
        }
        $body = call_user_func($this->http, self::RATES . '?base=' . $currency . '&symbols=USD');
        $j = is_string($body) ? json_decode($body, true) : null;
        $usd = $j['rates']['USD'] ?? null;
        if (!is_numeric($usd) || (float) $usd <= 0) {
            $this->log('error', 'exchange rate lookup failed for ' . $currency);
            return null;
        }
        $rate = rtrim(rtrim(sprintf('%.8F', (float) $usd), '0'), '.');
        \Configuration::updateGlobalValue($key, json_encode(['rate' => $rate, 'at' => $now]));
        return $rate;
    }

    public function lastPayment(int $orderId): ?array
    {
        $row = \Db::getInstance()->getRow('SELECT `payment_id`, `amount_usd`, `amount`, `currency`, `created_at` FROM `'
            . _DB_PREFIX_ . 'stegopay_payment` WHERE `id_order` = ' . (int) $orderId . ' ORDER BY `id_stegopay_payment` DESC', false);
        if (!is_array($row) || empty($row['payment_id'])) {
            return null;
        }
        $row['created_at'] = (int) $row['created_at'];
        return $row;
    }

    public function savePayment(int $orderId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        $ok = \Db::getInstance()->insert('stegopay_payment', [
            'payment_id' => pSQL($paymentId), 'id_order' => (int) $orderId, 'amount_usd' => pSQL($amountUsd),
            'amount' => pSQL($amount), 'currency' => pSQL($currency), 'created_at' => (int) $now,
        ]);
        if (!$ok) {
            $this->log('error', 'could not save payment ' . $paymentId . ' for order ' . $orderId);
        }
    }

    /**
     * The Logic options from the shop's configuration ($get is Configuration::get). The powered-by switch is left out
     * while never saved (shops from before it existed), so its default, on, applies.
     */
    public static function options(array $fields, callable $get): array
    {
        $o = [];
        foreach ($fields as $k => $opt) {
            $o[$opt] = (string) $get($k);
        }
        $p = $get('STEGOPAY_POWERED_BY');
        if ($p !== false && $p !== null && $p !== '') {
            $o['powered_by'] = (string) $p;
        }
        return $o;
    }

    /** The admin switch's position: on while never saved. */
    public static function poweredBySwitch($saved): int
    {
        return ($saved === false || $saved === null || $saved === '') ? 1 : (int) $saved;
    }

    public function claim(string $paymentId): bool
    {
        // one row per payment id (primary key): of two webhooks at once, only one inserts it
        $db = \Db::getInstance();
        $ok = $db->execute('INSERT IGNORE INTO `' . _DB_PREFIX_ . "stegopay_claim` (`payment_id`, `created_at`) VALUES ('"
            . pSQL($paymentId) . "', " . (int) call_user_func($this->clock) . ')', false);
        return $ok && (int) $db->Affected_Rows() === 1;
    }

    public function unclaim(string $paymentId): void
    {
        \Db::getInstance()->delete('stegopay_claim', "`payment_id` = '" . pSQL($paymentId) . "'", 0, false);
    }

    public function complete(int $orderId, string $paymentId, string $note): void
    {
        $o = $this->load($orderId);
        if (!$o) {
            throw new \RuntimeException('order ' . $orderId . ' not found');
        }
        $this->appendNote($o, $note);
        // a retry after a half-done attempt must not add the payment twice
        $have = false;
        foreach ((array) \OrderPayment::getByOrderReference($o->reference) as $p) {
            if ((string) $p->transaction_id === $paymentId) {
                $have = true;
            }
        }
        if (!$have && !$o->addOrderPayment((float) $o->total_paid, $this->methodName, $paymentId)) {
            throw new \RuntimeException('could not add the order payment');
        }
        $this->setState($o, (int) \Configuration::get('PS_OS_PAYMENT'));
    }

    public function hold(int $orderId, string $note): void
    {
        $o = $this->load($orderId);
        if (!$o) {
            throw new \RuntimeException('order ' . $orderId . ' not found');
        }
        $this->appendNote($o, $note);
        if ((int) $o->current_state !== self::reviewState()) {
            $this->setState($o, self::reviewState());
        }
    }

    public function note(int $orderId, string $note): void
    {
        $o = $this->load($orderId);
        if ($o) {
            $this->appendNote($o, $note);
        }
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $severity = ['error' => 3, 'warning' => 2][$level] ?? 1;
        \PrestaShopLogger::addLog('Crypto payments: ' . $message . ($context ? ' ' . json_encode($context) : ''), $severity,
            null, isset($context['order']) ? 'Order' : null, isset($context['order']) ? (int) $context['order'] : null, true);
    }

    // ------------------------------------------------------------------ helpers

    /** @return \Order|null  the order, only when it was placed with this module */
    private function load(int $id)
    {
        if ($id <= 0) {
            return null;
        }
        $o = new \Order($id);
        if (!\Validate::isLoadedObject($o) || (string) $o->module !== $this->moduleName) {
            return null;
        }
        return $o;
    }

    /** The order's private note (back office order page), one dated line per event. */
    private function appendNote($o, string $note): void
    {
        $line = gmdate('Y-m-d H:i', (int) call_user_func($this->clock)) . ' UTC: ' . str_replace(['<', '>'], '', $note);
        $o->note = trim((string) $o->note) === '' ? $line : rtrim((string) $o->note) . "\n" . $line;
        if (!$o->update()) {
            throw new \RuntimeException('could not save the order note');
        }
    }

    private function setState($o, int $state): void
    {
        if ($state <= 0) {
            throw new \RuntimeException('order state not set up');
        }
        $h = new \OrderHistory();
        $h->id_order = (int) $o->id;
        $h->changeIdOrderState($state, $o, true);
        if (!$h->addWithemail(true)) {
            throw new \RuntimeException('could not save the order history');
        }
    }

    public static function httpGet(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
                                CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
                                CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ($body === false || $code !== 200) ? null : (string) $body;
    }
}
