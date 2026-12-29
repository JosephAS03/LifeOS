<?php

declare(strict_types=1);

namespace LifeOS\Admin;

use DateTimeImmutable;
use DateTimeZone;
use LifeOS\Services\TaskService;

final class TasksPage
{
    public function __construct(
        private readonly TaskService $taskService
    ) {
    }

    public function boot(): void
    {
        add_action('admin_menu', [$this, 'registerMenu']);
        add_action('admin_post_life_os_admin_task_create', [$this, 'handleTaskCreate']);
        add_action('admin_post_life_os_admin_task_update', [$this, 'handleTaskUpdate']);
        add_action('admin_post_life_os_admin_task_bulk', [$this, 'handleTaskBulk']);
        add_action('admin_post_life_os_admin_task_complete', [$this, 'handleTaskComplete']);
        add_action('admin_post_life_os_admin_task_reactivate', [$this, 'handleTaskReactivate']);
        add_action('admin_post_life_os_admin_task_cancel', [$this, 'handleTaskCancel']);
        add_action('admin_post_life_os_admin_task_delete', [$this, 'handleTaskDelete']);
        add_action('admin_post_life_os_admin_group_create', [$this, 'handleGroupCreate']);
        add_action('admin_post_life_os_admin_group_update', [$this, 'handleGroupUpdate']);
        add_action('admin_post_life_os_admin_group_complete', [$this, 'handleGroupComplete']);
        add_action('admin_post_life_os_admin_group_reactivate', [$this, 'handleGroupReactivate']);
        add_action('admin_post_life_os_admin_recurring_create', [$this, 'handleRecurringCreate']);
        add_action('admin_post_life_os_admin_recurring_bulk_create', [$this, 'handleRecurringBulkCreate']);
        add_action('admin_post_life_os_admin_recurring_bulk_manage', [$this, 'handleRecurringBulkManage']);
        add_action('admin_post_life_os_admin_recurring_pause', [$this, 'handleRecurringPause']);
        add_action('admin_post_life_os_admin_recurring_resume', [$this, 'handleRecurringResume']);
        add_action('admin_post_life_os_admin_recurring_delete', [$this, 'handleRecurringDelete']);
        add_action('admin_post_life_os_admin_recurring_clear_all', [$this, 'handleRecurringClearAll']);
        add_action('admin_post_life_os_admin_recurring_process', [$this, 'handleRecurringProcess']);
        add_action('admin_post_life_os_admin_voice_reminder_create', [$this, 'handleVoiceReminderCreate']);
        add_action('admin_post_life_os_admin_voice_reminder_cancel', [$this, 'handleVoiceReminderCancel']);
    }

    public function registerMenu(): void
    {
        add_submenu_page(
            'life-os',
            'LIFE OS Tasks',
            'Tasks',
            'manage_options',
            'life-os-tasks',
            [$this, 'render']
        );
    }

    public function render(): void
    {
        if (! $this->canManage()) {
            wp_die('You do not have permission to manage LIFE OS tasks.', 403);
        }

        $this->taskService->processDueRecurringTasks();
        $this->taskService->decayDueTasks();

        $tab = $this->currentTab();
        echo '<div class="wrap">';
        echo '<h1>LIFE OS Tasks</h1>';
        $this->renderNotice();
        $this->renderTabs($tab);

        match ($tab) {
            'groups' => $this->renderGroupsTab(),
            'recurring' => $this->renderRecurringTab(),
            'reports' => $this->renderReportsTab(),
            'voice-reminders' => $this->renderVoiceRemindersTab(),
            default => $this->renderTasksTab(),
        };

        echo '</div>';
    }

    private function renderTasksTab(): void
    {
        $userId = get_current_user_id();
        $groups = $this->taskService->listTaskGroups($userId, 100);
        $tasks = $this->taskService->listTasks($userId, null, 250);
        $editingTask = $this->editingTask($userId);

        echo '<p>Manage one-off and generated tasks. Due dates are optional; no due date means the task stays until checked, cancelled, or deleted. Due-dated tasks now decay after <strong>12 hours</strong> by default.</p>';

        if ($editingTask) {
            echo '<h2>Edit Task</h2>';
            $this->taskForm('life_os_admin_task_update', 'life_os_admin_task_update_' . (int) $editingTask['id'], 'Update Task', $groups, $editingTask);
        }

        echo '<h2>Add Task</h2>';
        $this->taskForm('life_os_admin_task_create', 'life_os_admin_task_create', 'Add Task', $groups);

        echo '<h2>Tasks</h2>';
        if ($tasks === []) {
            echo '<p>No tasks yet.</p>';
            return;
        }

        echo '<form id="life-os-bulk-task-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('life_os_admin_task_bulk');
        echo '<input type="hidden" name="action" value="life_os_admin_task_bulk" />';
        echo '<div class="life-os-admin-bulk" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin:10px 0 14px;padding:12px;background:#fff;border:1px solid #dcdcde;border-radius:6px">';
        echo '<label>Bulk Action<br><select name="bulk_action" required><option value="">Choose...</option><option value="complete">Complete</option><option value="reactivate">Reactivate / Uncomplete</option><option value="cancel">Cancel</option><option value="delete">Delete</option><option value="priority">Set Priority</option><option value="group">Set Group</option><option value="due_at">Set Due Date</option></select></label>';
        echo '<label>Priority<br><select name="bulk_priority"><option value="normal">Normal</option><option value="low">Low</option><option value="high">High</option><option value="urgent">Urgent</option><option value="critical">Critical</option></select></label>';
        echo '<label>Group<br><select name="bulk_group_id"><option value="0">Ungrouped / default</option>';
        foreach ($groups as $group) {
            echo '<option value="' . esc_attr((string) $group['id']) . '">' . esc_html((string) $group['name']) . '</option>';
        }
        echo '</select></label>';
        echo '<label>Due At<br><input type="datetime-local" name="bulk_due_at" /></label>';
        submit_button('Apply to Selected', 'secondary', 'submit', false);
        echo '</div></form>';

        echo '<script>
document.addEventListener("DOMContentLoaded",function(){
  const form=document.getElementById("life-os-bulk-task-form");
  const selectAll=document.getElementById("life-os-task-select-all");
  if(selectAll){
    selectAll.addEventListener("change",function(){
      document.querySelectorAll("input[data-life-os-task-select]").forEach(function(box){box.checked=selectAll.checked;});
    });
  }
  if(form){
    form.addEventListener("submit",function(event){
      const action=form.querySelector("[name=bulk_action]");
      if(action&&action.value==="delete"&&!window.confirm("Delete the selected tasks?")){event.preventDefault();}
    });
  }
});
</script>';
        echo '<table class="widefat striped"><thead><tr><th style="width:60px"><label><input id="life-os-task-select-all" type="checkbox" aria-label="Select all tasks" /> All</label></th><th style="width:80px">Done</th><th>Task</th><th>Group</th><th>Due</th><th>Decay</th><th>Priority</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        foreach ($tasks as $task) {
            echo '<tr>';
            echo '<td><input form="life-os-bulk-task-form" data-life-os-task-select type="checkbox" name="task_ids[]" value="' . esc_attr((string) $task['id']) . '" aria-label="Select task" /></td>';
            echo '<td>' . $this->completeTaskForm($task) . '</td>';
            echo '<td><strong>' . esc_html((string) $task['title']) . '</strong>' . (! empty($task['description']) ? '<br><small>' . esc_html((string) $task['description']) . '</small>' : '') . '</td>';
            echo '<td>' . esc_html((string) ($task['group_name'] ?? 'Ungrouped')) . '<br><small>' . esc_html($this->bucketLabel($task)) . '</small></td>';
            echo '<td>' . esc_html($this->formatDate((string) ($task['due_at'] ?? ''))) . '</td>';
            echo '<td>' . esc_html($this->formatDecay($task)) . '</td>';
            echo '<td>' . esc_html(ucfirst((string) ($task['priority'] ?? 'normal'))) . '</td>';
            echo '<td>' . esc_html($this->taskStatusLabel($task)) . '</td>';
            echo '<td>' . $this->taskActionLinks($task) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private function renderGroupsTab(): void
    {
        $userId = get_current_user_id();
        $groups = $this->taskService->listTaskGroups($userId, 100);
        $editingGroup = $this->editingGroup($userId);

        echo '<p>Groups can be completed/reactivated together. Recurring-task groups can send one Voice Monkey message when any task is overdue or when all open tasks in the group are overdue.</p>';

        if ($editingGroup) {
            echo '<h2>Edit Group</h2>';
            $this->groupForm('life_os_admin_group_update', 'life_os_admin_group_update_' . (int) $editingGroup['id'], 'Update Group', $editingGroup);
        }

        echo '<h2>Add Group</h2>';
        $this->groupForm('life_os_admin_group_create', 'life_os_admin_group_create', 'Add Group');

        echo '<h2>Groups</h2>';
        echo '<table class="widefat striped"><thead><tr><th>Name</th><th>Type</th><th>Notification</th><th>Voice Message</th><th>Actions</th></tr></thead><tbody>';
        foreach ($groups as $group) {
            $groupId = (int) $group['id'];
            echo '<tr>';
            echo '<td><strong>' . esc_html((string) $group['name']) . '</strong></td>';
            echo '<td>' . esc_html(ucwords(str_replace('_', ' ', (string) $group['type']))) . '</td>';
            echo '<td>' . esc_html(ucwords(str_replace('_', ' ', (string) $group['notification_condition']))) . '</td>';
            echo '<td><small>' . esc_html((string) ($group['voice_message'] ?? '')) . '</small></td>';
            echo '<td>'
                . '<a class="button button-small" href="' . esc_url(add_query_arg(['page' => 'life-os-tasks', 'tab' => 'groups', 'edit_group' => $groupId], admin_url('admin.php'))) . '">Edit</a> '
                . '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_group_complete&group_id=' . $groupId), 'life_os_admin_group_complete_' . $groupId)) . '">Check all</a> '
                . '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_group_reactivate&group_id=' . $groupId), 'life_os_admin_group_reactivate_' . $groupId)) . '">Uncheck/reactivate</a>'
                . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private function renderRecurringTab(): void
    {
        $userId = get_current_user_id();
        $groups = $this->taskService->listTaskGroups($userId, 100);
        $recurring = $this->taskService->listRecurringTasks($userId, null, 250);
        $recentBulkIds = get_transient('life_os_recent_bulk_recurring_' . $userId);
        $recentBulk = is_array($recentBulkIds) ? $this->taskService->getRecurringTasksByIds($recentBulkIds, $userId) : [];

        echo '<p>Recurring rules create visible, checkable tasks only once they are inside their configured <strong>Seen At</strong> lead window. Example: due at 6 PM with Seen At 4 hours appears at 2 PM.</p>';
        echo '<h2>Add Recurring Task</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:900px">';
        wp_nonce_field('life_os_admin_recurring_create');
        echo '<input type="hidden" name="action" value="life_os_admin_recurring_create" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->textRow('title', 'Title', true);
        $this->textareaRow('description', 'Description');
        $this->priorityRow('priority');
        $this->groupRow($groups, 0);
        $this->frequencyRow();
        $this->numberRow('interval_count', 'Every N Units', '1', 'For example: every 2 weeks = Frequency Weekly + Every N Units 2.', '1');
        $this->datetimeRow('first_due_at', 'First Due At');
        $this->datetimeRow('end_at', 'End At');
        $this->decimalRow('seen_at_hours', 'Seen At Hours Before Due', '4', 'The generated task appears this many hours before it is due. Decimals are allowed.');
        $this->decimalRow('decay_after_hours', 'Decay After Hours', '12', '0 = generated tasks never decay. Decimals are allowed: .25 = 15 minutes, .5 = 30 minutes.');
        $this->weekdayRow();
        $this->textareaRow('skip_dates', 'Skip Dates');
        echo '<tr><td></td><td><p class="description">One Eastern-time date per line or comma-separated, for example 2026-06-01.</p></td></tr>';
        $this->textareaRow('date_overrides', 'Date Overrides JSON');
        echo '<tr><td></td><td><p class="description">JSON keyed by Eastern-time date. Values can include title, description, priority, due_time, or due_at.</p></td></tr>';
        echo '</tbody></table>';
        submit_button('Add Recurring Task');
        echo '</form>';

        $this->bulkRecurringForm($groups);
        $this->bulkRecurringManageForm($groups, $recurring !== [] || $recentBulk !== []);
        $this->renderRecentlyBulkCreatedRecurring($recentBulk);

        echo '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:12px 0 16px">';
        echo '<a class="button button-secondary" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_recurring_process'), 'life_os_admin_recurring_process')) . '">Generate Seen Recurring Tasks Now</a>';
        if ($recurring !== []) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline" onsubmit="return confirm(\'Clear ALL recurring task rules? Generated tasks that already exist will remain.\');">';
            wp_nonce_field('life_os_admin_recurring_clear_all');
            echo '<input type="hidden" name="action" value="life_os_admin_recurring_clear_all" />';
            submit_button('Clear All Recurring Tasks', 'delete', 'submit', false);
            echo '</form>';
        }
        echo '</div>';

        if ($recurring === []) {
            echo '<p>No recurring task rules yet.</p>';
            return;
        }

        echo '<table class="widefat striped"><thead><tr><th style="width:60px">Select</th><th>Rule</th><th>Group</th><th>Schedule</th><th>Rules</th><th>Next Due</th><th>Seen At</th><th>Decay</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        foreach ($recurring as $rule) {
            $ruleMeta = $this->decodeMetadata($rule['metadata_json'] ?? null);
            echo '<tr>';
            echo '<td><input form="life-os-recurring-bulk-manage-form" data-life-os-recurring-select type="checkbox" name="rule_ids[]" value="' . esc_attr((string) $rule['id']) . '" aria-label="Select recurring rule" /></td>';
            echo '<td><strong>' . esc_html((string) $rule['title']) . '</strong>' . (! empty($rule['description']) ? '<br><small>' . esc_html((string) $rule['description']) . '</small>' : '') . '</td>';
            echo '<td>' . esc_html((string) ($rule['group_name'] ?? 'Ungrouped')) . '</td>';
            echo '<td>Every ' . esc_html((string) $rule['interval_count']) . ' ' . esc_html((string) $rule['frequency']) . '</td>';
            echo '<td><small>' . esc_html($this->recurringRulesSummary($ruleMeta)) . '</small></td>';
            echo '<td>' . esc_html($this->formatDate((string) ($rule['next_due_at'] ?? ''))) . '</td>';
            echo '<td>' . esc_html($this->formatHours((string) ($rule['seen_at_hours'] ?? '4'))) . '</td>';
            echo '<td>' . esc_html($this->formatDecay($rule)) . '</td>';
            echo '<td>' . esc_html(ucfirst((string) $rule['status'])) . '</td>';
            echo '<td>' . $this->recurringActionLinks($rule) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private function renderReportsTab(): void
    {
        $date = isset($_GET['life_os_report_date']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_report_date'])) : wp_date('Y-m-d');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = wp_date('Y-m-d');
        }
        $report = $this->taskService->taskCompletionReport(get_current_user_id(), $date);

        echo '<p>Read-only daily completion percentages. The report uses tasks due on that day; tasks without due dates are counted on their creation day.</p>';
        echo '<form method="get"><input type="hidden" name="page" value="life-os-tasks" /><input type="hidden" name="tab" value="reports" />';
        echo '<label>Date <input type="date" name="life_os_report_date" value="' . esc_attr($date) . '" /></label> ';
        submit_button('View Report', 'secondary', '', false);
        echo '</form>';

        $overall = $report['overall'];
        echo '<h2>' . esc_html((string) $report['date']) . '</h2>';
        echo '<p><strong>All tasks:</strong> ' . esc_html((string) $overall['completed']) . ' / ' . esc_html((string) $overall['total']) . ' completed &mdash; <strong>' . esc_html((string) $overall['percentage']) . '%</strong></p>';

        echo $this->reportGraph($overall, $report['groups']);
        echo '<table class="widefat striped"><thead><tr><th>Group</th><th>Completed</th><th>Total</th><th>Percent</th></tr></thead><tbody>';
        foreach ($report['groups'] as $group) {
            echo '<tr><td>' . esc_html((string) $group['group']) . '</td><td>' . esc_html((string) $group['completed']) . '</td><td>' . esc_html((string) $group['total']) . '</td><td>' . esc_html((string) $group['percentage']) . '%</td></tr>';
        }
        if ($report['groups'] === []) {
            echo '<tr><td colspan="4">No tasks for this day.</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function reportGraph(array $overall, array $groups): string
    {
        $rows = array_merge([[
            'group' => 'All',
            'completed' => (int) ($overall['completed'] ?? 0),
            'total' => (int) ($overall['total'] ?? 0),
            'percentage' => (float) ($overall['percentage'] ?? 0),
        ]], $groups);

        $html = '<style>
.life-os-report-graph{max-width:920px;margin:18px 0;padding:16px;background:#fff;border:1px solid #d8dee8;border-radius:8px;box-shadow:0 8px 24px rgba(15,23,42,.05)}
.life-os-report-row{display:grid;grid-template-columns:180px 1fr 92px;gap:12px;align-items:center;margin:10px 0}
.life-os-report-label{font-weight:700;color:#1f2937}
.life-os-report-track{height:18px;background:#eef2f7;border-radius:999px;overflow:hidden}
.life-os-report-fill{height:100%;background:linear-gradient(90deg,#0f766e,#2563eb);border-radius:999px}
.life-os-report-value{text-align:right;font-weight:700;color:#334155}
@media(max-width:700px){.life-os-report-row{grid-template-columns:1fr}.life-os-report-value{text-align:left}}
</style><div class="life-os-report-graph">';

        foreach ($rows as $row) {
            $percentage = max(0.0, min(100.0, (float) ($row['percentage'] ?? 0)));
            $html .= '<div class="life-os-report-row">';
            $html .= '<div class="life-os-report-label">' . esc_html((string) ($row['group'] ?? 'Group')) . '</div>';
            $html .= '<div class="life-os-report-track"><div class="life-os-report-fill" style="width:' . esc_attr((string) $percentage) . '%"></div></div>';
            $html .= '<div class="life-os-report-value">' . esc_html((string) ($row['completed'] ?? 0)) . '/' . esc_html((string) ($row['total'] ?? 0)) . ' (' . esc_html((string) $percentage) . '%)</div>';
            $html .= '</div>';
        }

        return $html . '</div>';
    }

    private function renderVoiceRemindersTab(): void
    {
        $reminders = $this->taskService->listVoiceReminders(get_current_user_id(), 150);

        echo '<p>Create timed Voice Monkey reminders. They use the default Voice Monkey target unless you provide a specific target/device.</p>';
        echo '<h2>Add Timed Voice Reminder</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:900px">';
        wp_nonce_field('life_os_admin_voice_reminder_create');
        echo '<input type="hidden" name="action" value="life_os_admin_voice_reminder_create" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->textRow('title', 'Title', true);
        $this->textareaRow('message', 'Spoken Message');
        $this->textRow('target', 'Voice Monkey Target/Device', false);
        $this->datetimeRow('scheduled_at', 'Send At');
        echo '</tbody></table>';
        submit_button('Schedule Voice Reminder');
        echo '</form>';

        echo '<h2>Voice Reminders</h2>';
        echo '<table class="widefat striped"><thead><tr><th>Title</th><th>Send At</th><th>Status</th><th>Target</th><th>Message</th><th>Actions</th></tr></thead><tbody>';
        foreach ($reminders as $reminder) {
            $reminderId = (int) $reminder['id'];
            echo '<tr>';
            echo '<td><strong>' . esc_html((string) $reminder['title']) . '</strong></td>';
            echo '<td>' . esc_html($this->formatDate((string) ($reminder['scheduled_at'] ?? ''))) . '</td>';
            echo '<td>' . esc_html(ucfirst((string) $reminder['status'])) . '</td>';
            echo '<td>' . esc_html((string) ($reminder['target'] ?? 'Default')) . '</td>';
            echo '<td><small>' . esc_html((string) $reminder['message']) . '</small></td>';
            echo '<td>' . ((string) $reminder['status'] === 'scheduled' ? '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_voice_reminder_cancel&reminder_id=' . $reminderId), 'life_os_admin_voice_reminder_cancel_' . $reminderId)) . '">Cancel</a>' : '&mdash;') . '</td>';
            echo '</tr>';
        }
        if ($reminders === []) {
            echo '<tr><td colspan="6">No voice reminders yet.</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function taskForm(string $action, string $nonce, string $button, array $groups, ?array $task = null): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:900px">';
        wp_nonce_field($nonce);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        if ($task) {
            echo '<input type="hidden" name="task_id" value="' . esc_attr((string) $task['id']) . '" />';
        }
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->textRow('title', 'Title', true, (string) ($task['title'] ?? ''));
        $this->textareaRow('description', 'Description', (string) ($task['description'] ?? ''));
        $this->priorityRow('priority', (string) ($task['priority'] ?? 'normal'));
        $this->groupRow($groups, (int) ($task['group_id'] ?? 0));
        $this->datetimeRow('due_at', 'Due At', $this->utcToLocalInput((string) ($task['due_at'] ?? '')));
        $this->decimalRow('decay_after_hours', 'Decay After Hours', (string) ($task['decay_after_hours'] ?? '12'), '0 = never decay. Decimals are allowed: .25 = 15 minutes, .5 = 30 minutes. Ignored when there is no due date.');
        echo '</tbody></table>';
        submit_button($button);
        echo '</form>';
    }

    private function groupForm(string $action, string $nonce, string $button, ?array $group = null): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:900px">';
        wp_nonce_field($nonce);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        if ($group) {
            echo '<input type="hidden" name="group_id" value="' . esc_attr((string) $group['id']) . '" />';
        }
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->textRow('name', 'Name', true, (string) ($group['name'] ?? ''));
        echo '<tr><th scope="row"><label for="life_os_type">Type</label></th><td><select id="life_os_type" name="type">';
        foreach (['custom' => 'Custom', 'recurring' => 'Recurring', 'non_recurring' => 'Non-Recurring'] as $value => $label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected((string) ($group['type'] ?? 'custom'), $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_notification_condition">Voice Monkey Notification</label></th><td><select id="life_os_notification_condition" name="notification_condition">';
        foreach (['none' => 'None', 'individual' => 'Individual task messages', 'any_due' => 'One group message when any are due', 'all_due' => 'One group message when all open tasks are due'] as $value => $label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected((string) ($group['notification_condition'] ?? 'none'), $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select><p class="description">The default Non-Recurring tasks group uses individual task messages.</p></td></tr>';
        $this->textareaRow('voice_message', 'Group Voice Message', (string) ($group['voice_message'] ?? ''));
        echo '<tr><td></td><td><p class="description">Available tokens: {group}, {count}, {tasks}, {condition}</p></td></tr>';
        echo '</tbody></table>';
        submit_button($button);
        echo '</form>';
    }

    private function bulkRecurringForm(array $groups): void
    {
        echo '<h2>Bulk Add Recurring Tasks</h2>';
        echo '<p>Use one line per recurring rule: <code>Title | First Due At | Priority | Description</code>. The date, priority, and description parts are optional; shared schedule fields apply when a line leaves First Due At blank.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:900px">';
        wp_nonce_field('life_os_admin_recurring_bulk_create');
        echo '<input type="hidden" name="action" value="life_os_admin_recurring_bulk_create" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="life_os_bulk_recurring_tasks">Recurring Tasks</label></th><td><textarea class="large-text code" rows="8" id="life_os_bulk_recurring_tasks" name="bulk_recurring_tasks" placeholder="Take vitamins | 2026-06-05T08:00 | normal | Daily morning check&#10;Review budget | 2026-06-07T18:00 | high"></textarea><p class="description">Lines beginning with # are ignored. Use your site timezone for dates.</p></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_group_id">Group</label></th><td><select id="life_os_bulk_group_id" name="bulk_group_id"><option value="0">Ungrouped / default</option>';
        foreach ($groups as $group) {
            echo '<option value="' . esc_attr((string) $group['id']) . '">' . esc_html((string) $group['name']) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_frequency">Frequency</label></th><td><select id="life_os_bulk_frequency" name="bulk_frequency"><option value="hourly">Hourly</option><option value="daily" selected>Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_interval_count">Every N Units</label></th><td><input type="number" min="1" id="life_os_bulk_interval_count" name="bulk_interval_count" value="1" /></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_first_due_at">Shared First Due At</label></th><td><input type="datetime-local" id="life_os_bulk_first_due_at" name="bulk_first_due_at" /></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_end_at">End At</label></th><td><input type="datetime-local" id="life_os_bulk_end_at" name="bulk_end_at" /></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_seen_at_hours">Seen At Hours Before Due</label></th><td><input type="number" min="0" step="0.01" id="life_os_bulk_seen_at_hours" name="bulk_seen_at_hours" value="4" /></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_decay_after_hours">Decay After Hours</label></th><td><input type="number" min="0" step="0.01" id="life_os_bulk_decay_after_hours" name="bulk_decay_after_hours" value="12" /></td></tr>';
        echo '<tr><th scope="row">Weekdays</th><td><fieldset><legend class="screen-reader-text">Weekdays</legend>';
        foreach (['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'] as $value => $label) {
            echo '<label style="margin-right:12px"><input type="checkbox" name="bulk_weekdays[]" value="' . esc_attr($value) . '" /> ' . esc_html($label) . '</label>';
        }
        echo '</fieldset></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_skip_dates">Skip Dates</label></th><td><textarea class="large-text" rows="3" id="life_os_bulk_skip_dates" name="bulk_skip_dates"></textarea></td></tr>';
        echo '<tr><th scope="row"><label for="life_os_bulk_date_overrides">Date Overrides JSON</label></th><td><textarea class="large-text" rows="3" id="life_os_bulk_date_overrides" name="bulk_date_overrides"></textarea></td></tr>';
        echo '</tbody></table>';
        submit_button('Bulk Add Recurring Tasks');
        echo '</form>';
    }

    private function bulkRecurringManageForm(array $groups, bool $hasRules): void
    {
        if (! $hasRules) {
            return;
        }

        echo '<h2>Manage Recurring Tasks</h2>';
        echo '<form id="life-os-recurring-bulk-manage-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('life_os_admin_recurring_bulk_manage');
        echo '<input type="hidden" name="action" value="life_os_admin_recurring_bulk_manage" />';
        echo '<div class="life-os-admin-bulk" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin:10px 0 14px;padding:12px;background:#fff;border:1px solid #dcdcde;border-radius:6px">';
        echo '<label style="align-self:center"><input id="life-os-recurring-select-all" type="checkbox" aria-label="Select all visible recurring rules" /> Select all visible</label>';
        echo '<label>Bulk Action<br><select name="bulk_recurring_action" required><option value="">Choose...</option><option value="edit">Bulk Edit Fields</option><option value="pause">Pause</option><option value="resume">Resume</option><option value="end">End</option><option value="delete">Delete</option><option value="priority">Set Priority</option><option value="group">Set Group</option><option value="schedule">Set Schedule Fields</option></select></label>';
        echo '<label>Edit Title<br><input type="text" name="bulk_recurring_edit_title" placeholder="No change" /></label>';
        echo '<label>Edit Description<br><input type="text" name="bulk_recurring_edit_description" placeholder="No change" /></label>';
        echo '<label>Edit Status<br><select name="bulk_recurring_edit_status"><option value="">No change</option><option value="active">Active</option><option value="paused">Paused</option><option value="ended">Ended</option></select></label>';
        echo '<label>Edit Priority<br><select name="bulk_recurring_edit_priority"><option value="">No change</option><option value="normal">Normal</option><option value="low">Low</option><option value="high">High</option><option value="urgent">Urgent</option><option value="critical">Critical</option></select></label>';
        echo '<label>Edit Group<br><select name="bulk_recurring_edit_group_id"><option value="">No change</option><option value="0">Ungrouped / default</option>';
        foreach ($groups as $group) {
            echo '<option value="' . esc_attr((string) $group['id']) . '">' . esc_html((string) $group['name']) . '</option>';
        }
        echo '</select></label>';
        echo '<label>Priority<br><select name="bulk_recurring_priority"><option value="normal">Normal</option><option value="low">Low</option><option value="high">High</option><option value="urgent">Urgent</option><option value="critical">Critical</option></select></label>';
        echo '<label>Group<br><select name="bulk_recurring_group_id"><option value="0">Ungrouped / default</option>';
        foreach ($groups as $group) {
            echo '<option value="' . esc_attr((string) $group['id']) . '">' . esc_html((string) $group['name']) . '</option>';
        }
        echo '</select></label>';
        echo '<label>Frequency<br><select name="bulk_recurring_frequency"><option value="">No change</option><option value="hourly">Hourly</option><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></label>';
        echo '<label>Every N<br><input type="number" min="1" name="bulk_recurring_interval_count" style="width:90px" /></label>';
        echo '<label>Next Due<br><input type="datetime-local" name="bulk_recurring_next_due_at" /></label>';
        echo '<label>End At<br><input type="datetime-local" name="bulk_recurring_end_at" /></label>';
        echo '<label>Seen Hours<br><input type="number" min="0" step="0.01" name="bulk_recurring_seen_at_hours" style="width:100px" /></label>';
        echo '<label>Decay Hours<br><input type="number" min="0" step="0.01" name="bulk_recurring_decay_after_hours" style="width:100px" /></label>';
        submit_button('Apply to Selected', 'secondary', 'submit', false);
        echo '</div></form>';

        echo '<script>
document.addEventListener("DOMContentLoaded",function(){
  const form=document.getElementById("life-os-recurring-bulk-manage-form");
  const selectAll=document.getElementById("life-os-recurring-select-all");
  if(selectAll){
    selectAll.addEventListener("change",function(){
      document.querySelectorAll("input[data-life-os-recurring-select]").forEach(function(box){box.checked=selectAll.checked;});
    });
  }
  if(form){
    form.addEventListener("submit",function(event){
      const action=form.querySelector("[name=bulk_recurring_action]");
      if(action&&action.value==="delete"&&!window.confirm("Delete the selected recurring task rules? Generated tasks that already exist will remain.")){event.preventDefault();}
    });
  }
});
</script>';
    }

    private function renderRecentlyBulkCreatedRecurring(array $rules): void
    {
        if ($rules === []) {
            return;
        }

        echo '<h2>Recently Bulk Created</h2>';
        echo '<p>These rules were created by your last bulk recurring-task import.</p>';
        echo '<table class="widefat striped"><thead><tr><th style="width:60px">Select</th><th>Rule</th><th>Group</th><th>Schedule</th><th>Rules</th><th>Next Due</th><th>Seen At</th><th>Decay</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        foreach ($rules as $rule) {
            $ruleMeta = $this->decodeMetadata($rule['metadata_json'] ?? null);
            echo '<tr>';
            echo '<td><input form="life-os-recurring-bulk-manage-form" data-life-os-recurring-select type="checkbox" name="rule_ids[]" value="' . esc_attr((string) $rule['id']) . '" aria-label="Select recurring rule" /></td>';
            echo '<td><strong>' . esc_html((string) $rule['title']) . '</strong>' . (! empty($rule['description']) ? '<br><small>' . esc_html((string) $rule['description']) . '</small>' : '') . '</td>';
            echo '<td>' . esc_html((string) ($rule['group_name'] ?? 'Ungrouped')) . '</td>';
            echo '<td>Every ' . esc_html((string) $rule['interval_count']) . ' ' . esc_html((string) $rule['frequency']) . '</td>';
            echo '<td><small>' . esc_html($this->recurringRulesSummary($ruleMeta)) . '</small></td>';
            echo '<td>' . esc_html($this->formatDate((string) ($rule['next_due_at'] ?? ''))) . '</td>';
            echo '<td>' . esc_html($this->formatHours((string) ($rule['seen_at_hours'] ?? '4'))) . '</td>';
            echo '<td>' . esc_html($this->formatDecay($rule)) . '</td>';
            echo '<td>' . esc_html(ucfirst((string) $rule['status'])) . '</td>';
            echo '<td>' . $this->recurringActionLinks($rule) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    public function handleTaskCreate(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_task_create');

        $title = $this->postText('title');
        if ($title === '') {
            $this->redirect('task_error', 'Task title is required.');
        }

        $this->taskService->createTask(get_current_user_id(), [
            'title' => $title,
            'description' => $this->postTextarea('description'),
            'priority' => $this->postText('priority') ?: 'normal',
            'group_id' => (int) $this->postRaw('group_id'),
            'due_at' => $this->normalizeLocalInputToIso($this->postText('due_at')),
            'decay_after_hours' => $this->postRaw('decay_after_hours'),
        ], 'admin');

        $this->redirect('task_created');
    }

    public function handleTaskUpdate(): void
    {
        $this->requireAdmin();
        $taskId = isset($_POST['task_id']) ? (int) $_POST['task_id'] : 0;
        check_admin_referer('life_os_admin_task_update_' . $taskId);
        $this->taskService->updateTask($taskId, get_current_user_id(), [
            'title' => $this->postText('title'),
            'description' => $this->postTextarea('description'),
            'priority' => $this->postText('priority') ?: 'normal',
            'group_id' => (int) $this->postRaw('group_id'),
            'due_at' => $this->normalizeLocalInputToIso($this->postText('due_at')),
            'decay_after_hours' => $this->postRaw('decay_after_hours'),
        ], 'admin');
        $this->redirect('task_updated');
    }

    public function handleTaskBulk(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_task_bulk');

        $taskIds = isset($_POST['task_ids']) && is_array($_POST['task_ids'])
            ? array_map('absint', wp_unslash($_POST['task_ids']))
            : [];
        $taskIds = array_values(array_filter(array_unique($taskIds)));
        if ($taskIds === []) {
            $this->redirect('task_error', 'Select at least one task.');
        }

        $bulkAction = sanitize_key($this->postRaw('bulk_action'));
        if ($bulkAction === '') {
            $this->redirect('task_error', 'Choose a bulk action.');
        }
        if (! in_array($bulkAction, ['complete', 'reactivate', 'cancel', 'delete', 'priority', 'group', 'due_at'], true)) {
            $this->redirect('task_error', 'Choose a valid bulk action.');
        }

        $userId = get_current_user_id();
        $updated = $this->taskService->bulkUpdateTasks($taskIds, $userId, $bulkAction, [
            'priority' => $this->postText('bulk_priority') ?: 'normal',
            'group_id' => (int) $this->postRaw('bulk_group_id'),
            'due_at' => $this->normalizeLocalInputToIso($this->postText('bulk_due_at')),
        ], 'admin_bulk');

        $verb = $bulkAction === 'delete' ? 'deleted' : 'updated';
        $this->redirect('tasks_bulk_updated', $updated . ' task(s) ' . $verb . '.');
    }

    public function handleTaskComplete(): void
    {
        $this->requireAdmin();
        $taskId = isset($_POST['task_id']) ? (int) $_POST['task_id'] : 0;
        check_admin_referer('life_os_admin_task_complete_' . $taskId);
        $this->taskService->completeTask($taskId, get_current_user_id(), 'admin_checkbox');
        $this->redirect('task_completed');
    }

    public function handleTaskReactivate(): void
    {
        $this->requireAdmin();
        $taskId = isset($_GET['task_id']) ? (int) $_GET['task_id'] : 0;
        check_admin_referer('life_os_admin_task_reactivate_' . $taskId);
        $this->taskService->reactivateTask($taskId, get_current_user_id(), 'admin');
        $this->redirect('task_reactivated');
    }

    public function handleTaskCancel(): void
    {
        $this->requireAdmin();
        $taskId = isset($_GET['task_id']) ? (int) $_GET['task_id'] : 0;
        check_admin_referer('life_os_admin_task_cancel_' . $taskId);
        $this->taskService->cancelTask($taskId, get_current_user_id(), 'admin');
        $this->redirect('task_cancelled');
    }

    public function handleTaskDelete(): void
    {
        $this->requireAdmin();
        $taskId = isset($_GET['task_id']) ? (int) $_GET['task_id'] : 0;
        check_admin_referer('life_os_admin_task_delete_' . $taskId);
        $this->taskService->deleteTask($taskId, get_current_user_id(), 'admin');
        $this->redirect('task_deleted');
    }

    public function handleGroupCreate(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_group_create');
        $this->taskService->createTaskGroup(get_current_user_id(), [
            'name' => $this->postText('name'),
            'type' => $this->postText('type'),
            'notification_condition' => $this->postText('notification_condition'),
            'voice_message' => $this->postTextarea('voice_message'),
        ], 'admin');
        $this->redirect('group_created', '', 'groups');
    }

    public function handleGroupUpdate(): void
    {
        $this->requireAdmin();
        $groupId = isset($_POST['group_id']) ? (int) $_POST['group_id'] : 0;
        check_admin_referer('life_os_admin_group_update_' . $groupId);
        $this->taskService->updateTaskGroup($groupId, get_current_user_id(), [
            'name' => $this->postText('name'),
            'type' => $this->postText('type'),
            'notification_condition' => $this->postText('notification_condition'),
            'voice_message' => $this->postTextarea('voice_message'),
        ], 'admin');
        $this->redirect('group_updated', '', 'groups');
    }

    public function handleGroupComplete(): void
    {
        $this->handleGroupBulk(true, 'group_completed');
    }

    public function handleGroupReactivate(): void
    {
        $this->handleGroupBulk(false, 'group_reactivated');
    }

    public function handleRecurringCreate(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_recurring_create');

        $title = $this->postText('title');
        if ($title === '') {
            $this->redirect('task_error', 'Recurring task title is required.', 'recurring');
        }

        $this->taskService->createRecurringTask(get_current_user_id(), [
            'title' => $title,
            'description' => $this->postTextarea('description'),
            'priority' => $this->postText('priority') ?: 'normal',
            'group_id' => (int) $this->postRaw('group_id'),
            'frequency' => $this->postText('frequency') ?: 'daily',
            'interval_count' => $this->postRaw('interval_count') ?: 1,
            'first_due_at' => $this->normalizeLocalInputToIso($this->postText('first_due_at')),
            'end_at' => $this->normalizeLocalInputToIso($this->postText('end_at')),
            'seen_at_hours' => $this->postRaw('seen_at_hours'),
            'decay_after_hours' => $this->postRaw('decay_after_hours'),
            'weekdays' => isset($_POST['weekdays']) && is_array($_POST['weekdays']) ? array_map('sanitize_key', wp_unslash($_POST['weekdays'])) : [],
            'skip_dates' => $this->postTextarea('skip_dates'),
            'date_overrides' => $this->postTextarea('date_overrides'),
        ], 'admin');

        $this->redirect('recurring_created', '', 'recurring');
    }

    public function handleRecurringBulkCreate(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_recurring_bulk_create');

        $items = $this->parseBulkRecurringTasks($this->postTextarea('bulk_recurring_tasks'));
        if ($items === []) {
            $this->redirect('task_error', 'Add at least one recurring task line.', 'recurring');
        }

        $result = $this->taskService->createRecurringTasks(get_current_user_id(), $items, [
            'group_id' => (int) $this->postRaw('bulk_group_id'),
            'frequency' => $this->postText('bulk_frequency') ?: 'daily',
            'interval_count' => $this->postRaw('bulk_interval_count') ?: 1,
            'first_due_at' => $this->normalizeLocalInputToIso($this->postText('bulk_first_due_at')),
            'end_at' => $this->normalizeLocalInputToIso($this->postText('bulk_end_at')),
            'seen_at_hours' => $this->postRaw('bulk_seen_at_hours'),
            'decay_after_hours' => $this->postRaw('bulk_decay_after_hours'),
            'weekdays' => isset($_POST['bulk_weekdays']) && is_array($_POST['bulk_weekdays']) ? array_map('sanitize_key', wp_unslash($_POST['bulk_weekdays'])) : [],
            'skip_dates' => $this->postTextarea('bulk_skip_dates'),
            'date_overrides' => $this->postTextarea('bulk_date_overrides'),
        ], 'admin_bulk');

        $created = (int) ($result['created_count'] ?? 0);
        $skipped = (int) ($result['skipped_count'] ?? 0);
        if ($created === 0) {
            $this->redirect('task_error', 'No recurring task rules were created.', 'recurring');
        }

        $createdIds = isset($result['created_ids']) && is_array($result['created_ids']) ? array_values(array_filter(array_map('absint', $result['created_ids']))) : [];
        if ($createdIds !== []) {
            set_transient('life_os_recent_bulk_recurring_' . get_current_user_id(), $createdIds, 10 * MINUTE_IN_SECONDS);
        }

        $message = $created . ' recurring task rule(s) created.';
        if ($skipped > 0) {
            $message .= ' ' . $skipped . ' line(s) skipped.';
        }

        $this->redirect('recurring_bulk_created', $message, 'recurring');
    }

    public function handleRecurringBulkManage(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_recurring_bulk_manage');

        $ruleIds = isset($_POST['rule_ids']) && is_array($_POST['rule_ids'])
            ? array_map('absint', wp_unslash($_POST['rule_ids']))
            : [];
        $ruleIds = array_values(array_filter(array_unique($ruleIds)));
        if ($ruleIds === []) {
            $this->redirect('task_error', 'Select at least one recurring task rule.', 'recurring');
        }

        $bulkAction = sanitize_key($this->postRaw('bulk_recurring_action'));
        if (! in_array($bulkAction, ['edit', 'pause', 'resume', 'end', 'delete', 'priority', 'group', 'schedule'], true)) {
            $this->redirect('task_error', 'Choose a valid recurring bulk action.', 'recurring');
        }

        $payload = match ($bulkAction) {
            'edit' => $this->recurringBulkEditPayload(),
            'priority' => [
                'priority' => $this->postText('bulk_recurring_priority') ?: 'normal',
            ],
            'group' => [
                'group_id' => (int) $this->postRaw('bulk_recurring_group_id'),
            ],
            'schedule' => $this->recurringBulkSchedulePayload(),
            default => [],
        };

        if ($bulkAction === 'schedule' && $payload === []) {
            $this->redirect('task_error', 'Enter at least one schedule field to update.', 'recurring');
        }
        if ($bulkAction === 'edit' && $payload === []) {
            $this->redirect('task_error', 'Enter at least one recurring task field to edit.', 'recurring');
        }

        $updated = $this->taskService->bulkUpdateRecurringTasks($ruleIds, get_current_user_id(), $bulkAction, $payload, 'admin_bulk');
        $verb = match ($bulkAction) {
            'pause' => 'paused',
            'resume' => 'resumed',
            'end' => 'ended',
            'delete' => 'deleted',
            'edit' => 'edited',
            default => 'updated',
        };

        $this->redirect('recurring_bulk_updated', $updated . ' recurring task rule(s) ' . $verb . '.', 'recurring');
    }

    public function handleRecurringPause(): void
    {
        $this->handleRecurringStatus('paused', 'recurring_paused');
    }

    public function handleRecurringResume(): void
    {
        $this->handleRecurringStatus('active', 'recurring_resumed');
    }

    public function handleRecurringDelete(): void
    {
        $this->requireAdmin();
        $ruleId = isset($_GET['rule_id']) ? (int) $_GET['rule_id'] : 0;
        check_admin_referer('life_os_admin_recurring_delete_' . $ruleId);
        $this->taskService->deleteRecurringTask($ruleId, get_current_user_id(), 'admin');
        $this->redirect('recurring_deleted', '', 'recurring');
    }

    public function handleRecurringClearAll(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_recurring_clear_all');

        $deleted = $this->taskService->deleteAllRecurringTasks(get_current_user_id(), 'admin_clear_all');
        delete_transient('life_os_recent_bulk_recurring_' . get_current_user_id());

        $this->redirect('recurring_cleared', $deleted . ' recurring task rule(s) cleared.', 'recurring');
    }

    public function handleRecurringProcess(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_recurring_process');
        $created = $this->taskService->processDueRecurringTasks();
        $this->redirect('recurring_processed', $created . ' seen recurring task(s) generated.', 'recurring');
    }

    public function handleVoiceReminderCreate(): void
    {
        $this->requireAdmin();
        check_admin_referer('life_os_admin_voice_reminder_create');
        $message = $this->postTextarea('message');
        if ($message === '') {
            $this->redirect('task_error', 'Voice reminder message is required.', 'voice-reminders');
        }
        $this->taskService->createVoiceReminder(get_current_user_id(), [
            'title' => $this->postText('title') ?: 'Voice Monkey Reminder',
            'message' => $message,
            'target' => $this->postText('target'),
            'scheduled_at' => $this->normalizeLocalInputToIso($this->postText('scheduled_at')),
        ], 'admin');
        $this->redirect('voice_reminder_created', '', 'voice-reminders');
    }

    public function handleVoiceReminderCancel(): void
    {
        $this->requireAdmin();
        $reminderId = isset($_GET['reminder_id']) ? (int) $_GET['reminder_id'] : 0;
        check_admin_referer('life_os_admin_voice_reminder_cancel_' . $reminderId);
        $this->taskService->cancelVoiceReminder($reminderId, get_current_user_id(), 'admin');
        $this->redirect('voice_reminder_cancelled', '', 'voice-reminders');
    }

    private function handleGroupBulk(bool $complete, string $notice): void
    {
        $this->requireAdmin();
        $groupId = isset($_GET['group_id']) ? (int) $_GET['group_id'] : 0;
        check_admin_referer('life_os_admin_group_' . ($complete ? 'complete' : 'reactivate') . '_' . $groupId);
        $this->taskService->setGroupTaskCompletion($groupId, get_current_user_id(), $complete, 'admin');
        $this->redirect($notice, '', 'groups');
    }

    private function handleRecurringStatus(string $status, string $notice): void
    {
        $this->requireAdmin();
        $ruleId = isset($_GET['rule_id']) ? (int) $_GET['rule_id'] : 0;
        check_admin_referer('life_os_admin_recurring_' . $status . '_' . $ruleId);
        $this->taskService->setRecurringTaskStatus($ruleId, get_current_user_id(), $status, 'admin');
        $this->redirect($notice, '', 'recurring');
    }

    private function parseBulkRecurringTasks(string $raw): array
    {
        $items = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = array_pad(array_map('trim', explode('|', $line, 4)), 4, '');
            $title = $parts[0];
            if ($title === '') {
                continue;
            }

            $item = ['title' => $title];
            if ($parts[1] !== '') {
                $item['first_due_at'] = $this->normalizeLocalInputToIso($parts[1]);
            }
            if ($parts[2] !== '') {
                $item['priority'] = $parts[2];
            }
            if ($parts[3] !== '') {
                $item['description'] = $parts[3];
            }

            $items[] = $item;
        }

        return $items;
    }

    private function recurringBulkSchedulePayload(): array
    {
        $payload = [];

        $frequency = $this->postText('bulk_recurring_frequency');
        if ($frequency !== '') {
            $payload['frequency'] = $frequency;
        }

        $interval = $this->postRaw('bulk_recurring_interval_count');
        if ($interval !== '') {
            $payload['interval_count'] = $interval;
        }

        $nextDueAt = $this->postText('bulk_recurring_next_due_at');
        if ($nextDueAt !== '') {
            $payload['next_due_at'] = $this->normalizeLocalInputToIso($nextDueAt);
        }

        $endAt = $this->postText('bulk_recurring_end_at');
        if ($endAt !== '') {
            $payload['end_at'] = $this->normalizeLocalInputToIso($endAt);
        }

        $seenAtHours = $this->postRaw('bulk_recurring_seen_at_hours');
        if ($seenAtHours !== '') {
            $payload['seen_at_hours'] = $seenAtHours;
        }

        $decayAfterHours = $this->postRaw('bulk_recurring_decay_after_hours');
        if ($decayAfterHours !== '') {
            $payload['decay_after_hours'] = $decayAfterHours;
        }

        return $payload;
    }

    private function recurringBulkEditPayload(): array
    {
        $payload = $this->recurringBulkSchedulePayload();

        $title = $this->postText('bulk_recurring_edit_title');
        if ($title !== '') {
            $payload['title'] = $title;
        }

        $description = $this->postText('bulk_recurring_edit_description');
        if ($description !== '') {
            $payload['description'] = $description;
        }

        $status = $this->postText('bulk_recurring_edit_status');
        if (in_array($status, ['active', 'paused', 'ended'], true)) {
            $payload['status'] = $status;
        }

        $priority = $this->postText('bulk_recurring_edit_priority');
        if ($priority !== '') {
            $payload['priority'] = $priority;
        }

        $groupId = $this->postRaw('bulk_recurring_edit_group_id');
        if ($groupId !== '') {
            $payload['group_id'] = (int) $groupId;
        }

        return $payload;
    }

    private function currentTab(): string
    {
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : 'tasks';
        return in_array($tab, ['tasks', 'groups', 'recurring', 'reports', 'voice-reminders'], true) ? $tab : 'tasks';
    }

    private function renderTabs(string $active): void
    {
        $tabs = [
            'tasks' => 'Tasks',
            'groups' => 'Groups',
            'recurring' => 'Recurring Tasks',
            'reports' => 'Reports',
            'voice-reminders' => 'Voice Reminders',
        ];
        echo '<nav class="nav-tab-wrapper" style="margin-bottom:1rem">';
        foreach ($tabs as $key => $label) {
            $class = $active === $key ? 'nav-tab nav-tab-active' : 'nav-tab';
            echo '<a class="' . esc_attr($class) . '" href="' . esc_url(add_query_arg(['page' => 'life-os-tasks', 'tab' => $key], admin_url('admin.php'))) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    private function renderNotice(): void
    {
        $notice = isset($_GET['life_os_notice']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_notice'])) : '';
        if ($notice === '') {
            return;
        }

        $message = match ($notice) {
            'task_created' => 'Task created.',
            'task_updated' => 'Task updated.',
            'task_completed' => 'Task completed.',
            'task_reactivated' => 'Task reactivated and its decay period was reset.',
            'task_cancelled' => 'Task cancelled.',
            'task_deleted' => 'Task deleted.',
            'tasks_bulk_updated' => isset($_GET['life_os_message']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_message'])) : 'Bulk task update complete.',
            'group_created' => 'Task group created.',
            'group_updated' => 'Task group updated.',
            'group_completed' => 'Group tasks checked.',
            'group_reactivated' => 'Group tasks unchecked/reactivated.',
            'recurring_created' => 'Recurring task rule created.',
            'recurring_bulk_created' => isset($_GET['life_os_message']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_message'])) : 'Recurring task rules created.',
            'recurring_bulk_updated' => isset($_GET['life_os_message']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_message'])) : 'Recurring task rules updated.',
            'recurring_paused' => 'Recurring task rule paused.',
            'recurring_resumed' => 'Recurring task rule resumed.',
            'recurring_deleted' => 'Recurring task rule deleted.',
            'recurring_cleared' => isset($_GET['life_os_message']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_message'])) : 'Recurring task rules cleared.',
            'recurring_processed' => isset($_GET['life_os_message']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_message'])) : 'Recurring tasks processed.',
            'voice_reminder_created' => 'Voice reminder scheduled.',
            'voice_reminder_cancelled' => 'Voice reminder cancelled.',
            'task_error' => isset($_GET['life_os_message']) ? sanitize_text_field(wp_unslash((string) $_GET['life_os_message'])) : 'Something went wrong.',
            default => '',
        };

        if ($message === '') {
            return;
        }

        $class = $notice === 'task_error' ? 'notice notice-error' : 'notice notice-success';
        echo '<div class="' . esc_attr($class) . '"><p>' . esc_html($message) . '</p></div>';
    }

    private function completeTaskForm(array $task): string
    {
        if (! $this->taskService->isTaskVisible($task) || ! $this->taskService->isTaskIncomplete($task)) {
            return '&mdash;';
        }

        $taskId = (int) $task['id'];
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $html .= wp_nonce_field('life_os_admin_task_complete_' . $taskId, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="life_os_admin_task_complete" />';
        $html .= '<input type="hidden" name="task_id" value="' . esc_attr((string) $taskId) . '" />';
        $html .= '<input type="checkbox" onchange="this.form.submit();" aria-label="Complete task" />';
        $html .= '</form>';

        return $html;
    }

    private function taskActionLinks(array $task): string
    {
        $taskId = (int) $task['id'];
        $links = [];
        $links[] = '<a class="button button-small" href="' . esc_url(add_query_arg(['page' => 'life-os-tasks', 'tab' => 'tasks', 'edit_task' => $taskId], admin_url('admin.php'))) . '">Edit</a>';
        if ((string) ($task['status'] ?? '') !== 'cancelled' && $this->taskService->isTaskVisible($task)) {
            $links[] = '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_task_cancel&task_id=' . $taskId), 'life_os_admin_task_cancel_' . $taskId)) . '">Cancel</a>';
        }
        if ((string) ($task['status'] ?? '') === 'cancelled' || ! $this->taskService->isTaskVisible($task) || $this->taskService->isTaskComplete($task)) {
            $links[] = '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_task_reactivate&task_id=' . $taskId), 'life_os_admin_task_reactivate_' . $taskId)) . '">Reactivate</a>';
        }
        $links[] = '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_task_delete&task_id=' . $taskId), 'life_os_admin_task_delete_' . $taskId)) . '" onclick="return confirm(\'Delete this task?\');">Delete</a>';

        return implode(' ', $links);
    }

    private function taskStatusLabel(array $task): string
    {
        if ((string) ($task['status'] ?? '') === 'cancelled') {
            return 'Cancelled';
        }

        return ucfirst($this->taskService->taskCompletionStatus($task)) . ' / ' . ucfirst($this->taskService->taskVisibilityStatus($task));
    }

    private function recurringActionLinks(array $rule): string
    {
        $ruleId = (int) $rule['id'];
        $links = [];
        if ((string) $rule['status'] === 'active') {
            $links[] = '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_recurring_pause&rule_id=' . $ruleId), 'life_os_admin_recurring_paused_' . $ruleId)) . '">Pause</a>';
        } else {
            $links[] = '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_recurring_resume&rule_id=' . $ruleId), 'life_os_admin_recurring_active_' . $ruleId)) . '">Resume</a>';
        }
        $links[] = '<a class="button button-small" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=life_os_admin_recurring_delete&rule_id=' . $ruleId), 'life_os_admin_recurring_delete_' . $ruleId)) . '">Delete</a>';

        return implode(' ', $links);
    }

    private function editingTask(int $userId): ?array
    {
        $taskId = isset($_GET['edit_task']) ? (int) $_GET['edit_task'] : 0;
        if ($taskId <= 0) {
            return null;
        }
        $task = $this->taskService->getTask($taskId);
        return $task && (int) $task['wp_user_id'] === $userId ? $task : null;
    }

    private function editingGroup(int $userId): ?array
    {
        $groupId = isset($_GET['edit_group']) ? (int) $_GET['edit_group'] : 0;
        if ($groupId <= 0) {
            return null;
        }
        $group = $this->taskService->getTaskGroup($groupId);
        return $group && (int) $group['wp_user_id'] === $userId ? $group : null;
    }

    private function textRow(string $name, string $label, bool $required = false, string $value = ''): void
    {
        echo '<tr><th scope="row"><label for="life_os_' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td><input class="regular-text" type="text" id="life_os_' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" ' . ($required ? 'required' : '') . ' /></td></tr>';
    }

    private function textareaRow(string $name, string $label, string $value = ''): void
    {
        echo '<tr><th scope="row"><label for="life_os_' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td><textarea class="large-text" rows="3" id="life_os_' . esc_attr($name) . '" name="' . esc_attr($name) . '">' . esc_textarea($value) . '</textarea></td></tr>';
    }

    private function priorityRow(string $name, string $selected = 'normal'): void
    {
        echo '<tr><th scope="row"><label for="life_os_' . esc_attr($name) . '">Priority</label></th><td><select id="life_os_' . esc_attr($name) . '" name="' . esc_attr($name) . '">';
        foreach (['low', 'normal', 'high', 'urgent', 'critical'] as $value) {
            echo '<option value="' . esc_attr($value) . '" ' . selected($selected, $value, false) . '>' . esc_html(ucfirst($value)) . '</option>';
        }
        echo '</select></td></tr>';
    }

    private function groupRow(array $groups, int $selected = 0): void
    {
        echo '<tr><th scope="row"><label for="life_os_group_id">Group</label></th><td><select id="life_os_group_id" name="group_id"><option value="0">Ungrouped / default</option>';
        foreach ($groups as $group) {
            echo '<option value="' . esc_attr((string) $group['id']) . '" ' . selected($selected, (int) $group['id'], false) . '>' . esc_html((string) $group['name']) . '</option>';
        }
        echo '</select></td></tr>';
    }

    private function frequencyRow(): void
    {
        echo '<tr><th scope="row"><label for="life_os_frequency">Frequency</label></th><td><select id="life_os_frequency" name="frequency"><option value="hourly">Hourly</option><option value="daily" selected>Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></td></tr>';
    }

    private function weekdayRow(): void
    {
        echo '<tr><th scope="row">Weekdays</th><td><fieldset><legend class="screen-reader-text">Weekdays</legend>';
        foreach (['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'] as $value => $label) {
            echo '<label style="margin-right:12px"><input type="checkbox" name="weekdays[]" value="' . esc_attr($value) . '" /> ' . esc_html($label) . '</label>';
        }
        echo '<p class="description">Leave blank to use the normal frequency. Select days to generate only on those Eastern-time weekdays.</p></fieldset></td></tr>';
    }

    private function datetimeRow(string $name, string $label, string $value = ''): void
    {
        echo '<tr><th scope="row"><label for="life_os_' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td><input type="datetime-local" id="life_os_' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" /></td></tr>';
    }

    private function numberRow(string $name, string $label, string $value, string $description, string $min = '0'): void
    {
        echo '<tr><th scope="row"><label for="life_os_' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td><input type="number" min="' . esc_attr($min) . '" id="life_os_' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" /> <p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private function decimalRow(string $name, string $label, string $value, string $description): void
    {
        echo '<tr><th scope="row"><label for="life_os_' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td><input type="number" min="0" step="0.01" id="life_os_' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" /> <p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private function formatDate(string $gmtTime): string
    {
        return $gmtTime !== '' ? get_date_from_gmt($gmtTime, 'M j, Y g:i A') : 'No due date';
    }

    private function formatDecay(array $row): string
    {
        if (empty($row['due_at']) && empty($row['next_due_at'])) {
            return 'Forever';
        }
        if (! isset($row['decay_after_hours']) || $row['decay_after_hours'] === null || $row['decay_after_hours'] === '') {
            return '12 hours';
        }
        $hours = (float) $row['decay_after_hours'];
        if ($hours <= 0) {
            return 'Forever';
        }
        return $this->formatHours((string) $hours);
    }

    private function formatHours(string $hours): string
    {
        $number = (float) $hours;
        if ($number === 1.0) {
            return '1 hour';
        }
        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.') . ' hours';
    }

    private function bucketLabel(array $task): string
    {
        if ((string) ($task['group_type'] ?? '') !== 'non_recurring') {
            return '';
        }
        if (empty($task['due_at'])) {
            return 'No due date';
        }
        $due = strtotime((string) $task['due_at'] . ' UTC');
        if ($due === false) {
            return '';
        }
        $startToday = strtotime(gmdate('Y-m-d 00:00:00'));
        if ($due < $startToday + DAY_IN_SECONDS) {
            return 'Today';
        }
        if ($due < $startToday + 2 * DAY_IN_SECONDS) {
            return 'Tomorrow';
        }
        if ($due < $startToday + 7 * DAY_IN_SECONDS) {
            return 'Later this week';
        }
        if ($due < $startToday + 31 * DAY_IN_SECONDS) {
            return 'Later this month';
        }
        if ($due < $startToday + 92 * DAY_IN_SECONDS) {
            return 'Later this quarter';
        }
        return 'Later this year';
    }

    private function decodeMetadata(mixed $metadata): array
    {
        $decoded = is_string($metadata) && $metadata !== '' ? json_decode($metadata, true) : [];
        return is_array($decoded) ? $decoded : [];
    }

    private function recurringRulesSummary(array $metadata): string
    {
        $parts = [];
        if (! empty($metadata['weekdays']) && is_array($metadata['weekdays'])) {
            $parts[] = 'Days: ' . implode(', ', array_map('ucfirst', (array) $metadata['weekdays']));
        }
        if (! empty($metadata['skip_dates']) && is_array($metadata['skip_dates'])) {
            $parts[] = 'Skips: ' . count($metadata['skip_dates']);
        }
        if (! empty($metadata['date_overrides']) && is_array($metadata['date_overrides'])) {
            $parts[] = 'Overrides: ' . count($metadata['date_overrides']);
        }

        return $parts !== [] ? implode(' | ', $parts) : 'Standard cadence';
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

    private function utcToLocalInput(string $gmtTime): string
    {
        if ($gmtTime === '') {
            return '';
        }
        $timestamp = strtotime($gmtTime . ' UTC');
        if ($timestamp === false) {
            return '';
        }
        return wp_date('Y-m-d\TH:i', $timestamp);
    }

    private function postText(string $key): string
    {
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash((string) $_POST[$key])) : '';
    }

    private function postTextarea(string $key): string
    {
        return isset($_POST[$key]) ? sanitize_textarea_field(wp_unslash((string) $_POST[$key])) : '';
    }

    private function postRaw(string $key): string
    {
        return isset($_POST[$key]) ? trim((string) wp_unslash($_POST[$key])) : '';
    }

    private function requireAdmin(): void
    {
        if (! $this->canManage()) {
            wp_die('You do not have permission to manage LIFE OS tasks.', 403);
        }
    }

    private function canManage(): bool
    {
        return current_user_can('manage_life_os') || current_user_can('manage_options');
    }

    private function redirect(string $notice, string $message = '', string $tab = 'tasks'): never
    {
        $args = [
            'page' => 'life-os-tasks',
            'tab' => $tab,
            'life_os_notice' => $notice,
        ];

        if ($message !== '') {
            $args['life_os_message'] = $message;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }
}
