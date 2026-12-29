<?php

declare(strict_types=1);

namespace LifeOS\Admin;

final class TableSorter
{
    public function boot(): void
    {
        add_action('admin_footer', [$this, 'printAssets']);
    }

    public function printAssets(): void
    {
        if (! $this->isLifeOsAdminScreen()) {
            return;
        }

        echo <<<'HTML'
<style>
.life-os-sortable-table th[data-life-os-sortable]{cursor:pointer;user-select:none}
.life-os-sortable-table th[data-life-os-sortable]:hover{color:#135e96}
.life-os-sortable-table th[data-life-os-sortable]:focus{outline:2px solid #2271b1;outline-offset:-2px}
.life-os-sort-indicator{display:inline-block;margin-left:6px;color:#2271b1;font-size:11px;font-weight:700}
</style>
<script>
(() => {
  const interactiveSelector = 'a,button,input,select,textarea,label,.button';
  const tables = document.querySelectorAll('.wrap table.widefat:not(.form-table):not(.life-os-admin-sort-disabled)');

  const cellText = (cell) => {
    if (!cell) {
      return '';
    }

    const control = cell.querySelector('input, select, textarea');
    let controlText = '';
    if (control) {
      if (control.type === 'checkbox' || control.type === 'radio') {
        controlText = control.checked ? '1' : '0';
      } else {
        controlText = control.value || '';
      }
    }

    const clone = cell.cloneNode(true);
    clone.querySelectorAll('script,style,.screen-reader-text').forEach((node) => node.remove());
    return `${controlText} ${clone.textContent || ''}`.replace(/\s+/g, ' ').trim();
  };

  const dateValue = (value) => {
    const dateish = /\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)\b|\d{4}-\d{2}-\d{2}|\d{1,2}:\d{2}/i.test(value);
    if (!dateish || /no due date|n\/a/i.test(value)) {
      return Number.NaN;
    }

    return Date.parse(value);
  };

  const numberValue = (value) => {
    const match = value.replace(/,/g, '').match(/-?\$?\d+(?:\.\d+)?%?/);
    if (!match) {
      return Number.NaN;
    }

    return Number(match[0].replace(/[$%]/g, ''));
  };

  const compareValues = (left, right) => {
    const leftDate = dateValue(left);
    const rightDate = dateValue(right);
    if (!Number.isNaN(leftDate) && !Number.isNaN(rightDate)) {
      return leftDate - rightDate;
    }

    const leftNumber = numberValue(left);
    const rightNumber = numberValue(right);
    if (!Number.isNaN(leftNumber) && !Number.isNaN(rightNumber)) {
      return leftNumber - rightNumber;
    }

    return left.localeCompare(right, undefined, {
      numeric: true,
      sensitivity: 'base'
    });
  };

  const sortTable = (table, columnIndex) => {
    const tbody = table.tBodies[0];
    if (!tbody) {
      return;
    }

    const headers = Array.from(table.tHead.rows[0].cells);
    const currentColumn = Number(table.dataset.lifeOsSortColumn || -1);
    const currentDirection = table.dataset.lifeOsSortDirection || 'desc';
    const direction = currentColumn === columnIndex && currentDirection === 'asc' ? 'desc' : 'asc';
    const multiplier = direction === 'asc' ? 1 : -1;
    const rows = Array.from(tbody.rows);

    rows
      .map((row, index) => ({
        row,
        index,
        value: cellText(row.cells[columnIndex])
      }))
      .sort((a, b) => {
        const compared = compareValues(a.value, b.value);
        return compared === 0 ? a.index - b.index : compared * multiplier;
      })
      .forEach(({row}) => tbody.appendChild(row));

    table.dataset.lifeOsSortColumn = String(columnIndex);
    table.dataset.lifeOsSortDirection = direction;

    headers.forEach((header, index) => {
      const active = index === columnIndex;
      header.setAttribute('aria-sort', active ? (direction === 'asc' ? 'ascending' : 'descending') : 'none');
      header.classList.toggle('is-life-os-sorted', active);
      header.classList.toggle('is-life-os-sort-asc', active && direction === 'asc');
      header.classList.toggle('is-life-os-sort-desc', active && direction === 'desc');
      const indicator = header.querySelector('.life-os-sort-indicator');
      if (indicator) {
        indicator.textContent = active ? (direction === 'asc' ? '^' : 'v') : '';
      }
    });
  };

  tables.forEach((table) => {
    if (!table.tHead || !table.tHead.rows.length || !table.tBodies.length || table.tBodies[0].rows.length < 2) {
      return;
    }

    table.classList.add('life-os-sortable-table');
    Array.from(table.tHead.rows[0].cells).forEach((header, index) => {
      header.dataset.lifeOsSortable = '1';
      header.tabIndex = 0;
      header.setAttribute('aria-sort', 'none');
      header.title = 'Sort by ' + cellText(header);

      const indicator = document.createElement('span');
      indicator.className = 'life-os-sort-indicator';
      indicator.setAttribute('aria-hidden', 'true');
      header.appendChild(indicator);

      header.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target && target.closest(interactiveSelector)) {
          return;
        }
        sortTable(table, index);
      });

      header.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' && event.key !== ' ') {
          return;
        }
        event.preventDefault();
        sortTable(table, index);
      });
    });
  });
})();
</script>
HTML;
    }

    private function isLifeOsAdminScreen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && str_contains((string) $screen->id, 'life-os')) {
            return true;
        }

        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';

        return str_starts_with($page, 'life-os');
    }
}
