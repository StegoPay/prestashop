<?php
/**
 * Tests without PrestaShop: the shared logic against fakes, then the PrestaShop adapter against stand-ins for
 * PrestaShop's classes on an in-memory SQLite database. Run: php tests/run.php
 */

error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

define('_PS_VERSION_', '9.2.2');
define('_DB_PREFIX_', 'ps_');
define('_MYSQL_ENGINE_', 'InnoDB');

$lib = __DIR__ . '/../cryptopayments/classes/';
foreach (['core/Money', 'core/Client', 'core/Store', 'core/Logic', 'PrestaShopStore'] as $f) {
    require $lib . $f . '.php';
}

require __DIR__ . '/core.php';
require __DIR__ . '/adapter.php';

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
