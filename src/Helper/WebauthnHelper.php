<?php

namespace Mosparo\Helper;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Entity\User;
use Mosparo\Repository\WebauthnCredentialRepository;

class WebauthnHelper
{
    protected EntityManagerInterface $entityManager;

    protected WebauthnCredentialRepository $webauthnCredentialRepository;

    public function __construct(EntityManagerInterface $entityManager, WebauthnCredentialRepository $webauthnCredentialRepository)
    {
        $this->entityManager = $entityManager;
        $this->webauthnCredentialRepository = $webauthnCredentialRepository;
    }

    public function resetWebauthnKeys(User $user): void
    {
        if (!$user->getUserHandle()) {
            return;
        }

        $credentials = $this->webauthnCredentialRepository->findBy(['userHandle' => $user->getUserHandle()]);

        foreach ($credentials as $credential) {
            $this->entityManager->remove($credential);
        }
    }
}
