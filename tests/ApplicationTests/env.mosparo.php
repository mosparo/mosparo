<?php

return array (
    'database_system' => 'sqlite',
    'database_driver' => 'pdo_sqlite',
    'mosparo_installed' => true,
    'mosparo_installed_version' => 'test',
    'encryption_key' => 'dead000000000000000000000000000000000000000000000000000000000000',
    'database_path' => __DIR__ . '/test-data.db',
    'oidc0_enabled' => true,
    'oidc0_alias' => 'mosparo-test',
    'oidc0_name' => 'mosparo Test',
    'oidc0_well_known_url' => 'https://example.com/.well-known/openid-configuration',
);
