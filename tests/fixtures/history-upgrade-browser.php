<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
$locale = ($_GET['lang'] ?? '') === 'cs' ? 'cs' : 'en';
$translator = new Translator(new Catalog($root . '/locales'), $locale, 'UTC');
$twig = new Environment(new FilesystemLoader($root . '/templates'), ['autoescape' => 'html']);
$twig->addFunction(new TwigFunction('t', $translator->text(...)));
$keys = [
    'history_upgrade.preparing', 'history_upgrade.progress', 'history_upgrade.failed_title',
    'history_upgrade.complete_title', 'history_upgrade.complete_summary', 'history_upgrade.checked',
    'history_upgrade.complete_note', 'history_upgrade.updating_title', 'history_upgrade.updating_summary',
    'history_upgrade.saved_note', 'history_upgrade.generic_error', 'history_upgrade.timeout_error',
    'history_upgrade.safe_error', 'history_upgrade.forbidden_error', 'history_upgrade.csrf_error',
    'history_upgrade.auth_error',
];
?>
<!doctype html>
<html lang="<?= htmlspecialchars($translator->locale, ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="local-fixture">
    <link rel="stylesheet" href="/public/assets/css/dashboard.css">
    <title>History upgrade local check</title>
</head>
<body>
    <main style="max-width: 45rem; margin: 3rem auto; padding: 1rem">
        <h1>History upgrade local check</h1>
        <p>The response button completes one pending local request. No server or notification service is contacted.</p>
        <button id="resolve-batch" type="button">Complete pending batch</button>
        <p id="request-count" aria-live="polite">Batch requests: 0</p>
    </main>
    <?= $twig->render('_history_library_upgrade_dialog.twig', ['layout' => ['page' => 'now-playing']]) ?>
    <div hidden data-jellydash-i18n="<?= htmlspecialchars($translator->browserPayload($keys), ENT_QUOTES, 'UTF-8') ?>"></div>
    <script src="/public/assets/js/i18n.js"></script>
    <script>
        (function () {
            var pending = [];
            var count = 0;
            window.fetch = function (url, options) {
                if (url !== '/api/history-library-upgrade.php') {
                    return Promise.reject(new Error('Unexpected local request.'));
                }
                if (options.method === 'GET') {
                    return Promise.resolve({ ok: true, json: function () {
                        return Promise.resolve({ required: true, state: 'pending', total: 3, processed: 0, percent: 0 });
                    } });
                }
                count += 1;
                document.getElementById('request-count').textContent = 'Batch requests: ' + count;
                return new Promise(function (resolve) { pending.push(resolve); });
            };
            document.getElementById('resolve-batch').addEventListener('click', function () {
                var resolve = pending.shift();
                if (resolve) {
                    resolve({ ok: true, json: function () {
                        return Promise.resolve({ required: true, state: 'running', total: 3, processed: 1, percent: 33 });
                    } });
                }
            });
        }());
    </script>
    <script src="/public/assets/js/history-library-upgrade.js"></script>
</body>
</html>
