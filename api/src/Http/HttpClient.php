<?php
declare(strict_types=1);

namespace Lynx\Http;

/**
 * Minimal HTTPS client for Ace Host (curl preferred, stream fallback).
 */
final class HttpClient
{
    /**
     * @param array<string, string> $headers
     * @param array<string, string>|string|null $form
     * @return array{status: int, body: string, json: array<string, mixed>|null}
     */
    public static function request(
        string $method,
        string $url,
        array $headers = [],
        array|string|null $form = null,
        int $timeoutSec = 20
    ): array {
        $method = strtoupper($method);
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }

        $body = null;
        if ($form !== null) {
            if (is_array($form)) {
                $body = http_build_query($form);
                $headerLines[] = 'Content-Type: application/x-www-form-urlencoded';
            } else {
                $body = $form;
            }
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['status' => 0, 'body' => '', 'json' => null];
            }
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => $timeoutSec,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $raw = is_string($raw) ? $raw : '';
        } else {
            $opts = [
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headerLines),
                    'timeout' => $timeoutSec,
                    'ignore_errors' => true,
                ],
            ];
            if ($body !== null) {
                $opts['http']['content'] = $body;
            }
            $raw = @file_get_contents($url, false, stream_context_create($opts));
            $raw = is_string($raw) ? $raw : '';
            $status = 0;
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
                $status = (int) $m[1];
            }
        }

        $json = null;
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $json = $decoded;
            }
        }

        return ['status' => $status, 'body' => $raw, 'json' => $json];
    }
}
