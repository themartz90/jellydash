<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\CatalogMaintenance;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$checker = new CatalogMaintenance(new Catalog($root . '/locales'), $root . '/var/cache');
try {
    if ($argc === 4 && $argv[1] === 'stamp') {
        $digest = $checker->stamp($argv[2], $argv[3]);
        printf("%s %s matches %s\n", $argv[2], $argv[3], $digest);
        exit(0);
    }
    $complete = $reviewed = null;
    $completeAll = $argc === 2 && $argv[1] === '--complete-all';
    if ($argc === 2 && preg_match('/\A--(complete|reviewed)=([a-z0-9-]+)\z/', $argv[1], $match)) {
        if ($match[1] === 'complete') {
            $complete = $match[2];
        } else {
            $reviewed = $match[2];
        }
    } elseif (!$completeAll && $argc !== 1) {
        throw new InvalidArgumentException('Usage: php bin/check-catalogs.php [--complete-all | --complete=LOCALE | --reviewed=LOCALE | stamp LOCALE KEY]');
    }
    $result = $checker->check($complete, $reviewed, $completeAll);
    echo implode(PHP_EOL, $result['lines']) . PHP_EOL;
    exit($result['passed'] ? 0 : 1);
} catch (InvalidArgumentException|RuntimeException|JsonException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
