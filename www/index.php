<?php

declare(strict_types=1);

// režim údržby během deploye (bin/deploy/trigger.sh <cíl> before|after), ještě před načtením vendor/
if (is_file(__DIR__ . '/../temp/deploy/maintenance')) {
	require __DIR__ . '/deploy/maintenance.php';
}

require __DIR__ . '/../vendor/autoload.php';

$bootstrap = new App\Bootstrap;
$container = $bootstrap->bootWebApplication();
$application = $container->getByType(Nette\Application\Application::class);
$application->run();
