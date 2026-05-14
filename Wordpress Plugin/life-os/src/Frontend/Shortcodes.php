<?php

declare(strict_types=1);

namespace LifeOS\Frontend;

use DateTimeImmutable;
use DateTimeZone;
use LifeOS\Repositories\TimelineRepository;
use LifeOS\Services\FinanceProviderInterface;
use LifeOS\Services\HealthImportService;
use LifeOS\Services\MoodService;
use LifeOS\Services\PageProvisioner;
use LifeOS\Services\TaskService;
use LifeOS\Support\Options;

final class Shortcodes
{
    private const DOMAIN_LABELS = [
        'tasks' => 'Tasks',
        'health' => 'Health',
        'finance' => 'Finance',
        'mood' => 'Mood',
        'calendar' => 'Calendar',
        'notifications' => 'Alerts',
    ];

    public function __construct(
        private readonly TaskService $taskService,
        private readonly MoodService $moodService,
        private readonly HealthImportService $healthImportService,
        private readonly FinanceProviderInterface $financeProvider,
        private readonly TimelineRepository $timelineRepository,
        private readonly PageProvisioner $pageProvisioner,
        private readonly Options $options
    ) {
    }

    public function boot(): void
    {
        add_shortcode('life_os_dashboard', [$this, 'renderDashboard']);
        add_shortcode('life_os_tasks', [$this, 'renderTasks']);
        add_shortcode('life_os_health', [$this, 'renderHealth']);
        add_shortcode('life_os_finance', [$this, 'renderFinance']);
        add_shortcode('life_os_mood', [$this, 'renderMood']);
        add_shortcode('life_os_timeline', [$this, 'renderTimeline']);

        add_action('admin_post_life_os_front_task_create', [$this, 'handleTaskCreate']);
        add_action('admin_post_life_os_front_mood_create', [$this, 'handleMoodCreate']);
    }

    public function renderDashboard(): string
    {
        if (! is_user_logged_in()) {
            return $this->privateState('LIFE OS is private', 'Sign in to open your dashboard, timeline, and personal system data.');
        }

        $userId = get_current_user_id();
        $tasks = $this->taskService->listTasks($userId, null, 24);
        $pendingTasks = array_values(array_filter($tasks, static fn (array $task): bool => (string) $task['status'] === 'pending'));
        $moods = $this->moodService->listEntries($userId, 6);
        $healthSummary = $this->healthImportService->summaryForDate($userId, gmdate('Y-m-d'));
        $healthRecords = $this->healthImportService->recentRecords($userId, 6);
        $finance = $this->financeProvider->dashboardData($userId);
        $transactions = array_slice((array) ($finance['transactions'] ?? []), 0, 6);
        $timelineItems = $this->timelineRepository->recent($userId, 8);
        $financeStatus = (array) ($finance['status'] ?? []);

        $sections = [];
        $sections[] = '<section class="life-os-grid life-os-grid-4">'
            . $this->statCard('Open Queue', (string) count($pendingTasks), 'Tasks currently in motion', 'teal')
            . $this->statCard('Due Soon', (string) $this->taskService->countDueWithinHours($userId, 24), 'Items due in the next 24 hours', 'amber')
            . $this->statCard('Steps Today', (string) ((int) ($healthSummary['steps'] ?? 0)), 'Health bridge summary for today', 'mint')
            . $this->statCard('Finance Feed', ! empty($financeStatus['connected']) ? 'Live' : 'Offline', ! empty($financeStatus['connected']) ? 'SimpleFIN archive connected' : 'Connect a provider to start archiving', ! empty($financeStatus['connected']) ? 'navy' : 'rose')
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-2">'
            . $this->cardList(
                'Focus Queue',
                array_map(fn (array $task): string => $this->taskLine($task), array_slice($pendingTasks, 0, 5)),
                'No open tasks yet. Add one from the Tasks suite.',
                'The queue stays shared with Discord and the dashboard.'
            )
            . $this->cardList(
                'System Readiness',
                [
                    $this->readinessLine('Health bridge', $this->healthBridgeConfigured() ? 'Ready to accept signed imports.' : 'Set a Health Bridge Secret in LIFE OS settings.', $this->healthBridgeConfigured() ? 'mint' : 'amber'),
                    $this->readinessLine('Finance archive', ! empty($financeStatus['connected']) ? 'SimpleFIN connected and syncing on schedule.' : 'Open Finance Connections to attach SimpleFIN.', ! empty($financeStatus['connected']) ? 'teal' : 'rose'),
                    $this->readinessLine('Timeline recall', count($timelineItems) > 0 ? 'Recent cross-suite context is available.' : 'Timeline will populate as data flows in.', count($timelineItems) > 0 ? 'navy' : 'slate'),
                ],
                'No system notes yet.'
            )
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-3">'
            . $this->cardList(
                'Recent Health',
                array_map(fn (array $record): string => $this->healthRecordLine($record), $healthRecords),
                'No health records have been imported yet.',
                'Today\'s summary only rolls up metrics you have already archived locally.'
            )
            . $this->cardList(
                'Recent Mood',
                array_map(fn (array $entry): string => $this->moodLine($entry), $moods),
                'No mood check-ins yet.',
                'Mood context becomes useful once you log even short notes.'
            )
            . $this->cardList(
                'Recent Finance',
                array_map(fn (array $transaction): string => $this->financeLine($transaction), $transactions),
                'No finance transactions are archived yet.',
                'Finance entries remain available even after the provider window passes.'
            )
            . '</section>';

        $sections[] = $this->timelineStack(
            'Recent Timeline',
            array_map(fn (array $item): string => $this->timelineCard($item), $timelineItems),
            'No timeline items yet.',
            'Use the Timeline suite to ask what was true around a specific moment.'
        );

        return $this->page(
            'dashboard',
            $this->hero(
                'Personal Operating System',
                'A calmer view of everything that matters.',
                'LIFE OS brings your tasks, health, mood, finance, and timeline context into one private control surface built for daily use rather than setup screens.',
                [
                    $this->chip('Timezone ' . (string) $this->options->get('timezone', 'UTC'), 'slate'),
                    $this->chip($this->healthBridgeConfigured() ? 'Health bridge configured' : 'Health bridge needs setup', $this->healthBridgeConfigured() ? 'mint' : 'amber'),
                    $this->chip(! empty($financeStatus['connected']) ? 'Finance archive connected' : 'Finance archive offline', ! empty($financeStatus['connected']) ? 'teal' : 'rose'),
                ],
                [
                    ['label' => 'Open Tasks', 'url' => $this->featureUrl('tasks'), 'tone' => 'primary'],
                    ['label' => 'Review Timeline', 'url' => $this->featureUrl('timeline'), 'tone' => 'secondary'],
                    ['label' => 'Finance Connections', 'url' => current_user_can('manage_life_os') ? admin_url('admin.php?page=life-os-finance') : $this->featureUrl('finance'), 'tone' => 'ghost'],
                ]
            ),
            $sections
        );
    }

    public function renderTasks(): string
    {
        if (! is_user_logged_in()) {
            return $this->privateState('Tasks are private', 'Sign in to review your queue and add new work.');
        }

        $userId = get_current_user_id();
        $tasks = $this->taskService->listTasks($userId, null, 60);
        $pendingTasks = array_values(array_filter($tasks, static fn (array $task): bool => (string) $task['status'] === 'pending'));
        $completedTasks = array_values(array_filter($tasks, static fn (array $task): bool => (string) $task['status'] === 'completed'));
        $decayedTasks = array_values(array_filter($tasks, static fn (array $task): bool => (string) $task['status'] === 'decayed'));
        $overdueCount = count(array_filter($pendingTasks, fn (array $task): bool => $this->isOverdue($task)));
        $nextDue = $this->firstDueTask($pendingTasks);

        $sections = [];
        $sections[] = $this->renderNotices();
        $sections[] = '<section class="life-os-grid life-os-grid-4">'
            . $this->statCard('Pending', (string) count($pendingTasks), 'Active items still in the queue', 'teal')
            . $this->statCard('Due 24h', (string) $this->taskService->countDueWithinHours($userId, 24), 'Needs attention soon', 'amber')
            . $this->statCard('Overdue', (string) $overdueCount, 'Past due and still open', $overdueCount > 0 ? 'rose' : 'mint')
            . $this->statCard('Recently Closed', (string) count($completedTasks), 'Completed tasks kept in local history', 'navy')
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-2">'
            . $this->taskFormPanel()
            . $this->cardList(
                'Queue Lens',
                [
                    $this->readinessLine('Next due', $nextDue ? $this->formatTaskHeadline($nextDue) : 'No due-dated task is queued right now.', 'slate'),
                    $this->readinessLine('Decay system', count($decayedTasks) > 0 ? count($decayedTasks) . ' item(s) have decayed into the vault.' : 'Nothing has decayed into the vault yet.', 'amber'),
                    $this->readinessLine('Usage tip', 'Use description and priority on important items so later timeline lookups have better context.', 'mint'),
                ],
                'No queue notes yet.'
            )
            . '</section>';

        $sections[] = $this->tableWrap(
            ['Task', 'Due', 'Priority', 'Status'],
            array_map(fn (array $task): array => [
                $this->taskCell($task),
                $this->formatDueCell($task),
                $this->priorityBadge((string) ($task['priority'] ?? 'normal')),
                $this->statusBadge((string) $task['status']),
            ], array_slice($pendingTasks, 0, 18)),
            'No open tasks yet.',
            'Open Queue',
            'Everything here is still active. Discord and the site work against the same queue.'
        );

        $closedRows = array_map(fn (array $task): array => [
            $this->taskCell($task),
            $this->formatClosedAtCell($task),
            $this->priorityBadge((string) ($task['priority'] ?? 'normal')),
            $this->statusBadge((string) $task['status']),
        ], array_slice(array_merge($completedTasks, $decayedTasks), 0, 18));

        $sections[] = $this->tableWrap(
            ['Task', 'Closed / Updated', 'Priority', 'State'],
            $closedRows,
            'No completed or decayed tasks yet.',
            'Closed + Archived',
            'Completed and decayed items remain queryable for later timeline lookups.'
        );

        return $this->page(
            'tasks',
            $this->hero(
                'Tasks Suite',
                'A queue built for follow-through.',
                'Capture work quickly, decide what matters now, and keep enough metadata that your future self can understand why something existed.',
                [
                    $this->chip('Pending ' . count($pendingTasks), 'teal'),
                    $this->chip('Overdue ' . $overdueCount, $overdueCount > 0 ? 'rose' : 'mint'),
                    $this->chip('Decayed ' . count($decayedTasks), 'amber'),
                ],
                [
                    ['label' => 'Jump to Quick Add', 'url' => '#life-os-task-form', 'tone' => 'primary'],
                    ['label' => 'See Timeline', 'url' => $this->featureUrl('timeline'), 'tone' => 'secondary'],
                ]
            ),
            $sections
        );
    }

    public function renderHealth(): string
    {
        if (! is_user_logged_in()) {
            return $this->privateState('Health data is private', 'Sign in to view imported metrics and setup guidance.');
        }

        $userId = get_current_user_id();
        $summary = $this->healthImportService->summaryForDate($userId, gmdate('Y-m-d'));
        $recentRecords = $this->healthImportService->recentRecords($userId, 20);
        $endpoint = rest_url('life-os/v1/health/import');
        $bridgeId = 'iphone-shortcuts';
        $signatureFormula = '{timestamp}.{nonce}.POST./health/import.{rawBody}';
        $samplePayload = wp_json_encode([
            'wp_user_id' => $userId,
            'source' => 'ios_shortcut',
            'timezone' => (string) $this->options->get('timezone', 'UTC'),
            'records' => [
                [
                    'type' => 'step_count',
                    'value' => 7421,
                    'unit' => 'count',
                    'start_at' => gmdate('Y-m-d\T00:00:00P'),
                    'end_at' => gmdate('Y-m-d\T23:59:59P'),
                    'source_id' => 'steps-' . gmdate('Y-m-d'),
                ],
                [
                    'type' => 'sleep_interval',
                    'value' => 1,
                    'unit' => 'interval',
                    'start_at' => gmdate('Y-m-d\T23:05:00P', strtotime('-1 day')),
                    'end_at' => gmdate('Y-m-d\T06:41:00P'),
                    'source_id' => 'sleep-' . gmdate('Y-m-d'),
                ],
                [
                    'type' => 'heart_rate',
                    'value' => 62,
                    'unit' => 'bpm',
                    'start_at' => gmdate('Y-m-d\T09:30:00P'),
                    'source_id' => 'hr-' . gmdate('Y-m-d') . '-0930',
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $sections = [];
        $sections[] = '<section class="life-os-grid life-os-grid-4">'
            . $this->statCard('Steps Today', (string) ((int) ($summary['steps'] ?? 0)), 'Summed from archived step_count records', 'teal')
            . $this->statCard('Sleep Hours', (string) ($summary['sleep_hours'] ?? 0), 'Rolled up from sleep_interval entries', 'navy')
            . $this->statCard('Avg Heart Rate', $summary['average_heart_rate'] !== null ? (string) $summary['average_heart_rate'] : 'n/a', 'Average of imported heart rate records', 'rose')
            . $this->statCard('Latest Weight', $summary['latest_weight'] !== null ? (string) $summary['latest_weight'] : 'n/a', 'Most recent archived weight reading', 'mint')
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-2">'
            . $this->cardList(
                'Bridge Checklist',
                [
                    $this->readinessLine('1. Save a secret', $this->healthBridgeConfigured() ? 'Health Bridge Secret is already configured in LIFE OS settings.' : 'Open LIFE OS settings and save a Health Bridge Secret before sending requests.', $this->healthBridgeConfigured() ? 'mint' : 'amber'),
                    $this->readinessLine('2. Send signed requests', 'Your Shortcut or script must send HMAC-signed POST requests to the import endpoint.', 'teal'),
                    $this->readinessLine('3. Reuse source_id', 'Use source_id for stable dedupe so re-running a shortcut does not create duplicates.', 'navy'),
                    $this->readinessLine('4. Archive locally', 'LIFE OS stores imported records and timeline entries locally once they arrive.', 'slate'),
                ],
                'No setup notes yet.'
            )
            . $this->cardList(
                'Metrics That Power Today\'s Summary',
                [
                    $this->metricLine('step_count', 'Totals the day\'s steps'),
                    $this->metricLine('sleep_interval', 'Converts intervals into sleep hours'),
                    $this->metricLine('heart_rate / resting_heart_rate', 'Averages pulse samples'),
                    $this->metricLine('weight', 'Shows the latest recorded weight'),
                ],
                'Any metric type can be stored, but these feed the current summary cards.',
                'Other metric types still land in the health timeline and raw record history.'
            )
            . '</section>';

        if (current_user_can('manage_life_os')) {
            $sections[] = '<section class="life-os-grid life-os-grid-2">'
                . $this->codePanel(
                    'Bridge Endpoint',
                    $endpoint,
                    'POST signed JSON to this endpoint from your Shortcut, script, or bridge service.'
                )
                . $this->codePanel(
                    'Required Headers',
                    "Content-Type: application/json\n"
                    . "X-LifeOS-Bridge-Id: {$bridgeId}\n"
                    . "X-LifeOS-Timestamp: 2026-05-13T21:45:00Z\n"
                    . "X-LifeOS-Nonce: <uuid>\n"
                    . "X-LifeOS-Signature: <hex hmac sha256>",
                    'Use the Health Bridge Secret from LIFE OS settings to compute the signature.'
                )
                . '</section>';

            $sections[] = '<section class="life-os-grid life-os-grid-2">'
                . $this->codePanel(
                    'Signature Message',
                    $signatureFormula,
                    'HMAC SHA-256 over the exact raw JSON body. The request target for signing is /health/import.'
                )
                . $this->codePanel(
                    'Sample Payload',
                    $samplePayload ?: '{}',
                    'At minimum, each record needs type and start_at. end_at, value, unit, and source_id are optional but recommended.'
                )
                . '</section>';
        }

        $sections[] = $this->tableWrap(
            ['When', 'Metric', 'Value', 'Source'],
            array_map(fn (array $record): array => [
                $this->formatHealthTimeCell($record),
                $this->metricBadge((string) $record['metric_type']),
                $this->formatHealthValueCell($record),
                $this->chip(ucwords(str_replace('_', ' ', (string) $record['source'])), 'slate'),
            ], $recentRecords),
            'No health records have been imported yet.',
            'Recent Health Records',
            'Every accepted record is archived locally and also written into the timeline.'
        );

        return $this->page(
            'health',
            $this->hero(
                'Health Suite',
                'Bring private metrics into the timeline.',
                'The current health flow is bridge-based: you choose the device or script that reads Apple Health or another source, then LIFE OS accepts signed imports and turns them into local history.',
                [
                    $this->chip($this->healthBridgeConfigured() ? 'Bridge secret saved' : 'Bridge secret missing', $this->healthBridgeConfigured() ? 'mint' : 'amber'),
                    $this->chip('Records today ' . (string) ($summary['records_count'] ?? 0), 'teal'),
                    $this->chip('Endpoint ready', 'navy'),
                ],
                [
                    ['label' => 'LIFE OS Settings', 'url' => current_user_can('manage_life_os') ? admin_url('admin.php?page=life-os') : $this->featureUrl('dashboard'), 'tone' => 'primary'],
                    ['label' => 'Health Timeline', 'url' => $this->featureUrl('timeline') . '?life_os_domains%5B%5D=health', 'tone' => 'secondary'],
                ]
            ),
            $sections
        );
    }

    public function renderFinance(): string
    {
        if (! is_user_logged_in()) {
            return $this->privateState('Finance data is private', 'Sign in to view archived accounts, ledger history, and finance insights.');
        }

        $finance = $this->financeProvider->dashboardData(get_current_user_id());
        $status = (array) ($finance['status'] ?? []);
        $transactions = (array) ($finance['transactions'] ?? []);
        $accounts = (array) ($finance['accounts'] ?? []);
        $categories = (array) ($finance['category_totals'] ?? []);
        $budgetProjection = (array) ($finance['budget_projection'] ?? []);
        $recurring = (array) ($finance['recurring'] ?? []);
        $subscriptions = (array) ($finance['subscriptions'] ?? []);
        $timeline = (array) ($finance['timeline'] ?? []);

        $sections = [];

        if (! ($status['connected'] ?? false) && $transactions === []) {
            $sections[] = $this->cardList(
                'Finance Connection Needed',
                [
                    $this->readinessLine('SimpleFIN', 'Open Finance Connections and paste a SimpleFIN setup token to start archiving data.', 'rose'),
                    $this->readinessLine('CSV fallback', 'You can also import a manual CSV later through the finance import endpoint.', 'amber'),
                    $this->readinessLine('Retention model', 'Once data is imported, LIFE OS keeps the local archive even after upstream lookback expires.', 'navy'),
                ],
                'No finance provider is connected yet.'
            );
        }

        $sections[] = '<section class="life-os-grid life-os-grid-4">'
            . $this->statCard('Accounts', (string) count($accounts), 'Normalized accounts archived locally', 'teal')
            . $this->statCard('Stored Transactions', (string) (int) (($status['counts']['transactions'] ?? 0)), 'Local ledger rows retained beyond provider windows', 'navy')
            . $this->statCard('Recurring Signals', (string) count($recurring), 'Patterns inferred from your archive', 'amber')
            . $this->statCard('Subscriptions', (string) count($subscriptions), 'Likely recurring services detected', 'rose')
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-3">'
            . $this->cardList(
                'Feed Status',
                [
                    $this->readinessLine('Provider', ! empty($status['connected']) ? 'SimpleFIN connected' : 'Not connected', ! empty($status['connected']) ? 'mint' : 'rose'),
                    $this->readinessLine('Last successful sync', ! empty($status['last_success_at']) ? (string) $status['last_success_at'] : 'No sync has completed yet.', 'slate'),
                    $this->readinessLine('Raw logs', (string) (int) (($status['counts']['raw_logs'] ?? 0)) . ' append-only payload rows', 'navy'),
                ],
                'No finance status is available yet.'
            )
            . $this->cardList(
                'Local Retention',
                [
                    $this->metricLine('Daily feed', 'SimpleFIN is treated as a daily update source rather than real time'),
                    $this->metricLine('Archive', 'Imported transactions stay available locally even after upstream lookback expires'),
                    $this->metricLine('Rebuild path', 'Raw logs and import batches allow future reprocessing'),
                ],
                'Retention details will appear once the first sync finishes.'
            )
            . $this->cardList(
                'Receipt + Budget Notes',
                [
                    $this->metricLine('Receipt matching', 'Receipts should attach to local archived transactions, not provider responses'),
                    $this->metricLine('Categories', 'Provider raw data is preserved, but local categorization drives projections'),
                    $this->metricLine('Budgets', 'Projected monthly totals are based on your archived 30-day actuals'),
                ],
                'Budget and receipt tools build on the same local ledger.'
            )
            . '</section>';

        $sections[] = $this->tableWrap(
            ['Institution', 'Account', 'Balance', 'Available', 'As Of'],
            array_map(fn (array $account): array => [
                '<strong>' . esc_html((string) ($account['institution_name'] ?? '')) . '</strong><br><small>' . esc_html((string) ($account['subtype'] ?? 'account')) . '</small>',
                esc_html((string) ($account['account_name'] ?? '')),
                $this->amountBadge((float) ($account['current_balance'] ?? 0), (string) ($account['currency_code'] ?? '')),
                $this->amountBadge((float) ($account['available_balance'] ?? 0), (string) ($account['currency_code'] ?? '')),
                esc_html((string) ($account['balance_date'] ?? 'n/a')),
            ], array_slice($accounts, 0, 12)),
            'No connected finance accounts yet.',
            'Accounts',
            'Balances are archived locally so historical snapshots can outlive the provider feed.'
        );

        $sections[] = $this->tableWrap(
            ['Date', 'Merchant', 'Category', 'Amount'],
            array_map(fn (array $transaction): array => [
                esc_html((string) $transaction['date_posted']),
                '<strong>' . esc_html((string) $transaction['name']) . '</strong><br><small>' . esc_html((string) ($transaction['merchant_name'] ?? 'Archived transaction')) . '</small>',
                $this->chip(ucfirst(str_replace('_', ' ', (string) ($transaction['category'] ?? 'uncategorized'))), 'slate'),
                $this->amountBadge((float) $transaction['amount'], (string) ($transaction['iso_currency_code'] ?? 'USD')),
            ], array_slice($transactions, 0, 20)),
            'No transactions have been archived yet.',
            'Ledger',
            'These rows come from the normalized finance tables, not from live provider responses.'
        );

        $sections[] = '<section class="life-os-grid life-os-grid-2">'
            . $this->cardList(
                'Category Spend (30d)',
                array_map(fn (array $row): string => '<strong>' . esc_html(ucfirst(str_replace('_', ' ', (string) $row['category']))) . '</strong><br><small>$' . esc_html(number_format((float) $row['actual_30d'], 2)) . ' actual spend</small>', $categories),
                'Categories will appear once transactions are archived.'
            )
            . $this->cardList(
                'Subscription Candidates',
                array_map(fn (array $row): string => '<strong>' . esc_html((string) $row['merchant']) . '</strong><br><small>' . esc_html((string) $row['date_posted']) . ' | $' . esc_html(number_format((float) $row['amount'], 2)) . '</small>', $subscriptions),
                'No likely subscriptions detected yet.'
            )
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-2">'
            . $this->tableWrap(
                ['Merchant', 'Amount', 'Occurrences', 'Latest'],
                array_map(fn (array $row): array => [
                    esc_html((string) $row['merchant']),
                    $this->amountBadge((float) $row['amount'], 'USD'),
                    esc_html((string) $row['count']),
                    esc_html((string) $row['latest_date']),
                ], $recurring),
                'No recurring-spend patterns detected yet.',
                'Recurring Spend',
                'These are local heuristic detections, not provider-owned recurring objects.'
            )
            . $this->tableWrap(
                ['Category', 'Actual 30d', 'Projected Monthly'],
                array_map(fn (array $row): array => [
                    esc_html(ucfirst(str_replace('_', ' ', (string) $row['category']))),
                    '$' . esc_html(number_format((float) $row['actual_30d'], 2)),
                    '$' . esc_html(number_format((float) $row['projected_monthly'], 2)),
                ], $budgetProjection),
                'Budget projections will appear after enough transactions are archived.',
                'Budget Projection',
                'Projections currently mirror recent actuals, making them easy to refine later.'
            )
            . '</section>';

        $sections[] = $this->timelineStack(
            'Finance Timeline',
            array_map(fn (array $item): string => $this->timelineCard($item), $timeline),
            'No finance timeline entries yet.',
            'Timeline entries stay queryable even if the source transaction disappears from the provider feed later.'
        );

        return $this->page(
            'finance',
            $this->hero(
                'Finance Suite',
                'Daily feed in, durable archive out.',
                'SimpleFIN is treated as an inbound read-only feed. LIFE OS keeps the normalized tables, raw payload logs, and long-term timeline so your history remains useful after upstream limits kick in.',
                [
                    $this->chip(! empty($status['connected']) ? 'SimpleFIN connected' : 'SimpleFIN not connected', ! empty($status['connected']) ? 'teal' : 'rose'),
                    $this->chip('Raw logs ' . (string) (int) (($status['counts']['raw_logs'] ?? 0)), 'navy'),
                    $this->chip('Last sync ' . (! empty($status['last_success_at']) ? 'available' : 'pending'), ! empty($status['last_success_at']) ? 'mint' : 'amber'),
                ],
                [
                    ['label' => current_user_can('manage_life_os') ? 'Manage Finance Connections' : 'Open Finance', 'url' => current_user_can('manage_life_os') ? admin_url('admin.php?page=life-os-finance') : $this->featureUrl('finance'), 'tone' => 'primary'],
                    ['label' => 'View Timeline', 'url' => $this->featureUrl('timeline') . '?life_os_domains%5B%5D=finance', 'tone' => 'secondary'],
                ]
            ),
            $sections
        );
    }

    public function renderMood(): string
    {
        if (! is_user_logged_in()) {
            return $this->privateState('Mood data is private', 'Sign in to log check-ins and review emotional context.');
        }

        $entries = $this->moodService->listEntries(get_current_user_id(), 30);
        $moodCounts = $this->moodCounts($entries);
        $lastEntry = $entries[0] ?? null;

        $sections = [];
        $sections[] = $this->renderNotices();
        $sections[] = '<section class="life-os-grid life-os-grid-4">'
            . $this->statCard('Check-ins', (string) count($entries), 'Recent mood entries kept in local history', 'teal')
            . $this->statCard('Dominant Mood', $this->dominantMood($moodCounts), 'Most frequent recent category', 'rose')
            . $this->statCard('Last Check-in', $lastEntry ? ucfirst((string) $lastEntry['category']) : 'n/a', $lastEntry ? $this->localTime((string) $lastEntry['happened_at']) : 'Nothing logged yet', 'navy')
            . $this->statCard('Noted Entries', (string) count(array_filter($entries, static fn (array $entry): bool => trim((string) ($entry['note'] ?? '')) !== '')), 'Entries with extra written context', 'mint')
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-2">'
            . $this->moodFormPanel()
            . $this->cardList(
                'Recent Pattern Snapshot',
                array_map(fn (string $category, int $count): string => '<strong>' . esc_html(ucfirst($category)) . '</strong><br><small>' . esc_html((string) $count) . ' check-in(s)</small>', array_keys($moodCounts), array_values($moodCounts)),
                'No mood patterns available yet.',
                'Short, honest notes here make timeline lookups much more useful later.'
            )
            . '</section>';

        $sections[] = $this->timelineStack(
            'Recent Mood Entries',
            array_map(fn (array $entry): string => $this->moodCard($entry), array_slice($entries, 0, 16)),
            'No mood entries yet.',
            'Each entry is timestamped and also written into the timeline.'
        );

        return $this->page(
            'mood',
            $this->hero(
                'Mood Suite',
                'Emotional context belongs next to the rest of your life.',
                'These entries are intentionally lightweight so you can preserve how a day felt without turning reflection into busywork.',
                [
                    $this->chip('Recent entries ' . count($entries), 'teal'),
                    $this->chip('Dominant ' . $this->dominantMood($moodCounts), 'rose'),
                ],
                [
                    ['label' => 'Log a Check-in', 'url' => '#life-os-mood-form', 'tone' => 'primary'],
                    ['label' => 'Open Timeline', 'url' => $this->featureUrl('timeline') . '?life_os_domains%5B%5D=mood', 'tone' => 'secondary'],
                ]
            ),
            $sections
        );
    }

    public function renderTimeline(): string
    {
        if (! is_user_logged_in()) {
            return $this->privateState('Timeline is private', 'Sign in to inspect moment-based context across every suite.');
        }

        $userId = get_current_user_id();
        $atInput = isset($_GET['life_os_at']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_at'])) : '';
        $radius = isset($_GET['life_os_radius']) ? max(15, (int) $_GET['life_os_radius']) : 60;
        $domains = $this->selectedDomains();
        $items = [];
        $mode = 'recent';

        if ($atInput !== '') {
            $atIso = $this->normalizeLocalInputToIso($atInput);
            if ($atIso !== null) {
                $items = $this->timelineRepository->moment($userId, gmdate('Y-m-d H:i:s', strtotime($atIso)), $radius * 60, $domains);
                $mode = 'moment';
            }
        }

        if ($items === []) {
            $items = $this->timelineRepository->recent($userId, 24, $domains);
        }

        $domainCounts = $this->timelineDomainCounts($items);

        $sections = [];
        $sections[] = '<section class="life-os-grid life-os-grid-4">'
            . $this->statCard('Mode', $mode === 'moment' ? 'Moment' : 'Recent', $mode === 'moment' ? 'Querying nearby context around a chosen timestamp' : 'Showing the latest cross-suite activity', 'teal')
            . $this->statCard('Items', (string) count($items), 'Rows returned from the timeline index', 'navy')
            . $this->statCard('Domains', (string) count($domainCounts), 'Distinct suites represented in this view', 'mint')
            . $this->statCard('Radius', (string) $radius . 'm', 'Applied to moment lookup mode', 'amber')
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-2">'
            . $this->timelineQueryPanel($atInput, $radius, $domains)
            . $this->cardList(
                'Visible Domains',
                $domainCounts !== [] ? array_map(fn (string $domain, int $count): string => $this->domainBadge($domain) . '<br><small>' . esc_html((string) $count) . ' item(s)</small>', array_keys($domainCounts), array_values($domainCounts)) : [],
                'No domain filters are active.',
                'Use the checkboxes in the lookup form to narrow the moment view to specific suites.'
            )
            . '</section>';

        $sections[] = $this->timelineStack(
            $mode === 'moment' ? 'Moment Results' : 'Recent Timeline',
            array_map(fn (array $item): string => $this->timelineCard($item), $items),
            'No timeline items were found for this query.',
            $mode === 'moment'
                ? 'Try widening the radius or removing a domain filter if you expected more context.'
                : 'The timeline fills itself as each suite begins storing events locally.'
        );

        return $this->page(
            'timeline',
            $this->hero(
                'Timeline Suite',
                'Ask what was true around a moment.',
                'This view is the connective tissue of LIFE OS. It lets you scan recent activity or anchor on a timestamp to understand what was happening across tasks, health, finance, mood, and more.',
                [
                    $this->chip($mode === 'moment' ? 'Moment lookup active' : 'Recent mode', 'teal'),
                    $this->chip($domains !== [] ? 'Filtered view' : 'All domains', $domains !== [] ? 'amber' : 'slate'),
                ],
                [
                    ['label' => 'Lookup a Moment', 'url' => '#life-os-timeline-form', 'tone' => 'primary'],
                    ['label' => 'Back to Dashboard', 'url' => $this->featureUrl('dashboard'), 'tone' => 'secondary'],
                ]
            ),
            $sections
        );
    }

    public function handleTaskCreate(): void
    {
        if (! is_user_logged_in()) {
            wp_die('You must be logged in to create a task.', 403);
        }

        check_admin_referer('life_os_front_task_create');

        $title = isset($_POST['title']) ? sanitize_text_field(wp_unslash((string) $_POST['title'])) : '';
        if ($title === '') {
            $this->redirectBack('task_error', 'Task title is required.');
        }

        $dueAt = isset($_POST['due_at']) ? sanitize_text_field(wp_unslash((string) $_POST['due_at'])) : '';
        $decayHours = isset($_POST['decay_after_hours']) && $_POST['decay_after_hours'] !== '' ? (int) $_POST['decay_after_hours'] : null;
        $description = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash((string) $_POST['description'])) : '';
        $priority = isset($_POST['priority']) ? sanitize_key(wp_unslash((string) $_POST['priority'])) : 'normal';

        $this->taskService->createTask(get_current_user_id(), [
            'title' => $title,
            'description' => $description,
            'priority' => $priority,
            'due_at' => $this->normalizeLocalInputToIso($dueAt),
            'decay_after_hours' => $decayHours,
        ], 'site_form');

        $this->redirectBack('task_created');
    }

    public function handleMoodCreate(): void
    {
        if (! is_user_logged_in()) {
            wp_die('You must be logged in to create a mood entry.', 403);
        }

        check_admin_referer('life_os_front_mood_create');

        $category = isset($_POST['category']) ? sanitize_key(wp_unslash((string) $_POST['category'])) : 'neutral';
        $note = isset($_POST['note']) ? sanitize_textarea_field(wp_unslash((string) $_POST['note'])) : '';
        $happenedAt = isset($_POST['happened_at']) ? sanitize_text_field(wp_unslash((string) $_POST['happened_at'])) : '';

        $this->moodService->createEntry(get_current_user_id(), [
            'category' => $category,
            'note' => $note,
            'happened_at' => $this->normalizeLocalInputToIso($happenedAt) ?: gmdate('c'),
        ], 'site_form');

        $this->redirectBack('mood_created');
    }

    private function page(string $active, string $hero, array $sections): string
    {
        $html = $this->styles();
        $html .= '<div class="life-os-shell">';
        $html .= $this->featureNav($active);
        $html .= $hero;

        foreach ($sections as $section) {
            if ($section === '') {
                continue;
            }
            $html .= $section;
        }

        $html .= '</div>';

        return $html;
    }

    private function privateState(string $title, string $body): string
    {
        return $this->styles()
            . '<div class="life-os-shell">'
            . '<section class="life-os-hero life-os-hero-compact"><div class="life-os-hero-copy"><span class="life-os-kicker">Private Workspace</span><h1>' . esc_html($title) . '</h1><p>' . esc_html($body) . '</p></div></section>'
            . '</div>';
    }

    private function hero(string $kicker, string $title, string $body, array $chips = [], array $actions = []): string
    {
        $html = '<section class="life-os-hero"><div class="life-os-hero-copy">';
        $html .= '<span class="life-os-kicker">' . esc_html($kicker) . '</span>';
        $html .= '<h1>' . esc_html($title) . '</h1>';
        $html .= '<p>' . esc_html($body) . '</p>';

        if ($chips !== []) {
            $html .= '<div class="life-os-chip-row">' . implode('', $chips) . '</div>';
        }

        if ($actions !== []) {
            $html .= '<div class="life-os-action-row">';
            foreach ($actions as $action) {
                $html .= $this->actionButton(
                    (string) ($action['label'] ?? 'Open'),
                    (string) ($action['url'] ?? '#'),
                    (string) ($action['tone'] ?? 'secondary')
                );
            }
            $html .= '</div>';
        }

        $html .= '</div><div class="life-os-hero-rail">';
        $html .= '<div class="life-os-hero-note"><strong>Built for retention</strong><span>Every suite is designed to preserve context locally so the system gets more useful over time.</span></div>';
        $html .= '<div class="life-os-hero-note"><strong>Built for recall</strong><span>Tasks, health, finance, mood, and notifications all flow into the same timeline-first memory.</span></div>';
        $html .= '</div></section>';

        return $html;
    }

    private function featureNav(string $active): string
    {
        $links = [];
        foreach ($this->pageProvisioner->pages() as $key => $page) {
            if (! $page['exists'] || $page['url'] === '') {
                continue;
            }

            $class = $key === $active ? 'life-os-nav-link is-active' : 'life-os-nav-link';
            $links[] = '<a class="' . esc_attr($class) . '" href="' . esc_url((string) $page['url']) . '">' . esc_html((string) $page['title']) . '</a>';
        }

        return '<nav class="life-os-nav">' . implode('', $links) . '</nav>';
    }

    private function taskFormPanel(): string
    {
        $html = '<section class="life-os-panel" id="life-os-task-form">';
        $html .= '<div class="life-os-panel-header"><div><h3>Quick Add Task</h3><p>Capture title, context, priority, and a soft decay rule in one step.</p></div></div>';
        $html .= '<form class="life-os-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $html .= wp_nonce_field('life_os_front_task_create', '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="life_os_front_task_create" />';
        $html .= '<label class="life-os-span-2">Title<input type="text" name="title" required /></label>';
        $html .= '<label class="life-os-span-2">Description<textarea name="description" rows="4" placeholder="Why this matters, what done looks like, or anything future-you will need."></textarea></label>';
        $html .= '<label>Priority<select name="priority"><option value="low">Low</option><option value="normal" selected>Normal</option><option value="high">High</option></select></label>';
        $html .= '<label>Due At<input type="datetime-local" name="due_at" /></label>';
        $html .= '<label>Decay After Hours<input type="number" min="1" name="decay_after_hours" placeholder="24" /></label>';
        $html .= '<div class="life-os-form-actions life-os-span-2"><button type="submit">Add Task</button></div>';
        $html .= '</form></section>';

        return $html;
    }

    private function moodFormPanel(): string
    {
        $html = '<section class="life-os-panel" id="life-os-mood-form">';
        $html .= '<div class="life-os-panel-header"><div><h3>Quick Log Mood</h3><p>Keep the check-in small enough that you\'ll actually do it, but rich enough to help later timeline recall.</p></div></div>';
        $html .= '<form class="life-os-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $html .= wp_nonce_field('life_os_front_mood_create', '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="life_os_front_mood_create" />';
        $html .= '<label>Category<select name="category"><option value="great">Great</option><option value="good">Good</option><option value="neutral" selected>Neutral</option><option value="low">Low</option><option value="overwhelmed">Overwhelmed</option></select></label>';
        $html .= '<label>Happened At<input type="datetime-local" name="happened_at" /></label>';
        $html .= '<label class="life-os-span-2">Note<textarea name="note" rows="4" placeholder="A sentence or two about what shaped the moment is enough."></textarea></label>';
        $html .= '<div class="life-os-form-actions life-os-span-2"><button type="submit">Save Mood Entry</button></div>';
        $html .= '</form></section>';

        return $html;
    }

    private function timelineQueryPanel(string $atInput, int $radius, array $domains): string
    {
        $html = '<section class="life-os-panel" id="life-os-timeline-form">';
        $html .= '<div class="life-os-panel-header"><div><h3>Moment Lookup</h3><p>Ask what was happening around a specific time and optionally narrow the view to selected suites.</p></div></div>';
        $html .= '<form class="life-os-form" method="get">';
        $html .= '<label>At<input type="datetime-local" name="life_os_at" value="' . esc_attr($atInput) . '" /></label>';
        $html .= '<label>Radius Minutes<input type="number" min="15" step="15" name="life_os_radius" value="' . esc_attr((string) $radius) . '" /></label>';
        $html .= '<fieldset class="life-os-domain-fieldset life-os-span-2"><legend>Filter Domains</legend><div class="life-os-domain-checks">';
        foreach (self::DOMAIN_LABELS as $domain => $label) {
            $checked = in_array($domain, $domains, true);
            $html .= '<label class="life-os-domain-check"><input type="checkbox" name="life_os_domains[]" value="' . esc_attr($domain) . '" ' . checked($checked, true, false) . ' /> <span>' . esc_html($label) . '</span></label>';
        }
        $html .= '</div></fieldset>';
        $html .= '<div class="life-os-form-actions life-os-span-2"><button type="submit">Run Lookup</button></div>';
        $html .= '</form></section>';

        return $html;
    }

    private function timelineStack(string $title, array $items, string $empty, string $intro = ''): string
    {
        $html = '<section class="life-os-panel">';
        $html .= '<div class="life-os-panel-header"><div><h3>' . esc_html($title) . '</h3>';
        if ($intro !== '') {
            $html .= '<p>' . esc_html($intro) . '</p>';
        }
        $html .= '</div></div>';

        if ($items === []) {
            $html .= '<p class="life-os-empty">' . esc_html($empty) . '</p></section>';
            return $html;
        }

        $html .= '<div class="life-os-stack">' . implode('', $items) . '</div></section>';

        return $html;
    }

    private function tableWrap(array $headers, array $rows, string $empty, string $title = '', string $intro = ''): string
    {
        $html = '<section class="life-os-panel">';
        if ($title !== '' || $intro !== '') {
            $html .= '<div class="life-os-panel-header"><div>';
            if ($title !== '') {
                $html .= '<h3>' . esc_html($title) . '</h3>';
            }
            if ($intro !== '') {
                $html .= '<p>' . esc_html($intro) . '</p>';
            }
            $html .= '</div></div>';
        }

        if ($rows === []) {
            $html .= '<p class="life-os-empty">' . esc_html($empty) . '</p></section>';
            return $html;
        }

        $html .= '<div class="life-os-table-wrap"><table class="life-os-table"><thead><tr>';
        foreach ($headers as $header) {
            $html .= '<th>' . esc_html($header) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $column) {
                $html .= '<td>' . $column . '</td>';
            }
            $html .= '</tr>';
        }

        $html .= '</tbody></table></div></section>';

        return $html;
    }

    private function cardList(string $title, array $items, string $empty, string $intro = ''): string
    {
        $html = '<section class="life-os-panel">';
        $html .= '<div class="life-os-panel-header"><div><h3>' . esc_html($title) . '</h3>';
        if ($intro !== '') {
            $html .= '<p>' . esc_html($intro) . '</p>';
        }
        $html .= '</div></div>';

        if ($items === []) {
            $html .= '<p class="life-os-empty">' . esc_html($empty) . '</p></section>';
            return $html;
        }

        $html .= '<ul class="life-os-card-list">';
        foreach ($items as $item) {
            $html .= '<li>' . $item . '</li>';
        }
        $html .= '</ul></section>';

        return $html;
    }

    private function codePanel(string $title, string $code, string $caption = ''): string
    {
        $html = '<section class="life-os-panel">';
        $html .= '<div class="life-os-panel-header"><div><h3>' . esc_html($title) . '</h3>';
        if ($caption !== '') {
            $html .= '<p>' . esc_html($caption) . '</p>';
        }
        $html .= '</div></div>';
        $html .= '<pre class="life-os-code"><code>' . esc_html($code) . '</code></pre>';
        $html .= '</section>';

        return $html;
    }

    private function statCard(string $label, string $value, string $caption, string $tone = 'slate'): string
    {
        return '<article class="life-os-stat life-os-tone-' . esc_attr($tone) . '"><div class="life-os-stat-label">' . esc_html($label) . '</div><strong>' . esc_html($value) . '</strong><span>' . esc_html($caption) . '</span></article>';
    }

    private function chip(string $label, string $tone = 'slate'): string
    {
        return '<span class="life-os-chip life-os-tone-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
    }

    private function actionButton(string $label, string $url, string $tone = 'secondary'): string
    {
        return '<a class="life-os-button is-' . esc_attr($tone) . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    private function statusBadge(string $status): string
    {
        $tone = match ($status) {
            'completed' => 'mint',
            'decayed' => 'amber',
            default => 'teal',
        };

        return '<span class="life-os-badge life-os-tone-' . esc_attr($tone) . '">' . esc_html(ucfirst($status)) . '</span>';
    }

    private function priorityBadge(string $priority): string
    {
        $tone = match ($priority) {
            'high' => 'rose',
            'low' => 'mint',
            default => 'slate',
        };

        return '<span class="life-os-badge life-os-tone-' . esc_attr($tone) . '">' . esc_html(ucfirst($priority)) . '</span>';
    }

    private function metricBadge(string $metric): string
    {
        return '<span class="life-os-badge life-os-tone-navy">' . esc_html(ucwords(str_replace('_', ' ', $metric))) . '</span>';
    }

    private function domainBadge(string $domain): string
    {
        return '<span class="life-os-domain-pill">' . esc_html(self::DOMAIN_LABELS[$domain] ?? ucfirst($domain)) . '</span>';
    }

    private function amountBadge(float $amount, string $currency): string
    {
        $class = $amount < 0 ? 'is-negative' : 'is-positive';
        $prefix = $currency !== '' ? esc_html($currency) . ' ' : '$';

        return '<span class="life-os-amount ' . esc_attr($class) . '">' . $prefix . esc_html(number_format($amount, 2)) . '</span>';
    }

    private function taskLine(array $task): string
    {
        $due = $this->formatDueText($task);
        $description = trim((string) ($task['description'] ?? ''));

        return '<strong>' . esc_html((string) $task['title']) . '</strong>'
            . '<div class="life-os-inline-meta">' . $this->statusBadge((string) $task['status']) . $this->priorityBadge((string) ($task['priority'] ?? 'normal')) . '</div>'
            . ($description !== '' ? '<br><small>' . esc_html($description) . '</small>' : '')
            . '<br><small>' . esc_html($due) . '</small>';
    }

    private function financeLine(array $transaction): string
    {
        return '<strong>' . esc_html((string) $transaction['name']) . '</strong>'
            . '<div class="life-os-inline-meta">' . $this->chip((string) $transaction['date_posted'], 'slate') . $this->amountBadge((float) $transaction['amount'], (string) ($transaction['iso_currency_code'] ?? 'USD')) . '</div>'
            . '<br><small>' . esc_html(ucfirst(str_replace('_', ' ', (string) ($transaction['category'] ?? 'uncategorized')))) . '</small>';
    }

    private function moodLine(array $entry): string
    {
        $note = trim((string) ($entry['note'] ?? ''));

        return $this->chip(ucfirst((string) $entry['category']), 'rose')
            . '<br><small>' . esc_html($this->localTime((string) $entry['happened_at'])) . '</small>'
            . ($note !== '' ? '<br><small>' . esc_html($note) . '</small>' : '');
    }

    private function healthRecordLine(array $record): string
    {
        return $this->metricBadge((string) $record['metric_type'])
            . '<br><small>' . esc_html($this->healthValue($record)) . '</small>'
            . '<br><small>' . esc_html($this->localTime((string) ($record['end_at'] ?: $record['start_at']))) . '</small>';
    }

    private function readinessLine(string $title, string $body, string $tone): string
    {
        return '<strong>' . esc_html($title) . '</strong><div class="life-os-inline-meta">' . $this->chip(ucfirst($tone), $tone) . '</div><br><small>' . esc_html($body) . '</small>';
    }

    private function metricLine(string $title, string $body): string
    {
        return '<strong>' . esc_html($title) . '</strong><br><small>' . esc_html($body) . '</small>';
    }

    private function taskCell(array $task): string
    {
        $title = '<strong>' . esc_html((string) $task['title']) . '</strong>';
        $description = trim((string) ($task['description'] ?? ''));

        if ($description === '') {
            return $title;
        }

        return $title . '<br><small>' . esc_html($description) . '</small>';
    }

    private function formatDueCell(array $task): string
    {
        if (empty($task['due_at'])) {
            return '<span class="life-os-muted">No due date</span>';
        }

        $formatted = $this->localTime((string) $task['due_at']);
        $suffix = $this->isOverdue($task) ? '<br><small class="life-os-text-danger">Overdue</small>' : '';

        return esc_html($formatted) . $suffix;
    }

    private function formatClosedAtCell(array $task): string
    {
        if (! empty($task['completed_at'])) {
            return esc_html($this->localTime((string) $task['completed_at']));
        }

        if (! empty($task['updated_at'])) {
            return esc_html($this->localTime((string) $task['updated_at']));
        }

        return '<span class="life-os-muted">n/a</span>';
    }

    private function formatHealthTimeCell(array $record): string
    {
        $start = (string) $record['start_at'];
        $end = (string) ($record['end_at'] ?? '');

        if ($end !== '') {
            return esc_html($this->localTime($start)) . '<br><small>' . esc_html($this->localTime($end)) . '</small>';
        }

        return esc_html($this->localTime($start));
    }

    private function formatHealthValueCell(array $record): string
    {
        return '<strong>' . esc_html($this->healthValue($record)) . '</strong>';
    }

    private function moodCard(array $entry): string
    {
        $note = trim((string) ($entry['note'] ?? ''));

        return '<article class="life-os-stack-card">'
            . '<div class="life-os-stack-top">' . $this->chip(ucfirst((string) $entry['category']), 'rose') . '<span class="life-os-muted">' . esc_html($this->localTime((string) $entry['happened_at'])) . '</span></div>'
            . ($note !== '' ? '<p>' . esc_html($note) . '</p>' : '<p class="life-os-muted">No extra note added for this check-in.</p>')
            . '</article>';
    }

    private function timelineCard(array $item): string
    {
        $time = (string) ($item['occurred_at'] ?: $item['start_at'] ?: $item['created_at']);
        $summary = trim((string) ($item['summary'] ?? ''));
        $domain = (string) $item['domain'];

        return '<article class="life-os-stack-card">'
            . '<div class="life-os-stack-top">' . $this->domainBadge($domain) . '<span class="life-os-muted">' . esc_html($this->localTime($time)) . '</span></div>'
            . '<h4>' . esc_html((string) $item['title']) . '</h4>'
            . '<p>' . esc_html($summary !== '' ? $summary : 'No extra summary was stored for this event.') . '</p>'
            . '</article>';
    }

    private function moodCounts(array $entries): array
    {
        $counts = [];
        foreach ($entries as $entry) {
            $category = (string) ($entry['category'] ?? 'neutral');
            if (! isset($counts[$category])) {
                $counts[$category] = 0;
            }
            $counts[$category]++;
        }

        arsort($counts);

        return $counts;
    }

    private function dominantMood(array $counts): string
    {
        if ($counts === []) {
            return 'n/a';
        }

        return ucfirst((string) array_key_first($counts));
    }

    private function timelineDomainCounts(array $items): array
    {
        $counts = [];
        foreach ($items as $item) {
            $domain = (string) ($item['domain'] ?? 'system');
            if (! isset($counts[$domain])) {
                $counts[$domain] = 0;
            }
            $counts[$domain]++;
        }

        arsort($counts);

        return $counts;
    }

    private function selectedDomains(): array
    {
        $domains = isset($_GET['life_os_domains']) ? (array) wp_unslash($_GET['life_os_domains']) : [];
        $domains = array_values(array_filter(array_map('sanitize_key', $domains), static fn (string $domain): bool => isset(self::DOMAIN_LABELS[$domain])));

        return array_values(array_unique($domains));
    }

    private function firstDueTask(array $tasks): ?array
    {
        foreach ($tasks as $task) {
            if (! empty($task['due_at'])) {
                return $task;
            }
        }

        return $tasks[0] ?? null;
    }

    private function formatTaskHeadline(array $task): string
    {
        $headline = (string) $task['title'];
        if (! empty($task['due_at'])) {
            $headline .= ' | ' . $this->localTime((string) $task['due_at']);
        }

        return $headline;
    }

    private function formatDueText(array $task): string
    {
        if (empty($task['due_at'])) {
            return 'No due date';
        }

        return $this->localTime((string) $task['due_at']) . ($this->isOverdue($task) ? ' | overdue' : '');
    }

    private function isOverdue(array $task): bool
    {
        if ((string) ($task['status'] ?? '') !== 'pending' || empty($task['due_at'])) {
            return false;
        }

        $timestamp = strtotime((string) $task['due_at'] . ' UTC');

        return $timestamp !== false && $timestamp < time();
    }

    private function healthValue(array $record): string
    {
        $value = $record['value_decimal'] ?? null;
        $unit = trim((string) ($record['unit'] ?? ''));

        if ($value === null || $value === '') {
            return $unit !== '' ? $unit : 'Recorded';
        }

        $formatted = number_format((float) $value, ((float) $value) === floor((float) $value) ? 0 : 2);

        return trim($formatted . ' ' . $unit);
    }

    private function localTime(string $gmtTime, string $format = 'M j, Y g:i A'): string
    {
        return get_date_from_gmt($gmtTime, $format);
    }

    private function healthBridgeConfigured(): bool
    {
        return trim((string) $this->options->get('health_bridge_secret', '')) !== '';
    }

    private function featureUrl(string $feature): string
    {
        $pages = $this->pageProvisioner->pages();
        if (! isset($pages[$feature]) || empty($pages[$feature]['url'])) {
            return home_url('/');
        }

        return (string) $pages[$feature]['url'];
    }

    private function renderNotices(): string
    {
        $notice = isset($_GET['life_os_notice']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_notice'])) : '';
        if ($notice === '') {
            return '';
        }

        $message = match ($notice) {
            'task_created' => 'Task created successfully.',
            'mood_created' => 'Mood entry saved successfully.',
            'task_error' => isset($_GET['life_os_message']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_message'])) : 'Something went wrong.',
            default => '',
        };

        if ($message === '') {
            return '';
        }

        $class = $notice === 'task_error' ? 'life-os-alert is-error' : 'life-os-alert is-success';

        return '<div class="' . esc_attr($class) . '">' . esc_html($message) . '</div>';
    }

    private function normalizeLocalInputToIso(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $value, wp_timezone());
        if (! $date instanceof DateTimeImmutable) {
            $unixTime = strtotime($value);
            return $unixTime === false ? null : gmdate('c', $unixTime);
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    private function redirectBack(string $notice, string $message = ''): never
    {
        $redirect = wp_get_referer() ?: home_url('/');
        $args = ['life_os_notice' => $notice];

        if ($message !== '') {
            $args['life_os_message'] = $message;
        }

        wp_safe_redirect(add_query_arg($args, $redirect));
        exit;
    }

    private function styles(): string
    {
        static $printed = false;
        if ($printed) {
            return '';
        }

        $printed = true;

        return <<<'HTML'
<style>
@import url('https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&family=Newsreader:opsz,wght@6..72,600;6..72,700&display=swap');
.life-os-shell{--paper:#fffdf7;--canvas:#f5f7f7;--card:#fffdfa;--ink:#132d35;--muted:#5a737d;--line:rgba(19,45,53,.12);--teal:#0f766e;--teal-dark:#0e5e58;--mint:#dff6ec;--amber:#ffbf5c;--rose:#e86f64;--navy:#22445d;--slate:#dbe5e8;font-family:"Manrope",sans-serif;color:var(--ink);margin:0 0 48px;padding:22px;border-radius:32px;border:1px solid rgba(19,45,53,.08);background:radial-gradient(circle at top left, rgba(255,191,92,.24), transparent 28%),radial-gradient(circle at top right, rgba(15,118,110,.18), transparent 26%),linear-gradient(180deg,#fffdf7 0%,#f3f7f7 100%);box-shadow:0 26px 60px rgba(19,45,53,.08);overflow:hidden}
.life-os-nav{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 22px}
.life-os-nav-link{display:inline-flex;align-items:center;justify-content:center;padding:12px 16px;border-radius:999px;background:rgba(255,255,255,.8);border:1px solid var(--line);color:var(--ink);font-size:.92rem;font-weight:700;text-decoration:none;backdrop-filter:blur(10px)}
.life-os-nav-link:hover{border-color:rgba(15,118,110,.3);transform:translateY(-1px)}
.life-os-nav-link.is-active{background:linear-gradient(135deg,var(--navy),#10293a);border-color:transparent;color:#fff;box-shadow:0 12px 28px rgba(34,68,93,.22)}
.life-os-hero{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(260px,.9fr);gap:20px;align-items:stretch;margin:0 0 22px;padding:24px;border-radius:30px;background:linear-gradient(145deg,#fff9ea 0%,#fff 42%,#ecf7f6 100%);border:1px solid rgba(19,45,53,.08);box-shadow:0 16px 40px rgba(19,45,53,.07)}
.life-os-hero-compact{grid-template-columns:1fr}
.life-os-kicker{display:inline-flex;align-items:center;gap:8px;padding:6px 10px;border-radius:999px;background:rgba(15,118,110,.08);color:var(--teal-dark);font-size:.78rem;font-weight:800;letter-spacing:.12em;text-transform:uppercase}
.life-os-hero h1{margin:14px 0 10px;font-family:"Newsreader",serif;font-size:clamp(2rem,4vw,3.6rem);line-height:.98;color:#102730}
.life-os-hero p{margin:0;max-width:62ch;color:var(--muted);font-size:1rem;line-height:1.65}
.life-os-chip-row,.life-os-action-row,.life-os-inline-meta{display:flex;flex-wrap:wrap;gap:10px}
.life-os-chip-row{margin-top:18px}
.life-os-action-row{margin-top:20px}
.life-os-button{display:inline-flex;align-items:center;justify-content:center;padding:12px 16px;border-radius:16px;text-decoration:none;font-weight:800;border:1px solid transparent;transition:transform .15s ease,box-shadow .15s ease,background .15s ease}
.life-os-button:hover{transform:translateY(-1px)}
.life-os-button.is-primary{background:linear-gradient(135deg,var(--teal),#109484);color:#fff;box-shadow:0 14px 28px rgba(15,118,110,.24)}
.life-os-button.is-secondary{background:rgba(255,255,255,.9);border-color:rgba(34,68,93,.16);color:var(--navy)}
.life-os-button.is-ghost{background:transparent;border-color:var(--line);color:var(--ink)}
.life-os-hero-rail{display:grid;gap:14px}
.life-os-hero-note{padding:16px 18px;border-radius:22px;background:rgba(255,255,255,.72);border:1px solid rgba(19,45,53,.08)}
.life-os-hero-note strong{display:block;margin-bottom:6px;font-size:.95rem}
.life-os-hero-note span{display:block;color:var(--muted);line-height:1.55}
.life-os-grid{display:grid;gap:18px;margin:0 0 18px}
.life-os-grid-2{grid-template-columns:repeat(auto-fit,minmax(290px,1fr))}
.life-os-grid-3{grid-template-columns:repeat(auto-fit,minmax(240px,1fr))}
.life-os-grid-4{grid-template-columns:repeat(auto-fit,minmax(180px,1fr))}
.life-os-panel{background:rgba(255,255,255,.88);border:1px solid rgba(19,45,53,.08);border-radius:24px;padding:20px;box-shadow:0 14px 30px rgba(19,45,53,.05)}
.life-os-panel-header{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin:0 0 16px}
.life-os-panel-header h3{margin:0 0 6px;font-family:"Newsreader",serif;font-size:1.55rem;line-height:1.05;color:#12303b}
.life-os-panel-header p{margin:0;color:var(--muted);line-height:1.55}
.life-os-empty,.life-os-muted{color:var(--muted)}
.life-os-muted{font-size:.92rem}
.life-os-text-danger{color:#b5342b}
.life-os-stat{padding:18px;border-radius:22px;border:1px solid rgba(19,45,53,.08);background:linear-gradient(180deg,rgba(255,255,255,.96),rgba(255,255,255,.78))}
.life-os-stat strong{display:block;margin-top:10px;font-family:"Newsreader",serif;font-size:2rem;line-height:1;color:#0f2f36}
.life-os-stat span{display:block;margin-top:8px;color:var(--muted);font-size:.92rem;line-height:1.45}
.life-os-stat-label{font-size:.82rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
.life-os-tone-teal{background:linear-gradient(180deg,rgba(15,118,110,.08),rgba(255,255,255,.92));color:var(--teal-dark)}
.life-os-tone-mint{background:linear-gradient(180deg,rgba(223,246,236,.9),rgba(255,255,255,.92))}
.life-os-tone-amber{background:linear-gradient(180deg,rgba(255,191,92,.16),rgba(255,255,255,.92))}
.life-os-tone-rose{background:linear-gradient(180deg,rgba(232,111,100,.12),rgba(255,255,255,.92))}
.life-os-tone-navy{background:linear-gradient(180deg,rgba(34,68,93,.12),rgba(255,255,255,.92))}
.life-os-tone-slate{background:linear-gradient(180deg,rgba(219,229,232,.76),rgba(255,255,255,.92))}
.life-os-chip,.life-os-badge,.life-os-domain-pill,.life-os-amount{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:7px 11px;border-radius:999px;font-size:.8rem;font-weight:800;line-height:1}
.life-os-badge,.life-os-domain-pill{font-size:.78rem}
.life-os-chip.life-os-tone-teal,.life-os-badge.life-os-tone-teal{background:rgba(15,118,110,.12);color:var(--teal-dark)}
.life-os-chip.life-os-tone-mint,.life-os-badge.life-os-tone-mint{background:rgba(223,246,236,.95);color:#0f6b53}
.life-os-chip.life-os-tone-amber,.life-os-badge.life-os-tone-amber{background:rgba(255,191,92,.22);color:#915d00}
.life-os-chip.life-os-tone-rose,.life-os-badge.life-os-tone-rose{background:rgba(232,111,100,.14);color:#a33f35}
.life-os-chip.life-os-tone-navy,.life-os-badge.life-os-tone-navy{background:rgba(34,68,93,.12);color:var(--navy)}
.life-os-chip.life-os-tone-slate,.life-os-badge.life-os-tone-slate,.life-os-domain-pill{background:rgba(219,229,232,.9);color:#35515d}
.life-os-amount{padding:8px 12px;border:1px solid rgba(19,45,53,.08);background:#fff}
.life-os-amount.is-negative{color:#ab3d34;background:rgba(232,111,100,.08)}
.life-os-amount.is-positive{color:#17604d;background:rgba(223,246,236,.7)}
.life-os-card-list{list-style:none;padding:0;margin:0}
.life-os-card-list li{padding:12px 0;border-bottom:1px solid rgba(19,45,53,.08)}
.life-os-card-list li:last-child{border-bottom:none;padding-bottom:0}
.life-os-card-list li:first-child{padding-top:0}
.life-os-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.life-os-span-2{grid-column:span 2}
.life-os-form label,.life-os-domain-fieldset{display:grid;gap:7px;font-size:.9rem;font-weight:700;color:#173844}
.life-os-domain-fieldset{padding:0;margin:0;border:none}
.life-os-domain-fieldset legend{padding:0 0 8px;font-size:.9rem;font-weight:800;color:#173844}
.life-os-domain-checks{display:flex;flex-wrap:wrap;gap:10px}
.life-os-domain-check{display:flex;align-items:center;gap:8px;padding:10px 12px;border-radius:14px;background:rgba(255,255,255,.88);border:1px solid rgba(19,45,53,.08);font-weight:700;color:var(--ink)}
.life-os-form input,.life-os-form select,.life-os-form textarea{width:100%;padding:11px 13px;border:1px solid rgba(19,45,53,.14);border-radius:14px;background:#fff;color:var(--ink);font:inherit;box-sizing:border-box}
.life-os-form textarea{resize:vertical}
.life-os-form input:focus,.life-os-form select:focus,.life-os-form textarea:focus{outline:none;border-color:rgba(15,118,110,.44);box-shadow:0 0 0 4px rgba(15,118,110,.08)}
.life-os-form-actions{display:flex;justify-content:flex-start}
.life-os-form button{padding:12px 18px;border:none;border-radius:16px;background:linear-gradient(135deg,var(--teal),#109484);color:#fff;font-weight:800;cursor:pointer;box-shadow:0 12px 24px rgba(15,118,110,.22)}
.life-os-form button:hover{transform:translateY(-1px)}
.life-os-table-wrap{overflow:auto}
.life-os-table{width:100%;border-collapse:collapse;min-width:600px}
.life-os-table th,.life-os-table td{padding:13px 10px;border-bottom:1px solid rgba(19,45,53,.08);text-align:left;vertical-align:top}
.life-os-table th{font-size:.78rem;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);font-weight:800}
.life-os-stack{display:grid;gap:12px}
.life-os-stack-card{padding:16px 18px;border-radius:18px;border:1px solid rgba(19,45,53,.08);background:linear-gradient(180deg,rgba(255,255,255,.96),rgba(247,250,250,.92))}
.life-os-stack-card h4{margin:10px 0 8px;font-size:1.05rem;color:#12303b}
.life-os-stack-card p{margin:0;color:var(--muted);line-height:1.55}
.life-os-stack-top{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap}
.life-os-code{margin:0;padding:16px 18px;border-radius:18px;background:#10232b;color:#e9f6f4;overflow:auto;font-size:.85rem;line-height:1.6}
.life-os-alert{padding:13px 16px;border-radius:18px;margin:0 0 18px;font-weight:700}
.life-os-alert.is-success{background:#ecfdf3;color:#156c44;border:1px solid #b7ebc6}
.life-os-alert.is-error{background:#fff1f2;color:#a61b29;border:1px solid #fecdd3}
@media (max-width:900px){
  .life-os-hero{grid-template-columns:1fr}
}
@media (max-width:782px){
  .life-os-shell{padding:16px;border-radius:24px}
  .life-os-hero{padding:18px;border-radius:24px}
  .life-os-form{grid-template-columns:1fr}
  .life-os-span-2{grid-column:auto}
  .life-os-table{min-width:520px}
}
</style>
HTML;
    }
}
