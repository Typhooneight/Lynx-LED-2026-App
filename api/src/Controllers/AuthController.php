<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Response;

/**
 * Auth route stubs — email/password + OAuth land in later phases.
 * No bootstrap admin password is stored in this scaffold.
 */
final class AuthController
{
    public static function login(): void
    {
        Response::json([
            'error' => 'not_implemented',
            'message' => 'Auth login stub — implement email/password sessions next',
            'path' => '/api/auth/login',
        ], 501);
    }

    public static function logout(): void
    {
        Response::json([
            'error' => 'not_implemented',
            'message' => 'Auth logout stub',
            'path' => '/api/auth/logout',
        ], 501);
    }

    public static function me(): void
    {
        Response::json([
            'error' => 'not_implemented',
            'message' => 'Auth me stub — returns session user when implemented',
            'path' => '/api/auth/me',
        ], 501);
    }

    public static function changePassword(): void
    {
        Response::json([
            'error' => 'not_implemented',
            'message' => 'Force password change after bootstrap admin seed (later phase)',
            'path' => '/api/auth/change-password',
        ], 501);
    }
}
