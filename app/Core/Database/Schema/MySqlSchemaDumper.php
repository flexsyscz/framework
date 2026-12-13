<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;


/**
 * Struktura MySQL a MariaDB z information_schema, sjednocená tak, aby šly porovnat i mezi sebou.
 */
final class MySqlSchemaDumper extends SchemaDumper
{
	private const string NumericTypes = '~^(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real)\b~';

	private ?string $version = null;


	protected function getPlatform(): string
	{
		preg_match('~^\d+(\.\d+)*~', $this->getVersion(), $m);
		return ($this->isMariaDb() ? 'mariadb' : 'mysql') . ' ' . ($m[0] ?? $this->getVersion());
	}


	protected function getDatabase(): string
	{
		return (string) self::str($this->connection->query('SELECT DATABASE()')->fetchField());
	}


	protected function collect(): void
	{
		$views = $this->collectTables();
		$this->collectColumns($views);
		$this->collectIndexes();
		$this->collectForeignKeys();
		$this->collectTriggers();
	}


	/**
	 * @return array<string, true> názvy view (jejich sloupce se neporovnávají)
	 */
	private function collectTables(): array
	{
		$views = [];
		$rows = $this->fetch('
			SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine,
				TABLE_COLLATION AS collation, TABLE_COMMENT AS comment
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
		');

		foreach ($rows as $row) {
			$name = (string) self::str($row['name']);
			$type = strtoupper((string) self::str($row['type']));
			if ($type === 'VIEW') {
				$views[$name] = true;
				$this->add('view', $name);
				continue;
			} elseif ($type === 'SEQUENCE') {
				continue;
			}

			$this->add('table', $name);
			$this->add('engine', $name, null, strtolower((string) self::str($row['engine'])));
			if (($collation = self::str($row['collation'])) !== null) {
				$this->add('collation', $name, null, $this->normalizeCharset($collation));
			}

			if (($comment = (string) self::str($row['comment'])) !== '') {
				$this->add('comment', $name, null, $comment);
			}
		}

		return $views;
	}


	/**
	 * @param array<string, true> $views
	 */
	private function collectColumns(array $views): void
	{
		$jsonColumns = $this->getMariaDbJsonColumns();
		$rows = $this->fetch('
			SELECT TABLE_NAME AS tbl, COLUMN_NAME AS name, ORDINAL_POSITION AS position,
				COLUMN_DEFAULT AS dflt, IS_NULLABLE AS nullable, COLUMN_TYPE AS type, EXTRA AS extra,
				COLLATION_NAME AS collation, COLUMN_COMMENT AS comment
			FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
		');

		foreach ($rows as $row) {
			$table = (string) self::str($row['tbl']);
			if (isset($views[$table])) {
				continue;
			}

			$name = (string) self::str($row['name']);
			$type = $this->normalizeType((string) self::str($row['type']));
			if ($type === 'longtext' && isset($jsonColumns["$table.$name"])) {
				$type = 'json';
			}

			$extra = $this->normalizeExtra((string) self::str($row['extra']));
			$default = $this->normalizeDefault(self::str($row['dflt']), $type, (string) self::str($row['extra']));

			$definition = $type
				. (self::str($row['nullable']) === 'YES' ? ' null' : ' not null')
				. ($default !== null ? ' default ' . $default : '')
				. ($extra !== '' ? ' ' . $extra : '');

			$this->add('column', $table, $name, $definition);
			$this->add('position', $table, $name, (string) self::str($row['position']));
			if (($collation = self::str($row['collation'])) !== null && $type !== 'json') {
				$this->add('collation', $table, $name, $this->normalizeCharset($collation));
			}

			if (($comment = (string) self::str($row['comment'])) !== '') {
				$this->add('comment', $table, $name, $comment);
			}
		}
	}


	private function collectIndexes(): void
	{
		$rows = $this->fetch('
			SELECT TABLE_NAME AS tbl, INDEX_NAME AS name, NON_UNIQUE AS non_unique,
				COLUMN_NAME AS col, SUB_PART AS sub_part, INDEX_TYPE AS type
			FROM information_schema.STATISTICS
			WHERE TABLE_SCHEMA = DATABASE()
			ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX
		');

		$indexes = [];
		foreach ($rows as $row) {
			$key = self::str($row['tbl']) . "\0" . self::str($row['name']);
			$column = self::str($row['col']) ?? '(expression)';
			if (($subPart = self::str($row['sub_part'])) !== null) {
				$column .= "($subPart)";
			}

			$indexes[$key]['columns'][] = $column;
			$indexes[$key]['unique'] = self::str($row['non_unique']) === '0';
			$indexes[$key]['type'] = strtolower((string) self::str($row['type']));
		}

		foreach ($indexes as $key => $index) {
			[$table, $name] = explode("\0", $key, 2);
			$columns = '(' . implode(', ', $index['columns']) . ')';
			if ($name === 'PRIMARY') {
				$this->add('pk', $table, null, $columns);
				continue;
			}

			$this->add('index', $table, $name, ($index['unique'] ? 'unique ' : '') . $columns
				. ($index['type'] !== 'btree' ? ' using ' . $index['type'] : ''));
		}
	}


	private function collectForeignKeys(): void
	{
		$rows = $this->fetch('
			SELECT k.TABLE_NAME AS tbl, k.CONSTRAINT_NAME AS name, k.COLUMN_NAME AS col,
				k.REFERENCED_TABLE_NAME AS ref_tbl, k.REFERENCED_COLUMN_NAME AS ref_col,
				r.UPDATE_RULE AS on_update, r.DELETE_RULE AS on_delete
			FROM information_schema.KEY_COLUMN_USAGE k
			JOIN information_schema.REFERENTIAL_CONSTRAINTS r
				ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
				AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
				AND r.TABLE_NAME = k.TABLE_NAME
			WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
			ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION
		');

		$keys = [];
		foreach ($rows as $row) {
			$key = self::str($row['tbl']) . "\0" . self::str($row['name']);
			$keys[$key]['columns'][] = (string) self::str($row['col']);
			$keys[$key]['refColumns'][] = (string) self::str($row['ref_col']);
			$keys[$key]['refTable'] = (string) self::str($row['ref_tbl']);
			$keys[$key]['onUpdate'] = $this->normalizeRule((string) self::str($row['on_update']));
			$keys[$key]['onDelete'] = $this->normalizeRule((string) self::str($row['on_delete']));
		}

		foreach ($keys as $key => $fk) {
			[$table, $name] = explode("\0", $key, 2);
			$this->add('fk', $table, $name, sprintf(
				'(%s) -> %s(%s) on delete %s on update %s',
				implode(', ', $fk['columns']),
				$fk['refTable'],
				implode(', ', $fk['refColumns']),
				$fk['onDelete'],
				$fk['onUpdate'],
			));
		}
	}


	private function collectTriggers(): void
	{
		$rows = $this->fetch('
			SELECT EVENT_OBJECT_TABLE AS tbl, TRIGGER_NAME AS name, ACTION_TIMING AS timing, EVENT_MANIPULATION AS event
			FROM information_schema.TRIGGERS
			WHERE TRIGGER_SCHEMA = DATABASE()
		');

		foreach ($rows as $row) {
			$this->add('trigger', (string) self::str($row['tbl']), (string) self::str($row['name']),
				strtolower(self::str($row['timing']) . ' ' . self::str($row['event'])));
		}
	}


	/**
	 * MariaDB ukládá JSON jako longtext s kontrolou json_valid().
	 * @return array<string, true> "tabulka.sloupec"
	 */
	private function getMariaDbJsonColumns(): array
	{
		if (!$this->isMariaDb()) {
			return [];
		}

		$columns = [];
		$rows = $this->fetch('
			SELECT TABLE_NAME AS tbl, CHECK_CLAUSE AS clause
			FROM information_schema.CHECK_CONSTRAINTS
			WHERE CONSTRAINT_SCHEMA = DATABASE()
		');

		foreach ($rows as $row) {
			if (preg_match('~^json_valid\(`([^`]+)`\)$~i', trim((string) self::str($row['clause'])), $m)) {
				$columns[self::str($row['tbl']) . '.' . $m[1]] = true;
			}
		}

		return $columns;
	}


	private function normalizeType(string $type): string
	{
		$type = strtolower(trim($type));
		if (str_starts_with($type, 'tinyint(1)')) {
			return $type;
		}

		// MySQL 8 šířku zobrazení celých čísel neuvádí, MariaDB ano
		return (string) preg_replace('~^(tinyint|smallint|mediumint|int|integer|bigint)\(\d+\)~', '$1', $type);
	}


	/**
	 * MariaDB: NULL jako řetězec 'NULL', textové literály v uvozovkách, čísla a výrazy bez nich.
	 * MySQL: literály bez uvozovek, výrazy označené v EXTRA jako DEFAULT_GENERATED.
	 */
	private function normalizeDefault(?string $value, string $type, string $extra): ?string
	{
		if ($value === null) {
			return null;
		}

		if ($this->isMariaDb()) {
			if ($value === 'NULL') {
				return null;
			} elseif (preg_match("~^'(.*)'$~s", $value, $m)) {
				return "'" . str_replace("''", "'", $m[1]) . "'";
			}

			return $this->normalizeExpression($value);
		}

		if (stripos($extra, 'default_generated') !== false || preg_match('~^current_timestamp~i', $value)) {
			return $this->normalizeExpression($value);
		} elseif (preg_match("~^b'[01]*'$~", $value) || preg_match(self::NumericTypes, $type)) {
			return $value;
		}

		return "'" . $value . "'";
	}


	private function normalizeExtra(string $extra): string
	{
		$extra = strtolower($extra);
		$extra = str_replace('default_generated', '', $extra);
		$extra = $this->normalizeExpression($extra);
		return trim((string) preg_replace('~\s+~', ' ', $extra));
	}


	private function normalizeRule(string $rule): string
	{
		$rule = strtolower($rule);
		// v InnoDB jsou NO ACTION a RESTRICT totéž, MySQL a MariaDB je ale vypisují různě
		return $rule === 'no action' ? 'restrict' : $rule;
	}


	private function normalizeCharset(string $collation): string
	{
		return (string) preg_replace('~^utf8mb3_~', 'utf8_', strtolower($collation));
	}


	private function getVersion(): string
	{
		return $this->version ??= (string) self::str($this->connection->query('SELECT VERSION()')->fetchField());
	}


	private function isMariaDb(): bool
	{
		return stripos($this->getVersion(), 'mariadb') !== false;
	}
}
