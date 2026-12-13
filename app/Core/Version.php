<?php

declare(strict_types=1);

namespace App\Core;


/**
 * Verze aplikace ze souboru `version` v kořeni projektu (generuje bin/deploy/git-version.sh).
 * Formát souboru: "<git describe --tags> | <datum posledního commitu>".
 */
final readonly class Version
{
	public function __construct(
		public ?string $version = null,
		public ?string $date = null,
	) {
	}


	public static function fromFile(string $file): self
	{
		$contents = is_file($file) ? @file_get_contents($file) : false;
		if ($contents === false || trim($contents) === '') {
			return new self;
		}

		$parts = array_map(trim(...), explode('|', $contents, 2));
		return new self(
			$parts[0] !== '' ? $parts[0] : null,
			isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null,
		);
	}


	public function isKnown(): bool
	{
		return $this->version !== null;
	}
}
