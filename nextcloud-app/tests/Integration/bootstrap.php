<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * PHPUnit bootstrap for the integration suite.
 *
 * Runs inside a Nextcloud container (tests/Integration/run.sh) with this
 * checkout mounted read-only. The app under test is the copy Nextcloud has
 * installed, so the classes, migrations and database are the ones a real
 * request uses.
 *
 * PHPUnit comes from tests/Integration/composer.json, not the app's dev
 * dependencies: those autoload files (amphp, from psalm) that clash with other
 * apps' copies, and carry doctrine/dbal 4 where server ships 3.x. Its loader is
 * still moved behind Nextcloud's, so server classes always come from server.
 */

$serverRoot = getenv('NC_SERVER_ROOT') ?: '/var/www/html';
if (!is_file($serverRoot . '/lib/base.php')) {
    fwrite(STDERR, "Nextcloud not found at $serverRoot. Run the suite with `composer test:integration`.\n");
    exit(1);
}

/** @var \Composer\Autoload\ClassLoader $devLoader */
$devLoader = require __DIR__ . '/vendor/autoload.php';
$devLoader->unregister();

require_once $serverRoot . '/lib/base.php';

$devLoader->register(false);

if (!\OCP\Server::get(\OCP\IConfig::class)->getSystemValueBool('installed', false)) {
    fwrite(STDERR, "Nextcloud at $serverRoot is not installed yet.\n");
    exit(1);
}

$appManager = \OCP\Server::get(\OCP\App\IAppManager::class);
if (!$appManager->isEnabledForAnyone('aiquila')) {
    fwrite(STDERR, "The aiquila app is not enabled in this Nextcloud.\n");
    exit(1);
}

// The installed copy must be this working tree's, or the suite tests stale
// code. The tarball is rebuilt from the tree by `make build-tarball` + `make up`.
$installed = $appManager->getAppPath('aiquila');
$digest = static function (string $root): string {
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/lib', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        /** @var SplFileInfo $file */
        if ($file->isFile()) {
            $files[substr($file->getPathname(), strlen($root))] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($files);
    return hash('sha256', serialize($files) . hash_file('sha256', $root . '/appinfo/info.xml'));
};
if (getenv('AIQUILA_ALLOW_STALE') !== '1' && $digest($installed) !== $digest(dirname(__DIR__, 2))) {
    fwrite(STDERR, "The installed app at $installed differs from this checkout (lib/ or appinfo/info.xml).\n"
        . "Rebuild and reinstall it first:\n"
        . "  cd docker/installation && make build-tarball && make up\n"
        . "  docker compose exec -T nextcloud bash /docker-entrypoint-hooks.d/post-installation/aiquila-install.sh\n"
        . "  docker compose exec -T nextcloud su -p www-data -s /bin/sh -c 'php /var/www/html/occ upgrade'\n"
        . "AIQUILA_ALLOW_STALE=1 skips this check.\n");
    exit(1);
}

\OC_App::loadApp('aiquila');
