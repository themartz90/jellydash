<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\LocaleRegistry;

$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';

if (LocaleRegistry::localizationAvailable()) {
    exit(77);
}
$catalog = new Catalog($root . '/locales');
putenv('APP_DEFAULT_LANGUAGE=fr');
putenv('APP_TIMEZONE=Europe/Prague');
$_COOKIE[LocalePreference::COOKIE] = 'de';
$translator = LocalePreference::translator('cs', $catalog);
echo json_encode([
    $translator->locale,
    $catalog->locales->accepts('cs'),
    $catalog->locales->accepts('de'),
    $catalog->locales->accepts('fr'),
    $translator->selectableLocales(),
    $translator->text('now_playing.stream_count', ['count' => 1]),
    $translator->text('now_playing.stream_count', ['count' => 2]),
    $translator->number(1234.5),
    $translator->date(1774823400),
], JSON_THROW_ON_ERROR);
