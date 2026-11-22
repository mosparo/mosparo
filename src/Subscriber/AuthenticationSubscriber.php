<?php

namespace Mosparo\Subscriber;

use DateInterval;
use DateTime;
use Mosparo\Entity\User;
use Mosparo\Helper\ConfigHelper;
use Mosparo\Helper\InterfaceHelper;
use Mosparo\Helper\LocaleHelper;
use Mosparo\Security\Voter\RecentlyAuthenticatedVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Exception\AuthenticationExpiredException;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

class AuthenticationSubscriber implements EventSubscriberInterface
{
    use TargetPathTrait;

    const SESSION_EXPIRED_AFTER_SESSION_KEY = 'expiredAfter';

    const DEFAULT_SESSION_DURATION = 120;

    protected Security $security;

    protected LocaleHelper $localeHelper;

    protected InterfaceHelper $interfaceHelper;

    protected ConfigHelper $configHelper;

    public function __construct(Security $security, LocaleHelper $localeHelper, InterfaceHelper $interfaceHelper, ConfigHelper $configHelper)
    {
        $this->security = $security;
        $this->localeHelper = $localeHelper;
        $this->interfaceHelper = $interfaceHelper;
        $this->configHelper = $configHelper;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => [['onLoginSuccess', 20]],
            RequestEvent::class => [['onKernelRequest', 7]],
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();

        if (!($event->getUser() instanceof User)) {
            return;
        }

        $this->localeHelper->storeUserSettingsInSession($request->getSession(), $event->getUser());
        $this->interfaceHelper->storeUserSettingsInSession($request->getSession(), $event->getUser());

        // Set the authentication timestamp
        $request->getSession()->set(RecentlyAuthenticatedVoter::SESSION_KEY, new DateTime());

        $maxSessionDuration = $this->configHelper->getEnvironmentConfigValue('authentication_max_session_duration', self::DEFAULT_SESSION_DURATION);
        $request->getSession()->set(self::SESSION_EXPIRED_AFTER_SESSION_KEY, (new DateTime())->add(new DateInterval(sprintf('PT%dM', $maxSessionDuration))));
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$this->security->getUser() || !$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $session = $request->getSession();
        $expiredAfter = $session->get(self::SESSION_EXPIRED_AFTER_SESSION_KEY);

        if (!$expiredAfter || $expiredAfter < new DateTime()) {
            if ($expiredAfter && $request->getMethod() === 'POST' && new DateTime() < (clone $expiredAfter)->add(new DateInterval('PT5M'))) {
                return;
            }

            $this->security->logout(false);

            // The firewall saves the target path (GET only) and redirects to the login page
            throw new AuthenticationExpiredException();
        }
    }
}
