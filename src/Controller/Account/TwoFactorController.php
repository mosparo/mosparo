<?php

namespace Mosparo\Controller\Account;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Enum\AuthSource;
use Mosparo\Util\TokenGenerator;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Google\GoogleAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/account/two-factor')]
class TwoFactorController extends AbstractController
{
    protected TranslatorInterface $translator;

    public function __construct(TranslatorInterface $translator)
    {
        $this->translator = $translator;
    }

    #[Route('/status', name: 'account_two_factor_status')]
    public function status(): Response
    {
        /** @var \Mosparo\Entity\User $user */
        $user = $this->getUser();

        if ($user->getAuthSource() !== AuthSource::LOCAL || $user->getAuthMethod() !== 'password') {
            return $this->redirectToRoute('account_overview');
        }

        if (!$user->isGoogleAuthenticatorEnabled()) {
            return $this->redirectToRoute('account_two_factor_start');
        }

        return $this->render('account/two-factor-authentication/status.html.twig');
    }

    #[Route('/start', name: 'account_two_factor_start')]
    #[Route('/start/force', name: 'account_two_factor_start_force', methods: ['POST'], defaults: ['_reauth_target_route' => 'account_two_factor_status'])]
    public function start(Request $request, GoogleAuthenticatorInterface $googleAuthenticator): Response
    {
        /** @var \Mosparo\Entity\User $user */
        $user = $this->getUser();

        if ($user->getAuthSource() !== AuthSource::LOCAL || $user->getAuthMethod() !== 'password') {
            return $this->redirectToRoute('account_overview');
        }

        if ($request->attributes->get('_route') === 'account_two_factor_start_force' && !$this->isCsrfTokenValid('set_up_2fa_force', $request->request->get('tfa-token'))) {
            throw $this->createAccessDeniedException();
        }

        if ($user->isGoogleAuthenticatorEnabled() && $request->attributes->get('_route') !== 'account_two_factor_start_force') {
            return $this->redirectToRoute('account_two_factor_status');
        } else {
            $form = $this->createQrCodeForm();
            $secret = $request->getSession()->get('googleAuthenticatorSecret') ?? $googleAuthenticator->generateSecret();
            $user->setGoogleAuthenticatorSecret($secret);

            $request->getSession()->set('googleAuthenticatorSecret', $secret);

            $qrCodeContent = $googleAuthenticator->getQRContent($user);

            return $this->render('account/two-factor-authentication/start.html.twig', [
                'form' => $form->createView(),
                'secret' => $secret,
                'qrCodeContent' => $qrCodeContent,
            ]);
        }
    }

    #[Route('/verify', name: 'account_two_factor_verify', methods: ['POST'], defaults: ['_reauth_target_route' => 'account_two_factor_start'])]
    public function verify(Request $request): Response
    {
        /** @var \Mosparo\Entity\User $user */
        $user = $this->getUser();

        if ($user->getAuthSource() !== AuthSource::LOCAL || $user->getAuthMethod() !== 'password') {
            return $this->redirectToRoute('account_overview');
        }

        $form = $this->createQrCodeForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $verifyForm = $this->createVerifyForm();

            return $this->render('account/two-factor-authentication/verify.html.twig', [
                'form' => $verifyForm->createView(),
            ]);
        }

        return $this->redirectToRoute('account_two_factor_status');
    }

    #[Route('/backup-codes', name: 'account_two_factor_backup_codes', methods: ['POST'], defaults: ['_reauth_target_route' => 'account_two_factor_start'])]
    public function backupCodes(Request $request, EntityManagerInterface $entityManager, GoogleAuthenticatorInterface $googleAuthenticator): Response
    {
        /** @var \Mosparo\Entity\User $user */
        $user = $this->getUser();

        if ($user->getAuthSource() !== AuthSource::LOCAL || $user->getAuthMethod() !== 'password') {
            return $this->redirectToRoute('account_overview');
        }

        $form = $this->createVerifyForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (!$request->getSession()->has('googleAuthenticatorSecret')) {
                return $this->redirectToRoute('account_two_factor_status');
            }

            $secret = $request->getSession()->get('googleAuthenticatorSecret');
            $token = $form->get('token')->getData();

            /** @var \Mosparo\Entity\User $user */
            $user = $this->getUser();
            $user->setGoogleAuthenticatorSecret($secret);

            // If the verification fails, we show the form again so the user can enter another code.
            if (!$googleAuthenticator->checkCode($user, $token)) {
                $form->addError(new FormError($this->translator->trans('account.twoFactor.verify.invalidCode', [], 'mosparo')));

                return $this->render('account/two-factor-authentication/verify.html.twig', [
                    'form' => $form->createView(),
                ]);
            }

            // Generate the backup codes
            $backupCodes = $this->generateBackupCodes();

            // Save the secret
            $entityManager->flush();

            $request->getSession()->remove('googleAuthenticatorSecret');

            return $this->render('account/two-factor-authentication/backup-codes.html.twig', [
                'backupCodes' => $backupCodes
            ]);
        }

        return $this->redirectToRoute('account_two_factor_status');
    }

    #[Route('/reset-backup-codes', name: 'account_two_factor_reset_backup_codes', methods: ['POST'], defaults: ['_reauth_target_route' => 'account_two_factor_status'])]
    public function resetBackupCodes(Request $request, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('reset_backup_codes', $request->request->get('tfa-token'))) {
            throw $this->createAccessDeniedException();
        }

        /** @var \Mosparo\Entity\User $user */
        $user = $this->getUser();

        if ($user->getAuthSource() !== AuthSource::LOCAL || $user->getAuthMethod() !== 'password') {
            return $this->redirectToRoute('account_overview');
        }

        // Generate the backup codes
        $backupCodes = $this->generateBackupCodes();

        // Save the secret
        $entityManager->flush();

        return $this->render('account/two-factor-authentication/backup-codes.html.twig', [
            'backupCodes' => $backupCodes
        ]);
    }

    #[Route('/disable', name: 'account_two_factor_disable', methods: ['POST'], defaults: ['_reauth_target_route' => 'account_two_factor_status'])]
    public function disable(Request $request, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('disable_2fa', $request->request->get('tfa-token'))) {
            throw $this->createAccessDeniedException();
        }

        /** @var \Mosparo\Entity\User $user */
        $user = $this->getUser();

        if ($user->getAuthSource() !== AuthSource::LOCAL || $user->getAuthMethod() !== 'password') {
            return $this->redirectToRoute('account_overview');
        }

        $user->setGoogleAuthenticatorSecret(null);
        $user->resetBackupCodes();

        $entityManager->flush();

        $session = $request->getSession();
        $session->getFlashBag()->add(
            'success',
            $this->translator->trans(
                'account.twoFactor.message.successfullyDisabled',
                [],
                'mosparo'
            )
        );

        return $this->redirectToRoute('account_overview');
    }

    protected function generateBackupCodes(): array
    {
        /** @var \Mosparo\Entity\User $user */
        $user = $this->getUser();
        $user->resetBackupCodes();
        $backupCodes = [];
        $tokenGenerator = new TokenGenerator();

        for ($i = 0; $i < 4; $i++) {
            $code = $tokenGenerator->generateShortToken();
            $backupCodes[] = $code;
            $user->addBackupCode($code);
        }

        return $backupCodes;
    }

    protected function createQrCodeForm(): FormInterface
    {
        return $this->createFormBuilder([], ['translation_domain' => 'mosparo'])
            ->setAction($this->generateUrl('account_two_factor_verify'))
            ->getForm();
    }

    protected function createVerifyForm(): FormInterface
    {
        return $this->createFormBuilder([], ['translation_domain' => 'mosparo'])
            ->setAction($this->generateUrl('account_two_factor_backup_codes'))
            ->add('token', TextType::class, ['attr' => [
                'autocomplete' => 'one-time-code',
                'autofocus' => 'autofocus',
                'inputmode' => 'numeric',
                'pattern' => '[0-9]*',
            ]])
            ->getForm();
    }
}
