<?php

namespace Mosparo\Tests\ApplicationTests\Command;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Entity\User;
use Mosparo\Entity\WebauthnCredential;
use Mosparo\Enum\AuthSource;
use Mosparo\Util\TokenGenerator;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;
use Webauthn\TrustPath\EmptyTrustPath;

class UpdateAuthMethodCommandTest extends KernelTestCase
{
    protected Application $application;

    protected function setUp(): void
    {
        $this->application = new Application(self::bootKernel());
    }

    protected function createCommandTester(string $command = 'mosparo:user:update-auth-method'): CommandTester
    {
        return new CommandTester($this->application->find($command));
    }

    protected function findUser(string $email): ?User
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    protected function clearEntityManager(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    public function testSwitchToLocal(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'switch-to-local@mosparo.test',
            '--auth-method' => 'oidc_mosparo-test',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $user = $this->findUser('switch-to-local@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertNull($user->getPassword());

        $user->setUserHandle((new TokenGenerator())->generateShortToken());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'switch-to-local@mosparo.test',
            '--switch-to-local' => true,
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);
        $this->assertStringContainsString('Updated the user "switch-to-local@mosparo.test".', $commandTester->getDisplay());

        $this->clearEntityManager();

        $user = $this->findUser('switch-to-local@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(AuthSource::LOCAL, $user->getAuthSource());
        $this->assertEquals('password', $user->getAuthMethod());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'mosparoPassword'));
        $this->assertNull($user->getUserHandle());
    }

    public function testSwitchToLocalWithStdinPassword(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'switch-to-local-with-pw-from-stdin@mosparo.test',
            '--auth-method' => 'oidc_mosparo-test',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $user = $this->findUser('switch-to-local-with-pw-from-stdin@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertNull($user->getPassword());

        $commandTester = $this->createCommandTester();
        $commandTester->setInputs(['mosparoStdinPassword']);

        $returnCode = $commandTester->execute([
            'email' => 'switch-to-local-with-pw-from-stdin@mosparo.test',
            '--switch-to-local' => true,
            '--password-from-stdin' => true,
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);
        $this->assertStringContainsString('Updated the user "switch-to-local-with-pw-from-stdin@mosparo.test".', $commandTester->getDisplay());

        $this->clearEntityManager();

        $user = $this->findUser('switch-to-local-with-pw-from-stdin@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(AuthSource::LOCAL, $user->getAuthSource());
        $this->assertEquals('password', $user->getAuthMethod());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'mosparoStdinPassword'));
    }

    public function testSwitchToLocalResetWebauthn(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'switch-to-local-reset-webauthn@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $user = $this->findUser('switch-to-local-reset-webauthn@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(['ROLE_USER'], $user->getRoles());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $userHandle = (new TokenGenerator())->generateShortToken();
        $user->setUserHandle($userHandle);
        $user->setAuthMethod('webauthn');
        $webauthCredential = new WebauthnCredential('testCred', 'testCredId', '', [], '', new EmptyTrustPath(), Uuid::v4(), 'testKey', $userHandle, 0);
        $entityManager->persist($webauthCredential);
        $entityManager->flush();

        $commandTester = $this->createCommandTester();

        $this->clearEntityManager();

        $returnCode = $commandTester->execute([
            'email' => 'switch-to-local-reset-webauthn@mosparo.test',
            '--switch-to-local' => true,
            '--password' => 'mosparoPasswordNew',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);
        $this->assertStringContainsString('Updated the user "switch-to-local-reset-webauthn@mosparo.test".', $commandTester->getDisplay());

        $this->clearEntityManager();

        $user = $this->findUser('switch-to-local-reset-webauthn@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(AuthSource::LOCAL, $user->getAuthSource());
        $this->assertEquals('password', $user->getAuthMethod());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'mosparoPasswordNew'));
        $this->assertNull($user->getUserHandle());

        $webauthnCredentialRepository = $entityManager->getRepository(WebauthnCredential::class);
        $this->assertEmpty($webauthnCredentialRepository->findBy(['userHandle' => $userHandle]));
    }

    public function testSwitchToOidc(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'switch-to-oidc@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $user = $this->findUser('switch-to-oidc@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'mosparoPassword'));

        $user->setUserHandle((new TokenGenerator())->generateShortToken());
        $user->setGoogleAuthenticatorSecret((new TokenGenerator())->generateToken());
        $user->addBackupCode('testBackupCode');

        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'switch-to-oidc@mosparo.test',
            '--switch-to-oidc' => 'oidc_mosparo-test',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);
        $this->assertStringContainsString('Updated the user "switch-to-oidc@mosparo.test".', $commandTester->getDisplay());

        $this->clearEntityManager();

        $user = $this->findUser('switch-to-oidc@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(AuthSource::REMOTE_OIDC, $user->getAuthSource());
        $this->assertEquals('oidc_oidc0', $user->getAuthMethod());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertNull($user->getPassword());
        $this->assertEmpty($user->getGoogleAuthenticatorSecret());
        $this->assertFalse($user->isBackupCode('testBackupCode'));
        $this->assertNull($user->getUserHandle());
    }

    public function testResetTwoFactor(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'reset-two-factor@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $user = $this->findUser('reset-two-factor@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(AuthSource::LOCAL, $user->getAuthSource());
        $this->assertEquals('password', $user->getAuthMethod());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'mosparoPassword'));

        $userHandle = (new TokenGenerator())->generateShortToken();
        $user->setUserHandle($userHandle);
        $user->setGoogleAuthenticatorSecret((new TokenGenerator())->generateToken());
        $user->addBackupCode('testBackupCode');

        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'reset-two-factor@mosparo.test',
            '--reset-2fa' => true,
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);
        $this->assertStringContainsString('Updated the user "reset-two-factor@mosparo.test".', $commandTester->getDisplay());

        $this->clearEntityManager();

        $user = $this->findUser('reset-two-factor@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(AuthSource::LOCAL, $user->getAuthSource());
        $this->assertEquals('password', $user->getAuthMethod());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertEmpty($user->getGoogleAuthenticatorSecret());
        $this->assertFalse($user->isBackupCode('testBackupCode'));
        $this->assertEquals($userHandle, $user->getUserHandle());
    }

    public function testResetTwoFactorButKeepWebauthn(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'reset-two-factor-but-keep-webauthn@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $user = $this->findUser('reset-two-factor-but-keep-webauthn@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(AuthSource::LOCAL, $user->getAuthSource());
        $this->assertEquals('password', $user->getAuthMethod());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'mosparoPassword'));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $userHandle = (new TokenGenerator())->generateShortToken();
        $user->setUserHandle($userHandle);
        $user->setAuthMethod('webauthn');
        $user->setGoogleAuthenticatorSecret((new TokenGenerator())->generateToken());
        $user->addBackupCode('testBackupCode');

        $webauthCredential = new WebauthnCredential('testCred', 'testCredId', '', [], '', new EmptyTrustPath(), Uuid::v4(), 'testKey', $userHandle, 0);
        $entityManager->persist($webauthCredential);
        $entityManager->flush();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'reset-two-factor-but-keep-webauthn@mosparo.test',
            '--reset-2fa' => true,
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);
        $this->assertStringContainsString('Updated the user "reset-two-factor-but-keep-webauthn@mosparo.test".', $commandTester->getDisplay());

        $this->clearEntityManager();

        $user = $this->findUser('reset-two-factor-but-keep-webauthn@mosparo.test');

        $this->assertNotNull($user);
        $this->assertEquals(AuthSource::LOCAL, $user->getAuthSource());
        $this->assertEquals('webauthn', $user->getAuthMethod());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertEmpty($user->getGoogleAuthenticatorSecret());
        $this->assertFalse($user->isBackupCode('testBackupCode'));
        $this->assertEquals($userHandle, $user->getUserHandle());

        $webauthnCredentialRepository = $entityManager->getRepository(WebauthnCredential::class);
        $this->assertNotEmpty($webauthnCredentialRepository->findBy(['userHandle' => $userHandle]));
    }

    public function testSwitchToLocalWithNonExistingUser(): void
    {
        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'non-existing-user@mosparo.test',
            '--switch-to-local' => true,
        ]);

        $this->assertEquals(Command::FAILURE, $returnCode);
        $this->assertStringContainsString('The user "non-existing-user@mosparo.test" does not exist.', $commandTester->getDisplay());
    }

    public function testCommandWithoutFunctionalities(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'test-without-functionalities@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'test-without-functionalities@mosparo.test',
        ]);

        $this->assertEquals(Command::FAILURE, $returnCode);
        $this->assertStringContainsString('No functionality specified. Please use either --switch-to-local, --switch-to-oidc, or --reset-2fa.', $commandTester->getDisplay());
    }

    public function testCommandWithTooManyFunctionalities(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'test-with-too-many-functionalities@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'test-with-too-many-functionalities@mosparo.test',
            '--switch-to-local' => true,
            '--reset-2fa' => true,
        ]);

        $this->assertEquals(Command::FAILURE, $returnCode);
        $this->assertStringContainsString('Too many functionalities specified. Please use only one of --switch-to-local, --switch-to-oidc, or --reset-2fa.', $commandTester->getDisplay());
    }

    public function testSwitchToOidcWithPassword(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'test-switch-to-oidc-with-password@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'test-switch-to-oidc-with-password@mosparo.test',
            '--switch-to-oidc' => 'oidc_mosparo-test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::FAILURE, $returnCode);
        $this->assertStringContainsString('You cannot specify a password with the functionalities --switch-to-oidc or --reset-2fa', $commandTester->getDisplay());
    }

    public function testSwitchToLocalWithBothPasswordOptions(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'test-switch-to-local-with-both-pw-options@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'test-switch-to-local-with-both-pw-options@mosparo.test',
            '--switch-to-local' => true,
            '--password' => 'mosparoPassword',
            '--password-from-stdin' => true,
        ]);

        $this->assertEquals(Command::FAILURE, $returnCode);
        $this->assertStringContainsString('Use either the --password option or --password-from-stdin, not both.', $commandTester->getDisplay());
    }

    public function testSwitchToInvalidOidcAuthMethod(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'test-switch-to-invalid-oidc-auth-method@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'test-switch-to-invalid-oidc-auth-method@mosparo.test',
            '--switch-to-oidc' => 'invalid_oidc_mosparo-test',
        ]);

        $this->assertEquals(Command::FAILURE, $returnCode);
        $this->assertStringContainsString('The specified auth method is not valid since it has the wrong format.', $commandTester->getDisplay());
    }

    public function testSwitchToInvalidOidcClient(): void
    {
        $createTester = $this->createCommandTester('mosparo:user:create');
        $returnCode = $createTester->execute([
            'email' => 'test-switch-to-invalid-oidc-client@mosparo.test',
            '--password' => 'mosparoPassword',
        ]);

        $this->assertEquals(Command::SUCCESS, $returnCode);

        $this->clearEntityManager();

        $commandTester = $this->createCommandTester();

        $returnCode = $commandTester->execute([
            'email' => 'test-switch-to-invalid-oidc-client@mosparo.test',
            '--switch-to-oidc' => 'oidc_invalid-test',
        ]);

        $this->assertEquals(Command::FAILURE, $returnCode);
        $this->assertStringContainsString('The specified auth method is not valid since no OIDC client is found.', $commandTester->getDisplay());
    }
}
