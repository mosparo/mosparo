<?php

namespace Mosparo\Command;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Entity\User;
use Mosparo\Enum\AuthSource;
use Mosparo\Helper\PasswordHelper;
use Mosparo\Helper\WebauthnHelper;
use Mosparo\Security\Oidc\OidcManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(name: 'mosparo:user:update-auth-method')]
class UpdateAuthMethodCommand extends Command
{
    protected EntityManagerInterface $entityManager;

    protected UserPasswordHasherInterface $userPasswordHasher;

    protected ValidatorInterface $validator;

    protected OidcManager $oidcManager;

    protected WebauthnHelper $webauthnHelper;

    public function __construct(
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $userPasswordHasher,
        ValidatorInterface $validator,
        OidcManager $oidcManager,
        WebauthnHelper $webauthnHelper
    ) {
        parent::__construct();

        $this->entityManager = $entityManager;
        $this->userPasswordHasher = $userPasswordHasher;
        $this->validator = $validator;
        $this->oidcManager = $oidcManager;
        $this->webauthnHelper = $webauthnHelper;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Updates the auth method of a user.')
            ->setHelp('The command updates a user\'s auth method; for example, if you want to set the auth method with automation, or if you need to reset a user\'s method after the user lost the passkey, 2FA devices, or the OIDC identity provider is offline.')
            ->addArgument('email', InputArgument::REQUIRED, 'The email address of the user, which is also the username.')

            ->addOption('switch-to-local', null, InputOption::VALUE_NONE, 'Switches the user back to the password authentication. You need to specify a new password. One of --password or --password-from-stdin is required.')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'The password of the user.')
            ->addOption('password-from-stdin', null, InputOption::VALUE_NONE, 'Read the password from the standard input instead of the --password option.')

            ->addOption('switch-to-oidc', null, InputOption::VALUE_REQUIRED, 'Switches the auth method to the given OIDC client. Specify the OIDC client in the format "oidc_{alias}".')

            ->addOption('reset-2fa', null, InputOption::VALUE_NONE, 'Resets the two-factor authentication of an user. This option leaves everything else as it is.')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $formatter = $this->getHelper('formatter');

        $email = $input->getArgument('email');
        $userRepository = $this->entityManager->getRepository(User::class);

        $user = $userRepository->findOneBy(['email' => $email]);

        if (!$user) {
            $output->writeln($formatter->formatBlock([sprintf('The user "%s" does not exist.', $email)], 'error', true));

            return Command::FAILURE;
        }

        $options = ['switch-to-local', 'switch-to-oidc', 'reset-2fa'];
        $optionCount = 0;
        foreach ($options as $option) {
            if ($input->getOption($option)) {
                $optionCount++;
            }
        }
        if ($optionCount === 0) {
            $output->writeln($formatter->formatBlock(['No functionality specified. Please use either --switch-to-local, --switch-to-oidc, or --reset-2fa.'], 'error', true));

            return Command::FAILURE;
        } else if ($optionCount > 1) {
            $output->writeln($formatter->formatBlock(['Too many functionalities specified. Please use only one of --switch-to-local, --switch-to-oidc, or --reset-2fa.'], 'error', true));

            return Command::FAILURE;
        }

        if (!$input->getOption('switch-to-local') && ($input->getOption('password') || $input->getOption('password-from-stdin'))) {
            $output->writeln($formatter->formatBlock(['You cannot specify a password with the functionalities --switch-to-oidc or --reset-2fa.'], 'error', true));

            return Command::FAILURE;
        }

        $resetWebauthn = false;
        if ($input->getOption('switch-to-local')) {
            $user->setAuthSource(AuthSource::LOCAL);
            $user->setAuthMethod('password');

            try {
                $password = $this->determinePassword($input, $output);
            } catch (\InvalidArgumentException $e) {
                $output->writeln($formatter->formatBlock([$e->getMessage()], 'error', true));

                return Command::FAILURE;
            }

            $user->setPassword($this->userPasswordHasher->hashPassword($user, $password));

            $resetWebauthn = true;
        } else if ($input->getOption('switch-to-oidc')) {
            $authMethod = $input->getOption('switch-to-oidc');
            if (!str_starts_with($authMethod, 'oidc_')) {
                $output->writeln($formatter->formatBlock(['The specified auth method is not valid since it has the wrong format.'], 'error', true));

                return Command::FAILURE;
            }

            $oidcClient = $this->oidcManager->getOidcClientForAuthMethod($authMethod, true);
            if (!$oidcClient) {
                $output->writeln($formatter->formatBlock(['The specified auth method is not valid since no OIDC client is found.'], 'error', true));

                return Command::FAILURE;
            }

            $user->setAuthSource(AuthSource::REMOTE_OIDC);
            $user->setAuthMethod('oidc_' . $oidcClient->getKey());

            $user->setPassword(null);
            $user->setGoogleAuthenticatorSecret(null);
            $user->resetBackupCodes();

            $resetWebauthn = true;
        } else if ($input->getOption('reset-2fa')) {
            $user->setGoogleAuthenticatorSecret(null);
            $user->resetBackupCodes();
        }

        $violations = $this->validator->validate($user);
        if (count($violations) > 0) {
            $messages = [];
            foreach ($violations as $violation) {
                $messages[] = sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
            }

            $output->writeln($formatter->formatBlock($messages, 'error', true));

            return Command::FAILURE;
        }

        // Reset Webauthn keys
        if ($resetWebauthn) {
            $this->webauthnHelper->resetWebauthnKeys($user);
            $user->setUserHandle(null);
        }

        $this->entityManager->flush();

        $output->writeln($formatter->formatBlock([sprintf('Updated the user "%s".', $email)], 'info', true));

        return Command::SUCCESS;
    }

    protected function determinePassword(InputInterface $input, OutputInterface $output): string
    {
        $password = $input->getOption('password');
        $passwordFromStdin = $input->getOption('password-from-stdin');

        if ($password !== null && $passwordFromStdin) {
            throw new \InvalidArgumentException('Use either the --password option or --password-from-stdin, not both.');
        }

        if ($passwordFromStdin) {
            $stream = ($input instanceof StreamableInputInterface) ? $input->getStream() : null;
            $password = fgets($stream ?? STDIN);

            if ($password === false) {
                throw new \InvalidArgumentException('No password was found on the standard input.');
            }

            // Remove the line break of the piped line, but keep spaces, which can be part of the password.
            $password = preg_replace('/\r?\n$/', '', $password);
        }

        if ($password === null || $password === '') {
            throw new \InvalidArgumentException('The password cannot be empty.');
        }

        // The password form counts the characters of the password as well, not the bytes.
        $passwordLength = mb_strlen($password);
        if ($passwordLength < PasswordHelper::MINIMUM_PASSWORD_LENGTH || $passwordLength > PasswordHelper::MAXIMUM_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(sprintf('The password must be between %d and %d characters long.', PasswordHelper::MINIMUM_PASSWORD_LENGTH, PasswordHelper::MAXIMUM_PASSWORD_LENGTH));
        }

        return $password;
    }
}
