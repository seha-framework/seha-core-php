<?php

declare(strict_types=1);

/* Router of the php -S process started by `lode quarry`. */

require dirname(__DIR__) . '/src/autoload.php';

$path = (string) getenv('SEHA_QUARRY_STATE');
$state = json_decode((string) @file_get_contents($path), true);
if (!is_array($state)) {
    http_response_code(500);
    exit;
}
\Seha\I18n::setLocale((string) getenv('SEHA_LOCALE'));
$db = \Seha\Data\Db::fromEnv();
(new \Seha\Tools\Quarry($db, $state, $path))->handle(
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'),
    $_SERVER,
    (string) file_get_contents('php://input'),
);
