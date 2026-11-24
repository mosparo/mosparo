<?php

namespace Mosparo\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Exception;
use Gracious\DoctrineEncryptionBundle\Type\Encrypted as BaseEncrypted;

class Encrypted extends BaseEncrypted
{
    public function convertToPHPValue($value, AbstractPlatform $platform): string
    {
        $decryptedValue = parent::convertToPHPValue($value, $platform);

        // Empty values are never encrypted, so an empty result means that the decryption failed.
        if (!empty($value) && $decryptedValue === '') {
            throw new Exception('Could not decrypt database value of type "encrypted".');
        }

        return $decryptedValue;
    }
}
