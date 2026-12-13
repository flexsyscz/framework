<?php

/**
 * Stránka údržby – vkládá ji www/index.php, pokud existuje temp/deploy/maintenance
 * (vytváří ho akce `before` v runner.php, maže akce `after`).
 *
 * Nezávisí na vendor/. Vrátí-li `return`, aplikace pokračuje normálně:
 *  - příznak je starší než MaxAge (zapomenuté `after` nesmí web shodit natrvalo),
 *  - IP klienta je uvedena v config/.debug (seznam IP, ne `true`).
 */

declare(strict_types=1);

(function (): void {
	$maxAge = 30 * 60;
	$rootDir = dirname(__DIR__, 2);

	$since = (int) @file_get_contents($rootDir . '/temp/deploy/maintenance');
	if ($since > 0 && time() - $since > $maxAge) {
		return;
	}

	$debugFile = $rootDir . '/config/.debug';
	$contents = is_file($debugFile) ? @file_get_contents($debugFile) : false;
	if ($contents !== false && $contents !== 'true') {
		$ips = array_map(trim(...), explode("\n", $contents));
		if (in_array($_SERVER['REMOTE_ADDR'] ?? '', $ips, true)) {
			return;
		}
	}

	http_response_code(503);
	header('Retry-After: 300');
	header('Cache-Control: no-store');
	header('Content-Type: text/html; charset=utf-8');
	?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex">
	<title>Maintenance in progress</title>
	<style>
		body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 16px/1.5 system-ui, sans-serif; color: #333; background: #f5f5f5; }
		main { max-width: 32rem; padding: 2rem; text-align: center; }
		h1 { font-size: 1.5rem; margin: 0 0 .5rem; }
		p { margin: 0 0 1.5rem; color: #666; }
	</style>
</head>
<body>
	<main>
		<h1>Maintenance in progress</h1>
		<p>We are updating the application, it will be back in a few minutes.</p>
	</main>
</body>
</html>
<?php
	exit;
})();
