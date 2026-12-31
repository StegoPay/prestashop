<?php
/**
 * PrestaShopStore against small stand-ins for the PrestaShop classes it uses. The two module tables live in an
 * in-memory SQLite database, created from the module's own schema (MySQL syntax, lightly translated).
 */

use StegoPay\PrestaShop\{Client, Logic, PrestaShopStore};

// ------------------------------------------------------------------ stand-ins

final class Configuration
{
    public static $v = [];
    public static function get($k) { return self::$v[$k] ?? false; }
    public static function getGlobalValue($k) { return self::$v[$k] ?? false; }
    public static function updateValue($k, $val) { self::$v[$k] = $val; return true; }
    public static function updateGlobalValue($k, $val) { self::$v[$k] = $val; return true; }
}

final class Validate
{
    public static function isLoadedObject($o) { return is_object($o) && !empty($o->id); }
}

function pSQL($s) { return str_replace("'", "''", (string) $s); }

final class Db
{
    private static $i;
    public $pdo;
    private $affected = 0;
    public $failExecute = false;
    public static function getInstance() { return self::$i; }
    public static function reset(): void
    {
        self::$i = new self();
        self::$i->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (PrestaShopStore::schema() as $sql) {
            self::$i->execute($sql);
        }
    }
    private static function lite(string $sql): string
    {
        $sql = str_replace(['INSERT IGNORE', 'AUTO_INCREMENT'], ['INSERT OR IGNORE', 'AUTOINCREMENT'], $sql);
        return preg_replace('/\) ENGINE=\w+ DEFAULT CHARSET=\w+$/', ')', $sql);
    }
    public function execute($sql, $cache = true)
    {
        if ($this->failExecute) { return false; }
        $st = $this->pdo->prepare(self::lite($sql));
        $st->execute();
        $this->affected = $st->rowCount();
        return true;
    }
    public function Affected_Rows() { return $this->affected; }
    public function getRow($sql, $cache = true)
    {
        $r = $this->pdo->query(self::lite($sql) . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return $r ?: false;
    }
    public function insert($table, $data)
    {
        $cols = implode('`, `', array_keys($data));
        $vals = implode(', ', array_map(function ($v) { return is_int($v) ? (string) $v : "'" . $v . "'"; }, $data));
        try { return $this->execute("INSERT INTO `" . _DB_PREFIX_ . "$table` (`$cols`) VALUES ($vals)"); }
        catch (PDOException $e) { return false; }
    }
    public function delete($table, $where, $limit = 0, $cache = true)
    {
        return $this->execute("DELETE FROM `" . _DB_PREFIX_ . "$table` WHERE $where");
    }
    public function count(string $table): int { return (int) $this->pdo->query("SELECT COUNT(*) FROM `" . _DB_PREFIX_ . "$table`")->fetchColumn(); }
}

final class OrderState
{
    public static $rows = [];
    public $id; public $name; public $paid;
    public function __construct($id = null, $lang = null)
    {
        if (isset(self::$rows[$id])) { $this->id = $id; $this->name = self::$rows[$id]['name']; $this->paid = self::$rows[$id]['paid']; }
    }
}

final class Currency
{
    public static $rows = [1 => 'EUR', 2 => 'USD'];
    public $id; public $iso_code;
    public function __construct($id = null) { if (isset(self::$rows[$id])) { $this->id = $id; $this->iso_code = self::$rows[$id]; } }
}

final class OrderPayment
{
    public static $rows = [];
    public static function getByOrderReference($ref)
    {
        return array_values(array_filter(self::$rows, function ($p) use ($ref) { return $p->order_reference === $ref; }));
    }
}

final class Order
{
    public static $rows = [];
    public static $failUpdate = false;
    public static $failPayment = false;
    public $id; public $reference; public $total_paid; public $id_currency; public $current_state; public $module; public $note = '';
    public function __construct($id = null)
    {
        if (isset(self::$rows[$id])) { foreach (self::$rows[$id] as $k => $v) { $this->$k = $v; } $this->id = $id; }
    }
    public function update()
    {
        if (self::$failUpdate) { return false; }
        foreach (array_keys(self::$rows[$this->id]) as $k) { self::$rows[$this->id][$k] = $this->$k; }
        return true;
    }
    public function addOrderPayment($amount, $method = null, $txid = null)
    {
        if (self::$failPayment) { return false; }
        OrderPayment::$rows[] = (object) ['order_reference' => $this->reference, 'amount' => $amount, 'payment_method' => $method, 'transaction_id' => $txid];
        return true;
    }
}

final class OrderHistory
{
    public static $log = [];   // [order, state, use_existing_payment, emailed]
    public $id_order;
    private $state;
    public function changeIdOrderState($state, $order, $useExisting = false)
    {
        $order->current_state = $state;
        $order->update();
        $this->state = [$this->id_order, $state, $useExisting];
    }
    public function addWithemail($autodate = true) { self::$log[] = array_merge($this->state, [true]); return true; }
}

final class PrestaShopLogger
{
    public static $log = [];
    public static function addLog($msg, $severity = 1, $code = null, $type = null, $id = null, $dup = false) { self::$log[] = [$severity, $msg, $type, $id]; }
}

// ------------------------------------------------------------------ fixtures

const PS_AWAIT = 20, PS_REVIEW = 21, PS_PAID = 2, PS_CANCELED = 6, PS_SHIPPED = 4;

final class Net
{
    public $calls = 0;
    public $body = '{"amount":1.0,"base":"EUR","date":"2026-12-30","rates":{"USD":1.0597}}';
    public function fn(): callable { return function ($url) { $this->calls++; Net::$last = $url; return $this->body; }; }
    public static $last;
}

function psReset(array $order = []): array
{
    Configuration::$v = ['STEGOPAY_OS_AWAITING' => PS_AWAIT, 'STEGOPAY_OS_REVIEW' => PS_REVIEW, 'PS_OS_PAYMENT' => PS_PAID, 'PS_LANG_DEFAULT' => 1];
    OrderState::$rows = [PS_AWAIT => ['name' => [1 => 'Awaiting crypto payment'], 'paid' => false], PS_REVIEW => ['name' => [1 => 'Crypto payment: check needed'], 'paid' => false],
                         PS_PAID => ['name' => [1 => 'Payment accepted'], 'paid' => true], PS_CANCELED => ['name' => [1 => 'Canceled'], 'paid' => false],
                         PS_SHIPPED => ['name' => [1 => 'Shipped'], 'paid' => true]];
    Order::$rows = [7 => $order + ['reference' => 'XKBKNABJK', 'total_paid' => '46.000000', 'id_currency' => 1, 'current_state' => PS_AWAIT, 'module' => 'cryptopayments', 'note' => '']];
    Order::$failUpdate = Order::$failPayment = false;
    OrderPayment::$rows = []; OrderHistory::$log = []; PrestaShopLogger::$log = [];
    Db::reset();
    $net = new Net();
    $clock = new class { public $t = NOW; };
    $st = new PrestaShopStore('cryptopayments', 'Cryptocurrency', $net->fn(), function () use ($clock) { return $clock->t; });
    return [$st, $net, $clock];
}

// ------------------------------------------------------------------ adapter tests

t('ps order(): reference as key, total to 2 dp, currency code, awaiting needs payment, state name', function () {
    list($st) = psReset(['total_paid' => '61.199999']);
    eq($st->order(7), ['id' => 7, 'key' => 'XKBKNABJK', 'total' => '61.20', 'currency' => 'EUR', 'needs_payment' => true, 'paid' => false, 'status' => 'Awaiting crypto payment']);
});
t('ps order(): held orders still take a payment; paid, shipped and cancelled ones do not', function () {
    foreach ([[PS_REVIEW, true, false], [PS_PAID, false, true], [PS_SHIPPED, false, true], [PS_CANCELED, false, false]] as list($state, $needs, $paid)) {
        list($st) = psReset(['current_state' => $state]);
        $o = $st->order(7);
        eq([$o['needs_payment'], $o['paid']], [$needs, $paid], "state $state");
    }
});
t('ps order(): orders of other payment modules, and unknown ids, are not ours', function () {
    list($st) = psReset(['module' => 'ps_wirepayment']);
    eq($st->order(7), null);
    eq($st->order(8), null);
    eq($st->order(0), null);
});
t('ps usdRate(): ECB rate fetched once and cached for an hour, then fetched again', function () {
    list($st, $net, $clock) = psReset();
    eq($st->usdRate('EUR'), '1.0597');
    eq(Net::$last, 'https://api.frankfurter.dev/v1/latest?base=EUR&symbols=USD');
    $clock->t += 3599;
    $net->body = '{"rates":{"USD":1.2}}';
    eq([$st->usdRate('EUR'), $net->calls], ['1.0597', 1]);
    $clock->t += 2;
    eq([$st->usdRate('EUR'), $net->calls], ['1.2', 2]);
});
t('ps usdRate(): a failed or odd answer gives no rate (logged); a bad code is not fetched', function () {
    list($st, $net) = psReset();
    foreach ([null, 'oops', '{"rates":{"USD":0}}', '{"rates":{}}'] as $b) {
        $net->body = $b;
        eq($st->usdRate('EUR'), null);
    }
    eq(PrestaShopLogger::$log[0][0], 3);
    $n = $net->calls;
    eq($st->usdRate('eur'), null);
    eq($st->usdRate("EUR'"), null);
    eq($net->calls, $n);
});
t('ps savePayment()/lastPayment(): the newest payment of that order', function () {
    list($st) = psReset();
    eq($st->lastPayment(7), null);
    $st->savePayment(7, 'pay_a', '48.75', '46.00', 'EUR', NOW);
    $st->savePayment(7, 'pay_b', '50.00', '47.18', 'EUR', NOW);
    $st->savePayment(8, 'pay_c', '1.00', '1.00', 'USD', NOW + 5);
    eq($st->lastPayment(7), ['payment_id' => 'pay_b', 'amount_usd' => '50.00', 'amount' => '47.18', 'currency' => 'EUR', 'created_at' => NOW]);
});
t('ps claim(): once per payment id; unclaim() lets a retry claim it', function () {
    list($st) = psReset();
    eq([$st->claim('pay_x'), $st->claim('pay_x'), $st->claim('pay_y')], [true, false, true]);
    $st->unclaim('pay_x');
    eq([$st->claim('pay_x'), $st->claim('pay_x')], [true, false]);
    Db::getInstance()->failExecute = true;
    eq($st->claim('pay_z'), false);
});
t('ps complete(): an order payment with the payment id as transaction id, then "Payment accepted" with its email', function () {
    list($st) = psReset();
    $st->complete(7, 'pay_1', 'Crypto payment pay_1 received: 48.75 USD.');
    eq(count(OrderPayment::$rows), 1);
    $p = OrderPayment::$rows[0];
    eq([$p->order_reference, (float) $p->amount, $p->payment_method, $p->transaction_id], ['XKBKNABJK', 46.0, 'Cryptocurrency', 'pay_1']);
    eq(OrderHistory::$log, [[7, PS_PAID, true, true]]);
    eq(Order::$rows[7]['current_state'], PS_PAID);
    eq((bool) preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d UTC: Crypto payment pay_1 received/', Order::$rows[7]['note']), true);
});
t('ps complete() retried after a half-done try: no second order payment', function () {
    list($st) = psReset();
    OrderPayment::$rows[] = (object) ['order_reference' => 'XKBKNABJK', 'amount' => 46.0, 'payment_method' => 'Cryptocurrency', 'transaction_id' => 'pay_1'];
    OrderPayment::$rows[] = (object) ['order_reference' => 'OTHERREF', 'amount' => 1.0, 'payment_method' => 'x', 'transaction_id' => 'pay_2'];
    $st->complete(7, 'pay_1', 'again');
    eq(count(OrderPayment::$rows), 2);
    eq(Order::$rows[7]['current_state'], PS_PAID);
    $st->complete(7, 'pay_2', 'another order\'s payment id is not ours');
    eq(count(OrderPayment::$rows), 3);
});
t('ps complete(): failures throw (so the webhook answers 500 and unclaims)', function () {
    list($st) = psReset();
    Order::$failPayment = true;
    throwsMsg(function () use ($st) { $st->complete(7, 'pay_1', 'x'); }, '/order payment/');
    eq(OrderHistory::$log, []);
    list($st) = psReset();
    Order::$failUpdate = true;
    throwsMsg(function () use ($st) { $st->complete(7, 'pay_1', 'x'); }, '/note/');
    list($st) = psReset();
    throwsMsg(function () use ($st) { $st->complete(9, 'pay_1', 'x'); }, '/not found/');
    list($st) = psReset();
    unset(Configuration::$v['PS_OS_PAYMENT']);
    throwsMsg(function () use ($st) { $st->complete(7, 'pay_1', 'x'); }, '/state not set up/');
});
t('ps hold(): moves to "check needed" once, every reason goes in the note', function () {
    list($st) = psReset();
    $st->hold(7, 'first');
    $st->hold(7, 'second <b>');
    eq(OrderHistory::$log, [[7, PS_REVIEW, true, true]]);
    $lines = explode("\n", Order::$rows[7]['note']);
    eq([count($lines), substr($lines[1], -10)], [2, ': second b'], 'no markup in notes');
    list($st) = psReset();
    throwsMsg(function () use ($st) { $st->hold(9, 'x'); }, '/not found/');
});
t('ps note(): appended below an existing note, state unchanged; unknown order ignored', function () {
    list($st) = psReset(['note' => 'Merchant wrote this.']);
    $st->note(7, 'Crypto payment seen');
    $st->note(9, 'nobody');
    eq(explode("\n", Order::$rows[7]['note'])[0], 'Merchant wrote this.');
    eq(count(explode("\n", Order::$rows[7]['note'])), 2);
    eq([OrderHistory::$log, Order::$rows[7]['current_state']], [[], PS_AWAIT]);
});
t('ps log(): severities, order link and context', function () {
    list($st) = psReset();
    $st->log('error', 'boom', ['order' => 7]);
    $st->log('warning', 'hm');
    $st->log('info', 'fyi');
    eq(array_column(PrestaShopLogger::$log, 0), [3, 2, 1]);
    eq([PrestaShopLogger::$log[0][1], PrestaShopLogger::$log[0][2], PrestaShopLogger::$log[0][3]], ['Crypto payments: boom {"order":7}', 'Order', 7]);
    eq(PrestaShopLogger::$log[1][2], null);
});
t('ps end to end: EUR 46.00 order -> USD 48.75 payment, paid webhook completes once, repeat does nothing', function () use ($OPTS, $URLS) {
    list($st) = psReset();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $st, NOW);
    eq($api->calls[0][2]['amount_usd'], '48.75');
    eq($api->calls[0][2]['metadata'], ['order_id' => 7, 'order_key' => 'XKBKNABJK', 'amount' => '46.00', 'currency' => 'EUR']);
    $pid = $st->lastPayment(7)['payment_id'];
    $api->payments[$pid]['status'] = 'paid';
    eq(hook($api, $c, $st, 'payment.paid', $pid, $s), [200, 'ok']);
    eq(hook($api, $c, $st, 'payment.paid', $pid, $s), [200, 'already recorded']);
    eq([count(OrderPayment::$rows), OrderPayment::$rows[0]->transaction_id, Order::$rows[7]['current_state']], [1, $pid, PS_PAID]);
    eq(Db::getInstance()->count('stegopay_claim'), 1);
    Order::$rows[7]['module'] = 'ps_wirepayment';
    eq(hook($api, $c, $st, 'payment.paid', $pid, $s), [200, 'ignored']);
});
t('ps end to end: recording fails -> 500 and unclaimed; the retry records it once', function () use ($OPTS, $URLS) {
    list($st) = psReset();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $st, NOW);
    $pid = $st->lastPayment(7)['payment_id'];
    $api->payments[$pid]['status'] = 'paid';
    Order::$failPayment = true;
    eq(hook($api, $c, $st, 'payment.paid', $pid, $s)[0], 500);
    eq(Db::getInstance()->count('stegopay_claim'), 0);
    Order::$failPayment = false;
    eq(hook($api, $c, $st, 'payment.paid', $pid, $s), [200, 'ok']);
    eq(count(OrderPayment::$rows), 1);
});
t('ps settings: options() maps the configuration; the powered-by line shows unless switched off', function () {
    $fields = ['STEGOPAY_LIVE_API_KEY' => 'live_api_key', 'STEGOPAY_ACCEPT_LATE' => 'accept_late'];
    $conf = ['STEGOPAY_LIVE_API_KEY' => 'stego_live_x', 'STEGOPAY_ACCEPT_LATE' => '1'];
    $get = function ($k) use (&$conf) { return $conf[$k] ?? false; };   // Configuration::get(): false when never saved
    eq(PrestaShopStore::options($fields, $get), ['live_api_key' => 'stego_live_x', 'accept_late' => '1']);
    eq(Logic::poweredBy(Logic::settings(PrestaShopStore::options($fields, $get))) !== '', true, 'saved before the setting existed: shown');
    $conf['STEGOPAY_POWERED_BY'] = '0';
    eq(Logic::poweredBy(Logic::settings(PrestaShopStore::options($fields, $get))), '', 'switched off');
    $conf['STEGOPAY_POWERED_BY'] = '1';
    eq(Logic::poweredBy(Logic::settings(PrestaShopStore::options($fields, $get))) !== '', true, 'switched on');
    eq([PrestaShopStore::poweredBySwitch(false), PrestaShopStore::poweredBySwitch('0'), PrestaShopStore::poweredBySwitch('1')], [1, 0, 1], 'the admin switch');
});
