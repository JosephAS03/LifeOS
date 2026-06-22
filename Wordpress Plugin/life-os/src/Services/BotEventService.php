<?php

declare(strict_types=1);

namespace LifeOS\Services;

use LifeOS\Support\Hmac;
use LifeOS\Support\Options;

final class BotEventService
{
    private const EVENT_PATH = '/events';

    public function __construct(
        private readonly Options $options,
        private readonly Hmac $hmac,
        private readonly AuditLogService $auditLogService
    ) {
    }

    public function send(string $eventType, int $userId, array $payload): void
    {
        $url = trim((string) $this->options->get('bot_event_webhook_url', ''));
        $secret = (string) $this->options->get('bot_shared_secret', '');

        if ($url === '' || $secret === '') {
            return;
        }

        $body = wp_json_encode([
            'event_type' => sanitize_key($eventType),
            'wp_user_id' => $userId,
            'timezone' => (string) $this->options->get('timezone', 'America/New_York'),
            'sent_at' => gmdate('c'),
            'payload' => $payload,
        ]);

        if (! is_string($body)) {
            return;
        }

        $timestamp = gmdate('c');
        $nonce = wp_generate_uuid4();
        $signature = $this->hmac->sign($secret, $timestamp, $nonce, 'POST', self::EVENT_PATH, $body);

        $response = wp_remote_post($url, [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-LifeOS-Timestamp' => $timestamp,
                'X-LifeOS-Nonce' => $nonce,
                'X-LifeOS-Signature' => $signature,
                'X-LifeOS-Source' => 'wordpress',
            ],
            'body' => $body,
            'timeout' => 5,
        ]);

        if (is_wp_error($response)) {
            $this->auditLogService->record('bot_event_failed', 'bot_event', null, [
                'event_type' => $eventType,
                'error' => $response->get_error_message(),
            ], $userId);
            return;
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status >= 400) {
            $this->auditLogService->record('bot_event_failed', 'bot_event', null, [
                'event_type' => $eventType,
                'status' => $status,
            ], $userId);
        }
    }
}
