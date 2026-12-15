<?php

declare(strict_types=1);

namespace App\UI\Front\Sign;

use App\UI\Accessory\Forms\ForgottenPassword\ForgottenPasswordFormFactory;
use App\UI\Accessory\Forms\SignIn\SignInFormFactory;
use App\UI\Accessory\Presenters\BasePresenter;
use Flexsyscz\Application\UI\Accessory\JsScope;
use Nette\Application\UI\Form;


/**
 * @property-read SignTemplate $template
 */
final class SignPresenter extends BasePresenter
{
	use JsScope;

	private SignInFormFactory $signInFormFactory;
	private ForgottenPasswordFormFactory $forgottenPasswordFormFactory;


	public function __construct(
		SignInFormFactory $signInFormFactory,
		ForgottenPasswordFormFactory $forgottenPasswordFormFactory,
	) {
		parent::__construct();

		$this->signInFormFactory = $signInFormFactory;
		$this->forgottenPasswordFormFactory = $forgottenPasswordFormFactory;
	}


	public function actionIn(): void
	{
		if ($this->getUser()->isLoggedIn()) {
			$this->redirect(':Front:Home:');
		}
	}


	public function renderIn(): void
	{
		$this->redrawControl('main');
	}


	public function actionForgottenPassword(): void
	{
		if ($this->getUser()->isLoggedIn()) {
			$this->redirect(':Front:Home:');
		}
	}


	public function renderForgottenPassword(): void
	{
		$this->redrawControl('main');
	}


	public function actionOut(): void
	{
		$this->getUser()->logout();
		$this->redirect(':Front:Home:');
	}


	protected function createComponentSignInForm(): Form
	{
		return $this->signInFormFactory->create(function() {
			$this->redirect(':Front:Home:');
		});
	}


	protected function createComponentForgottenPasswordForm(): Form
	{
		return $this->forgottenPasswordFormFactory->create(function() {
			$this->flashSuccess('flashes.resetLinkSent');
			$this->redirect('in');
		});
	}
}
