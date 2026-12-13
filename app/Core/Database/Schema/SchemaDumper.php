<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use Nextras\Dbal\IConnection;


/**
 * Normalizovaný výpis struktury databáze pro porovnání mezi prostředími (bin/deploy/db-checker.sh).
 *
 * Formát: hlavička `# <klíč> <hodnota>`, pak seřazené řádky `<druh>\t<objekt>\t<definice>`.
 * Objekt je `tabulka` nebo `tabulka.název`. Druhy:
 *   table, view, column, pk, index, fk, trigger      – porovnávají se vždy
 *   collation, engine, position, comment             – jen v režimu --strict (StrictKinds)
 */
abstract class SchemaDumper
{
	public const int FormatVersion = 1;
	public const array StrictKinds = ['collation', 'engine', 'position', 'comment'];

	/** @var list<string> */
	private array $lines = [];

	/** @var list<string> */
	private array $ignore = [];


	public function __construct(
		protected readonly IConnection $connection,
	) {
	}


	/**
	 * @param list<string> $ignore vzory názvů tabulek (fnmatch), které se vynechají
	 * @return list<string>
	 */
	final public function dump(array $ignore = []): array
	{
		$this->lines = [];
		$this->ignore = $ignore;
		$this->collect();

		$lines = array_values(array_unique($this->lines));
		sort($lines, SORT_STRING);

		return [
			'# schema ' . self::FormatVersion,
			'# platform ' . $this->getPlatform(),
			'# database ' . $this->getDatabase(),
			...$lines,
		];
	}


	abstract protected function collect(): void;


	/**
	 * Rodina a verze serveru, např. "mariadb 11.4.5", "postgresql 16.4".
	 */
	abstract protected function getPlatform(): string;


	abstract protected function getDatabase(): string;


	final protected function add(string $kind, string $table, ?string $name = null, string $definition = ''): void
	{
		foreach ($this->ignore as $pattern) {
			if (fnmatch($pattern, $table)) {
				return;
			}
		}

		$object = $name === null ? $table : $table . '.' . $name;
		$this->lines[] = rtrim($kind . "\t" . $this->clean($object) . "\t" . $this->clean($definition));
	}


	/**
	 * @return list<array<string, mixed>>
	 */
	final protected function fetch(string $sql, mixed ...$args): array
	{
		$rows = [];
		foreach ($this->connection->query($sql, ...$args) as $row) {
			$rows[] = $row->toArray();
		}

		return $rows;
	}


	final protected static function str(mixed $value): ?string
	{
		return match (true) {
			$value === null => null,
			is_bool($value) => $value ? '1' : '0',
			is_scalar($value), $value instanceof \Stringable => (string) $value,
			default => null,
		};
	}


	/**
	 * Sjednotí zápis výrazů ve výchozích hodnotách napříč servery.
	 */
	final protected function normalizeExpression(string $expression): string
	{
		$expression = trim($expression);
		if (preg_match('~^(current_timestamp|now|localtimestamp)\s*(\(\s*\))?$~i', $expression)) {
			return 'current_timestamp';
		}

		return preg_replace_callback(
			'~\b(current_timestamp|now|localtimestamp)\s*\(\s*(\d*)\s*\)~i',
			fn(array $m): string => 'current_timestamp' . ($m[2] !== '' ? "($m[2])" : ''),
			$expression,
		) ?? $expression;
	}


	private function clean(string $value): string
	{
		return trim((string) preg_replace('~\s+~', ' ', $value));
	}
}
