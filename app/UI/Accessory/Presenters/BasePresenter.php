<?php

declare(strict_types=1);

namespace App\UI\Accessory\Presenters;

use App\Core\Version;
use App\Model\Languages\Languages;
use App\Model\Users\User;
use Flexsyscz\Application\UI\Presenters\Presenter;
use Flexsyscz\Security\User\LoggedUser;


/**
 * @property-read BaseTemplate $template
 */
abstract class BasePresenter extends Presenter
{
	use PresenterCompositionTrait;

	private Version $version;


	final public function injectVersion(Version $version): void
	{
		$this->version = $version;
	}


	public function checkRequirements(mixed $element): void
	{
		if (method_exists($this, 'checkPermissions')) {
			if (!$this->checkPermissions($element)) {
				$this->registerDefaultTranslations();
				if ($this->getUser()->isLoggedIn()) {
					$this->flashError('!app.flashes.notAuthorized');
				}
				$this->redirect(':Front:Sign:in');
			}
		}

		parent::checkRequirements($element);
	}


	public function beforeRender(): void
	{
		parent::beforeRender();

		$user = $this->getUser();

		$userEntity = $user instanceof LoggedUser ? $user->getEntity() : null;

		$this->template->user = $user;
		$this->template->userEntity = $userEntity instanceof User ? $userEntity : null;
		$this->template->identity = $user->getIdentity();

		$language = Languages::tryFrom($this->translatorNamespace->translator->getLanguage());
		$this->template->language = $language;
		$this->template->version = $this->version;

		if (method_exists($this, 'setJsScope')) {
			$this->setJsScope();
		}
	}
}
