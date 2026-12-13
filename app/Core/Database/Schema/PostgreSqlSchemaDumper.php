<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use Nextras\Dbal\IConnection;


/**
 * Struktura PostgreSQL z pg_catalog pro jedno schéma (výchozí `public`).
 */
final class PostgreSqlSchemaDumper extends SchemaDumper
{
	private const array Rules = [
		'a' => 'no action',
		'r' => 'restrict',
		'c' => 'cascade',
		'n' => 'set null',
		'd' => 'set default',
	];


	public function __construct(
		IConnection $connection,
		private readonly string $schema = 'public',
	) {
		parent::__construct($connection);
	}


	protected function getPlatform(): string
	{
		$version = (string) self::str($this->connection->query('SHOW server_version')->fetchField());
		preg_match('~^\d+(\.\d+)*~', $version, $m);
		return 'postgresql ' . ($m[0] ?? $version);
	}


	protected function getDatabase(): string
	{
		return self::str($this->connection->query('SELECT current_database()')->fetchField()) . '.' . $this->schema;
	}


	protected function collect(): void
	{
		$this->collectTables();
		$this->collectColumns();
		$this->collectIndexes();
		$this->collectForeignKeys();
		$this->collectTriggers();
	}


	private function collectTables(): void
	{
		$rows = $this->fetch("
			SELECT c.relname AS name, c.relkind AS kind, obj_description(c.oid, 'pg_class') AS comment
			FROM pg_class c
			JOIN pg_namespace n ON n.oid = c.relnamespace
			WHERE n.nspname = %s AND c.relkind IN ('r', 'p', 'v', 'm') AND NOT c.relispartition
		", $this->schema);

		foreach ($rows as $row) {
			$name = (string) self::str($row['name']);
			if (in_array(self::str($row['kind']), ['v', 'm'], true)) {
				$this->add('view', $name);
				continue;
			}

			$this->add('table', $name);
			if (($comment = (string) self::str($row['comment'])) !== '') {
				$this->add('comment', $name, null, $comment);
			}
		}
	}


	private function collectColumns(): void
	{
		$rows = $this->fetch("
			SELECT c.relname AS tbl, a.attname AS name, a.attnum AS position,
				format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull AS not_null,
				pg_get_expr(d.adbin, d.adrelid) AS dflt, a.attidentity AS identity, a.attgenerated AS generated,
				co.collname AS collation, col_description(c.oid, a.attnum) AS comment
			FROM pg_attribute a
			JOIN pg_class c ON c.oid = a.attrelid
			JOIN pg_namespace n ON n.oid = c.relnamespace
			LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
			LEFT JOIN pg_collation co ON co.oid = a.attcollation
			WHERE n.nspname = %s AND c.relkind IN ('r', 'p') AND NOT c.relispartition
				AND a.attnum > 0 AND NOT a.attisdropped
		", $this->schema);

		foreach ($rows as $row) {
			$table = (string) self::str($row['tbl']);
			$name = (string) self::str($row['name']);
			$default = self::str($row['dflt']);
			$generated = (string) self::str($row['generated']);

			$definition = strtolower((string) self::str($row['type']))
				. (in_array($row['not_null'], [true, 't', '1', 1], true) ? ' not null' : ' null');

			if ((string) self::str($row['identity']) !== '' || ($default !== null && preg_match('~^nextval\(~i', $default))) {
				// identity i serial (nextval ze sekvence) jsou pro porovnání totéž
				$definition .= ' identity';
			} elseif ($generated === 's' && $default !== null) {
				$definition .= ' generated as (' . $this->normalizeDefault($default) . ') stored';
			} elseif ($default !== null) {
				$definition .= ' default ' . $this->normalizeDefault($default);
			}

			$this->add('column', $table, $name, $definition);
			$this->add('position', $table, $name, (string) self::str($row['position']));
			if (($collation = self::str($row['collation'])) !== null) {
				$this->add('collation', $table, $name, $collation);
			}

			if (($comment = (string) self::str($row['comment'])) !== '') {
				$this->add('comment', $table, $name, $comment);
			}
		}
	}


	private function collectIndexes(): void
	{
		$rows = $this->fetch("
			SELECT t.relname AS tbl, i.relname AS name, ix.indisprimary AS is_primary, ix.indisunique AS is_unique,
				am.amname AS method, pg_get_expr(ix.indpred, ix.indrelid) AS predicate,
				ARRAY_TO_STRING(ARRAY(
					SELECT pg_get_indexdef(ix.indexrelid, k + 1, true)
					FROM generate_subscripts(ix.indkey, 1) AS k
					ORDER BY k
				), ', ') AS columns
			FROM pg_index ix
			JOIN pg_class t ON t.oid = ix.indrelid
			JOIN pg_class i ON i.oid = ix.indexrelid
			JOIN pg_namespace n ON n.oid = t.relnamespace
			JOIN pg_am am ON am.oid = i.relam
			WHERE n.nspname = %s AND NOT t.relispartition
		", $this->schema);

		foreach ($rows as $row) {
			$table = (string) self::str($row['tbl']);
			$columns = '(' . self::str($row['columns']) . ')';
			if (in_array($row['is_primary'], [true, 't', '1', 1], true)) {
				$this->add('pk', $table, null, $columns);
				continue;
			}

			$method = (string) self::str($row['method']);
			$predicate = self::str($row['predicate']);
			$this->add('index', $table, (string) self::str($row['name']),
				(in_array($row['is_unique'], [true, 't', '1', 1], true) ? 'unique ' : '') . $columns
				. ($method !== 'btree' ? ' using ' . $method : '')
				. ($predicate !== null ? ' where ' . $predicate : ''));
		}
	}


	private function collectForeignKeys(): void
	{
		$rows = $this->fetch("
			SELECT t.relname AS tbl, con.conname AS name, ft.relname AS ref_tbl,
				ARRAY_TO_STRING(ARRAY(
					SELECT a.attname FROM unnest(con.conkey) WITH ORDINALITY AS k(attnum, ord)
					JOIN pg_attribute a ON a.attrelid = con.conrelid AND a.attnum = k.attnum
					ORDER BY k.ord
				), ', ') AS cols,
				ARRAY_TO_STRING(ARRAY(
					SELECT a.attname FROM unnest(con.confkey) WITH ORDINALITY AS k(attnum, ord)
					JOIN pg_attribute a ON a.attrelid = con.confrelid AND a.attnum = k.attnum
					ORDER BY k.ord
				), ', ') AS ref_cols,
				con.confupdtype AS on_update, con.confdeltype AS on_delete
			FROM pg_constraint con
			JOIN pg_class t ON t.oid = con.conrelid
			JOIN pg_class ft ON ft.oid = con.confrelid
			JOIN pg_namespace n ON n.oid = t.relnamespace
			WHERE con.contype = 'f' AND n.nspname = %s AND NOT t.relispartition
		", $this->schema);

		foreach ($rows as $row) {
			$this->add('fk', (string) self::str($row['tbl']), (string) self::str($row['name']), sprintf(
				'(%s) -> %s(%s) on delete %s on update %s',
				self::str($row['cols']),
				self::str($row['ref_tbl']),
				self::str($row['ref_cols']),
				self::Rules[(string) self::str($row['on_delete'])] ?? '?',
				self::Rules[(string) self::str($row['on_update'])] ?? '?',
			));
		}
	}


	private function collectTriggers(): void
	{
		$rows = $this->fetch('
			SELECT event_object_table AS tbl, trigger_name AS name, action_timing AS timing, event_manipulation AS event
			FROM information_schema.triggers
			WHERE trigger_schema = %s
		', $this->schema);

		$triggers = [];
		foreach ($rows as $row) {
			$key = self::str($row['tbl']) . "\0" . self::str($row['name']);
			$triggers[$key]['timing'] = strtolower((string) self::str($row['timing']));
			$triggers[$key]['events'][] = strtolower((string) self::str($row['event']));
		}

		foreach ($triggers as $key => $trigger) {
			[$table, $name] = explode("\0", $key, 2);
			sort($trigger['events']);
			$this->add('trigger', $table, $name, $trigger['timing'] . ' ' . implode(' or ', $trigger['events']));
		}
	}


	/**
	 * Odstraní přetypování ('abc'::character varying → 'abc') a sjednotí časové funkce.
	 */
	private function normalizeDefault(string $value): string
	{
		$value = (string) preg_replace("~::[a-z_][a-z0-9_ ]*(\(\d+(,\s*\d+)?\))?(\[\])?~i", '', $value);
		return $this->normalizeExpression($value);
	}
}
