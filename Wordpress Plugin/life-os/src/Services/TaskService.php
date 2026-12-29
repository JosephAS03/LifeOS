<?php

declare(strict_types=1);

namespace LifeOS\Services;

use DateTimeImmutable;
use DateTimeZone;
use LifeOS\Repositories\TimelineRepository;
use LifeOS\Support\Tables;

final class TaskService
{
    private const DEFAULT_DECAY_AFTER_HOURS = 12.0;
    private const DEFAULT_RECURRING_SEEN_AT_HOURS = 4.0;

    public function __construct(
        private readonly TimelineRepository $timelineRepository,
        private readonly AuditLogService $auditLogService
    ) {
    }

    private ?BotEventService $botEventService = null;
    private ?bool $taskStatusColumnsReady = null;

    public function setBotEventService(BotEventService $botEventService): void
    {
        $this->botEventService = $botEventService;
    }

    public function listTasks(int $userId, ?string $status = null, int $limit = 100): array
    {
        global $wpdb;

        $tasksTable = Tables::prefixed('tasks');
        $groupsTable = Tables::prefixed('task_groups');
        $limit = max(1, min(500, $limit));

        $select = "SELECT t.*, g.name AS group_name, g.type AS group_type, g.notification_condition AS group_notification_condition FROM {$tasksTable} t LEFT JOIN {$groupsTable} g ON g.id = t.group_id";
        if ($status) {
            $sql = $wpdb->prepare(
                $select . " WHERE t.wp_user_id = %d AND t.status = %s ORDER BY COALESCE(g.name, ''), COALESCE(t.due_at, t.created_at) ASC LIMIT %d",
                $userId,
                sanitize_key($status),
                $limit
            );
        } else {
            $sql = $wpdb->prepare(
                $select . " WHERE t.wp_user_id = %d ORDER BY FIELD(t.status, 'pending', 'decayed', 'completed', 'cancelled'), COALESCE(g.name, ''), COALESCE(t.due_at, t.created_at) ASC LIMIT %d",
                $userId,
                $limit
            );
        }

        $rows = $wpdb->get_results($sql, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    public function listChecklistTasks(int $userId, int $limit = 500): array
    {
        global $wpdb;

        if (! $this->hasTaskStatusColumns()) {
            return array_values(array_filter(
                $this->listTasks($userId, null, $limit),
                static fn (array $task): bool => in_array((string) ($task['status'] ?? ''), ['pending', 'completed'], true)
            ));
        }

        $tasksTable = Tables::prefixed('tasks');
        $groupsTable = Tables::prefixed('task_groups');
        $limit = max(1, min(500, $limit));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.*, g.name AS group_name, g.type AS group_type, g.notification_condition AS group_notification_condition FROM {$tasksTable} t LEFT JOIN {$groupsTable} g ON g.id = t.group_id WHERE t.wp_user_id = %d AND t.status <> 'cancelled' AND t.visibility_status = 'visible' AND t.completion_status IN ('incomplete', 'completed') ORDER BY COALESCE(g.name, ''), COALESCE(t.due_at, t.created_at), t.id ASC LIMIT %d",
                $userId,
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    public function taskCompletionStatus(array $task): string
    {
        $status = isset($task['completion_status']) ? sanitize_key((string) $task['completion_status']) : '';
        if (in_array($status, ['incomplete', 'completed'], true)) {
            return $status;
        }

        return (string) ($task['status'] ?? '') === 'completed' || ! empty($task['completed_at'])
            ? 'completed'
            : 'incomplete';
    }

    public function taskVisibilityStatus(array $task): string
    {
        $status = isset($task['visibility_status']) ? sanitize_key((string) $task['visibility_status']) : '';
        if (in_array($status, ['visible', 'decayed'], true)) {
            return $status;
        }

        return (string) ($task['status'] ?? '') === 'decayed' ? 'decayed' : 'visible';
    }

    public function isTaskComplete(array $task): bool
    {
        return $this->taskCompletionStatus($task) === 'completed';
    }

    public function isTaskIncomplete(array $task): bool
    {
        return $this->taskCompletionStatus($task) === 'incomplete';
    }

    public function isTaskVisible(array $task): bool
    {
        return (string) ($task['status'] ?? '') !== 'cancelled'
            && $this->taskVisibilityStatus($task) === 'visible';
    }

    public function createTask(int $userId, array $payload, string $source = 'manual'): array
    {
        global $wpdb;

        $now = gmdate('Y-m-d H:i:s');
        $table = Tables::prefixed('tasks');
        $title = sanitize_text_field((string) ($payload['title'] ?? ''));
        $description = isset($payload['description']) ? sanitize_textarea_field((string) $payload['description']) : null;
        $dueAt = $this->normalizeOptionalDateTime($payload['due_at'] ?? null);
        $decayHours = $this->resolveDecayHours($payload, $dueAt);
        $priority = $this->sanitizePriority((string) ($payload['priority'] ?? 'normal'));
        $recurrenceKey = isset($payload['recurrence_key']) ? sanitize_text_field((string) $payload['recurrence_key']) : null;
        $groupId = $this->resolveTaskGroupId($userId, $payload, $recurrenceKey !== null || $source === 'recurring_task');
        $metadata = $this->taskMetadata($payload, $source);

        $insert = [
            'wp_user_id' => $userId,
            'group_id' => $groupId,
            'title' => $title,
            'description' => $description,
            'status' => 'pending',
            'due_at' => $dueAt,
            'decay_after_hours' => $this->decimalForDb($decayHours),
            'priority' => $priority,
            'source' => sanitize_key($source),
            'recurrence_key' => $recurrenceKey ?: null,
            'metadata_json' => wp_json_encode($metadata),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $formats = ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'];

        if ($this->hasTaskStatusColumns()) {
            $insert['completion_status'] = 'incomplete';
            $insert['visibility_status'] = 'visible';
            $formats[] = '%s';
            $formats[] = '%s';
        }

        $wpdb->insert($table, $insert, $formats);

        $taskId = (int) $wpdb->insert_id;

        $this->timelineRepository->upsert('task', $taskId, [
            'wp_user_id' => $userId,
            'domain' => 'tasks',
            'title' => $title,
            'summary' => $description,
            'occurred_at' => $dueAt,
            'start_at' => $dueAt,
            'precision_type' => $dueAt ? 'exact' : 'open_ended',
            'source' => $source,
            'metadata' => [
                'status' => 'pending',
                'priority' => $priority,
                'decay_after_hours' => $decayHours,
                'recurrence_key' => $recurrenceKey,
                'group_id' => $groupId,
            ],
        ]);

        $this->auditLogService->record('task_created', 'task', $taskId, [
            'title' => $title,
            'due_at' => $dueAt,
            'decay_after_hours' => $decayHours,
            'group_id' => $groupId,
            'source' => $source,
        ], $userId);

        $task = $this->getTask($taskId) ?: [];
        $this->notifyBot('task_created', $userId, ['task' => $task]);

        return $task;
    }

    public function updateTask(int $taskId, int $userId, array $payload, string $source = 'manual'): ?array
    {
        global $wpdb;

        $task = $this->getTask($taskId);
        if (! $task || (int) $task['wp_user_id'] !== $userId) {
            return null;
        }

        $updates = ['updated_at' => gmdate('Y-m-d H:i:s')];
        $formats = ['%s'];

        if (array_key_exists('title', $payload)) {
            $updates['title'] = sanitize_text_field((string) $payload['title']);
            $formats[] = '%s';
        }

        if (array_key_exists('description', $payload)) {
            $updates['description'] = sanitize_textarea_field((string) $payload['description']);
            $formats[] = '%s';
        }

        if (array_key_exists('priority', $payload)) {
            $updates['priority'] = $this->sanitizePriority((string) $payload['priority']);
            $formats[] = '%s';
        }

        if (array_key_exists('group_id', $payload)) {
            $updates['group_id'] = $this->sanitizeExistingGroupId($userId, (int) $payload['group_id']);
            $formats[] = '%d';
        }

        if (array_key_exists('due_at', $payload)) {
            $updates['due_at'] = $this->normalizeOptionalDateTime($payload['due_at']);
            $formats[] = '%s';
        }

        if (array_key_exists('decay_after_hours', $payload) || array_key_exists('due_at', $payload)) {
            $effectiveDueAt = array_key_exists('due_at', $updates) ? $updates['due_at'] : ($task['due_at'] ?: null);
            if (array_key_exists('decay_after_hours', $payload)) {
                $updates['decay_after_hours'] = $this->decimalForDb($this->resolveDecayHours($payload, $effectiveDueAt ?: null));
            } elseif ($task['decay_after_hours'] === null || $task['decay_after_hours'] === '') {
                $updates['decay_after_hours'] = $this->decimalForDb($this->resolveDecayHours([], $effectiveDueAt ?: null));
            } else {
                $updates['decay_after_hours'] = $this->decimalForDb((float) $task['decay_after_hours']);
            }
            $formats[] = '%s';
        }

        $wpdb->update(Tables::prefixed('tasks'), $updates, ['id' => $taskId], $formats, ['%d']);

        $updated = $this->getTask($taskId);
        if ($updated) {
            $this->timelineRepository->upsert('task', $taskId, [
                'wp_user_id' => $userId,
                'domain' => 'tasks',
                'title' => $updated['title'],
                'summary' => $updated['description'],
                'occurred_at' => $updated['due_at'],
                'start_at' => $updated['due_at'],
                'precision_type' => $updated['due_at'] ? 'exact' : 'open_ended',
                'source' => $source,
                'metadata' => [
                    'status' => $updated['status'],
                    'priority' => $updated['priority'],
                    'decay_after_hours' => $updated['decay_after_hours'],
                    'group_id' => $updated['group_id'] ?? null,
                ],
            ]);
        }

        $this->auditLogService->record('task_updated', 'task', $taskId, ['source' => $source], $userId);

        if ($updated) {
            $this->notifyBot('task_updated', $userId, ['task' => $updated]);
        }

        return $updated;
    }

    public function completeTask(int $taskId, int $userId, string $source = 'manual'): ?array
    {
        global $wpdb;

        $table = Tables::prefixed('tasks');
        $task = $this->getTask($taskId);
        if (! $task || (int) $task['wp_user_id'] !== $userId) {
            return null;
        }

        $completedAt = gmdate('Y-m-d H:i:s');
        $updates = [
            'status' => 'completed',
            'completed_at' => $completedAt,
            'updated_at' => $completedAt,
        ];
        $formats = ['%s', '%s', '%s'];
        if ($this->hasTaskStatusColumns()) {
            $updates['completion_status'] = 'completed';
            $formats[] = '%s';
        }

        $wpdb->update(
            $table,
            $updates,
            ['id' => $taskId],
            $formats,
            ['%d']
        );

        $this->timelineRepository->upsert('task', $taskId, [
            'wp_user_id' => $userId,
            'domain' => 'tasks',
            'title' => $task['title'],
            'summary' => $task['description'],
            'occurred_at' => $completedAt,
            'start_at' => $task['due_at'],
            'precision_type' => 'exact',
            'source' => $source,
            'metadata' => [
                'status' => 'completed',
                'completed_at' => $completedAt,
            ],
        ]);

        $this->auditLogService->record('task_completed', 'task', $taskId, [
            'completed_at' => $completedAt,
            'source' => $source,
        ], $userId);

        $this->auditLogService->appendTaskCompletionFile([
            'task_id' => $taskId,
            'wp_user_id' => $userId,
            'title' => $task['title'],
            'completed_at' => $completedAt,
            'source' => $source,
        ]);

        $updated = $this->getTask($taskId);
        if ($updated) {
            $this->notifyBot('task_completed', $userId, ['task' => $updated]);
        }

        return $updated;
    }

    public function cancelTask(int $taskId, int $userId, string $source = 'manual'): ?array
    {
        global $wpdb;

        $task = $this->getTask($taskId);
        if (! $task || (int) $task['wp_user_id'] !== $userId) {
            return null;
        }

        $cancelledAt = gmdate('Y-m-d H:i:s');
        $wpdb->update(
            Tables::prefixed('tasks'),
            [
                'status' => 'cancelled',
                'updated_at' => $cancelledAt,
            ],
            ['id' => $taskId],
            ['%s', '%s'],
            ['%d']
        );

        $this->auditLogService->record('task_cancelled', 'task', $taskId, [
            'cancelled_at' => $cancelledAt,
            'source' => $source,
        ], $userId);

        $updated = $this->getTask($taskId);
        if ($updated) {
            $this->notifyBot('task_cancelled', $userId, ['task' => $updated]);
        }

        return $updated;
    }

    public function deleteTask(int $taskId, int $userId, string $source = 'manual'): bool
    {
        global $wpdb;

        $task = $this->getTask($taskId);
        if (! $task || (int) $task['wp_user_id'] !== $userId) {
            return false;
        }

        $deleted = $wpdb->delete(Tables::prefixed('tasks'), ['id' => $taskId], ['%d']);
        if ($deleted) {
            $this->auditLogService->record('task_deleted', 'task', $taskId, ['source' => $source], $userId);
            $this->notifyBot('task_deleted', $userId, ['task_id' => $taskId]);
        }

        return (bool) $deleted;
    }

    public function bulkUpdateTasks(array $taskIds, int $userId, string $action, array $payload = [], string $source = 'manual'): int
    {
        $taskIds = array_values(array_filter(array_unique(array_map('absint', $taskIds))));
        if ($taskIds === []) {
            return 0;
        }

        $updated = 0;
        foreach ($taskIds as $taskId) {
            $result = match (sanitize_key($action)) {
                'complete' => $this->completeTask($taskId, $userId, $source),
                'reactivate', 'uncomplete' => $this->reactivateTask($taskId, $userId, $source),
                'cancel' => $this->cancelTask($taskId, $userId, $source),
                'delete' => $this->deleteTask($taskId, $userId, $source),
                'priority' => $this->updateTask($taskId, $userId, [
                    'priority' => $payload['priority'] ?? 'normal',
                ], $source),
                'group' => $this->updateTask($taskId, $userId, [
                    'group_id' => (int) ($payload['group_id'] ?? 0),
                ], $source),
                'due_at' => $this->updateTask($taskId, $userId, [
                    'due_at' => $payload['due_at'] ?? null,
                ], $source),
                default => null,
            };

            if ($result !== null && $result !== false) {
                $updated++;
            }
        }

        $this->auditLogService->record('tasks_bulk_updated', 'task', 0, [
            'action' => sanitize_key($action),
            'count' => $updated,
            'source' => $source,
        ], $userId);

        return $updated;
    }

    public function reactivateTask(int $taskId, int $userId, string $source = 'manual'): ?array
    {
        global $wpdb;

        $task = $this->getTask($taskId);
        if (! $task || (int) $task['wp_user_id'] !== $userId) {
            return null;
        }

        $now = gmdate('Y-m-d H:i:s');
        $metadata = $this->decodeMetadata($task['metadata_json'] ?? null);
        $metadata['decay_reset_at'] = gmdate('c');
        $metadata['reactivated_via'] = $source;

        $decayHours = $this->storedDecayHours($task);
        if (! empty($task['due_at']) && $decayHours === null && ($task['decay_after_hours'] === null || $task['decay_after_hours'] === '')) {
            $decayHours = self::DEFAULT_DECAY_AFTER_HOURS;
        }

        $updates = [
            'status' => 'pending',
            'completed_at' => null,
            'decay_after_hours' => $this->decimalForDb($decayHours),
            'metadata_json' => wp_json_encode($metadata),
            'updated_at' => $now,
        ];
        $formats = ['%s', '%s', '%s', '%s', '%s'];
        if ($this->hasTaskStatusColumns()) {
            $updates['completion_status'] = 'incomplete';
            $updates['visibility_status'] = 'visible';
            $formats[] = '%s';
            $formats[] = '%s';
        }

        $wpdb->update(
            Tables::prefixed('tasks'),
            $updates,
            ['id' => $taskId],
            $formats,
            ['%d']
        );

        $this->auditLogService->record('task_reactivated', 'task', $taskId, [
            'decay_reset_at' => $now,
            'decay_after_hours' => $decayHours,
            'source' => $source,
        ], $userId);

        $updated = $this->getTask($taskId);
        if ($updated) {
            $this->notifyBot('task_reactivated', $userId, ['task' => $updated]);
        }

        return $updated;
    }

    public function snoozeTask(int $taskId, int $userId, int $minutes, string $source = 'manual'): ?array
    {
        global $wpdb;

        $task = $this->getTask($taskId);
        if (! $task || (int) $task['wp_user_id'] !== $userId) {
            return null;
        }

        $baseTime = $task['due_at'] ? strtotime($task['due_at'] . ' UTC') : time();
        $dueAt = gmdate('Y-m-d H:i:s', $baseTime + max(1, $minutes) * 60);
        $decayHours = $this->storedDecayHours($task) ?? self::DEFAULT_DECAY_AFTER_HOURS;

        $wpdb->update(
            Tables::prefixed('tasks'),
            [
                'due_at' => $dueAt,
                'decay_after_hours' => $this->decimalForDb($decayHours),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $taskId],
            ['%s', '%s', '%s'],
            ['%d']
        );

        $this->timelineRepository->upsert('task', $taskId, [
            'wp_user_id' => $userId,
            'domain' => 'tasks',
            'title' => $task['title'],
            'summary' => $task['description'],
            'occurred_at' => $dueAt,
            'start_at' => $dueAt,
            'precision_type' => 'exact',
            'source' => $source,
            'metadata' => [
                'status' => $task['status'],
                'snoozed' => true,
                'decay_after_hours' => $decayHours,
            ],
        ]);

        $this->auditLogService->record('task_snoozed', 'task', $taskId, [
            'due_at' => $dueAt,
            'minutes' => $minutes,
            'source' => $source,
        ], $userId);

        $updated = $this->getTask($taskId);
        if ($updated) {
            $this->notifyBot('task_snoozed', $userId, ['task' => $updated]);
        }

        return $updated;
    }

    public function decayDueTasks(): int
    {
        global $wpdb;

        $table = Tables::prefixed('tasks');
        $hasSplitStatus = $this->hasTaskStatusColumns();
        $where = $hasSplitStatus
            ? "status <> 'cancelled' AND visibility_status = 'visible' AND due_at IS NOT NULL"
            : "status = 'pending' AND due_at IS NOT NULL";
        $rows = $wpdb->get_results(
            "SELECT * FROM {$table} WHERE {$where}",
            ARRAY_A
        );

        $moved = 0;

        foreach ((array) $rows as $task) {
            $decayAt = $this->decayAtTimestamp($task);
            if ($decayAt === null || $decayAt > time()) {
                continue;
            }

            $decayedAt = gmdate('Y-m-d H:i:s');
            $metadata = $this->decodeMetadata($task['metadata_json'] ?? null);
            $metadata['visibility_status'] = 'decayed';
            $metadata['decayed_at'] = gmdate('c');
            $metadata['completion_status'] = $this->taskCompletionStatus($task);

            $wpdb->insert(
                Tables::prefixed('task_vault'),
                [
                    'task_id' => (int) $task['id'],
                    'wp_user_id' => (int) $task['wp_user_id'],
                    'title' => $task['title'],
                    'description' => $task['description'],
                    'status' => 'decayed',
                    'due_at' => $task['due_at'],
                    'decayed_at' => $decayedAt,
                    'restore_count' => 0,
                    'metadata_json' => wp_json_encode($metadata),
                ]
            );

            $updates = $hasSplitStatus
                ? [
                    'visibility_status' => 'decayed',
                    'metadata_json' => wp_json_encode($metadata),
                    'updated_at' => $decayedAt,
                ]
                : [
                    'status' => 'decayed',
                    'metadata_json' => wp_json_encode($metadata),
                    'updated_at' => $decayedAt,
                ];

            $wpdb->update(
                $table,
                $updates,
                ['id' => (int) $task['id']],
                ['%s', '%s', '%s'],
                ['%d']
            );

            $this->timelineRepository->upsert('task', (int) $task['id'], [
                'wp_user_id' => (int) $task['wp_user_id'],
                'domain' => 'tasks',
                'title' => $task['title'],
                'summary' => $task['description'],
                'occurred_at' => $decayedAt,
                'start_at' => $task['due_at'],
                'precision_type' => 'exact',
                'source' => 'system',
                'metadata' => [
                    'status' => $task['status'],
                    'completion_status' => $this->taskCompletionStatus($task),
                    'visibility_status' => 'decayed',
                    'decayed_at' => $decayedAt,
                    'decay_after_hours' => $this->storedDecayHours($task),
                ],
            ]);

            $this->auditLogService->record('task_decayed', 'task', (int) $task['id'], [
                'decayed_at' => $decayedAt,
                'completion_status' => $this->taskCompletionStatus($task),
                'visibility_status' => 'decayed',
                'decay_after_hours' => $this->storedDecayHours($task),
            ], (int) $task['wp_user_id']);

            $moved++;
        }

        return $moved;
    }

    public function enqueueDueVoiceMonkeyAlerts(int $limit = 50): int
    {
        global $wpdb;

        $tasksTable = Tables::prefixed('tasks');
        $groupsTable = Tables::prefixed('task_groups');
        $now = gmdate('Y-m-d H:i:s');
        $where = $this->hasTaskStatusColumns()
            ? "t.status <> 'cancelled' AND t.completion_status = 'incomplete' AND t.visibility_status = 'visible' AND t.due_at IS NOT NULL AND t.due_at <= %s"
            : "t.status = 'pending' AND t.due_at IS NOT NULL AND t.due_at <= %s";
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.*, g.name AS group_name, g.type AS group_type, g.notification_condition, g.voice_message FROM {$tasksTable} t LEFT JOIN {$groupsTable} g ON g.id = t.group_id WHERE {$where} ORDER BY COALESCE(t.group_id, 0), t.due_at ASC LIMIT %d",
                $now,
                max(1, min(250, $limit))
            ),
            ARRAY_A
        );

        $queued = 0;
        $byGroup = [];
        foreach ((array) $rows as $task) {
            $condition = (string) ($task['notification_condition'] ?? 'individual');
            $groupId = (int) ($task['group_id'] ?? 0);
            if ($groupId > 0 && in_array($condition, ['any_due', 'all_due'], true)) {
                $byGroup[$groupId][] = $task;
                continue;
            }
            $queued += $this->enqueueIndividualTaskAlert($task);
        }

        foreach ($byGroup as $groupId => $tasks) {
            $condition = (string) ($tasks[0]['notification_condition'] ?? 'any_due');
            if ($condition === 'all_due' && ! $this->allPendingTasksInGroupAreDue($groupId)) {
                continue;
            }
            $queued += $this->enqueueGroupTaskAlert($groupId, $tasks, $condition);
        }

        return $queued;
    }

    public function processDueRecurringTasks(int $limit = 100): int
    {
        global $wpdb;

        $table = Tables::prefixed('task_recurring_rules');
        $rules = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = 'active' AND next_due_at IS NOT NULL ORDER BY next_due_at ASC LIMIT %d",
                max(1, min(250, $limit))
            ),
            ARRAY_A
        );

        $created = 0;
        $now = time();

        foreach ((array) $rules as $rule) {
            $occurrencesForRule = 0;
            $nextDueAt = (string) $rule['next_due_at'];
            $endAt = ! empty($rule['end_at']) ? strtotime((string) $rule['end_at'] . ' UTC') : false;
            $seenAtHours = $this->resolveSeenAtHours(['seen_at_hours' => $rule['seen_at_hours'] ?? self::DEFAULT_RECURRING_SEEN_AT_HOURS]);
            $generationCutoffTimestamp = $now + (int) round($seenAtHours * 3600);
            $ruleMetadata = $this->decodeMetadata($rule['metadata_json'] ?? null);

            while ($nextDueAt !== '' && strtotime($nextDueAt . ' UTC') !== false && strtotime($nextDueAt . ' UTC') <= $generationCutoffTimestamp && $occurrencesForRule < 10) {
                $dueTimestamp = strtotime($nextDueAt . ' UTC');
                if ($endAt !== false && $dueTimestamp !== false && $dueTimestamp > $endAt) {
                    $wpdb->update(
                        $table,
                        ['status' => 'ended', 'updated_at' => gmdate('Y-m-d H:i:s')],
                        ['id' => (int) $rule['id']],
                        ['%s', '%s'],
                        ['%d']
                    );
                    break;
                }

                $recurrenceKey = 'recurring_' . (int) $rule['id'] . '_' . sha1($nextDueAt);
                $occurrencePayload = $this->recurringOccurrencePayload($rule, $nextDueAt, $ruleMetadata);
                if ($occurrencePayload !== null && ! $this->taskExistsByRecurrenceKey($recurrenceKey)) {
                    $this->createTask((int) $rule['wp_user_id'], [
                        'title' => $occurrencePayload['title'],
                        'description' => $occurrencePayload['description'],
                        'priority' => $occurrencePayload['priority'],
                        'group_id' => (int) ($rule['group_id'] ?? 0),
                        'due_at' => $occurrencePayload['due_at'],
                        'decay_after_hours' => $rule['decay_after_hours'],
                        'recurrence_key' => $recurrenceKey,
                        'recurrence' => [
                            'rule_id' => (int) $rule['id'],
                            'frequency' => (string) $rule['frequency'],
                            'interval_count' => (int) $rule['interval_count'],
                            'occurrence_due_at' => $nextDueAt,
                            'seen_at_hours' => $seenAtHours,
                        ],
                    ], 'recurring_task');
                    $created++;
                }

                $occurrencesForRule++;
                $nextDueAt = $this->nextOccurrenceWithRules((string) $rule['frequency'], (int) $rule['interval_count'], $nextDueAt, $ruleMetadata);
            }

            if ($occurrencesForRule > 0) {
                $wpdb->update(
                    $table,
                    [
                        'next_due_at' => $nextDueAt !== '' ? $nextDueAt : null,
                        'last_generated_at' => gmdate('Y-m-d H:i:s'),
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ],
                    ['id' => (int) $rule['id']],
                    ['%s', '%s', '%s'],
                    ['%d']
                );
            }
        }

        return $created;
    }

    public function listRecurringTasks(int $userId, ?string $status = null, int $limit = 100): array
    {
        global $wpdb;

        $table = Tables::prefixed('task_recurring_rules');
        $groupsTable = Tables::prefixed('task_groups');
        $limit = max(1, min(250, $limit));
        $select = "SELECT r.*, g.name AS group_name FROM {$table} r LEFT JOIN {$groupsTable} g ON g.id = r.group_id";

        if ($status) {
            $rows = $wpdb->get_results(
                $wpdb->prepare($select . " WHERE r.wp_user_id = %d AND r.status = %s ORDER BY r.next_due_at ASC LIMIT %d", $userId, sanitize_key($status), $limit),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare($select . " WHERE r.wp_user_id = %d ORDER BY FIELD(r.status, 'active', 'paused', 'ended'), r.next_due_at ASC LIMIT %d", $userId, $limit),
                ARRAY_A
            );
        }

        return is_array($rows) ? $rows : [];
    }

    public function getRecurringTasksByIds(array $ruleIds, int $userId): array
    {
        global $wpdb;

        $ruleIds = array_values(array_filter(array_unique(array_map('absint', $ruleIds))));
        if ($ruleIds === []) {
            return [];
        }

        $table = Tables::prefixed('task_recurring_rules');
        $groupsTable = Tables::prefixed('task_groups');
        $placeholders = implode(',', array_fill(0, count($ruleIds), '%d'));
        $args = array_merge([$userId], $ruleIds);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT r.*, g.name AS group_name FROM {$table} r LEFT JOIN {$groupsTable} g ON g.id = r.group_id WHERE r.wp_user_id = %d AND r.id IN ({$placeholders})",
                ...$args
            ),
            ARRAY_A
        );

        if (! is_array($rows)) {
            return [];
        }

        $order = array_flip($ruleIds);
        usort($rows, static fn (array $a, array $b): int => ($order[(int) $a['id']] ?? PHP_INT_MAX) <=> ($order[(int) $b['id']] ?? PHP_INT_MAX));

        return $rows;
    }

    public function createRecurringTask(int $userId, array $payload, string $source = 'manual'): array
    {
        global $wpdb;

        $now = gmdate('Y-m-d H:i:s');
        $firstDueAt = $this->normalizeOptionalDateTime($payload['first_due_at'] ?? $payload['next_due_at'] ?? $payload['due_at'] ?? null);
        $frequency = $this->sanitizeFrequency((string) ($payload['frequency'] ?? 'daily'));
        $intervalCount = max(1, min(365, (int) ($payload['interval_count'] ?? 1)));
        $endAt = $this->normalizeOptionalDateTime($payload['end_at'] ?? null);
        $decayHours = $this->resolveDecayHours(['decay_after_hours' => $payload['decay_after_hours'] ?? self::DEFAULT_DECAY_AFTER_HOURS], $firstDueAt);
        $seenAtHours = $this->resolveSeenAtHours($payload);
        $groupId = $this->sanitizeExistingGroupId($userId, (int) ($payload['group_id'] ?? 0));
        $metadata = $this->recurringRuleMetadata($payload, $source);

        $wpdb->insert(
            Tables::prefixed('task_recurring_rules'),
            [
                'wp_user_id' => $userId,
                'group_id' => $groupId,
                'title' => sanitize_text_field((string) ($payload['title'] ?? '')),
                'description' => isset($payload['description']) ? sanitize_textarea_field((string) $payload['description']) : null,
                'priority' => $this->sanitizePriority((string) ($payload['priority'] ?? 'normal')),
                'frequency' => $frequency,
                'interval_count' => $intervalCount,
                'next_due_at' => $firstDueAt,
                'end_at' => $endAt,
                'decay_after_hours' => $this->decimalForDb($decayHours),
                'seen_at_hours' => $this->decimalForDb($seenAtHours),
                'status' => sanitize_key((string) ($payload['status'] ?? 'active')) ?: 'active',
                'metadata_json' => wp_json_encode($metadata),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        $ruleId = (int) $wpdb->insert_id;

        $this->auditLogService->record('recurring_task_created', 'task_recurring_rule', $ruleId, [
            'frequency' => $frequency,
            'interval_count' => $intervalCount,
            'next_due_at' => $firstDueAt,
            'seen_at_hours' => $seenAtHours,
            'group_id' => $groupId,
            'source' => $source,
        ], $userId);

        return $this->getRecurringTask($ruleId) ?: [];
    }

    public function createRecurringTasks(int $userId, array $items, array $defaults = [], string $source = 'manual'): array
    {
        $created = [];
        $skipped = 0;
        $items = array_slice($items, 0, 100);

        foreach ($items as $item) {
            if (! is_array($item)) {
                $skipped++;
                continue;
            }

            $title = sanitize_text_field((string) ($item['title'] ?? ''));
            if ($title === '') {
                $skipped++;
                continue;
            }

            $payload = $defaults;
            foreach ($item as $key => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $payload[$key] = $value;
            }
            $payload['title'] = $title;

            $rule = $this->createRecurringTask($userId, $payload, $source);
            if ($rule === []) {
                $skipped++;
                continue;
            }
            $created[] = $rule;
        }

        return [
            'created_count' => count($created),
            'skipped_count' => $skipped,
            'created_ids' => array_map(static fn (array $rule): int => (int) ($rule['id'] ?? 0), $created),
            'recurring_tasks' => $created,
        ];
    }

    public function updateRecurringTask(int $ruleId, int $userId, array $payload, string $source = 'manual'): ?array
    {
        global $wpdb;

        $rule = $this->getRecurringTask($ruleId);
        if (! $rule || (int) $rule['wp_user_id'] !== $userId) {
            return null;
        }

        $updates = ['updated_at' => gmdate('Y-m-d H:i:s')];
        $formats = ['%s'];

        foreach (['title', 'description'] as $key) {
            if (array_key_exists($key, $payload)) {
                $updates[$key] = $key === 'title' ? sanitize_text_field((string) $payload[$key]) : sanitize_textarea_field((string) $payload[$key]);
                $formats[] = '%s';
            }
        }

        if (array_key_exists('priority', $payload)) {
            $updates['priority'] = $this->sanitizePriority((string) $payload['priority']);
            $formats[] = '%s';
        }

        if (array_key_exists('group_id', $payload)) {
            $updates['group_id'] = $this->sanitizeExistingGroupId($userId, (int) $payload['group_id']);
            $formats[] = '%d';
        }

        if (array_key_exists('frequency', $payload)) {
            $updates['frequency'] = $this->sanitizeFrequency((string) $payload['frequency']);
            $formats[] = '%s';
        }

        if (array_key_exists('interval_count', $payload)) {
            $updates['interval_count'] = max(1, min(365, (int) $payload['interval_count']));
            $formats[] = '%d';
        }

        if (array_key_exists('next_due_at', $payload) || array_key_exists('first_due_at', $payload) || array_key_exists('due_at', $payload)) {
            $updates['next_due_at'] = $this->normalizeOptionalDateTime($payload['next_due_at'] ?? $payload['first_due_at'] ?? $payload['due_at'] ?? null);
            $formats[] = '%s';
        }

        if (array_key_exists('end_at', $payload)) {
            $updates['end_at'] = $this->normalizeOptionalDateTime($payload['end_at']);
            $formats[] = '%s';
        }

        if (array_key_exists('decay_after_hours', $payload)) {
            $effectiveDue = $updates['next_due_at'] ?? ($rule['next_due_at'] ?: null);
            $updates['decay_after_hours'] = $this->decimalForDb($this->resolveDecayHours($payload, $effectiveDue ?: null));
            $formats[] = '%s';
        }

        if (array_key_exists('seen_at_hours', $payload)) {
            $updates['seen_at_hours'] = $this->decimalForDb($this->resolveSeenAtHours($payload));
            $formats[] = '%s';
        }

        if (array_key_exists('status', $payload)) {
            $updates['status'] = $this->sanitizeRuleStatus((string) $payload['status']);
            $formats[] = '%s';
        }

        if ($this->payloadHasRecurringRuleMetadata($payload)) {
            $metadata = $this->decodeMetadata($rule['metadata_json'] ?? null);
            $metadata = array_merge($metadata, $this->recurringRuleMetadata($payload, $source));
            $updates['metadata_json'] = wp_json_encode($metadata);
            $formats[] = '%s';
        }

        $wpdb->update(Tables::prefixed('task_recurring_rules'), $updates, ['id' => $ruleId], $formats, ['%d']);

        $this->auditLogService->record('recurring_task_updated', 'task_recurring_rule', $ruleId, [
            'source' => $source,
        ], $userId);

        return $this->getRecurringTask($ruleId);
    }

    public function setRecurringTaskStatus(int $ruleId, int $userId, string $status, string $source = 'manual'): ?array
    {
        return $this->updateRecurringTask($ruleId, $userId, ['status' => $status], $source);
    }

    public function bulkUpdateRecurringTasks(array $ruleIds, int $userId, string $action, array $payload = [], string $source = 'manual'): int
    {
        $ruleIds = array_values(array_filter(array_unique(array_map('absint', $ruleIds))));
        if ($ruleIds === []) {
            return 0;
        }

        $action = sanitize_key($action);
        $updated = 0;

        foreach ($ruleIds as $ruleId) {
            $result = match ($action) {
                'pause' => $this->setRecurringTaskStatus($ruleId, $userId, 'paused', $source),
                'resume' => $this->setRecurringTaskStatus($ruleId, $userId, 'active', $source),
                'end' => $this->setRecurringTaskStatus($ruleId, $userId, 'ended', $source),
                'delete' => $this->deleteRecurringTask($ruleId, $userId, $source),
                'edit' => $this->updateRecurringTask($ruleId, $userId, $payload, $source),
                'priority' => $this->updateRecurringTask($ruleId, $userId, [
                    'priority' => $payload['priority'] ?? 'normal',
                ], $source),
                'group' => $this->updateRecurringTask($ruleId, $userId, [
                    'group_id' => (int) ($payload['group_id'] ?? 0),
                ], $source),
                'schedule' => $this->updateRecurringTask($ruleId, $userId, $this->bulkRecurringSchedulePayload($payload), $source),
                default => null,
            };

            if ($result !== null && $result !== false) {
                $updated++;
            }
        }

        $this->auditLogService->record('recurring_tasks_bulk_updated', 'task_recurring_rule', 0, [
            'action' => $action,
            'count' => $updated,
            'source' => $source,
        ], $userId);

        return $updated;
    }

    public function deleteRecurringTask(int $ruleId, int $userId, string $source = 'manual'): bool
    {
        global $wpdb;

        $rule = $this->getRecurringTask($ruleId);
        if (! $rule || (int) $rule['wp_user_id'] !== $userId) {
            return false;
        }

        $deleted = $wpdb->delete(Tables::prefixed('task_recurring_rules'), ['id' => $ruleId], ['%d']);
        if ($deleted) {
            $this->auditLogService->record('recurring_task_deleted', 'task_recurring_rule', $ruleId, [
                'source' => $source,
            ], $userId);
        }

        return (bool) $deleted;
    }

    public function deleteAllRecurringTasks(int $userId, string $source = 'manual'): int
    {
        global $wpdb;

        $deleted = $wpdb->delete(Tables::prefixed('task_recurring_rules'), ['wp_user_id' => $userId], ['%d']);
        $count = $deleted === false ? 0 : (int) $deleted;

        $this->auditLogService->record('recurring_tasks_cleared', 'task_recurring_rule', 0, [
            'count' => $count,
            'source' => $source,
        ], $userId);

        return $count;
    }

    private function bulkRecurringSchedulePayload(array $payload): array
    {
        $updates = [];

        foreach (['frequency', 'interval_count', 'next_due_at', 'first_due_at', 'due_at', 'end_at', 'seen_at_hours', 'decay_after_hours'] as $key) {
            if (! array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
                continue;
            }
            $updates[$key] = $payload[$key];
        }

        return $updates;
    }

    public function listTaskGroups(int $userId, int $limit = 100): array
    {
        global $wpdb;

        $this->ensureDefaultTaskGroup($userId);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM " . Tables::prefixed('task_groups') . " WHERE wp_user_id = %d ORDER BY type DESC, name ASC LIMIT %d",
                $userId,
                max(1, min(250, $limit))
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    public function createTaskGroup(int $userId, array $payload, string $source = 'manual'): array
    {
        global $wpdb;

        $name = sanitize_text_field((string) ($payload['name'] ?? ''));
        if ($name === '') {
            $name = 'New Task Group';
        }

        $now = gmdate('Y-m-d H:i:s');
        $type = $this->sanitizeGroupType((string) ($payload['type'] ?? 'custom'));
        $condition = $this->sanitizeNotificationCondition((string) ($payload['notification_condition'] ?? 'none'));
        $message = sanitize_textarea_field((string) ($payload['voice_message'] ?? ''));

        $wpdb->insert(
            Tables::prefixed('task_groups'),
            [
                'wp_user_id' => $userId,
                'name' => $name,
                'slug' => sanitize_title($name),
                'type' => $type,
                'notification_condition' => $condition,
                'voice_message' => $message,
                'status' => 'active',
                'metadata_json' => wp_json_encode(['created_via' => $source]),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        $groupId = (int) $wpdb->insert_id;
        $this->auditLogService->record('task_group_created', 'task_group', $groupId, ['source' => $source], $userId);

        return $this->getTaskGroup($groupId) ?: [];
    }

    public function updateTaskGroup(int $groupId, int $userId, array $payload, string $source = 'manual'): ?array
    {
        global $wpdb;

        $group = $this->getTaskGroup($groupId);
        if (! $group || (int) $group['wp_user_id'] !== $userId) {
            return null;
        }

        $updates = ['updated_at' => gmdate('Y-m-d H:i:s')];
        $formats = ['%s'];

        if (array_key_exists('name', $payload)) {
            $updates['name'] = sanitize_text_field((string) $payload['name']);
            $updates['slug'] = sanitize_title((string) $updates['name']);
            $formats[] = '%s';
            $formats[] = '%s';
        }
        if (array_key_exists('type', $payload)) {
            $updates['type'] = $this->sanitizeGroupType((string) $payload['type']);
            $formats[] = '%s';
        }
        if (array_key_exists('notification_condition', $payload)) {
            $updates['notification_condition'] = $this->sanitizeNotificationCondition((string) $payload['notification_condition']);
            $formats[] = '%s';
        }
        if (array_key_exists('voice_message', $payload)) {
            $updates['voice_message'] = sanitize_textarea_field((string) $payload['voice_message']);
            $formats[] = '%s';
        }

        $wpdb->update(Tables::prefixed('task_groups'), $updates, ['id' => $groupId], $formats, ['%d']);
        $this->auditLogService->record('task_group_updated', 'task_group', $groupId, ['source' => $source], $userId);

        return $this->getTaskGroup($groupId);
    }

    public function setGroupTaskCompletion(int $groupId, int $userId, bool $completed, string $source = 'manual', bool $includeDecayed = true): int
    {
        if ($groupId < 0) {
            return 0;
        }
        if ($groupId > 0) {
            $group = $this->getTaskGroup($groupId);
            if (! $group || (int) $group['wp_user_id'] !== $userId) {
                return 0;
            }
        }

        global $wpdb;
        $table = Tables::prefixed('tasks');
        $now = gmdate('Y-m-d H:i:s');
        $groupWhere = $groupId > 0 ? 'group_id = %d' : '(group_id = 0 OR group_id IS NULL)';
        $hasSplitStatus = $this->hasTaskStatusColumns();

        if ($completed) {
            $args = $groupId > 0 ? [$now, $now, $userId, $groupId] : [$now, $now, $userId];
            $set = $hasSplitStatus
                ? "status = 'completed', completion_status = 'completed', completed_at = %s, updated_at = %s"
                : "status = 'completed', completed_at = %s, updated_at = %s";
            $where = $hasSplitStatus
                ? "status <> 'cancelled' AND visibility_status = 'visible' AND completion_status = 'incomplete'"
                : "status = 'pending'";
            $updated = (int) $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$table} SET {$set} WHERE wp_user_id = %d AND {$groupWhere} AND {$where}",
                    ...$args
                )
            );
            $this->auditLogService->record('task_group_completed', 'task_group', $groupId, ['count' => $updated, 'source' => $source], $userId);
            return $updated;
        }

        if ($hasSplitStatus) {
            $visibilityWhere = $includeDecayed ? "visibility_status IN ('visible', 'decayed')" : "visibility_status = 'visible'";
            $visibilitySet = $includeDecayed ? ", visibility_status = 'visible'" : '';
            $statusWhere = "status <> 'cancelled' AND completion_status = 'completed' AND {$visibilityWhere}";
            $set = "status = 'pending', completion_status = 'incomplete'{$visibilitySet}, completed_at = NULL, updated_at = %s";
        } else {
            $statusWhere = $includeDecayed ? "status IN ('completed', 'decayed')" : "status = 'completed'";
            $set = "status = 'pending', completed_at = NULL, updated_at = %s";
        }

        $args = $groupId > 0 ? [$now, $userId, $groupId] : [$now, $userId];
        $updated = (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET {$set} WHERE wp_user_id = %d AND {$groupWhere} AND {$statusWhere}",
                ...$args
            )
        );
        $this->auditLogService->record('task_group_reactivated', 'task_group', $groupId, ['count' => $updated, 'source' => $source], $userId);

        return $updated;
    }

    public function getTaskGroup(int $groupId): ?array
    {
        global $wpdb;

        $group = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM " . Tables::prefixed('task_groups') . ' WHERE id = %d LIMIT 1', $groupId),
            ARRAY_A
        );

        return is_array($group) ? $group : null;
    }

    public function getRecurringTask(int $ruleId): ?array
    {
        global $wpdb;

        $rule = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM " . Tables::prefixed('task_recurring_rules') . ' WHERE id = %d LIMIT 1', $ruleId),
            ARRAY_A
        );

        return is_array($rule) ? $rule : null;
    }

    public function countDueWithinHours(int $userId, int $hours): int
    {
        global $wpdb;

        $table = Tables::prefixed('tasks');
        $start = gmdate('Y-m-d H:i:s');
        $end = gmdate('Y-m-d H:i:s', time() + ($hours * 3600));
        $where = $this->hasTaskStatusColumns()
            ? "wp_user_id = %d AND status <> 'cancelled' AND completion_status = 'incomplete' AND visibility_status = 'visible' AND due_at BETWEEN %s AND %s"
            : "wp_user_id = %d AND status = 'pending' AND due_at BETWEEN %s AND %s";

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE {$where}",
                $userId,
                $start,
                $end
            )
        );
    }

    public function listVisibleFocusTasks(int $userId, int $limit = 10, int $lookaheadHours = 24): array
    {
        global $wpdb;

        $tasksTable = Tables::prefixed('tasks');
        $groupsTable = Tables::prefixed('task_groups');
        $limit = max(1, min(100, $limit));
        $end = gmdate('Y-m-d H:i:s', time() + (max(0, $lookaheadHours) * 3600));
        $where = $this->hasTaskStatusColumns()
            ? "t.wp_user_id = %d AND t.status <> 'cancelled' AND t.completion_status = 'incomplete' AND t.visibility_status = 'visible' AND (t.due_at IS NULL OR t.due_at <= %s)"
            : "t.wp_user_id = %d AND t.status = 'pending' AND (t.due_at IS NULL OR t.due_at <= %s)";

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.*, g.name AS group_name, g.type AS group_type, g.notification_condition AS group_notification_condition FROM {$tasksTable} t LEFT JOIN {$groupsTable} g ON g.id = t.group_id WHERE {$where} ORDER BY CASE WHEN t.due_at IS NULL THEN 1 ELSE 0 END, COALESCE(t.due_at, t.created_at) ASC LIMIT %d",
                $userId,
                $end,
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    public function getTask(int $taskId): ?array
    {
        global $wpdb;

        $tasksTable = Tables::prefixed('tasks');
        $groupsTable = Tables::prefixed('task_groups');
        $task = $wpdb->get_row(
            $wpdb->prepare("SELECT t.*, g.name AS group_name FROM {$tasksTable} t LEFT JOIN {$groupsTable} g ON g.id = t.group_id WHERE t.id = %d LIMIT 1", $taskId),
            ARRAY_A
        );

        return is_array($task) ? $task : null;
    }

    public function taskCompletionReport(int $userId, string $dateYmd): array
    {
        global $wpdb;

        $timezone = wp_timezone();
        $day = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateYmd . ' 00:00:00', $timezone);
        if (! $day instanceof DateTimeImmutable) {
            $day = new DateTimeImmutable('today', $timezone);
        }
        $start = $day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $end = $day->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $tasksTable = Tables::prefixed('tasks');
        $groupsTable = Tables::prefixed('task_groups');
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.status, COALESCE(g.name, 'Ungrouped') AS group_name FROM {$tasksTable} t LEFT JOIN {$groupsTable} g ON g.id = t.group_id WHERE t.wp_user_id = %d AND t.status <> 'cancelled' AND COALESCE(t.due_at, t.created_at) >= %s AND COALESCE(t.due_at, t.created_at) < %s",
                $userId,
                $start,
                $end
            ),
            ARRAY_A
        );

        $overall = ['total' => 0, 'completed' => 0, 'percentage' => 0.0];
        $groups = [];
        foreach ((array) $rows as $row) {
            $groupName = (string) ($row['group_name'] ?: 'Ungrouped');
            if (! isset($groups[$groupName])) {
                $groups[$groupName] = ['group' => $groupName, 'total' => 0, 'completed' => 0, 'percentage' => 0.0];
            }
            $overall['total']++;
            $groups[$groupName]['total']++;
            if ((string) $row['status'] === 'completed') {
                $overall['completed']++;
                $groups[$groupName]['completed']++;
            }
        }

        $overall['percentage'] = $overall['total'] > 0 ? round(($overall['completed'] / $overall['total']) * 100, 1) : 0.0;
        foreach ($groups as &$group) {
            $group['percentage'] = $group['total'] > 0 ? round(($group['completed'] / $group['total']) * 100, 1) : 0.0;
        }
        unset($group);

        return [
            'date' => $day->format('Y-m-d'),
            'overall' => $overall,
            'groups' => array_values($groups),
        ];
    }

    public function createVoiceReminder(int $userId, array $payload, string $source = 'manual'): array
    {
        global $wpdb;

        $message = sanitize_textarea_field((string) ($payload['message'] ?? ''));
        $scheduledAt = $this->normalizeOptionalDateTime($payload['scheduled_at'] ?? null);
        $title = sanitize_text_field((string) ($payload['title'] ?? 'Voice Monkey Reminder'));
        $target = sanitize_text_field((string) ($payload['target'] ?? ''));
        $now = gmdate('Y-m-d H:i:s');

        $wpdb->insert(
            Tables::prefixed('voice_reminders'),
            [
                'wp_user_id' => $userId,
                'title' => $title,
                'message' => $message,
                'target' => $target ?: null,
                'scheduled_at' => $scheduledAt,
                'status' => 'scheduled',
                'dedupe_key' => 'voice_reminder_' . $userId . '_' . sha1($title . '|' . $message . '|' . (string) $scheduledAt . '|' . wp_generate_uuid4()),
                'metadata_json' => wp_json_encode(['created_via' => $source]),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        $reminderId = (int) $wpdb->insert_id;
        $this->auditLogService->record('voice_reminder_created', 'voice_reminder', $reminderId, ['scheduled_at' => $scheduledAt, 'source' => $source], $userId);

        $reminder = $this->getVoiceReminder($reminderId) ?: [];
        $this->notifyBot('voice_reminder_created', $userId, ['voice_reminder' => $reminder]);

        return $reminder;
    }

    public function listVoiceReminders(int $userId, int $limit = 100): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM " . Tables::prefixed('voice_reminders') . " WHERE wp_user_id = %d ORDER BY FIELD(status, 'scheduled', 'queued', 'sent', 'cancelled'), scheduled_at ASC LIMIT %d",
                $userId,
                max(1, min(250, $limit))
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    public function cancelVoiceReminder(int $reminderId, int $userId, string $source = 'manual'): bool
    {
        global $wpdb;

        $reminder = $this->getVoiceReminder($reminderId);
        if (! $reminder || (int) $reminder['wp_user_id'] !== $userId) {
            return false;
        }

        $updated = $wpdb->update(
            Tables::prefixed('voice_reminders'),
            ['status' => 'cancelled', 'updated_at' => gmdate('Y-m-d H:i:s')],
            ['id' => $reminderId],
            ['%s', '%s'],
            ['%d']
        );

        if ($updated) {
            $this->auditLogService->record('voice_reminder_cancelled', 'voice_reminder', $reminderId, ['source' => $source], $userId);
            $this->notifyBot('voice_reminder_cancelled', $userId, ['voice_reminder_id' => $reminderId]);
        }

        return (bool) $updated;
    }

    public function markVoiceReminderSentByBot(int $reminderId, int $userId): bool
    {
        global $wpdb;

        $reminder = $this->getVoiceReminder($reminderId);
        if (! $reminder || (int) $reminder['wp_user_id'] !== $userId) {
            return false;
        }

        $updated = $wpdb->update(
            Tables::prefixed('voice_reminders'),
            [
                'status' => 'sent',
                'sent_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $reminderId],
            ['%s', '%s', '%s'],
            ['%d']
        );

        return $updated !== false;
    }

    public function queueDueVoiceReminders(int $limit = 25): int
    {
        global $wpdb;

        $remindersTable = Tables::prefixed('voice_reminders');
        $notificationsTable = Tables::prefixed('notification_log');
        $now = gmdate('Y-m-d H:i:s');
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$remindersTable} WHERE status = 'scheduled' AND scheduled_at IS NOT NULL AND scheduled_at <= %s ORDER BY scheduled_at ASC LIMIT %d",
                $now,
                max(1, min(100, $limit))
            ),
            ARRAY_A
        );

        $queued = 0;
        foreach ((array) $rows as $reminder) {
            $dedupeKey = (string) ($reminder['dedupe_key'] ?? ('voice_reminder_' . (int) $reminder['id']));
            $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$notificationsTable} WHERE channel = %s AND dedupe_key = %s", 'voice_monkey', $dedupeKey));
            if ($exists > 0) {
                continue;
            }

            $metadata = [
                'source_type' => 'voice_reminder',
                'voice_reminder_id' => (int) $reminder['id'],
                'scheduled_for' => gmdate('c'),
            ];
            if (! empty($reminder['target'])) {
                $metadata['target'] = (string) $reminder['target'];
            }

            $wpdb->insert(
                $notificationsTable,
                [
                    'wp_user_id' => (int) $reminder['wp_user_id'],
                    'alert_type' => 'voice_reminder',
                    'channel' => 'voice_monkey',
                    'status' => 'queued',
                    'title' => $this->truncate((string) $reminder['title'], 190),
                    'message' => (string) $reminder['message'],
                    'dedupe_key' => $dedupeKey,
                    'provider_reference' => null,
                    'metadata_json' => wp_json_encode($metadata),
                    'created_at' => $now,
                ],
                ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
            );

            $wpdb->update($remindersTable, ['status' => 'queued', 'updated_at' => $now], ['id' => (int) $reminder['id']], ['%s', '%s'], ['%d']);
            $queued++;
        }

        return $queued;
    }

    private function getVoiceReminder(int $reminderId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM " . Tables::prefixed('voice_reminders') . ' WHERE id = %d LIMIT 1', $reminderId),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    private function enqueueIndividualTaskAlert(array $task): int
    {
        global $wpdb;

        $notificationsTable = Tables::prefixed('notification_log');
        $taskId = (int) $task['id'];
        $dueAt = (string) $task['due_at'];
        $dedupeKey = 'task_due_voice_monkey_' . $taskId . '_' . sha1($dueAt);
        $exists = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$notificationsTable} WHERE channel = %s AND dedupe_key = %s",
                'voice_monkey',
                $dedupeKey
            )
        );

        if ($exists > 0) {
            return 0;
        }

        $title = $this->truncate('Task Overdue: ' . (string) $task['title'], 190);
        $message = $this->taskDueAlertMessage($task);
        $metadata = [
            'source_type' => 'task_due',
            'task_id' => $taskId,
            'due_at' => $dueAt,
            'priority' => (string) ($task['priority'] ?? 'normal'),
            'scheduled_for' => gmdate('c'),
        ];

        $inserted = $wpdb->insert(
            $notificationsTable,
            [
                'wp_user_id' => (int) $task['wp_user_id'],
                'alert_type' => 'task_due',
                'channel' => 'voice_monkey',
                'status' => 'queued',
                'title' => $title,
                'message' => $message,
                'dedupe_key' => $dedupeKey,
                'provider_reference' => null,
                'metadata_json' => wp_json_encode($metadata),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        if ($inserted === false) {
            return 0;
        }

        $this->auditLogService->record('task_due_voice_monkey_queued', 'task', $taskId, [
            'due_at' => $dueAt,
            'dedupe_key' => $dedupeKey,
        ], (int) $task['wp_user_id']);

        return 1;
    }

    private function enqueueGroupTaskAlert(int $groupId, array $tasks, string $condition): int
    {
        global $wpdb;

        if ($tasks === []) {
            return 0;
        }

        $notificationsTable = Tables::prefixed('notification_log');
        $idsAndDates = array_map(static fn (array $task): string => (string) $task['id'] . ':' . (string) $task['due_at'], $tasks);
        $dedupeKey = 'task_group_due_voice_monkey_' . $groupId . '_' . $condition . '_' . sha1(implode('|', $idsAndDates));
        $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$notificationsTable} WHERE channel = %s AND dedupe_key = %s", 'voice_monkey', $dedupeKey));
        if ($exists > 0) {
            return 0;
        }

        $groupName = (string) ($tasks[0]['group_name'] ?? 'Task group');
        $taskTitles = implode(', ', array_map(fn (array $task): string => $this->spokenTaskTitle((string) $task['title']), array_slice($tasks, 0, 6)));
        $messageTemplate = trim((string) ($tasks[0]['voice_message'] ?? ''));
        if ($messageTemplate === '') {
            $messageTemplate = 'New LifeOS Alert. {group} has {count} overdue task(s). {tasks}.';
        }
        $message = strtr($messageTemplate, [
            '{group}' => $groupName,
            '{count}' => (string) count($tasks),
            '{tasks}' => $taskTitles,
            '{condition}' => $condition === 'all_due' ? 'all due' : 'some due',
        ]);

        $inserted = $wpdb->insert(
            $notificationsTable,
            [
                'wp_user_id' => (int) $tasks[0]['wp_user_id'],
                'alert_type' => 'task_group_due',
                'channel' => 'voice_monkey',
                'status' => 'queued',
                'title' => $this->truncate('Task Group Due: ' . $groupName, 190),
                'message' => $message,
                'dedupe_key' => $dedupeKey,
                'provider_reference' => null,
                'metadata_json' => wp_json_encode([
                    'source_type' => 'task_group_due',
                    'group_id' => $groupId,
                    'task_ids' => array_map(static fn (array $task): int => (int) $task['id'], $tasks),
                    'condition' => $condition,
                    'scheduled_for' => gmdate('c'),
                ]),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        return $inserted === false ? 0 : 1;
    }

    private function allPendingTasksInGroupAreDue(int $groupId): bool
    {
        global $wpdb;

        $table = Tables::prefixed('tasks');
        $now = gmdate('Y-m-d H:i:s');
        $where = $this->hasTaskStatusColumns()
            ? "group_id = %d AND status <> 'cancelled' AND completion_status = 'incomplete' AND visibility_status = 'visible'"
            : "group_id = %d AND status = 'pending'";
        $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where}", $groupId));
        if ($pending === 0) {
            return false;
        }
        $notDue = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where} AND (due_at IS NULL OR due_at > %s)", $groupId, $now));

        return $notDue === 0;
    }

    private function resolveTaskGroupId(int $userId, array $payload, bool $isRecurringGenerated): int
    {
        $groupId = isset($payload['group_id']) ? (int) $payload['group_id'] : 0;
        if ($groupId > 0) {
            return $this->sanitizeExistingGroupId($userId, $groupId);
        }

        if (! $isRecurringGenerated) {
            return $this->ensureDefaultTaskGroup($userId);
        }

        return 0;
    }

    private function sanitizeExistingGroupId(int $userId, int $groupId): int
    {
        if ($groupId <= 0) {
            return 0;
        }
        $group = $this->getTaskGroup($groupId);

        return $group && (int) $group['wp_user_id'] === $userId ? $groupId : 0;
    }

    private function ensureDefaultTaskGroup(int $userId): int
    {
        global $wpdb;

        $table = Tables::prefixed('task_groups');
        $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE wp_user_id = %d AND type = 'non_recurring' LIMIT 1", $userId));
        if ($existing > 0) {
            return $existing;
        }

        $now = gmdate('Y-m-d H:i:s');
        $wpdb->insert(
            $table,
            [
                'wp_user_id' => $userId,
                'name' => 'Non-Recurring tasks',
                'slug' => 'non-recurring-tasks',
                'type' => 'non_recurring',
                'notification_condition' => 'individual',
                'voice_message' => '',
                'status' => 'active',
                'metadata_json' => wp_json_encode(['system' => true]),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        return (int) $wpdb->insert_id;
    }

    private function resolveDecayHours(array $payload, ?string $dueAt): ?float
    {
        if ($dueAt === null || $dueAt === '') {
            return null;
        }

        if (! array_key_exists('decay_after_hours', $payload) || $payload['decay_after_hours'] === '') {
            return self::DEFAULT_DECAY_AFTER_HOURS;
        }

        $raw = $payload['decay_after_hours'];
        if (is_string($raw) && in_array(strtolower(trim($raw)), ['forever', 'never', 'none', 'null'], true)) {
            return null;
        }

        if (! is_numeric($raw)) {
            return self::DEFAULT_DECAY_AFTER_HOURS;
        }

        $hours = (float) $raw;
        if ($hours <= 0) {
            return null;
        }

        return min(87600.0, round($hours, 2));
    }

    private function resolveSeenAtHours(array $payload): float
    {
        $raw = $payload['seen_at_hours'] ?? self::DEFAULT_RECURRING_SEEN_AT_HOURS;
        if (! is_numeric($raw)) {
            return self::DEFAULT_RECURRING_SEEN_AT_HOURS;
        }

        return min(87600.0, max(0.0, round((float) $raw, 2)));
    }

    private function hasTaskStatusColumns(): bool
    {
        if ($this->taskStatusColumnsReady !== null) {
            return $this->taskStatusColumnsReady;
        }

        global $wpdb;

        $table = Tables::prefixed('tasks');
        $completion = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM `' . esc_sql($table) . '` LIKE %s', 'completion_status'));
        $visibility = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM `' . esc_sql($table) . '` LIKE %s', 'visibility_status'));
        $this->taskStatusColumnsReady = is_string($completion) && $completion !== '' && is_string($visibility) && $visibility !== '';

        return $this->taskStatusColumnsReady;
    }

    private function storedDecayHours(array $task): ?float
    {
        if (empty($task['due_at'])) {
            return null;
        }

        if (! isset($task['decay_after_hours']) || $task['decay_after_hours'] === null || $task['decay_after_hours'] === '') {
            return self::DEFAULT_DECAY_AFTER_HOURS;
        }

        $hours = (float) $task['decay_after_hours'];

        return $hours > 0 ? $hours : null;
    }

    private function decayAtTimestamp(array $task): ?int
    {
        $decayHours = $this->storedDecayHours($task);
        if ($decayHours === null || empty($task['due_at'])) {
            return null;
        }

        $anchor = strtotime((string) $task['due_at'] . ' UTC');
        if ($anchor === false) {
            return null;
        }

        $metadata = $this->decodeMetadata($task['metadata_json'] ?? null);
        if (! empty($metadata['decay_reset_at'])) {
            $reset = strtotime((string) $metadata['decay_reset_at']);
            if ($reset !== false && $reset > $anchor) {
                $anchor = $reset;
            }
        }

        return $anchor + (int) round($decayHours * 3600);
    }

    private function taskExistsByRecurrenceKey(string $recurrenceKey): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM " . Tables::prefixed('tasks') . ' WHERE recurrence_key = %s',
                $recurrenceKey
            )
        ) > 0;
    }

    private function taskDueAlertMessage(array $task): string
    {
        $title = $this->spokenTaskTitle((string) $task['title']);
        $priority = strtolower((string) ($task['priority'] ?? 'normal'));
        $parts = [
            'New LifeOS Alert.',
            'Task Overdue.',
            $title . '.',
        ];

        if ($this->shouldSpeakPriority($priority)) {
            $parts[] = 'With a ' . $this->spokenPriority($priority) . ' status marker.';
        }

        return implode(' ', array_filter($parts));
    }

    private function shouldSpeakPriority(string $priority): bool
    {
        return in_array($priority, ['high', 'urgent', 'critical'], true);
    }

    private function spokenPriority(string $priority): string
    {
        return match ($priority) {
            'urgent' => 'urgent',
            'critical' => 'critical',
            default => 'high',
        };
    }

    private function spokenTaskTitle(string $title): string
    {
        $title = trim(wp_strip_all_tags($title));

        if ($title === '') {
            return 'Unnamed task';
        }

        return $this->truncate($title, 160);
    }

    private function taskMetadata(array $payload, string $source): array
    {
        $metadata = is_array($payload['metadata'] ?? null) ? (array) $payload['metadata'] : [];
        $metadata['recurrence'] = $payload['recurrence'] ?? ($metadata['recurrence'] ?? null);
        $metadata['created_via'] = $source;

        return $metadata;
    }

    private function recurringRuleMetadata(array $payload, string $source): array
    {
        $metadata = is_array($payload['metadata'] ?? null) ? (array) $payload['metadata'] : [];
        $metadata['created_via'] = $metadata['created_via'] ?? $source;

        if (array_key_exists('weekdays', $payload)) {
            $metadata['weekdays'] = $this->sanitizeWeekdays($payload['weekdays']);
        }

        if (array_key_exists('skip_dates', $payload)) {
            $metadata['skip_dates'] = $this->sanitizeDateList($payload['skip_dates']);
        }

        if (array_key_exists('date_overrides', $payload)) {
            $metadata['date_overrides'] = $this->sanitizeDateOverrides($payload['date_overrides']);
        }

        return $metadata;
    }

    private function payloadHasRecurringRuleMetadata(array $payload): bool
    {
        return array_key_exists('weekdays', $payload)
            || array_key_exists('skip_dates', $payload)
            || array_key_exists('date_overrides', $payload)
            || array_key_exists('metadata', $payload);
    }

    private function recurringOccurrencePayload(array $rule, string $nextDueAt, array $metadata): ?array
    {
        $due = new DateTimeImmutable($nextDueAt, new DateTimeZone('UTC'));
        $localDue = $due->setTimezone(wp_timezone());
        $date = $localDue->format('Y-m-d');
        $weekday = strtolower($localDue->format('D'));
        $weekdays = is_array($metadata['weekdays'] ?? null) ? (array) $metadata['weekdays'] : [];
        $skipDates = is_array($metadata['skip_dates'] ?? null) ? (array) $metadata['skip_dates'] : [];

        if ($weekdays !== [] && ! in_array($weekday, $weekdays, true)) {
            return null;
        }

        if (in_array($date, $skipDates, true)) {
            return null;
        }

        $overrides = is_array($metadata['date_overrides'] ?? null) ? (array) $metadata['date_overrides'] : [];
        $override = is_array($overrides[$date] ?? null) ? (array) $overrides[$date] : [];
        $dueAt = $nextDueAt;
        if (! empty($override['due_at'])) {
            $dueAt = $this->normalizeOptionalDateTime($override['due_at']) ?: $nextDueAt;
        } elseif (! empty($override['due_time']) && preg_match('/^\d{1,2}:\d{2}$/', (string) $override['due_time'])) {
            $overrideDue = DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' ' . (string) $override['due_time'], wp_timezone());
            $dueAt = $overrideDue instanceof DateTimeImmutable ? $overrideDue->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : $nextDueAt;
        }

        return [
            'title' => sanitize_text_field((string) ($override['title'] ?? $rule['title'] ?? '')),
            'description' => sanitize_textarea_field((string) ($override['description'] ?? $rule['description'] ?? '')),
            'priority' => $this->sanitizePriority((string) ($override['priority'] ?? $rule['priority'] ?? 'normal')),
            'due_at' => $dueAt,
        ];
    }

    private function nextOccurrenceWithRules(string $frequency, int $intervalCount, string $fromUtc, array $metadata): string
    {
        $weekdays = is_array($metadata['weekdays'] ?? null) ? (array) $metadata['weekdays'] : [];
        if ($weekdays === []) {
            return $this->nextOccurrence($frequency, $intervalCount, $fromUtc);
        }

        $candidate = (new DateTimeImmutable($fromUtc, new DateTimeZone('UTC')))->setTimezone(wp_timezone());
        for ($i = 0; $i < 14; $i++) {
            $candidate = $candidate->modify('+1 day');
            if (in_array(strtolower($candidate->format('D')), $weekdays, true)) {
                return $candidate->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }

        return $this->nextOccurrence($frequency, $intervalCount, $fromUtc);
    }

    private function sanitizeWeekdays(mixed $value): array
    {
        $raw = is_array($value) ? $value : preg_split('/[\s,]+/', (string) $value);
        $allowed = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        $days = [];
        foreach ((array) $raw as $day) {
            $key = strtolower(substr(sanitize_key((string) $day), 0, 3));
            if (in_array($key, $allowed, true)) {
                $days[] = $key;
            }
        }

        return array_values(array_unique($days));
    }

    private function sanitizeDateList(mixed $value): array
    {
        $raw = is_array($value) ? $value : preg_split('/[\s,]+/', (string) $value);
        $dates = [];
        foreach ((array) $raw as $date) {
            $date = trim((string) $date);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $dates[] = $date;
            }
        }

        return array_values(array_unique($dates));
    }

    private function sanitizeDateOverrides(mixed $value): array
    {
        $raw = is_array($value) ? $value : json_decode((string) $value, true);
        if (! is_array($raw)) {
            return [];
        }

        $overrides = [];
        foreach ($raw as $date => $override) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) || ! is_array($override)) {
                continue;
            }
            $overrides[(string) $date] = array_filter([
                'title' => isset($override['title']) ? sanitize_text_field((string) $override['title']) : null,
                'description' => isset($override['description']) ? sanitize_textarea_field((string) $override['description']) : null,
                'priority' => isset($override['priority']) ? $this->sanitizePriority((string) $override['priority']) : null,
                'due_time' => isset($override['due_time']) && preg_match('/^\d{1,2}:\d{2}$/', (string) $override['due_time']) ? (string) $override['due_time'] : null,
                'due_at' => isset($override['due_at']) ? (string) $override['due_at'] : null,
            ], static fn ($item): bool => $item !== null && $item !== '');
        }

        return $overrides;
    }

    private function nextOccurrence(string $frequency, int $intervalCount, string $fromUtc): string
    {
        $date = new DateTimeImmutable($fromUtc, new DateTimeZone('UTC'));
        $intervalCount = max(1, min(365, $intervalCount));
        $unit = match ($this->sanitizeFrequency($frequency)) {
            'hourly' => 'hour',
            'weekly' => 'week',
            'monthly' => 'month',
            'yearly' => 'year',
            default => 'day',
        };

        return $date->modify('+' . $intervalCount . ' ' . $unit)->format('Y-m-d H:i:s');
    }

    private function sanitizeFrequency(string $frequency): string
    {
        $frequency = sanitize_key($frequency);

        return in_array($frequency, ['hourly', 'daily', 'weekly', 'monthly', 'yearly'], true) ? $frequency : 'daily';
    }

    private function sanitizeRuleStatus(string $status): string
    {
        $status = sanitize_key($status);

        return in_array($status, ['active', 'paused', 'ended'], true) ? $status : 'active';
    }

    private function sanitizePriority(string $priority): string
    {
        $priority = sanitize_key($priority);

        return in_array($priority, ['low', 'normal', 'high', 'urgent', 'critical'], true) ? $priority : 'normal';
    }

    private function sanitizeGroupType(string $type): string
    {
        $type = sanitize_key($type);

        return in_array($type, ['custom', 'recurring', 'non_recurring'], true) ? $type : 'custom';
    }

    private function sanitizeNotificationCondition(string $condition): string
    {
        $condition = sanitize_key($condition);

        return in_array($condition, ['none', 'individual', 'any_due', 'all_due'], true) ? $condition : 'none';
    }

    private function decimalForDb(?float $value): ?string
    {
        return $value === null ? null : number_format($value, 2, '.', '');
    }

    private function decodeMetadata(mixed $metadata): array
    {
        $decoded = is_string($metadata) && $metadata !== '' ? json_decode($metadata, true) : [];

        return is_array($decoded) ? $decoded : [];
    }

    private function truncate(string $value, int $maxLength): string
    {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($value) <= $maxLength ? $value : mb_substr($value, 0, $maxLength - 1) . '…';
        }

        return strlen($value) <= $maxLength ? $value : substr($value, 0, $maxLength - 3) . '...';
    }

    private function notifyBot(string $eventType, int $userId, array $payload): void
    {
        if ($this->botEventService === null) {
            return;
        }

        $this->botEventService->send($eventType, $userId, $payload);
    }

    private function normalizeOptionalDateTime(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $unixTime = strtotime($value);

        return $unixTime === false ? null : gmdate('Y-m-d H:i:s', $unixTime);
    }
}
