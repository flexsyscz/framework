<?php

declare(strict_types=1);

namespace App\Model\Languages;

use Flexsyscz\Localization\Translations\SupportedLanguages;


enum Languages: string implements SupportedLanguages {
	case Czech = 'cs_CZ';
	case English = 'en_US';


	/**
	 * Finds the language by its short code (cs) or full code (cs_CZ, cs-CZ).
	 */
	public static function tryFromLocale(string $locale): ?self
	{
		$locale = str_replace('-', '_', $locale);
		foreach (self::cases() as $language) {
			if ($locale === $language->value || $locale === $language->getShortCode()) {
				return $language;
			}
		}

		return null;
	}


	public function getShortCode(): string
	{
		return preg_replace('#_.+#', '', $this->value);
	}


	public function getDescription(): string
	{
		$descriptions = [
			self::Czech->value => 'Čeština',
			self::English->value => 'English',
		];

		return $descriptions[$this->value];
	}
}
