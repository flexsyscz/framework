<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use Nextras\Dbal\IConnection;
use Nextras\Dbal\Platforms\MySqlPlatform;
use Nextras\Dbal\Platforms\PostgreSqlPlatform;


/**
 * Vybere výpis struktury podle platformy připojení aplikace.
 */
final class SchemaDumperFactory
{
	public function __construct(
		private readonly IConnection $connection,
	) {
	}


	public function create(string $postgreSqlSchema = 'public'): SchemaDumper
	{
		$platform = $this->connection->getPlatform()->getName();
		return match ($platform) {
			MySqlPlatform::NAME => new MySqlSchemaDumper($this->connection),
			PostgreSqlPlatform::NAME => new PostgreSqlSchemaDumper($this->connection, $postgreSqlSchema),
			default => throw new \RuntimeException("Unsupported database platform '$platform'."),
		};
	}
}
