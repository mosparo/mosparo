<?php

namespace Mosparo\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Gracious\DoctrineEncryptionBundle\Type\Hashed as BaseHashed;
use Mosparo\Util\HashUtil;

class Hashed extends BaseHashed
{
    public function convertToDatabaseValue($value, AbstractPlatform $platform): string
    {
        return HashUtil::hash($value);
    }
}
