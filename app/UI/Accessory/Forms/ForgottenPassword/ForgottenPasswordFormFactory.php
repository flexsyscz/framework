<?php

declare(strict_types=1);

namespace App\UI\Accessory\Forms\ForgottenPassword;

use App\UI\Accessory\Forms\FormFactory;
use Flexsyscz\Application\DI\Injectable;
use Flexsyscz\Localization\Translations\TranslatedComponent;
use Nette\Application\UI\Form;


/**
 * Mock-up of the password reset request. The skeleton does not send anything,
 * applications built on it implement the actual reset in onSuccess().
 */
final class ForgottenPasswordFormFactory implements Injectable
{
	use TranslatedComponent;

	private FormFactory $formFactory;

	/** @var callable */
	private $callback;


	public function __construct(FormFactory $formFactory)
	{
		$this->formFactory = $formFactory;
	}


	public function create(callable $callback): Form
	{
		$this->callback = $callback;
		$form = $this->formFactory->create();
		$form->setTranslator($this->translatorNamespace);
		$form->getElementPrototype()
			->setAttribute('class', 'ajax')
			->setAttribute('data-naja-force-redirect', true);

		$form->addText('login', 'login.label')
			->setRequired('login.rules.required');

		$form->addSubmit('submit', 'submit.label');

		$form->onSuccess[] = [$this, 'onSuccess'];

		return $form;
	}


	public function onSuccess(Form $form, ForgottenPasswordFormValues $values): void
	{
		// TODO: find the account by $values->login, create a one-time reset token and send it by e-mail.
		// Always report success so the response does not reveal whether the account exists.
		call_user_func($this->callback);
	}
}
