<?php

namespace Mosparo\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Mosparo\Enum\AuthSource;
use Mosparo\Repository\UserRepository;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\Google\TwoFactorInterface;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`', options: ['engine' => 'InnoDB'])]
#[UniqueEntity('email')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, BackupCodeInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id;

    #[ORM\Column(type: 'string', length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    private ?string $email;

    #[ORM\Column(type: 'json')]
    private ?array $roles = [];

    /**
     * @var ?string The hashed password
     */
    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $password;

    #[ORM\Column(name: 'googleAuthenticatorSecret', type: 'encrypted', nullable: true)]
    private ?string $googleAuthenticatorSecret = null;

    #[ORM\Column(type: 'encryptedJson')]
    private ?array $backupCodes = [];

    #[ORM\OneToMany(targetEntity: ProjectMember::class, mappedBy: 'user')]
    private Collection $projectMemberships;

    #[ORM\Column(type: 'encryptedJson')]
    private ?array $configValues = [];

    #[ORM\Column(type: 'smallint', nullable: true, enumType: AuthSource::class)]
    private ?AuthSource $authSource = AuthSource::LOCAL;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $authMethod = 'password';

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $userHandle = null;

    public function __construct()
    {
        $this->projectMemberships = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): self
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUsername(): string
    {
        return (string) $this->email;
    }

    /**
     * Returns the user identifier
     *
     * @return string
     */
    public function getUserIdentifier(): string
    {
        return $this->getUsername();
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        return array_unique($this->roles);
    }

    public function setRoles(array $roles): self
    {
        $this->roles = $roles;

        return $this;
    }

    public function hasRole($roleKey): bool
    {
        return in_array($roleKey, $this->roles);
    }

    public function addRole($roleKey): bool
    {
        if ($this->hasRole($roleKey)) {
            return false;
        }

        $this->roles[] = $roleKey;

        return true;
    }

    public function removeRole($roleKey): bool
    {
        if (!$this->hasRole($roleKey)) {
            return false;
        }

        $index = array_search($roleKey, $this->roles);
        array_splice($this->roles, $index, 1);

        return true;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): self
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Returning a salt is only needed, if you are not using a modern
     * hashing algorithm (e.g. bcrypt or sodium) in your security.yaml.
     *
     * @see UserInterface
     */
    public function getSalt(): ?string
    {
        return null;
    }

    /**
     * @see UserInterface
     */
    public function eraseCredentials(): void
    {
        // If you store any temporary, sensitive data on the user, clear it here
        // $this->plainPassword = null;
    }

    public function isGoogleAuthenticatorEnabled(): bool
    {
        return !empty($this->googleAuthenticatorSecret);
    }

    public function getGoogleAuthenticatorUsername(): string
    {
        return $this->email;
    }

    public function getGoogleAuthenticatorSecret(): ?string
    {
        return $this->googleAuthenticatorSecret;
    }

    public function setGoogleAuthenticatorSecret(?string $googleAuthenticatorSecret): void
    {
        $this->googleAuthenticatorSecret = $googleAuthenticatorSecret;
    }

    /**
     * Check if it is a valid backup code.
     *
     * @param string $code
     *
     * @return bool
     */
    public function isBackupCode(string $code): bool
    {
        return in_array($code, $this->backupCodes ?? [], true);
    }

    /**
     * Invalidate a backup code
     *
     * @param string $code
     */
    public function invalidateBackupCode(string $code): void
    {
        $key = array_search($code, $this->backupCodes ?? [], true);
        if ($key !== false){
            unset($this->backupCodes[$key]);
        }
    }

    /**
     * Add a backup code
     *
     * @param string $backUpCode
     */
    public function addBackupCode(string $backUpCode): void
    {
        if (!in_array($backUpCode, $this->backupCodes ?? [])) {
            $this->backupCodes[] = $backUpCode;
        }
    }

    /**
     * Resets all backup codes
     */
    public function resetBackupCodes(): void
    {
        $this->backupCodes = [];
    }

    /**
     * @return Collection|ProjectMember[]
     */
    public function getProjectMemberships(): Collection
    {
        return $this->projectMemberships;
    }

    public function addProjectMembership(ProjectMember $projectMembership): self
    {
        if (!$this->projectMemberships->contains($projectMembership)) {
            $this->projectMemberships[] = $projectMembership;
            $projectMembership->setUser($this);
        }

        return $this;
    }

    public function removeProjectMembership(ProjectMember $projectMembership): self
    {
        if ($this->projectMemberships->removeElement($projectMembership)) {
            // set the owning side to null (unless already changed)
            if ($projectMembership->getUser() === $this) {
                $projectMembership->setUser(null);
            }
        }

        return $this;
    }

    public function getConfigValues(): ?array
    {
        return $this->configValues;
    }

    public function setConfigValues(array $configValues): self
    {
        $this->configValues = $configValues;

        return $this;
    }

    public function getConfigValue($key)
    {
        if (!isset($this->configValues[$key])) {
            return null;
        }

        return $this->configValues[$key];
    }

    public function setConfigValue($key, $value): self
    {
        $this->configValues[$key] = $value;

        return $this;
    }

    public function getAuthSource(): AuthSource
    {
        return $this->authSource ?? AuthSource::LOCAL;
    }

    public function setAuthSource(AuthSource $authSource): self
    {
        $this->authSource = $authSource;

        return $this;
    }

    public function getAuthMethod(): string
    {
        return $this->authMethod ?? 'password';
    }

    public function setAuthMethod(?string $authMethod): self
    {
        $this->authMethod = $authMethod;

        return $this;
    }

    public function getUserHandle(): ?string
    {
        return $this->userHandle;
    }

    public function setUserHandle(?string $userHandle): self
    {
        $this->userHandle = $userHandle;

        return $this;
    }

    /**
     * This is required to prevent Symfony from storing the whole user object, including all project memberships
     * into the session, which is stored in the database and is limited to 64KB.
     */
    public function __serialize(): array
    {
        return [
            $this->id,
            $this->email,
            hash('crc32c', $this->password ?? ''),
            $this->roles,
            $this->authMethod,
            $this->userHandle
        ];
    }

    public function __unserialize(array $data): void
    {
        // This is a fallback for after the update to v1.4.6.
        if (isset($data["\x00Mosparo\Entity\User\x00id"])) {
            $this->id = $data["\x00Mosparo\Entity\User\x00id"];
            $this->email = $data["\x00Mosparo\Entity\User\x00email"];
            $this->password = $data["\x00Mosparo\Entity\User\x00password"];
            $this->roles = $data["\x00Mosparo\Entity\User\x00roles"];

            return;
        }

        // Fill the array to have 6 items to prevent issues after updating to v1.6.x
        $data = array_pad($data, 6, null);

        [
            $this->id,
            $this->email,
            $this->password,
            $this->roles,
            $this->authMethod,
            $this->userHandle
        ] = $data;
    }
}
