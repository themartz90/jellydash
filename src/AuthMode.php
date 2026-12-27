<?php

declare(strict_types=1);

namespace Mk\Framework;

/**
 * Resolves whether Jellydash login is currently enabled.
 *
 * Explicit AUTH_ENABLED=true in the environment is a hard floor that browser
 * settings cannot turn off. When AUTH_ENABLED is unset or false, owners can
 * toggle login in the database via AppSettings without editing .env or
 * container templates.
 */
final class AuthMode
{
    public const SETTING_KEY = 'auth_enabled';

    public static function envEnforcesLogin(): bool
    {
        return Config::bool('AUTH_ENABLED', false);
    }

    public static function isEnabled(): bool
    {
        if (self::envEnforcesLogin()) {
            return true;
        }

        return AppSettings::get(self::SETTING_KEY) === '1';
    }

    public static function isBrowserManaged(): bool
    {
        return !self::envEnforcesLogin() && AppSettings::get(self::SETTING_KEY) === '1';
    }
}
