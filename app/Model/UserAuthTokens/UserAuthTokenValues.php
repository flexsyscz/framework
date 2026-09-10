<?php

declare(strict_types=1);

namespace App\Model\UserAuthTokens;

use App\Model\Users\User;
use Flexsyscz\Model\Values;


final readonly class UserAuthTokenValues implements Values
{
	public function __construct(
		public User $user,
		public string $remoteAddress,
		public string $userAgent,
	) {
	}
}
