<?php

declare(strict_types=1);

namespace App\UI\Accessory\Forms\ForgottenPassword;

use Flexsyscz\Forms\FormValues;


final class ForgottenPasswordFormValues extends FormValues
{
	public function __construct(
		public string $login,
	) {
	}
}
