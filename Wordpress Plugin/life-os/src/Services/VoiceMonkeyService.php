<?php

declare(strict_types=1);

namespace LifeOS\Services;

use LifeOS\Support\Options;
use LifeOS\Support\Tables;
use RuntimeException;

final class VoiceMonkeyService
{
    private const BASE_URL = 'https://api-v3.voicemonkey.io';

    public function __construct(
        private readonly Options $options,
        private readonly AuditLogService $auditLogService
    ) {
    }

    public function configured(): bool
    {
        return $this->token() !== '' && $this->defaultTarget() !== '';
    }

    public function ready(): bool
    {
        return (string) $this->options->get('voice_monkey_enabled', '0') === '1' && $this->configured();
    }

    public function sendTestAnnouncement(?string $message = null): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('Voice Monkey token or default target is missing.');
        }

        $payload = [
            'token' => $this->token(),
            'device' => $this->defaultTarget(),
            'speech' => $message ?: 'This is a test announcement from LIFE OS.',
        ];

        $response = $this->request('POST', '/announce', $payload);

        $this->auditLogService->record('voice_monkey_test_sent', 'notification', null, [
            'target' => $this->defaultTarget(),
            'message' => $payload['speech'],
        ]);

        return $response;
    }

    public function processDueAnnouncements(int $limit = 10): array
    {
        global $wpdb;

        if ((string) $this->options->get('voice_monkey_enabled', '0') !== '1' || ! $this->configured()) {
            return [
                'queued' => 0,
                'sent' => 0,
                'failed' => 0,
            ];
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM " . Tables::prefixed('notification_log') . " WHERE channel = 'voice_monkey' AND status IN ('queued', 'retry') ORDER BY created_at ASC LIMIT %d",
                max(1, min(50, $limit))
            ),
            ARRAY_A
        );

        $queued = is_array($rows) ? count($rows) : 0;
        $sent = 0;
        $failed = 0;
        $now = time();

        foreach ((array) $rows as $row) {
            $metadata = is_string($row['metadata_json'] ?? null) ? json_decode((string) $row['metadata_json'], true) : [];
            if (! is_array($metadata)) {
                $metadata = [];
            }

            $scheduledFor = isset($metadata['scheduled_for']) ? strtotime((string) $metadata['scheduled_for']) : strtotime((string) $row['created_at'] . ' UTC');
            if ($scheduledFor !== false && $scheduledFor > $now) {
                continue;
            }

            try {
                $response = $this->request('POST', '/announce', [
                    'token' => $this->token(),
                    'device' => (string) ($metadata['target'] ?? $this->defaultTarget()),
                    'speech' => (string) ($row['message'] ?: $row['title']),
                ]);

                $wpdb->update(
                    Tables::prefixed('notification_log'),
                    [
                        'status' => 'sent',
                        'provider_reference' => isset($response['id']) ? sanitize_text_field((string) $response['id']) : null,
                    ],
                    ['id' => (int) $row['id']],
                    ['%s', '%s'],
                    ['%d']
                );

                if (($metadata['source_type'] ?? '') === 'voice_reminder' && ! empty($metadata['voice_reminder_id'])) {
                    $wpdb->update(
                        Tables::prefixed('voice_reminders'),
                        [
                            'status' => 'sent',
                            'sent_at' => gmdate('Y-m-d H:i:s'),
                            'updated_at' => gmdate('Y-m-d H:i:s'),
                        ],
                        ['id' => (int) $metadata['voice_reminder_id']],
                        ['%s', '%s', '%s'],
                        ['%d']
                    );
                }

                $this->auditLogService->record('voice_monkey_notification_sent', 'notification', (int) $row['id'], [
                    'target' => (string) ($metadata['target'] ?? $this->defaultTarget()),
                    'title' => (string) $row['title'],
                ], (int) $row['wp_user_id']);

                $sent++;
            } catch (RuntimeException $exception) {
                $wpdb->update(
                    Tables::prefixed('notification_log'),
                    [
                        'status' => 'failed',
                        'metadata_json' => wp_json_encode(array_merge($metadata, [
                            'last_error' => sanitize_text_field($exception->getMessage()),
                            'last_attempt_at' => gmdate('c'),
                        ])),
                    ],
                    ['id' => (int) $row['id']],
                    ['%s', '%s'],
                    ['%d']
                );

                $failed++;
            }
        }

        return [
            'queued' => $queued,
            'sent' => $sent,
            'failed' => $failed,
        ];
    }

    public function pendingAnnouncementsForBot(int $limit = 50): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM " . Tables::prefixed('notification_log') . " WHERE channel = 'voice_monkey' AND status IN ('queued', 'retry') ORDER BY created_at ASC LIMIT %d",
                max(1, min(100, $limit))
            ),
            ARRAY_A
        );

        return array_map(function (array $row): array {
            $metadata = is_string($row['metadata_json'] ?? null) ? json_decode((string) $row['metadata_json'], true) : [];
            if (! is_array($metadata)) {
                $metadata = [];
            }

            return [
                'id' => (int) $row['id'],
                'wp_user_id' => (int) $row['wp_user_id'],
                'alert_type' => (string) $row['alert_type'],
                'status' => (string) $row['status'],
                'title' => (string) $row['title'],
                'message' => (string) ($row['message'] ?: $row['title']),
                'target' => (string) ($metadata['target'] ?? $this->defaultTarget()),
                'dedupe_key' => (string) ($row['dedupe_key'] ?? ''),
                'scheduled_for' => (string) ($metadata['scheduled_for'] ?? gmdate('c', strtotime((string) $row['created_at'] . ' UTC') ?: time())),
                'metadata' => $metadata,
                'created_at' => (string) $row['created_at'],
            ];
        }, is_array($rows) ? $rows : []);
    }

    public function markAnnouncementSentByBot(int $notificationId, ?string $providerReference = null): bool
    {
        global $wpdb;

        $row = $this->notificationRow($notificationId);
        if (! $row) {
            return false;
        }

        $updated = $wpdb->update(
            Tables::prefixed('notification_log'),
            [
                'status' => 'sent',
                'provider_reference' => $providerReference ? sanitize_text_field($providerReference) : null,
            ],
            ['id' => $notificationId],
            ['%s', '%s'],
            ['%d']
        );

        $this->markVoiceReminderFromNotification($row, 'sent');

        return $updated !== false;
    }

    public function markAnnouncementFailedByBot(int $notificationId, string $error): bool
    {
        global $wpdb;

        $row = $this->notificationRow($notificationId);
        if (! $row) {
            return false;
        }

        $metadata = is_string($row['metadata_json'] ?? null) ? json_decode((string) $row['metadata_json'], true) : [];
        if (! is_array($metadata)) {
            $metadata = [];
        }

        $metadata['last_error'] = sanitize_text_field($error);
        $metadata['last_attempt_at'] = gmdate('c');
        $updated = $wpdb->update(
            Tables::prefixed('notification_log'),
            [
                'status' => 'failed',
                'metadata_json' => wp_json_encode($metadata),
            ],
            ['id' => $notificationId],
            ['%s', '%s'],
            ['%d']
        );

        return $updated !== false;
    }

    public function botDeliveryConfig(): array
    {
        return [
            'enabled' => (string) $this->options->get('voice_monkey_enabled', '0') === '1',
            'configured' => $this->configured(),
            'token' => $this->token(),
            'default_target' => $this->defaultTarget(),
        ];
    }

    private function request(string $method, string $path, array $payload = []): array
    {
        $response = wp_remote_request(self::BASE_URL . $path, [
            'method' => $method,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => $payload !== [] ? wp_json_encode($payload) : null,
            'timeout' => 20,
        ]);

        if (is_wp_error($response)) {
            throw new RuntimeException($response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if (! is_array($body)) {
            $body = [
                'raw' => (string) wp_remote_retrieve_body($response),
            ];
        }

        if ($status >= 400) {
            $message = (string) ($body['message'] ?? $body['error'] ?? ('Voice Monkey request failed with status ' . $status));
            throw new RuntimeException($message);
        }

        return $body;
    }

    private function token(): string
    {
        return trim((string) $this->options->get('voice_monkey_token', ''));
    }

    private function defaultTarget(): string
    {
        return trim((string) $this->options->get('voice_monkey_default_target', ''));
    }

    private function notificationRow(int $notificationId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM " . Tables::prefixed('notification_log') . ' WHERE id = %d LIMIT 1', $notificationId),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    private function markVoiceReminderFromNotification(array $row, string $status): void
    {
        global $wpdb;

        $metadata = is_string($row['metadata_json'] ?? null) ? json_decode((string) $row['metadata_json'], true) : [];
        if (! is_array($metadata) || ($metadata['source_type'] ?? '') !== 'voice_reminder' || empty($metadata['voice_reminder_id'])) {
            return;
        }

        $wpdb->update(
            Tables::prefixed('voice_reminders'),
            [
                'status' => $status,
                'sent_at' => $status === 'sent' ? gmdate('Y-m-d H:i:s') : null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => (int) $metadata['voice_reminder_id']],
            ['%s', '%s', '%s'],
            ['%d']
        );
    }
}
