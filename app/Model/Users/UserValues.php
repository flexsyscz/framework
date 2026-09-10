<?php

declare(strict_types=1);

namespace App\Model\Users;

use Flexsyscz\Model\Values;


final readonly class UserValues implements Values
{
	public function __construct(
		public string $username,
		public string $password,
	) {
	}
}
