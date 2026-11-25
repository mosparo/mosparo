<?php

namespace Mosparo\Helper;

use Mosparo\Entity\User;
use Mosparo\Exception;
use Mosparo\Repository\ResetPasswordRequestRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Validator\Constraints\PasswordStrength;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

class PasswordHelper
{
    const DEFAULT_MIN_LENGTH = 12;
    const DEFAULT_MIN_STRENGTH = PasswordStrength::STRENGTH_MEDIUM;
    const MINIMUM_PASSWORD_LENGTH = 8;
    const MAXIMUM_PASSWORD_LENGTH = 4096;

    protected ResetPasswordHelperInterface $resetPasswordHelper;

    protected ResetPasswordRequestRepository $resetPasswordRequestRepository;

    protected TranslatorInterface $translator;

    protected MailerInterface $mailer;

    protected MailHelper $mailHelper;

    protected ConfigHelper $configHelper;

    protected BodyRendererInterface $bodyRenderer;

    protected LoggerInterface $logger;

    protected array $deferredEmails = [];

    public function __construct(
        ResetPasswordHelperInterface $resetPasswordHelper,
        ResetPasswordRequestRepository $resetPasswordRequestRepository,
        TranslatorInterface $translator,
        MailerInterface $mailer,
        MailHelper $mailHelper,
        ConfigHelper $configHelper,
        BodyRendererInterface $bodyRenderer,
        LoggerInterface $logger
    ) {
        $this->resetPasswordHelper = $resetPasswordHelper;
        $this->resetPasswordRequestRepository = $resetPasswordRequestRepository;
        $this->translator = $translator;
        $this->mailer = $mailer;
        $this->mailHelper = $mailHelper;
        $this->configHelper = $configHelper;
        $this->bodyRenderer = $bodyRenderer;
        $this->logger = $logger;
    }

    public function sendResetPasswordEmail(User $user, $force = false, bool $afterResponse = false, ?Request $request = null): ResetPasswordToken
    {
        // If forced, remove all existing requests for this user
        if ($force) {
            $resetRequest = $this->resetPasswordRequestRepository->findOneBy([
                'user' => $user
            ]);

            if ($resetRequest !== null) {
                $this->resetPasswordRequestRepository->removeResetPasswordRequest($resetRequest);
            }
        }

        $mosparoOrigin = $this->findMosparoOrigin(!$afterResponse, $request);

        // Create new request
        try {
            $resetToken = $this->resetPasswordHelper->generateResetToken($user);
        } catch (ResetPasswordExceptionInterface $e) {
            throw $e;
        }

        // Send the email to the user
        $email = (new TemplatedEmail())
            ->to($user->getEmail())
            ->subject($this->translator->trans('password.email.subject', [], 'mosparo'))
            ->htmlTemplate('non_http/email/password/email.html.twig')
            ->context([
                'resetToken' => $resetToken,
                'cssCode' => $this->mailHelper->getEmailCssCode(),
                'mosparoOrigin' => $mosparoOrigin,
            ]);

        if ($afterResponse) {
            $this->bodyRenderer->render($email);
            $this->deferredEmails[] = $email;
        } else {
            try {
                $this->mailer->send($email);
            } catch (TransportException $e) {
                // Remove the reset request again since the mail wasn't sent
                $this->resetPasswordHelper->removeResetRequest($resetToken->getToken());

                $this->logger->error('Password reset email could not be sent: ' . $e->getMessage(), ['exception' => $e]);
                throw $e;
            }
        }

        return $resetToken;
    }

    /**
     * Sends the deferred emails after the response was sent (php-fpm), so that neither the duration of the SMTP
     * connection nor an SMTP error is visible to the requester.
     */
    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function sendDeferredEmails(): void
    {
        foreach ($this->deferredEmails as $email) {
            try {
                $this->mailer->send($email);
            } catch (\Throwable $e) {
                $this->logger->error('Deferred password reset email could not be sent: ' . $e->getMessage(), ['exception' => $e]);
            }
        }

        $this->deferredEmails = [];
    }

    public function getMinimumLength(): int
    {
        return max(8, (int) $this->configHelper->getEnvironmentConfigValue('authentication_password_min_length', self::DEFAULT_MIN_LENGTH));
    }

    public function getMinimumStrength(): int
    {
        return (int) $this->configHelper->getEnvironmentConfigValue('authentication_password_min_strength', self::DEFAULT_MIN_STRENGTH);
    }

    public function blockCompromisedPasswords(): bool
    {
        return (bool) $this->configHelper->getEnvironmentConfigValue('authentication_password_block_compromised', false);
    }

    public function canUseResetPasswordFunctionality(): bool
    {
        return (bool) $this->configHelper->getEnvironmentConfigValue('mosparo_url');
    }

    protected function findMosparoOrigin(bool $allowFromRequest, ?Request $request = null): string
    {
        $url = $this->configHelper->getEnvironmentConfigValue('mosparo_url', null);

        if (!$url && $allowFromRequest && $request) {
            return $request->getSchemeAndHttpHost();
        }

        $parsed = parse_url($url);
        if (!isset($parsed['scheme']) || !isset($parsed['host'])) {
            throw new Exception('Cannot find a valid URL');
        }

        $url = $parsed['scheme'] . '://' . $parsed['host'];
        if ($parsed['port'] ?? false) {
            $url .= ':' . $parsed['port'];
        }

        return $url;
    }
}
