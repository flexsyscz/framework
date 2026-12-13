<?php

/**
 * Deploy runner – serverová část nasazení, volají ho bin/deploy/trigger.sh a db-checker.sh.
 *
 * Záměrně nezávisí na Nette ani na vendor/: musí fungovat i s neplatnou cache
 * nebo během výměny vendor/. Jedinou výjimkou je akce `schema`, která spouští
 * aplikaci kvůli připojení k databázi.
 *
 * Ve výchozím stavu je vypnutý (odpovídá 404). Zapíná ho soubor config/.deploy
 * (jen na serveru, mimo git):
 *   1. řádek    tajný token (min. 32 znaků), např. `openssl rand -hex 32`
 *   další řádky volitelně povolené IP adresy (jedna na řádek), # komentář
 *
 * Nastavení v gitu: config/deploy.ini (např. co v temp/cache nemazat).
 *
 * Požadavek: POST, hlavička X-Deploy-Token, tělo action=<akce>
 *   status  stav serveru, nic nemění
 *   cache   smaže temp/cache (kromě [cache] keep[]) a resetuje OPcache
 *   before  zapne režim údržby (temp/deploy/maintenance → www/index.php vrací 503)
 *   after   smaže cache a vypne režim údržby
 *   vendor  rozbalí temp/deploy/vendor.zip a atomicky vymění vendor/
 *   schema  normalizovaný výpis struktury databáze (text/plain), viz App\Core\Database\Schema
 *
 * Z příkazové řádky (bez tokenu, lokálně): php www/deploy/runner.php <akce>
 */

declare(strict_types=1);

final class DeployRunner
{
	private const int MinTokenLength = 32;
	private const array Actions = [
		'status' => 'status',
		'cache' => 'clearCache',
		'before' => 'before',
		'after' => 'after',
		'vendor' => 'vendor',
		'schema' => 'schema',
	];

	/** akce jen pro čtení, neberou zámek */
	private const array ReadOnlyActions = ['status', 'schema'];
	private const int LockedCode = 409;

	private readonly string $tempDir;
	private readonly string $deployDir;
	private readonly float $startedAt;
	private string $action = '-';

	/** @var list<string> glob vzory relativně k temp/cache, které se nemažou */
	private array $cacheKeep = [];

	/** @var list<string> vzory názvů tabulek, které akce schema vynechá */
	private array $dbIgnore = [];
	private string $dbSchema = 'public';

	/** @var resource|null */
	private $lock = null;


	public function __construct(
		private readonly string $rootDir,
	) {
		$this->tempDir = $rootDir . '/temp';
		$this->deployDir = $this->tempDir . '/deploy';
		$this->startedAt = microtime(true);
	}


	public function __destruct()
	{
		if ($this->lock !== null) {
			flock($this->lock, LOCK_UN);
			fclose($this->lock);
		}
	}


	public function handle(): never
	{
		$access = $this->loadAccess();
		if ($access === null || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->send(404, ['error' => 'Not found']);
		}

		[$token, $allowedIps] = $access;
		$ip = $this->clientIp();
		if ($allowedIps !== [] && !in_array($ip, $allowedIps, true)) {
			$this->log('denied ip');
			$this->send(403, ['error' => 'Forbidden']);
		}

		$givenToken = $_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '';
		if (!is_string($givenToken) || !hash_equals($token, $givenToken)) {
			sleep(1);
			$this->log('invalid token');
			$this->send(403, ['error' => 'Forbidden']);
		}

		$action = $_POST['action'] ?? '';
		if (!is_string($action) || !isset(self::Actions[$action])) {
			$this->send(400, ['error' => 'Unknown action, allowed: ' . implode(', ', array_keys(self::Actions))]);
		}

		$this->action = $action;
		try {
			$result = $this->execute($action);
		} catch (Throwable $e) {
			$this->log('error: ' . $e->getMessage());
			$this->send($e->getCode() === self::LockedCode ? self::LockedCode : 500, ['error' => $e->getMessage()]);
		}

		$this->log('ok');
		if (is_string($result)) {
			$this->sendText($result);
		}

		$this->send(200, ['messages' => $result]);
	}


	/**
	 * Spuštění z příkazové řádky – bez tokenu, kdo má shell, má i přístup k souborům.
	 * @param list<string> $argv
	 */
	public function handleCli(array $argv): never
	{
		$action = $argv[1] ?? '';
		if (!isset(self::Actions[$action])) {
			fwrite(STDERR, "Usage: php www/deploy/runner.php <action>\nActions: " . implode(', ', array_keys(self::Actions)) . "\n");
			exit(2);
		}

		$this->action = $action;
		try {
			$result = $this->execute($action);
		} catch (Throwable $e) {
			$this->log('error: ' . $e->getMessage());
			fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
			exit(1);
		}

		$this->log('ok');
		echo is_string($result) ? $result : implode("\n", $result) . "\n";
		exit(0);
	}


	/**
	 * @return list<string>|string zprávy, nebo hotový textový výstup (schema)
	 */
	private function execute(string $action): array|string
	{
		$this->loadSettings();
		if (!in_array($action, self::ReadOnlyActions, true)) {
			// zámek uvolní ukončení procesu
			$this->ensureDir($this->deployDir);
			$lock = fopen($this->deployDir . '/lock', 'c');
			if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
				throw new RuntimeException('Another action is running, try again later.', self::LockedCode);
			}

			$this->lock = $lock;
		}

		$method = self::Actions[$action];
		/** @var list<string>|string */
		return $this->$method();
	}


	/**
	 * @return list<string>
	 */
	private function status(): array
	{
		$maintenanceFile = $this->deployDir . '/maintenance';
		$zipFile = $this->deployDir . '/vendor.zip';
		$since = is_file($maintenanceFile) ? (int) file_get_contents($maintenanceFile) : null;

		return [
			'PHP ' . PHP_VERSION . ' (' . PHP_SAPI . ')',
			'Maintenance: ' . ($since === null ? 'off' : 'on since ' . date('Y-m-d H:i:s', $since)),
			'OPcache: ' . ($this->isOpcacheEnabled() ? 'enabled' : 'disabled'),
			'Zip extension: ' . (class_exists(ZipArchive::class) ? 'yes' : 'no'),
			'vendor/autoload.php: ' . (is_file($this->rootDir . '/vendor/autoload.php') ? 'yes' : 'MISSING'),
			'temp/deploy/vendor.zip: ' . (is_file($zipFile) ? round((int) filesize($zipFile) / 1048576, 1) . ' MB' : 'none'),
			'Cache keep: ' . ($this->cacheKeep === [] ? 'none' : implode(', ', $this->cacheKeep)),
		];
	}


	/**
	 * @return list<string>
	 */
	private function clearCache(): array
	{
		$messages = [];
		$cacheDir = $this->tempDir . '/cache';

		// zbytky po předchozích neúspěšných mazáních
		foreach (glob($this->tempDir . '/cache.old-*', GLOB_ONLYDIR) ?: [] as $stale) {
			$this->tryDelete($stale, $messages);
		}

		if (!is_dir($cacheDir)) {
			$this->ensureDir($cacheDir);
			$messages[] = 'Cache did not exist, created an empty directory.';
			$messages[] = $this->resetOpcache();
			return $messages;
		}

		// přejmenování je atomické – běžící požadavky nenarazí na napůl smazanou cache
		$oldDir = $cacheDir . '.old-' . $this->stamp();
		if (!@rename($cacheDir, $oldDir)) {
			throw new RuntimeException('Cannot rename temp/cache.');
		}

		$this->ensureDir($cacheDir);
		$kept = $this->restoreKept($oldDir, $cacheDir, $messages);
		$this->tryDelete($oldDir, $messages);

		$messages[] = $kept > 0 ? "Cache cleared, $kept kept item(s)." : 'Cache cleared.';
		$messages[] = $this->resetOpcache();
		return $messages;
	}


	/**
	 * Vrátí položky odpovídající [cache] keep[] ze staré cache do nové.
	 * @param list<string> $messages
	 */
	private function restoreKept(string $fromDir, string $toDir, array &$messages): int
	{
		$kept = 0;
		foreach ($this->cacheKeep as $pattern) {
			// GLOB_BRACE není dostupný všude (např. musl/Alpine)
			foreach (glob($fromDir . '/' . $pattern, defined('GLOB_BRACE') ? GLOB_BRACE : 0) ?: [] as $source) {
				$relative = substr($source, strlen($fromDir) + 1);
				$target = $toDir . '/' . $relative;
				try {
					$this->ensureDir(dirname($target));
				} catch (RuntimeException $e) {
					$messages[] = 'Warning: ' . $e->getMessage();
					continue;
				}

				if (file_exists($target) || !@rename($source, $target)) {
					$messages[] = "Warning: cannot keep cache item $relative";
					continue;
				}

				$kept++;
			}
		}

		return $kept;
	}


	/**
	 * @return list<string>
	 */
	private function before(): array
	{
		if (file_put_contents($this->deployDir . '/maintenance', (string) time()) === false) {
			throw new RuntimeException('Cannot create temp/deploy/maintenance.');
		}

		return ['Maintenance mode on.'];
	}


	/**
	 * @return list<string>
	 */
	private function after(): array
	{
		$messages = $this->clearCache();
		$maintenanceFile = $this->deployDir . '/maintenance';
		if (is_file($maintenanceFile) && !@unlink($maintenanceFile)) {
			throw new RuntimeException('Cannot delete temp/deploy/maintenance.');
		}

		$messages[] = 'Maintenance mode off.';
		return $messages;
	}


	/**
	 * @return list<string>
	 */
	private function vendor(): array
	{
		if (!class_exists(ZipArchive::class)) {
			throw new RuntimeException('The PHP zip extension is not available on the server.');
		}

		$zipFile = $this->deployDir . '/vendor.zip';
		if (!is_file($zipFile)) {
			throw new RuntimeException('temp/deploy/vendor.zip not found – build it with `trigger.sh pack` and upload it via FTP.');
		}

		@set_time_limit(600);
		$messages = [];
		if (!is_file($this->deployDir . '/maintenance')) {
			$messages[] = 'Warning: maintenance mode is off, run this action between before and after.';
		}

		foreach (glob($this->rootDir . '/vendor.old-*', GLOB_ONLYDIR) ?: [] as $stale) {
			$this->tryDelete($stale, $messages);
		}

		$extractDir = $this->deployDir . '/vendor-extract';
		$this->delete($extractDir);
		$this->ensureDir($extractDir);

		$zip = new ZipArchive;
		if ($zip->open($zipFile, ZipArchive::RDONLY) !== true) {
			throw new RuntimeException('Cannot open vendor.zip.');
		}

		try {
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = (string) $zip->getNameIndex($i);
				if (!str_starts_with($name, 'vendor/') || in_array('..', explode('/', $name), true)) {
					throw new RuntimeException("Invalid archive entry: $name");
				}
			}

			if (!$zip->extractTo($extractDir)) {
				throw new RuntimeException('Extracting vendor.zip failed.');
			}

			$fileCount = $zip->numFiles;
		} finally {
			$zip->close();
		}

		$newVendor = $extractDir . '/vendor';
		if (!is_file($newVendor . '/autoload.php')) {
			throw new RuntimeException('The archive does not contain vendor/autoload.php.');
		}

		$currentVendor = $this->rootDir . '/vendor';
		$oldVendor = $this->rootDir . '/vendor.old-' . $this->stamp();
		if (is_dir($currentVendor) && !@rename($currentVendor, $oldVendor)) {
			throw new RuntimeException('Cannot rename the current vendor/.');
		}

		if (!@rename($newVendor, $currentVendor)) {
			if (is_dir($oldVendor)) {
				@rename($oldVendor, $currentVendor);
			}

			throw new RuntimeException('Cannot move the new vendor/ into place, the original was restored.');
		}

		$messages[] = "Vendor replaced ($fileCount entries).";
		$this->tryDelete($oldVendor, $messages);
		$this->tryDelete($extractDir, $messages);
		@unlink($zipFile);

		return array_merge($messages, $this->clearCache());
	}


	private function schema(): string
	{
		$autoload = $this->rootDir . '/vendor/autoload.php';
		if (!is_file($autoload)) {
			throw new RuntimeException('vendor/autoload.php not found, the schema action needs the application.');
		}

		require_once $autoload;
		$container = (new App\Bootstrap)->bootWebApplication();
		$factory = $container->getByType(App\Core\Database\Schema\SchemaDumperFactory::class);

		return implode("\n", $factory->create($this->dbSchema)->dump($this->dbIgnore)) . "\n";
	}


	private function resetOpcache(): string
	{
		if (!$this->isOpcacheEnabled()) {
			return 'OPcache is not enabled.';
		}

		return opcache_reset() ? 'OPcache reset.' : 'OPcache reset failed (opcache.restrict_api?).';
	}


	private function isOpcacheEnabled(): bool
	{
		return function_exists('opcache_reset') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL);
	}


	/**
	 * config/.deploy – token a povolené IP.
	 * @return array{string, list<string>}|null
	 */
	private function loadAccess(): ?array
	{
		$file = $this->rootDir . '/config/.deploy';
		$lines = is_file($file) ? @file($file, FILE_IGNORE_NEW_LINES) : false;
		if ($lines === false) {
			return null;
		}

		$lines = array_values(array_filter(
			array_map(trim(...), $lines),
			fn(string $line): bool => $line !== '' && !str_starts_with($line, '#'),
		));

		$token = array_shift($lines);
		if ($token === null || strlen($token) < self::MinTokenLength) {
			$this->log('config/.deploy: token is missing or shorter than ' . self::MinTokenLength . ' chars');
			return null;
		}

		return [$token, $lines];
	}


	/**
	 * config/deploy.ini – nastavení v gitu (nepovinné).
	 */
	private function loadSettings(): void
	{
		$file = $this->rootDir . '/config/deploy.ini';
		if (!is_file($file)) {
			return;
		}

		$settings = @parse_ini_file($file, true, INI_SCANNER_RAW);
		if ($settings === false) {
			throw new RuntimeException('Cannot parse config/deploy.ini.');
		}

		$keep = $settings['cache']['keep'] ?? [];
		foreach (is_array($keep) ? $keep : [$keep] as $pattern) {
			$pattern = trim((string) $pattern, " \t/");
			if ($pattern === '') {
				continue;
			} elseif (in_array('..', explode('/', $pattern), true)) {
				throw new RuntimeException("config/deploy.ini: invalid cache keep pattern '$pattern'.");
			}

			$this->cacheKeep[] = $pattern;
		}

		$ignore = $settings['db']['ignore'] ?? [];
		foreach (is_array($ignore) ? $ignore : [$ignore] as $pattern) {
			if (($pattern = trim((string) $pattern)) !== '') {
				$this->dbIgnore[] = $pattern;
			}
		}

		$schema = trim((string) ($settings['db']['schema'] ?? ''));
		if ($schema !== '') {
			$this->dbSchema = $schema;
		}
	}


	/**
	 * @param list<string> $messages
	 */
	private function tryDelete(string $path, array &$messages): void
	{
		try {
			$this->delete($path);
		} catch (RuntimeException $e) {
			$messages[] = 'Warning: ' . $e->getMessage();
		}
	}


	private function delete(string $path): void
	{
		if (is_link($path) || is_file($path)) {
			if (!@unlink($path)) {
				throw new RuntimeException("Cannot delete $path");
			}

			return;

		} elseif (!is_dir($path)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);

		/** @var SplFileInfo $item */
		foreach ($iterator as $item) {
			$itemPath = $item->getPathname();
			$deleted = $item->isDir() && !$item->isLink() ? @rmdir($itemPath) : @unlink($itemPath);
			if (!$deleted) {
				throw new RuntimeException("Cannot delete $itemPath");
			}
		}

		if (!@rmdir($path)) {
			throw new RuntimeException("Cannot delete $path");
		}
	}


	private function ensureDir(string $dir): void
	{
		if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
			throw new RuntimeException("Cannot create directory $dir");
		}
	}


	private function stamp(): string
	{
		return date('YmdHis') . '-' . bin2hex(random_bytes(3));
	}


	private function clientIp(): string
	{
		if (PHP_SAPI === 'cli') {
			return 'cli';
		}

		$ip = $_SERVER['REMOTE_ADDR'] ?? '';
		return is_string($ip) ? $ip : '';
	}


	private function log(string $result): void
	{
		@file_put_contents(
			$this->rootDir . '/log/deploy.log',
			sprintf("[%s] %s %s %s\n", date('Y-m-d H:i:s'), $this->clientIp(), $this->action, $result),
			FILE_APPEND | LOCK_EX,
		);
	}


	private function sendText(string $body): never
	{
		http_response_code(200);
		header('Content-Type: text/plain; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex, nofollow');
		echo $body;
		exit;
	}


	/**
	 * @param array<string, mixed> $payload
	 */
	private function send(int $code, array $payload): never
	{
		http_response_code($code);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex, nofollow');

		echo json_encode([
			'ok' => $code === 200,
			'action' => $this->action,
			...$payload,
			'duration' => round(microtime(true) - $this->startedAt, 3),
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
		exit;
	}
}


ini_set('display_errors', '0');
ignore_user_abort(true); // přerušené spojení (timeout klienta) nesmí zastavit rozběhnutou akci

$runner = new DeployRunner(dirname(__DIR__, 2));
if (PHP_SAPI === 'cli') {
	/** @var list<string> $argv */
	$runner->handleCli($argv);
}

$runner->handle();
