<?php
declare(strict_types=1);

use Lynx\Controllers\AdminDeviceController;
use Lynx\Controllers\AdminFirmwareController;
use Lynx\Controllers\AdminOtaController;
use Lynx\Controllers\AuthController;
use Lynx\Controllers\ClaimShareController;
use Lynx\Controllers\DeviceController;
use Lynx\Controllers\DeviceOtaController;
use Lynx\Controllers\HealthController;
use Lynx\Controllers\HomeController;
use Lynx\Controllers\OwnerDeviceController;
use Lynx\Router;

/** @var Router $router */
$router->get('/health', [HealthController::class, 'handle']);
$router->get('/healthz', [HealthController::class, 'handle']);

// Local email/password auth (sessions: Bearer token + optional cookie)
$router->post('/auth/register', [AuthController::class, 'register']);
$router->post('/auth/login', [AuthController::class, 'login']);
$router->post('/auth/logout', [AuthController::class, 'logout']);
$router->get('/auth/me', [AuthController::class, 'me']);
$router->post('/auth/change-password', [AuthController::class, 'changePassword']);
$router->get('/auth/bootstrap', [AuthController::class, 'bootstrapStatus']);
$router->post('/auth/bootstrap', [AuthController::class, 'bootstrapStatus']);

// Google / Apple OAuth (501 until credentials in config.local.php)
$router->get('/auth/oauth/status', [AuthController::class, 'oauthStatus']);
$router->get('/auth/oauth/google', [AuthController::class, 'oauthGoogle']);
$router->get('/auth/oauth/google/callback', [AuthController::class, 'oauthGoogleCallback']);
// Native iOS Google Sign-In (id_token → session JSON)
$router->post('/auth/oauth/google/native', [AuthController::class, 'oauthGoogleNative']);
$router->get('/auth/oauth/apple', [AuthController::class, 'oauthApple']);
$router->post('/auth/oauth/apple/callback', [AuthController::class, 'oauthAppleCallback']);
$router->get('/auth/oauth/apple/callback', [AuthController::class, 'oauthAppleCallback']);
// Native iOS Sign in with Apple (identity_token → session JSON)
$router->post('/auth/oauth/apple/native', [AuthController::class, 'oauthAppleNative']);

// MQTT-style HTTPS device API (not a broker)
$router->post('/device/state', [DeviceController::class, 'state']);
$router->get('/device/cmd', [DeviceController::class, 'cmd']);
$router->post('/device/cmd/ack', [DeviceController::class, 'cmdAck']);
$router->post('/device/lwt', [DeviceController::class, 'lwt']);
$router->post('/device/connection-status', [DeviceController::class, 'connectionStatus']);
// Auto GitHub OTA check (per device_type firmware_repo; SoftAP/offline safe)
$router->get('/device/ota/check', [DeviceOtaController::class, 'check']);

// Claim / share / ownership (session) — iOS QR claim + Remove Device
$router->post('/devices/claim', [ClaimShareController::class, 'claim']);
$router->post('/devices/{device_id}/release', [ClaimShareController::class, 'release']);
$router->post('/devices/{device_id}/shares', [ClaimShareController::class, 'createShare']);
$router->get('/devices/{device_id}/shares', [ClaimShareController::class, 'listShares']);
$router->post('/devices/{device_id}/shares/accept', [ClaimShareController::class, 'acceptShare']);
$router->post('/devices/{device_id}/shares/revoke', [ClaimShareController::class, 'revokeShare']);

// Home profile + locations (session)
$router->get('/home', [HomeController::class, 'getHome']);
$router->put('/home', [HomeController::class, 'putHome']);
$router->get('/home/locations', [HomeController::class, 'listLocations']);
$router->post('/home/locations', [HomeController::class, 'createLocation']);
$router->patch('/home/locations/{location_id}', [HomeController::class, 'patchLocation']);
$router->delete('/home/locations/{location_id}', [HomeController::class, 'deleteLocation']);

// Session owner / share — list, state, presets, fade, settings, commands
$router->get('/devices', [OwnerDeviceController::class, 'listMine']);
$router->get('/devices/{device_id}/state', [OwnerDeviceController::class, 'getState']);
$router->get('/devices/{device_id}/presets', [OwnerDeviceController::class, 'listPresets']);
$router->put('/devices/{device_id}/presets/{slot}', [OwnerDeviceController::class, 'savePreset']);
$router->patch('/devices/{device_id}/fade', [OwnerDeviceController::class, 'setFade']);
$router->patch('/devices/{device_id}/channel-names', [OwnerDeviceController::class, 'setChannelNames']);
$router->put('/devices/{device_id}/colour-groups', [OwnerDeviceController::class, 'putColourGroups']);
$router->post('/devices/{device_id}/colour-cycle', [OwnerDeviceController::class, 'setColourCycle']);
$router->patch('/devices/{device_id}', [OwnerDeviceController::class, 'patchDevice']);
$router->post('/devices/{device_id}/commands', [AdminDeviceController::class, 'enqueueCommand']);

// Admin / operator
$router->get('/admin/devices', [AdminDeviceController::class, 'inventory']);
$router->post('/admin/devices/register', [AdminDeviceController::class, 'register']);
$router->post('/admin/devices/{device_id}/unregister', [AdminDeviceController::class, 'unregister']);
$router->delete('/admin/devices/{device_id}', [AdminDeviceController::class, 'unregister']);
$router->post('/admin/devices/{device_id}/reissue-claim', [AdminDeviceController::class, 'reissueClaim']);
$router->post('/admin/devices/{device_id}/issue-token', [AdminDeviceController::class, 'issueToken']);
$router->post('/admin/devices/{device_id}/commands', [AdminDeviceController::class, 'enqueueCommand']);

// GitHub Releases OTA targets (fleet + per-device pin/hold) + auto-check policy
$router->get('/admin/ota/targets', [AdminOtaController::class, 'listTargets']);
$router->post('/admin/ota/targets', [AdminOtaController::class, 'setTarget']);
$router->post('/admin/ota/targets/{target_id}/nudge', [AdminOtaController::class, 'nudgeTarget']);
$router->post('/admin/ota/targets/{target_id}/deactivate', [AdminOtaController::class, 'deactivateTarget']);
$router->get('/admin/ota/auto', [AdminOtaController::class, 'getAuto']);
$router->put('/admin/ota/auto', [AdminOtaController::class, 'putAuto']);
$router->post('/admin/ota/auto', [AdminOtaController::class, 'putAuto']);

// USB Web Serial flash — list / proxy GitHub Release images (staff workstation)
$router->get('/admin/firmware/releases', [AdminFirmwareController::class, 'listReleases']);
$router->get('/admin/firmware/releases/{tag}/bin', [AdminFirmwareController::class, 'downloadBin']);
$router->get('/admin/firmware/releases/{tag}/flash-parts', [AdminFirmwareController::class, 'flashParts']);
$router->get('/admin/firmware/releases/{tag}/asset', [AdminFirmwareController::class, 'downloadAsset']);
$router->post('/admin/firmware/repositories', [AdminFirmwareController::class, 'addRepository']);
$router->delete('/admin/firmware/repositories/{device_type}', [AdminFirmwareController::class, 'removeRepository']);
$router->post('/admin/firmware/repositories/reset', [AdminFirmwareController::class, 'resetRepositories']);
