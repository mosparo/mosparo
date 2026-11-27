<?php

namespace Mosparo\Command;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Entity\User;
use Mosparo\Enum\AuthSource;
use Mosparo\Helper\PasswordHelper;
use Mosparo\Security\Oidc\OidcManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(name: 'mosparo:user:create')]
class CreateUserCommand extends Command
{
    const AVAILABLE_ROLES = ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_CAN_CREATE_PROJECTS', 'ROLE_CAN_MANAGE_PROJECT_GROUPS'];

    protected EntityManagerInterface $entityManager;

    protected UserPasswordHasherInterface $userPasswordHasher;

    protected ValidatorInterface $validator;

    protected OidcManager $oidcManager;

    public function __construct(EntityManagerInterface $entityManager, UserPasswordHasherInterface $userPasswordHasher, ValidatorInterface $validator, OidcManager $oidcManager)
    {
        parent::__construct();

        $this->entityManager = $entityManager;
        $this->userPasswordHasher = $userPasswordHasher;
        $this->validator = $validator;
        $this->oidcManager = $oidcManager;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Creates a user.')
            ->setHelp('The command creates a user without the setup wizard or the administration interface, so that an installation can be prepared in an automated deployment.')
            ->addArgument('email', InputArgument::REQUIRED, 'The email address of the user, which is also the username.')

            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'The password of the user. The command asks for the password if it is needed and neither this option nor --password-from-stdin is used and the auth method is not OIDC.')
            ->addOption('password-from-stdin', null, InputOption::VALUE_NONE, 'Read the password from the standard input instead of the --password option.')
            ->addOption('role', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, sprintf('The role of the user, usable multiple times (available roles: %s). Every user gets ROLE_USER. Without this option, a new user gets only ROLE_USER, and --update keeps the existing roles.', implode(', ', self::AVAILABLE_ROLES)))
            ->addOption('auth-method', null, InputOption::VALUE_REQUIRED, 'Sets the auth method for a new user. This option can only be used when creating a new user. Possible values: "password" or "oidc_{alias}".')
            ->addOption('update', null, InputOption::VALUE_NONE, 'Update an existing user instead of stopping with an error. The password is changed if --password or --password-from-stdin is used, and the roles if --role is used. Without any of these options, the command asks for a new password.')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $formatter = $this->getHelper('formatter');

        $email = $input->getArgument('email');
        $userRepository = $this->entityManager->getRepository(User::class);

        $user = $userRepository->findOneBy(['email' => $email]);
        $isNewUser = ($user === null);
        $authMethod = $input->getOption('auth-method');

        // A new user always needs a password. An update changes the password only if a password option is used, or if
        // no role is given either, because then the password is the only thing that can be updated.
        $receivedNewPassword = $input->getOption('password') !== null
            || $input->getOption('password-from-stdin');
        $askForNewPassword = !$input->getOption('role');
        $changePassword = $isNewUser
            || $receivedNewPassword
            || $askForNewPassword;

        if (!$isNewUser && !$input->getOption('update')) {
            $output->writeln($formatter->formatBlock([sprintf('The user "%s" exists already. Use --update to change the password or the roles of this user.', $email)], 'error', true));

            return Command::FAILURE;
        }

        if (!$isNewUser && $authMethod) {
            $output->writeln($formatter->formatBlock(['You cannot change the auth method of a user with this command. Please use mosparo:user:update-auth-method.'], 'error', true));

            return Command::FAILURE;
        }

        if (!$isNewUser && $changePassword && $user->getAuthMethod() !== 'password') {
            $output->writeln($formatter->formatBlock(['You cannot change the password of a user that does not use a password as the authentication method. Please use mosparo:user:update-auth-method.'], 'error', true));

            return Command::FAILURE;
        }

        $isOidcAuthMethod = $authMethod && str_starts_with($authMethod, 'oidc_');
        if ($receivedNewPassword && $isOidcAuthMethod) {
            $output->writeln($formatter->formatBlock(['You cannot set a password for an OIDC user. Please use either of the password options or the auth method.'], 'error', true));

            return Command::FAILURE;
        }

        if ($isNewUser) {
            $user = new User();
            $user->setEmail($email);

            if ($authMethod) {
                if ($isOidcAuthMethod) {
                    $user->setAuthSource(AuthSource::REMOTE_OIDC);

                    $oidcClient = $this->oidcManager->getOidcClientForAuthMethod($authMethod, true);
                    if (!$oidcClient) {
                        $output->writeln($formatter->formatBlock(['The specified auth method is not valid since no OIDC client is found.'], 'error', true));

                        return Command::FAILURE;
                    }

                    $authMethod = 'oidc_' . $oidcClient->getKey();
                    $changePassword = false;
                } else if ($authMethod === 'password') {
                    $user->setAuthSource(AuthSource::LOCAL);
                } else {
                    $output->writeln($formatter->formatBlock(['Invalid auth method. Allowed values are "password" or "oidc_{alias}".'], 'error', true));

                    return Command::FAILURE;
                }
            } else {
                $authMethod = 'password';
            }

            $user->setAuthMethod($authMethod);
        }

        try {
            $this->determineRoles($user, $input->getOption('role'));
            $password = $changePassword ? $this->determinePassword($input, $output) : null;
        } catch (\InvalidArgumentException $e) {
            $output->writeln($formatter->formatBlock([$e->getMessage()], 'error', true));

            return Command::FAILURE;
        }

        if ($password !== null) {
            $user->setPassword($this->userPasswordHasher->hashPassword($user, $password));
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

        if ($isNewUser) {
            $this->entityManager->persist($user);
        }

        $this->entityManager->flush();

        if ($isNewUser) {
            $message = sprintf('Created the user "%s" with the roles %s.', $email, implode(', ', $user->getRoles()));
        } else {
            $message = sprintf('Updated the user "%s" with the roles %s.', $email, implode(', ', $user->getRoles()));
        }

        $output->writeln($formatter->formatBlock([$message], 'info', true));

        return Command::SUCCESS;
    }

    protected function determineRoles(User $user, array $roles): void
    {
        if (!$roles) {
            // If no roles were specified in the command, and the user does not have any roles, we add the ROLE_USER as default.
            if (!$user->getRoles()) {
                $user->setRoles(['ROLE_USER']);
            }
            return;
        }

        $invalidRoles = array_diff($roles, self::AVAILABLE_ROLES);
        if ($invalidRoles) {
            throw new \InvalidArgumentException(sprintf('The role(s) %s are not available. Available roles: %s.', implode(', ', $invalidRoles), implode(', ', self::AVAILABLE_ROLES)));
        }

        // A user without ROLE_USER cannot sign in, so every other role needs ROLE_USER.
        if (!in_array('ROLE_USER', $roles)) {
            $roles[] = 'ROLE_USER';
        }

        $user->setRoles(array_values(array_unique($roles)));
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
        } else if ($password === null) {
            if (!$input->isInteractive()) {
                throw new \InvalidArgumentException('Use the --password option or --password-from-stdin if the command runs without an interactive terminal.');
            }

            $question = (new Question('Password: '))
                ->setHidden(true)
                ->setHiddenFallback(false)
            ;

            $password = $this->getHelper('question')->ask($input, $output, $question);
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
