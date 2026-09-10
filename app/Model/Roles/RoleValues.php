<?php

declare(strict_types=1);

namespace App\Model\Roles;

use Flexsyscz\Model\Values;


final readonly class RoleValues implements Values
{
	public function __construct(
		public string $name,
		public ?string $module = null,
		public ?string $title = null,
		public ?string $description = null,
	) {
	}
}
