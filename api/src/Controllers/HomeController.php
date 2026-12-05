<?php
declare(strict_types=1);

namespace Lynx\Controllers;

use Lynx\Activity;
use Lynx\Auth\AuthService;
use Lynx\Database;
use Lynx\Request;
use Lynx\Response;
use Lynx\SchemaPatch;
use Lynx\Uuid;
use PDO;

/**
 * Session home profile + named locations (iOS home settings).
 */
final class HomeController
{
    /** GET /api/home */
    public static function getHome(): void
    {
        self::ensureDb();
        SchemaPatch::ensureHomeLocations();
        $auth = AuthService::requireUser(null, false);
        $userId = (string) $auth['user']['id'];
        $home = self::loadOrCreateHome($userId);
        $locations = self::listLocationsForUser($userId);
        Response::json([
            'home' => $home,
            'locations' => $locations,
        ]);
    }

    /** PUT /api/home — upsert name + address */
    public static function putHome(): void
    {
        self::ensureDb();
        SchemaPatch::ensureHomeLocations();
        $auth = AuthService::requireUser(null, false);
        $userId = (string) $auth['user']['id'];
        $body = Request::jsonBody();

        $current = self::loadOrCreateHome($userId);
        $name = $current['name'];
        $address = $current['address'];

        if (array_key_exists('name', $body)) {
            if ($body['name'] !== null && !is_string($body['name'])) {
                Response::error('invalid_body', 'name must be a string', 400);
            }
            $trimmed = trim((string) ($body['name'] ?? ''));
            $name = $trimmed === '' ? 'My Home' : $trimmed;
            if (strlen($name) > 128) {
                Response::error('invalid_body', 'name must be 128 characters or fewer', 400);
            }
        }

        if (array_key_exists('address', $body)) {
            if ($body['address'] !== null && !is_string($body['address'])) {
                Response::error('invalid_body', 'address must be a string or null', 400);
            }
            $addr = $body['address'] === null ? null : trim((string) $body['address']);
            $address = ($addr === '') ? null : $addr;
            if ($address !== null && strlen($address) > 512) {
                Response::error('invalid_body', 'address must be 512 characters or fewer', 400);
            }
        }

        $now = self::nowMs();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO user_homes (user_id, name, address, updated_at)
             VALUES (:user_id, :name, :address, :updated_at)
             ON DUPLICATE KEY UPDATE
               name = VALUES(name),
               address = VALUES(address),
               updated_at = VALUES(updated_at)'
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':name' => $name,
            ':address' => $address,
            ':updated_at' => $now,
        ]);

        Activity::log('home.updated', $userId, null, [
            'name' => $name,
        ]);

        Response::json([
            'ok' => true,
            'home' => [
                'name' => $name,
                'address' => $address,
                'updated_at' => $now,
            ],
            'locations' => self::listLocationsForUser($userId),
        ]);
    }

    /** GET /api/home/locations */
    public static function listLocations(): void
    {
        self::ensureDb();
        SchemaPatch::ensureHomeLocations();
        $auth = AuthService::requireUser(null, false);
        $userId = (string) $auth['user']['id'];
        Response::json([
            'locations' => self::listLocationsForUser($userId),
        ]);
    }

    /** POST /api/home/locations — { name } */
    public static function createLocation(): void
    {
        self::ensureDb();
        SchemaPatch::ensureHomeLocations();
        $auth = AuthService::requireUser(null, false);
        $userId = (string) $auth['user']['id'];
        $body = Request::jsonBody();

        $name = isset($body['name']) ? trim((string) $body['name']) : '';
        if ($name === '') {
            Response::error('invalid_body', 'name is required', 400);
        }
        if (strlen($name) > 128) {
            Response::error('invalid_body', 'name must be 128 characters or fewer', 400);
        }

        $pdo = Database::pdo();
        $max = $pdo->prepare(
            'SELECT COALESCE(MAX(sort_order), -1) FROM home_locations WHERE user_id = :user_id'
        );
        $max->execute([':user_id' => $userId]);
        $sort = ((int) $max->fetchColumn()) + 1;

        $id = Uuid::v4();
        $now = self::nowMs();
        $ins = $pdo->prepare(
            'INSERT INTO home_locations (id, user_id, name, sort_order, created_at, updated_at)
             VALUES (:id, :user_id, :name, :sort_order, :created_at, :updated_at)'
        );
        $ins->execute([
            ':id' => $id,
            ':user_id' => $userId,
            ':name' => $name,
            ':sort_order' => $sort,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        Activity::log('home.location_created', $userId, null, [
            'location_id' => $id,
            'name' => $name,
        ]);

        Response::json([
            'ok' => true,
            'location' => [
                'id' => $id,
                'name' => $name,
                'sort_order' => $sort,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ], 201);
    }

    /** PATCH /api/home/locations/{location_id} — { name } */
    public static function patchLocation(): void
    {
        self::ensureDb();
        SchemaPatch::ensureHomeLocations();
        $auth = AuthService::requireUser(null, false);
        $userId = (string) $auth['user']['id'];
        $locationId = self::routeLocationId();
        $row = self::requireOwnedLocation($userId, $locationId);

        $body = Request::jsonBody();
        if (!array_key_exists('name', $body)) {
            Response::error('invalid_body', 'name is required', 400);
        }
        $name = trim((string) $body['name']);
        if ($name === '') {
            Response::error('invalid_body', 'name cannot be empty', 400);
        }
        if (strlen($name) > 128) {
            Response::error('invalid_body', 'name must be 128 characters or fewer', 400);
        }

        $now = self::nowMs();
        $pdo = Database::pdo();
        $upd = $pdo->prepare(
            'UPDATE home_locations SET name = :name, updated_at = :updated_at
             WHERE id = :id AND user_id = :user_id'
        );
        $upd->execute([
            ':name' => $name,
            ':updated_at' => $now,
            ':id' => $locationId,
            ':user_id' => $userId,
        ]);

        Activity::log('home.location_updated', $userId, null, [
            'location_id' => $locationId,
            'name' => $name,
        ]);

        Response::json([
            'ok' => true,
            'location' => [
                'id' => $locationId,
                'name' => $name,
                'sort_order' => (int) $row['sort_order'],
                'created_at' => (int) $row['created_at'],
                'updated_at' => $now,
            ],
        ]);
    }

    /** DELETE /api/home/locations/{location_id} */
    public static function deleteLocation(): void
    {
        self::ensureDb();
        SchemaPatch::ensureHomeLocations();
        $auth = AuthService::requireUser(null, false);
        $userId = (string) $auth['user']['id'];
        $locationId = self::routeLocationId();
        self::requireOwnedLocation($userId, $locationId);

        $pdo = Database::pdo();
        $pdo->prepare(
            'UPDATE devices SET location_id = NULL WHERE location_id = :id'
        )->execute([':id' => $locationId]);

        $del = $pdo->prepare(
            'DELETE FROM home_locations WHERE id = :id AND user_id = :user_id'
        );
        $del->execute([':id' => $locationId, ':user_id' => $userId]);

        Activity::log('home.location_deleted', $userId, null, [
            'location_id' => $locationId,
        ]);

        Response::json(['ok' => true, 'deleted' => $locationId]);
    }

    /** @return array{name: string, address: ?string, updated_at: int} */
    private static function loadOrCreateHome(string $userId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT name, address, updated_at FROM user_homes WHERE user_id = :user_id LIMIT 1'
        );
        $stmt->execute([':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return [
                'name' => (string) $row['name'],
                'address' => $row['address'] !== null ? (string) $row['address'] : null,
                'updated_at' => (int) $row['updated_at'],
            ];
        }

        $now = self::nowMs();
        $ins = $pdo->prepare(
            'INSERT INTO user_homes (user_id, name, address, updated_at)
             VALUES (:user_id, :name, NULL, :updated_at)'
        );
        $ins->execute([
            ':user_id' => $userId,
            ':name' => 'My Home',
            ':updated_at' => $now,
        ]);

        return [
            'name' => 'My Home',
            'address' => null,
            'updated_at' => $now,
        ];
    }

    /** @return list<array{id: string, name: string, sort_order: int, created_at: int, updated_at: int}> */
    private static function listLocationsForUser(string $userId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, name, sort_order, created_at, updated_at
             FROM home_locations
             WHERE user_id = :user_id
             ORDER BY sort_order ASC, name ASC'
        );
        $stmt->execute([':user_id' => $userId]);
        $out = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out[] = [
                'id' => strtolower((string) $row['id']),
                'name' => (string) $row['name'],
                'sort_order' => (int) $row['sort_order'],
                'created_at' => (int) $row['created_at'],
                'updated_at' => (int) $row['updated_at'],
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function requireOwnedLocation(string $userId, string $locationId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, name, sort_order, created_at, updated_at
             FROM home_locations
             WHERE id = :id AND user_id = :user_id
             LIMIT 1'
        );
        $stmt->execute([':id' => $locationId, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            Response::error('not_found', 'Location not found', 404);
        }
        return $row;
    }

    private static function routeLocationId(): string
    {
        $id = Request::routeParam('location_id');
        if ($id === null || !preg_match('/^[0-9a-fA-F-]{36}$/', $id)) {
            Response::error('invalid_location_id', 'location_id path must be a UUID', 400);
        }
        return strtolower($id);
    }

    private static function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    private static function ensureDb(): void
    {
        try {
            Database::pdo();
        } catch (\Throwable) {
            Response::error('db_unavailable', 'Database is not configured or unreachable', 503);
        }
    }
}
