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
        add_action('admin_post_life_os_front_task_complete', [$this, 'handleTaskComplete']);
        add_action('admin_post_life_os_front_task_reactivate', [$this, 'handleTaskReactivate']);
        add_action('admin_post_life_os_front_task_group_complete', [$this, 'handleTaskGroupComplete']);
        add_action('admin_post_life_os_front_task_group_reactivate', [$this, 'handleTaskGroupReactivate']);
        add_action('wp_ajax_life_os_front_task_create_ajax', [$this, 'handleTaskCreateAjax']);
        add_action('wp_ajax_life_os_front_task_toggle', [$this, 'handleTaskToggleAjax']);
        add_action('wp_ajax_life_os_front_task_group_toggle', [$this, 'handleTaskGroupToggleAjax']);
        add_action('admin_post_life_os_front_message_create', [$this, 'handleMessageCreate']);
        add_action('admin_post_life_os_front_mood_create', [$this, 'handleMoodCreate']);
    }

    public function renderDashboard(): string
    {
        if (! is_user_logged_in()) {
            return $this->privateState('LIFE OS is private', 'Sign in to open your dashboard, timeline, and personal system data.');
        }

        $userId = get_current_user_id();
        $this->taskService->processDueRecurringTasks();
        $this->taskService->decayDueTasks();
        $tasks = $this->taskService->listTasks($userId, null, 24);
        $pendingTasks = array_values(array_filter($tasks, static fn (array $task): bool => (string) $task['status'] === 'pending'));
        $focusTasks = $this->taskService->listVisibleFocusTasks($userId, 5);
        $moods = $this->moodService->listEntries($userId, 6);
        $healthSummary = $this->healthImportService->summaryForDate($userId, gmdate('Y-m-d'));
        $healthRecords = $this->healthImportService->recentRecords($userId, 6);
        $finance = $this->financeProvider->dashboardData($userId);
        $transactions = array_slice((array) ($finance['transactions'] ?? []), 0, 6);
        $timelineItems = $this->timelineRepository->recent($userId, 8);
        $financeStatus = (array) ($finance['status'] ?? []);

        $sections = [];
        $sections[] = $this->dashboardNowPanel();
        $sections[] = '<section class="life-os-grid life-os-grid-4">'
            . $this->statCard('Open Queue', (string) count($pendingTasks), 'Tasks currently in motion', 'teal')
            . $this->statCard('Due Soon', (string) $this->taskService->countDueWithinHours($userId, 24), 'Items due in the next 24 hours', 'amber')
            . $this->statCard('Steps Today', (string) ((int) ($healthSummary['steps'] ?? 0)), 'Health bridge summary for today', 'mint')
            . $this->statCard('Finance Feed', ! empty($financeStatus['connected']) ? 'Live' : 'Offline', ! empty($financeStatus['connected']) ? 'SimpleFIN archive connected' : 'Connect a provider to start archiving', ! empty($financeStatus['connected']) ? 'navy' : 'rose')
            . '</section>';

        $sections[] = '<section class="life-os-grid life-os-grid-2">'
            . $this->cardList(
                'Focus Queue',
                array_map(fn (array $task): string => $this->taskLine($task), $focusTasks),
                'No open tasks yet. Add one from the Tasks suite.',
                'Shows open tasks with no due date or a due date inside the next 24 hours.'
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
        [$groups, $visibleTasks] = $this->frontendTaskChecklistData($userId);

        $sections = [];
        $sections[] = $this->renderNotices();
        $sections[] = '<div class="life-os-ajax-notice" data-life-os-ajax-notice role="status" aria-live="polite"></div>';
        $sections[] = $this->taskFormPanel($groups);
        $sections[] = $this->taskCategoriesPanel($groups, $visibleTasks);

        $html = $this->styles();
        $html .= '<div class="life-os-shell life-os-tasks-only" data-life-os-ui="tasks-checkbox-0.2.14" data-life-os-ajax-url="' . esc_url(admin_url('admin-ajax.php')) . '" data-life-os-create-nonce="' . esc_attr(wp_create_nonce('life_os_front_task_create_ajax')) . '" data-life-os-task-nonce="' . esc_attr(wp_create_nonce('life_os_front_task_toggle')) . '" data-life-os-category-nonce="' . esc_attr(wp_create_nonce('life_os_front_task_group_toggle')) . '">';
        foreach ($sections as $section) {
            if ($section !== '') {
                $html .= $section;
            }
        }
        $html .= '</div>';
        $html .= $this->scripts();

        return $html;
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
        $periodTotals = (array) ($finance['period_totals'] ?? []);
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

        $sections[] = $this->financeTotalsPanel($periodTotals);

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
        $description = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash((string) $_POST['description'])) : '';
        $priority = isset($_POST['priority']) ? sanitize_key(wp_unslash((string) $_POST['priority'])) : 'normal';
        $groupId = isset($_POST['group_id']) ? (int) $_POST['group_id'] : 0;

        $this->taskService->createTask(get_current_user_id(), [
            'title' => $title,
            'description' => $description,
            'priority' => $priority,
            'group_id' => $groupId,
            'due_at' => $this->normalizeLocalInputToIso($dueAt),
        ], 'site_form');

        $this->redirectBack('task_created');
    }

    public function handleTaskCreateAjax(): void
    {
        if (! is_user_logged_in()) {
            wp_send_json_error(['message' => 'You must be logged in to create a task.'], 403);
        }

        check_ajax_referer('life_os_front_task_create_ajax', 'nonce');

        $title = isset($_POST['title']) ? sanitize_text_field(wp_unslash((string) $_POST['title'])) : '';
        if ($title === '') {
            wp_send_json_error(['message' => 'Task title is required.'], 422);
        }

        $dueAt = isset($_POST['due_at']) ? sanitize_text_field(wp_unslash((string) $_POST['due_at'])) : '';
        $description = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash((string) $_POST['description'])) : '';
        $priority = isset($_POST['priority']) ? sanitize_key(wp_unslash((string) $_POST['priority'])) : 'normal';
        $groupId = isset($_POST['group_id']) ? (int) $_POST['group_id'] : 0;

        $task = $this->taskService->createTask(get_current_user_id(), [
            'title' => $title,
            'description' => $description,
            'priority' => $priority,
            'group_id' => $groupId,
            'due_at' => $this->normalizeLocalInputToIso($dueAt),
        ], 'site_form');

        $this->sendFrontendTaskBoard(get_current_user_id(), 'Task created.', [
            'task_id' => (int) ($task['id'] ?? 0),
        ]);
    }

    public function handleTaskComplete(): void
    {
        if (! is_user_logged_in()) {
            wp_die('You must be logged in to complete a task.', 403);
        }

        $taskId = isset($_POST['task_id']) ? (int) $_POST['task_id'] : 0;
        if ($taskId <= 0) {
            $this->redirectBack('task_error', 'Task not found.');
        }

        check_admin_referer('life_os_front_task_complete_' . $taskId);

        $task = $this->taskService->completeTask($taskId, get_current_user_id(), 'site_checkbox');
        if (! $task) {
            $this->redirectBack('task_error', 'Task not found or not owned by your account.');
        }

        $this->redirectBack('task_completed');
    }

    public function handleTaskReactivate(): void
    {
        if (! is_user_logged_in()) {
            wp_die('You must be logged in to uncheck a task.', 403);
        }

        $taskId = isset($_POST['task_id']) ? (int) $_POST['task_id'] : 0;
        if ($taskId <= 0) {
            $this->redirectBack('task_error', 'Task not found.');
        }

        check_admin_referer('life_os_front_task_reactivate_' . $taskId);

        $task = $this->taskService->reactivateTask($taskId, get_current_user_id(), 'site_checkbox');
        if (! $task) {
            $this->redirectBack('task_error', 'Task not found or not owned by your account.');
        }

        $this->redirectBack('task_reactivated');
    }

    public function handleTaskToggleAjax(): void
    {
        if (! is_user_logged_in()) {
            wp_send_json_error(['message' => 'You must be logged in to update a task.'], 403);
        }

        check_ajax_referer('life_os_front_task_toggle', 'nonce');

        $taskId = isset($_POST['task_id']) ? (int) $_POST['task_id'] : 0;
        if ($taskId <= 0) {
            wp_send_json_error(['message' => 'Task not found.'], 404);
        }

        $userId = get_current_user_id();
        $checked = $this->ajaxBoolean('checked');
        $this->taskService->processDueRecurringTasks();
        $this->taskService->decayDueTasks();

        $task = $this->taskService->getTask($taskId);
        if (! $task || (int) $task['wp_user_id'] !== $userId) {
            wp_send_json_error(['message' => 'Task not found or not owned by your account.'], 404);
        }

        if (! $this->isFrontendVisibleTask($task)) {
            $this->sendFrontendTaskBoard($userId, 'That task has decayed and was removed from the checklist.', [
                'task_id' => $taskId,
                'visible' => false,
            ]);
        }

        $updated = $checked
            ? $this->taskService->completeTask($taskId, $userId, 'site_checkbox')
            : $this->taskService->reactivateTask($taskId, $userId, 'site_checkbox');

        if (! $updated) {
            wp_send_json_error(['message' => 'Task not found or not owned by your account.'], 404);
        }

        $this->sendFrontendTaskBoard($userId, $checked ? 'Task checked off.' : 'Task unchecked.', [
            'task_id' => $taskId,
            'checked' => (string) ($updated['status'] ?? '') === 'completed',
            'visible' => $this->isFrontendVisibleTask($updated),
        ]);
    }

    public function handleTaskGroupComplete(): void
    {
        $this->handleTaskGroupCompletion(true, 'task_group_completed');
    }

    public function handleTaskGroupReactivate(): void
    {
        $this->handleTaskGroupCompletion(false, 'task_group_reactivated');
    }

    public function handleTaskGroupToggleAjax(): void
    {
        if (! is_user_logged_in()) {
            wp_send_json_error(['message' => 'You must be logged in to update a task category.'], 403);
        }

        check_ajax_referer('life_os_front_task_group_toggle', 'nonce');

        $groupId = isset($_POST['group_id']) ? (int) $_POST['group_id'] : 0;
        if ($groupId < 0) {
            wp_send_json_error(['message' => 'Task category not found.'], 404);
        }

        $userId = get_current_user_id();
        if ($groupId > 0) {
            $group = $this->taskService->getTaskGroup($groupId);
            if (! $group || (int) $group['wp_user_id'] !== $userId) {
                wp_send_json_error(['message' => 'Task category not found.'], 404);
            }
        }

        $checked = $this->ajaxBoolean('checked');
        $this->taskService->processDueRecurringTasks();
        $this->taskService->decayDueTasks();
        $updated = $this->taskService->setGroupTaskCompletion($groupId, $userId, $checked, 'site_category', $checked);

        $this->sendFrontendTaskBoard($userId, $checked ? 'Category checked off.' : 'Category unchecked.', [
            'group_id' => $groupId,
            'checked' => $checked,
            'updated' => $updated,
        ]);
    }

    public function handleMessageCreate(): void
    {
        if (! is_user_logged_in()) {
            wp_die('You must be logged in to send a message.', 403);
        }

        check_admin_referer('life_os_front_message_create');

        $message = isset($_POST['message']) ? sanitize_textarea_field(wp_unslash((string) $_POST['message'])) : '';
        if ($message === '') {
            $this->redirectBack('task_error', 'Message is required.');
        }

        $sendAt = isset($_POST['scheduled_at']) ? sanitize_text_field(wp_unslash((string) $_POST['scheduled_at'])) : '';
        $this->taskService->createVoiceReminder(get_current_user_id(), [
            'title' => 'Message from LIFE OS',
            'message' => $message,
            'scheduled_at' => $this->normalizeLocalInputToIso($sendAt) ?: gmdate('c'),
        ], 'site_message');

        $this->redirectBack('message_created');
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

    private function handleTaskGroupCompletion(bool $complete, string $notice): void
    {
        if (! is_user_logged_in()) {
            wp_die('You must be logged in to update a task category.', 403);
        }

        $groupId = isset($_POST['group_id']) ? (int) $_POST['group_id'] : 0;
        if ($groupId < 0) {
            $this->redirectBack('task_error', 'Task category not found.');
        }

        check_admin_referer('life_os_front_task_group_' . ($complete ? 'complete' : 'reactivate') . '_' . $groupId);
        $updated = $this->taskService->setGroupTaskCompletion($groupId, get_current_user_id(), $complete, 'site_category', $complete);
        $this->redirectBack($notice, (string) $updated);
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
        $html .= $this->scripts();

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

    private function dashboardNowPanel(): string
    {
        $reference = $this->calendarReference();
        $timezone = (string) $reference['timezone'];

        $html = '<section class="life-os-panel life-os-now-panel">';
        $html .= '<div class="life-os-panel-header"><div><h3>Calendar Reference</h3><p>Current homepage date markers in the LIFE OS site timezone. Useful for scheduling, timeline lookups, and sanity-checking automation timing.</p></div>';
        $html .= $this->chip('Timezone ' . $timezone, 'navy');
        $html .= '</div>';
        $html .= '<div class="life-os-now-grid" data-life-os-now data-timezone="' . esc_attr($timezone) . '">';
        $html .= $this->nowMetric('Date', (string) $reference['date'], 'date', 'Current calendar date');
        $html .= $this->nowMetric('Time', (string) $reference['time'], 'time', 'Live clock');
        $html .= $this->nowMetric('Julian Date', (string) $reference['julian'], 'julian', 'Year and day-of-year');
        $html .= $this->nowMetric('Week of Year', (string) $reference['week'], 'week', 'ISO week number');
        $html .= '</div></section>';

        return $html;
    }

    private function nowMetric(string $label, string $value, string $field, string $caption): string
    {
        return '<article class="life-os-now-card"><span class="life-os-now-label">' . esc_html($label) . '</span><strong class="life-os-now-value" data-life-os-now-field="' . esc_attr($field) . '">' . esc_html($value) . '</strong><small class="life-os-now-caption">' . esc_html($caption) . '</small></article>';
    }

    private function frontendTaskChecklistData(int $userId): array
    {
        $this->taskService->processDueRecurringTasks();
        $this->taskService->decayDueTasks();

        $groups = $this->taskService->listTaskGroups($userId, 100);
        $tasks = $this->taskService->listChecklistTasks($userId, 500);
        $visibleTasks = array_values(array_filter($tasks, fn (array $task): bool => $this->isFrontendVisibleTask($task)));

        return [$groups, $visibleTasks];
    }

    private function sendFrontendTaskBoard(int $userId, string $message, array $extra = []): never
    {
        [$groups, $visibleTasks] = $this->frontendTaskChecklistData($userId);

        wp_send_json_success(array_merge([
            'message' => $message,
            'board_html' => $this->taskCategoriesPanel($groups, $visibleTasks),
        ], $extra));
    }

    private function ajaxBoolean(string $key): bool
    {
        $raw = isset($_POST[$key]) ? strtolower(trim((string) wp_unslash($_POST[$key]))) : '';

        return in_array($raw, ['1', 'true', 'yes', 'on', 'completed', 'checked'], true);
    }

    private function taskCategoriesPanel(array $groups, array $tasks): string
    {
        $tasksByGroup = [];
        foreach ($tasks as $task) {
            if (! $this->isFrontendVisibleTask($task)) {
                continue;
            }

            $groupId = (int) ($task['group_id'] ?? 0);
            $tasksByGroup[$groupId][] = $task;
        }

        $sections = [];
        foreach ($groups as $group) {
            $groupId = (int) ($group['id'] ?? 0);
            if ($groupId <= 0) {
                continue;
            }

            $groupTasks = $tasksByGroup[$groupId] ?? [];
            if ($groupTasks === []) {
                continue;
            }

            $sections[] = $this->taskCategorySection((string) ($group['name'] ?? 'Category'), $groupId, $groupTasks, true);
        }

        if (! empty($tasksByGroup[0])) {
            $sections[] = $this->taskCategorySection('Ungrouped', 0, $tasksByGroup[0], true);
        }

        if ($sections === []) {
            return '<section class="life-os-panel life-os-task-board"><p class="life-os-empty">No active or checked-off tasks yet.</p></section>';
        }

        return '<section class="life-os-panel life-os-task-board">' . implode('', $sections) . '</section>';
    }

    private function taskCategorySection(string $name, int $groupId, array $tasks, bool $canToggleCategory): string
    {
        $incomplete = count(array_filter($tasks, fn (array $task): bool => ! $this->taskService->isTaskComplete($task)));
        $isChecked = $tasks !== [] && $incomplete === 0;

        $html = '<article class="life-os-task-category">';
        $html .= '<header class="life-os-task-category-header">';
        $html .= $this->taskCategoryToggleForm($groupId, $name, $isChecked, $canToggleCategory);
        $html .= '<h3>' . esc_html($name) . '</h3>';
        $html .= '</header>';
        $html .= '<ul class="life-os-task-list">';
        foreach ($tasks as $task) {
            $html .= '<li>' . $this->taskChecklistToggleForm($task) . '</li>';
        }
        $html .= '</ul></article>';

        return $html;
    }

    private function taskCategoryToggleForm(int $groupId, string $name, bool $isChecked, bool $enabled): string
    {
        $action = $isChecked ? 'life_os_front_task_group_reactivate' : 'life_os_front_task_group_complete';
        $nonce = 'life_os_front_task_group_' . ($isChecked ? 'reactivate' : 'complete') . '_' . $groupId;
        $label = $isChecked ? 'Uncheck category ' . $name : 'Check off category ' . $name;

        $html = '<form class="life-os-check-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-life-os-category-form data-life-os-group-id="' . esc_attr((string) $groupId) . '" data-life-os-checked="' . esc_attr($isChecked ? '1' : '0') . '">';
        $html .= wp_nonce_field($nonce, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="hidden" name="group_id" value="' . esc_attr((string) $groupId) . '" />';
        $html .= '<button class="life-os-checkmark ' . ($isChecked ? 'is-checked' : 'is-open') . '" type="submit" aria-label="' . esc_attr($label) . '" ' . disabled(! $enabled, true, false) . '><span class="life-os-sr-only">' . esc_html($label) . '</span></button>';
        $html .= '</form>';

        return $html;
    }

    private function taskChecklistToggleForm(array $task): string
    {
        $taskId = (int) ($task['id'] ?? 0);
        $title = trim((string) ($task['title'] ?? 'Task'));
        $description = trim((string) ($task['description'] ?? ''));
        $isChecked = $this->taskService->isTaskComplete($task);

        if ($taskId <= 0) {
            return '<div class="life-os-task-item"><span class="life-os-checkmark ' . ($isChecked ? 'is-checked' : 'is-open') . '"></span><span class="life-os-task-title">' . esc_html($title) . '</span></div>';
        }

        $action = $isChecked ? 'life_os_front_task_reactivate' : 'life_os_front_task_complete';
        $nonce = 'life_os_front_task_' . ($isChecked ? 'reactivate' : 'complete') . '_' . $taskId;
        $label = $isChecked ? 'Uncheck task ' . $title : 'Check off task ' . $title;

        $html = '<form class="life-os-task-item" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-life-os-task-form data-life-os-task-id="' . esc_attr((string) $taskId) . '" data-life-os-checked="' . esc_attr($isChecked ? '1' : '0') . '">';
        $html .= wp_nonce_field($nonce, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="hidden" name="task_id" value="' . esc_attr((string) $taskId) . '" />';
        $html .= '<button class="life-os-checkmark ' . ($isChecked ? 'is-checked' : 'is-open') . '" type="submit" aria-label="' . esc_attr($label) . '"><span class="life-os-sr-only">' . esc_html($label) . '</span></button>';
        $html .= '<span class="life-os-task-copy"><span class="life-os-task-title">' . esc_html($title) . '</span>';
        if ($description !== '') {
            $html .= '<small>' . esc_html($description) . '</small>';
        }
        $html .= '</span></form>';

        return $html;
    }

    private function taskFormPanel(array $groups): string
    {
        $html = '<section class="life-os-panel" id="life-os-task-form">';
        $html .= '<div class="life-os-panel-header"><div><h3>Add Item</h3></div></div>';
        $html .= '<form class="life-os-form life-os-item-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-life-os-task-create-form>';
        $html .= wp_nonce_field('life_os_front_task_create', '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="life_os_front_task_create" />';
        $html .= '<label>Item<input type="text" name="title" required /></label>';
        $html .= '<label>Category<select name="group_id"><option value="0">Default category</option>';
        foreach ($groups as $group) {
            $html .= '<option value="' . esc_attr((string) $group['id']) . '">' . esc_html((string) $group['name']) . '</option>';
        }
        $html .= '</select></label>';
        $html .= '<div class="life-os-form-actions"><button type="submit">Add Item</button></div>';
        $html .= '</form></section>';

        return $html;
    }

    private function messageFormPanel(): string
    {
        $html = '<section class="life-os-panel" id="life-os-message-form">';
        $html .= '<div class="life-os-panel-header"><div><h3>Message Yourself</h3><p>Send a Discord text and Alexa announcement now, or schedule it for later. Leave Send At blank to send on the next bot dispatch.</p></div></div>';
        $html .= '<form class="life-os-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $html .= wp_nonce_field('life_os_front_message_create', '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="life_os_front_message_create" />';
        $html .= '<label class="life-os-span-2">Message<textarea name="message" rows="4" required></textarea></label>';
        $html .= '<label>Send At<input type="datetime-local" name="scheduled_at" /></label>';
        $html .= '<div class="life-os-form-actions"><button type="submit">Send / Schedule</button></div>';
        $html .= '</form></section>';

        return $html;
    }

    private function financeTotalsPanel(array $periodTotals): string
    {
        if ($periodTotals === []) {
            return '';
        }

        $maxSpend = 1.0;
        foreach ($periodTotals as $period) {
            $maxSpend = max($maxSpend, (float) ($period['spend'] ?? 0));
        }

        $html = '<section class="life-os-panel life-os-finance-totals">';
        $html .= '<div class="life-os-panel-header"><div><h3>Financial Totals</h3><p>Spend, income, net, and category mix across the main reporting windows.</p></div></div>';
        $html .= '<div class="life-os-total-bars">';
        foreach ($periodTotals as $period) {
            $spend = (float) ($period['spend'] ?? 0);
            $income = (float) ($period['income'] ?? 0);
            $net = (float) ($period['net'] ?? 0);
            $width = max(2, min(100, ($spend / $maxSpend) * 100));
            $html .= '<article class="life-os-total-row">';
            $html .= '<div><strong>' . esc_html((string) ($period['label'] ?? 'Period')) . '</strong><small>Since ' . esc_html((string) ($period['since'] ?? '')) . '</small></div>';
            $html .= '<div class="life-os-total-track"><span style="width:' . esc_attr(number_format($width, 2, '.', '')) . '%"></span></div>';
            $html .= '<div class="life-os-total-amounts"><span>Spend ' . esc_html($this->money($spend)) . '</span><span>Income ' . esc_html($this->money($income)) . '</span><span>Net ' . esc_html($this->money($net)) . '</span></div>';
            $html .= $this->financeCategoryMiniBars((array) ($period['categories'] ?? []));
            $html .= '</article>';
        }
        $html .= '</div></section>';

        return $html;
    }

    private function financeCategoryMiniBars(array $categories): string
    {
        if ($categories === []) {
            return '<div class="life-os-total-categories"><small>No spending categories in this window.</small></div>';
        }

        $max = 1.0;
        foreach ($categories as $category) {
            $max = max($max, (float) ($category['amount'] ?? 0));
        }

        $html = '<div class="life-os-total-categories">';
        foreach (array_slice($categories, 0, 5) as $category) {
            $amount = (float) ($category['amount'] ?? 0);
            $width = max(4, min(100, ($amount / $max) * 100));
            $html .= '<div class="life-os-category-bar"><span>' . esc_html(ucfirst(str_replace('_', ' ', (string) ($category['category'] ?? 'uncategorized')))) . '</span><b><i style="width:' . esc_attr(number_format($width, 2, '.', '')) . '%"></i></b><em>' . esc_html($this->money($amount)) . '</em></div>';
        }
        $html .= '</div>';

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
        if ($status === 'decayed') {
            return '';
        }

        $tone = match ($status) {
            'completed' => 'mint',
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

    private function money(float $amount): string
    {
        return '$' . number_format($amount, 2);
    }

    private function taskLine(array $task): string
    {
        $due = $this->formatDueText($task);
        $description = trim((string) ($task['description'] ?? ''));
        $group = ! empty($task['group_name']) ? $this->chip((string) $task['group_name'], 'slate') : '';
        $body = '<strong>' . esc_html((string) $task['title']) . '</strong>'
            . '<div class="life-os-inline-meta">' . $this->statusBadge((string) $task['status']) . $this->priorityBadge((string) ($task['priority'] ?? 'normal')) . $group . '</div>'
            . ($description !== '' ? '<br><small>' . esc_html($description) . '</small>' : '')
            . '<br><small>' . esc_html($due) . '</small>';

        if ((string) ($task['status'] ?? '') !== 'pending') {
            return $body;
        }

        return $this->taskCompleteForm($task, $body);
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
        $group = ! empty($task['group_name']) ? '<br><small>' . esc_html((string) $task['group_name']) . '</small>' : '';
        $body = $description === '' ? $title . $group : $title . '<br><small>' . esc_html($description) . '</small>' . $group;

        if ((string) ($task['status'] ?? '') !== 'pending') {
            return $body;
        }

        return $this->taskCompleteForm($task, $body);
    }

    private function taskCompleteForm(array $task, string $body): string
    {
        $taskId = (int) ($task['id'] ?? 0);
        if ($taskId <= 0) {
            return $body;
        }

        $html = '<form class="life-os-task-check-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $html .= wp_nonce_field('life_os_front_task_complete_' . $taskId, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="life_os_front_task_complete" />';
        $html .= '<input type="hidden" name="task_id" value="' . esc_attr((string) $taskId) . '" />';
        $html .= '<label class="life-os-task-check"><input type="checkbox" name="complete" value="1" onchange="this.form.submit();" /> <span>' . $body . '</span></label>';
        $html .= '<button class="life-os-task-complete-button" type="submit">Done</button>';
        $html .= '</form>';

        return $html;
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
        if (! $this->taskService->isTaskIncomplete($task) || empty($task['due_at'])) {
            return false;
        }

        $timestamp = strtotime((string) $task['due_at'] . ' UTC');

        return $timestamp !== false && $timestamp < time();
    }

    private function isFrontendVisibleTask(array $task): bool
    {
        if (! $this->taskService->isTaskVisible($task)) {
            return false;
        }

        return ! $this->taskHasReachedDecayWindow($task);
    }

    private function taskHasReachedDecayWindow(array $task): bool
    {
        $decayAt = $this->taskDecayAtTimestamp($task);

        return $decayAt !== null && $decayAt <= time();
    }

    private function taskDecayAtTimestamp(array $task): ?int
    {
        $decayHours = $this->taskDecayHours($task);
        if ($decayHours === null || empty($task['due_at'])) {
            return null;
        }

        $anchor = strtotime((string) $task['due_at'] . ' UTC');
        if ($anchor === false) {
            return null;
        }

        $metadata = $this->taskMetadata($task);
        if (! empty($metadata['decay_reset_at'])) {
            $reset = strtotime((string) $metadata['decay_reset_at']);
            if ($reset !== false && $reset > $anchor) {
                $anchor = $reset;
            }
        }

        return $anchor + (int) round($decayHours * 3600);
    }

    private function taskDecayHours(array $task): ?float
    {
        if (empty($task['due_at'])) {
            return null;
        }

        if (! isset($task['decay_after_hours']) || $task['decay_after_hours'] === null || $task['decay_after_hours'] === '') {
            return 12.0;
        }

        $hours = (float) $task['decay_after_hours'];

        return $hours > 0 ? $hours : null;
    }

    private function taskMetadata(array $task): array
    {
        $raw = $task['metadata_json'] ?? null;
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];

        return is_array($decoded) ? $decoded : [];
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

    private function calendarReference(): array
    {
        $timezone = $this->configuredTimezone();
        $now = new DateTimeImmutable('now', $timezone);
        $dayOfYear = ((int) $now->format('z')) + 1;

        return [
            'timezone' => $timezone->getName(),
            'date' => $now->format('l, F j, Y'),
            'time' => $now->format('g:i:s A'),
            'julian' => $now->format('Y') . '-' . str_pad((string) $dayOfYear, 3, '0', STR_PAD_LEFT),
            'week' => 'Week ' . $now->format('W'),
        ];
    }

    private function configuredTimezone(): DateTimeZone
    {
        $timezoneName = trim((string) $this->options->get('timezone', ''));
        if ($timezoneName === '') {
            $timezoneName = wp_timezone_string();
        }

        try {
            return new DateTimeZone($timezoneName !== '' ? $timezoneName : 'UTC');
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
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
            'task_completed' => 'Task checked off.',
            'task_reactivated' => 'Task unchecked.',
            'task_group_completed' => 'Category tasks marked complete.',
            'task_group_reactivated' => 'Category tasks marked open again.',
            'message_created' => 'Message queued for Discord text and Alexa delivery.',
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

    private function scripts(): string
    {
        static $printed = false;
        if ($printed) {
            return '';
        }

        $printed = true;

        return <<<'HTML'
<script>
(() => {
  const widgets = document.querySelectorAll('[data-life-os-now]');
  if (!widgets.length) {
    return;
  }

  const partEntries = (formatter, value) => Object.fromEntries(
    formatter.formatToParts(value)
      .filter((part) => part.type !== 'literal')
      .map((part) => [part.type, part.value])
  );

  const isoWeekNumber = (year, month, day) => {
    const date = new Date(Date.UTC(year, month - 1, day));
    const dayNumber = date.getUTCDay() || 7;
    date.setUTCDate(date.getUTCDate() + 4 - dayNumber);
    const yearStart = new Date(Date.UTC(date.getUTCFullYear(), 0, 1));

    return Math.ceil((((date - yearStart) / 86400000) + 1) / 7);
  };

  widgets.forEach((widget) => {
    const timeZone = widget.dataset.timezone || 'UTC';
    const fields = {
      date: widget.querySelector('[data-life-os-now-field="date"]'),
      time: widget.querySelector('[data-life-os-now-field="time"]'),
      julian: widget.querySelector('[data-life-os-now-field="julian"]'),
      week: widget.querySelector('[data-life-os-now-field="week"]')
    };

    const dateFormatter = new Intl.DateTimeFormat('en-US', {
      timeZone,
      weekday: 'long',
      month: 'long',
      day: 'numeric',
      year: 'numeric'
    });

    const timeFormatter = new Intl.DateTimeFormat('en-US', {
      timeZone,
      hour: 'numeric',
      minute: '2-digit',
      second: '2-digit',
      hour12: true
    });

    const datePartsFormatter = new Intl.DateTimeFormat('en-US', {
      timeZone,
      year: 'numeric',
      month: 'numeric',
      day: 'numeric'
    });

    const update = () => {
      const now = new Date();
      const parts = partEntries(datePartsFormatter, now);
      const year = Number(parts.year);
      const month = Number(parts.month);
      const day = Number(parts.day);
      const dayOfYear = Math.floor((Date.UTC(year, month - 1, day) - Date.UTC(year, 0, 1)) / 86400000) + 1;
      const weekNumber = isoWeekNumber(year, month, day);

      if (fields.date) {
        fields.date.textContent = dateFormatter.format(now);
      }
      if (fields.time) {
        fields.time.textContent = timeFormatter.format(now);
      }
      if (fields.julian) {
        fields.julian.textContent = `${year}-${String(dayOfYear).padStart(3, '0')}`;
      }
      if (fields.week) {
        fields.week.textContent = `Week ${String(weekNumber).padStart(2, '0')}`;
      }
    };

    update();
    window.setInterval(update, 1000);
  });
})();

(() => {
  const taskRoots = document.querySelectorAll('[data-life-os-ui^="tasks-checkbox"]');
  if (!taskRoots.length) {
    return;
  }

  const showNotice = (root, message, isError = false) => {
    const notice = root.querySelector('[data-life-os-ajax-notice]');
    if (!notice) {
      return;
    }

    notice.textContent = message || '';
    notice.className = message ? `life-os-ajax-notice ${isError ? 'is-error' : 'is-success'}` : 'life-os-ajax-notice';
  };

  const replaceBoard = (root, html) => {
    if (!html) {
      return;
    }

    const current = root.querySelector('.life-os-task-board');
    const wrapper = document.createElement('div');
    wrapper.innerHTML = html.trim();
    const next = wrapper.firstElementChild;
    if (current && next) {
      current.replaceWith(next);
    }
  };

  const postTaskAction = async (root, body) => {
    const response = await window.fetch(root.dataset.lifeOsAjaxUrl || '/wp-admin/admin-ajax.php', {
      method: 'POST',
      credentials: 'same-origin',
      body
    });

    const payload = await response.json();
    if (!response.ok || !payload.success) {
      throw new Error((payload && payload.data && payload.data.message) || 'Task update failed.');
    }

    replaceBoard(root, payload.data.board_html);
    showNotice(root, payload.data.message || 'Updated.');
  };

  taskRoots.forEach((root) => {
    root.addEventListener('submit', async (event) => {
      const form = event.target instanceof HTMLFormElement ? event.target : null;
      if (!form) {
        return;
      }

      const isCreate = form.matches('[data-life-os-task-create-form]');
      const isTask = form.matches('[data-life-os-task-form]');
      const isCategory = form.matches('[data-life-os-category-form]');
      if (!isCreate && !isTask && !isCategory) {
        return;
      }

      event.preventDefault();
      const body = new FormData(form);

      if (isCreate) {
        body.set('action', 'life_os_front_task_create_ajax');
        body.set('nonce', root.dataset.lifeOsCreateNonce || '');
      } else if (isTask) {
        const checked = form.dataset.lifeOsChecked !== '1';
        body.set('action', 'life_os_front_task_toggle');
        body.set('nonce', root.dataset.lifeOsTaskNonce || '');
        body.set('task_id', form.dataset.lifeOsTaskId || body.get('task_id') || '');
        body.set('checked', checked ? '1' : '0');
      } else {
        const checked = form.dataset.lifeOsChecked !== '1';
        body.set('action', 'life_os_front_task_group_toggle');
        body.set('nonce', root.dataset.lifeOsCategoryNonce || '');
        body.set('group_id', form.dataset.lifeOsGroupId || body.get('group_id') || '0');
        body.set('checked', checked ? '1' : '0');
      }

      const buttons = form.querySelectorAll('button, input, select, textarea');
      buttons.forEach((control) => {
        control.disabled = true;
      });

      try {
        await postTaskAction(root, body);
        if (isCreate) {
          form.reset();
          buttons.forEach((control) => {
            control.disabled = false;
          });
        }
      } catch (error) {
        showNotice(root, error instanceof Error ? error.message : 'Task update failed.', true);
        buttons.forEach((control) => {
          control.disabled = false;
        });
      }
    });
  });
})();
</script>
HTML;
    }

    private function styles(): string
    {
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
.life-os-now-panel{background:linear-gradient(145deg,#102730 0%,#183d48 52%,#215867 100%);border-color:rgba(255,255,255,.08);box-shadow:0 18px 42px rgba(16,39,48,.24)}
.life-os-now-panel .life-os-panel-header h3,.life-os-now-panel .life-os-panel-header p{color:#eff8f7}
.life-os-now-panel .life-os-panel-header p{opacity:.82}
.life-os-panel-header{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin:0 0 16px}
.life-os-panel-header h3{margin:0 0 6px;font-family:"Newsreader",serif;font-size:1.55rem;line-height:1.05;color:#12303b}
.life-os-panel-header p{margin:0;color:var(--muted);line-height:1.55}
.life-os-empty,.life-os-muted{color:var(--muted)}
.life-os-muted{font-size:.92rem}
.life-os-text-danger{color:#b5342b}
.life-os-now-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px}
.life-os-now-card{padding:18px;border-radius:22px;background:linear-gradient(180deg,rgba(255,255,255,.18),rgba(255,255,255,.08));border:1px solid rgba(255,255,255,.12);backdrop-filter:blur(8px)}
.life-os-now-label{display:block;font-size:.8rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:rgba(239,248,247,.72)}
.life-os-now-value{display:block;margin-top:10px;font-family:"Newsreader",serif;font-size:clamp(1.45rem,3vw,2.4rem);line-height:1.05;color:#fff}
.life-os-now-caption{display:block;margin-top:8px;color:rgba(239,248,247,.74);line-height:1.45}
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
.life-os-total-bars{display:grid;gap:14px}
.life-os-total-row{padding:15px;border:1px solid rgba(19,45,53,.08);border-radius:18px;background:linear-gradient(180deg,rgba(255,255,255,.96),rgba(247,250,250,.88))}
.life-os-total-row strong{display:block;color:#12303b}
.life-os-total-row small{display:block;margin-top:3px;color:var(--muted)}
.life-os-total-track{height:14px;margin:12px 0;background:#edf3f4;border-radius:999px;overflow:hidden}
.life-os-total-track span{display:block;height:100%;background:linear-gradient(90deg,#0f766e,#2563eb);border-radius:999px}
.life-os-total-amounts{display:flex;gap:8px;flex-wrap:wrap}
.life-os-total-amounts span{padding:7px 10px;border-radius:999px;background:#fff;border:1px solid rgba(19,45,53,.08);font-size:.8rem;font-weight:800;color:#334155}
.life-os-total-categories{display:grid;gap:8px;margin-top:12px}
.life-os-category-bar{display:grid;grid-template-columns:130px 1fr 72px;gap:8px;align-items:center;font-size:.78rem;color:#475569}
.life-os-category-bar b{display:block;height:8px;background:#eef2f7;border-radius:999px;overflow:hidden}
.life-os-category-bar i{display:block;height:100%;background:#e86f64;border-radius:999px}
.life-os-category-bar em{font-style:normal;text-align:right;font-weight:800;color:#334155}
.life-os-tasks-only{max-width:960px;margin:24px auto 56px;padding:24px;background:linear-gradient(180deg,#f8fbfb 0%,#eef6f3 100%);border:1px solid rgba(11,31,37,.10);border-radius:28px;box-shadow:0 24px 60px rgba(11,31,37,.12)}
.life-os-tasks-only .life-os-panel{background:#fff;border:1px solid rgba(11,31,37,.12);border-radius:18px;box-shadow:0 14px 36px rgba(11,31,37,.08)}
.life-os-tasks-only #life-os-task-form{margin-bottom:18px}
.life-os-tasks-only #life-os-task-form .life-os-panel-header{margin-bottom:12px}
.life-os-tasks-only #life-os-task-form h3{font-family:"Manrope",sans-serif;font-size:1rem;font-weight:900;letter-spacing:.02em;text-transform:uppercase;color:#112d35}
.life-os-tasks-only .life-os-form input,.life-os-tasks-only .life-os-form select{height:46px;border-radius:12px;border-color:rgba(17,45,53,.18);background:#fbfdfd}
.life-os-tasks-only .life-os-form button{height:46px;border-radius:12px;background:#155f75;box-shadow:0 10px 22px rgba(21,95,117,.22);white-space:nowrap}
.life-os-sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
.life-os-task-board{display:grid;gap:20px;padding:22px;background:#fff;border-color:rgba(11,31,37,.12);border-radius:18px;box-shadow:0 14px 36px rgba(11,31,37,.08)}
.life-os-task-category{padding:0}
.life-os-task-category + .life-os-task-category{padding-top:18px;border-top:1px solid #d9e1e3}
.life-os-task-category-header{display:flex;align-items:center;gap:10px;padding:0 0 13px;border-bottom:4px solid #111}
.life-os-task-category-header h3{margin:0;color:#050505;font-size:1.55rem;font-weight:900;line-height:1;text-transform:uppercase;letter-spacing:0}
.life-os-check-form,.life-os-task-item{margin:0}
.life-os-checkmark{--check-color:#8d8d8d;position:relative;display:inline-block;width:48px;height:48px;min-width:48px;padding:0;border:0;background:transparent;color:var(--check-color);cursor:pointer;appearance:none}
.life-os-task-category-header .life-os-checkmark{width:58px;height:58px;min-width:58px}
.life-os-checkmark.is-checked{--check-color:#1faa4d}
.life-os-checkmark:disabled{opacity:.5;cursor:not-allowed}
.life-os-checkmark::before{content:"";position:absolute;left:6px;right:5px;bottom:4px;height:38px;border-radius:8px;background:var(--check-color);box-shadow:inset 0 -2px 0 rgba(0,0,0,.12),0 4px 10px rgba(0,0,0,.10)}
.life-os-task-category-header .life-os-checkmark::before{height:45px}
.life-os-checkmark::after{content:"";position:absolute;left:18px;top:3px;width:17px;height:38px;border-right:7px solid #fff;border-bottom:7px solid #fff;border-radius:3px;transform:rotate(35deg)}
.life-os-task-category-header .life-os-checkmark::after{left:21px;top:0;width:20px;height:46px;border-right-width:8px;border-bottom-width:8px}
.life-os-checkmark:hover::before{filter:brightness(.94)}
.life-os-task-list{display:grid;gap:9px;list-style:none;margin:16px 0 0;padding:0 0 0 6px}
.life-os-task-list li{margin:0;padding:0}
.life-os-task-item{display:grid;grid-template-columns:56px minmax(0,1fr);align-items:center;gap:12px;padding:4px 8px;border-radius:12px;background:transparent;transition:background .15s ease}
.life-os-task-item:hover{background:#f4f8f8}
.life-os-task-title{display:block;color:#050505;font-size:1.35rem;font-style:italic;line-height:1.25;overflow-wrap:anywhere}
.life-os-task-copy small{display:block;margin-top:3px;color:#5f6669;font-size:.86rem;line-height:1.4;overflow-wrap:anywhere}
.life-os-ajax-notice{display:none;margin:0 0 18px;padding:12px 14px;border-radius:14px;font-weight:800}
.life-os-ajax-notice.is-success{display:block;background:#ecfdf3;color:#156c44;border:1px solid #b7ebc6}
.life-os-ajax-notice.is-error{display:block;background:#fff1f2;color:#a61b29;border:1px solid #fecdd3}
.life-os-card-list{list-style:none;padding:0;margin:0}
.life-os-card-list li{padding:12px 0;border-bottom:1px solid rgba(19,45,53,.08)}
.life-os-card-list li:last-child{border-bottom:none;padding-bottom:0}
.life-os-card-list li:first-child{padding-top:0}
.life-os-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.life-os-item-form{grid-template-columns:minmax(220px,1fr) minmax(180px,280px) auto;align-items:end}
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
.life-os-task-check-form{display:flex;align-items:flex-start;gap:10px;margin:0}
.life-os-task-check{display:flex;align-items:flex-start;gap:10px;cursor:pointer}
.life-os-task-check input[type=checkbox]{width:18px;height:18px;margin:2px 0 0;accent-color:var(--teal)}
.life-os-task-check span{display:block}
.life-os-task-complete-button{padding:6px 10px;border:1px solid rgba(15,118,110,.18);border-radius:999px;background:rgba(15,118,110,.08);color:var(--teal-dark);font-size:.75rem;font-weight:800;cursor:pointer;white-space:nowrap}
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
  .life-os-item-form{grid-template-columns:1fr}
  .life-os-span-2{grid-column:auto}
  .life-os-table{min-width:520px}
}
</style>
HTML;
    }
}
