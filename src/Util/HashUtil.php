<?php

namespace Mosparo\Util;

use IPLib\Factory;
use IPLib\Range\Subnet;

class HashUtil
{
    public static function hash($value)
    {
        $secret = $_ENV['APP_SECRET'] ?? null;
        if (!$secret) {
            throw new \RuntimeException('App secret not found.');
        }

        return hash_hmac('whirlpool', $value, $secret);
    }

    public static function sha256Hash($value)
    {
        return hash('sha256', $value);
    }

    public static function hashFast($value)
    {
        return hash('xxh128', $value);
    }

    public static function prepareRuleValueHash(string $type, string $value): string
    {
        if (!in_array($type, ['regex', 'uaRegex'])) {
            $value = match ($type) {
                'domain' => trim(mb_strtolower($value), './'),
                'email' => trim(mb_strtolower($value)),
                'url' => UrlUtil::normalizeUrl(mb_strtolower($value)),
                'ipAddress' => Factory::parseAddressString(mb_strtolower($value))?->toString() ?? mb_strtolower($value),
                'subnet' => Subnet::parseString(mb_strtolower($value))?->toString() ?? mb_strtolower($value),
                default => mb_strtolower($value)
            };
        }

        return HashUtil::hashFast($value);
    }
}
