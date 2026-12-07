import React from 'react';
import { TableHTMLAttributes, forwardRef, useMemo } from 'react';

export interface Column<T> {
  key: string;
  header: string;
  width?: string;
  minWidth?: string;
  align?: 'left' | 'center' | 'right';
  render?: (value: unknown, row: T, index: number) => React.ReactNode;
  sortable?: boolean;
}

export interface TableProps<T, C extends Column<unknown> = Column<unknown>> extends TableHTMLAttributes<HTMLTableElement> {
  columns: C[];
  data: T[];
  keyExtractor: (row: T, index: number) => string;
  rowClassName?: (row: T, index: number) => string;
  onRowClick?: (row: T, index: number) => void;
  striped?: boolean;
  hoverable?: boolean;
  bordered?: boolean;
  compact?: boolean;
  stickyHeader?: boolean;
  emptyMessage?: string;
  loading?: boolean;
  onSort?: (key: string, direction: 'asc' | 'desc') => void;
  sortKey?: string;
  sortDirection?: 'asc' | 'desc';
}

export interface TableAction<T> {
  label: string;
  onClick: (row: T, index: number) => void;
  variant?: 'primary' | 'secondary' | 'ghost' | 'danger' | 'text';
  icon?: React.ReactNode;
  disabled?: (row: T) => boolean;
  hidden?: (row: T) => boolean;
}

export interface TableWithActionsProps<T> extends TableProps<T> {
  actions: TableAction<T>[];
  actionColumnHeader?: string;
}

function sortData<T>(data: T[], columns: Column<T>[], sortKey: string, direction: 'asc' | 'desc'): T[] {
  const column = columns.find((c) => c.key === sortKey);
  if (!column || !column.sortable) return data;

  return [...data].sort((a, b) => {
    const aVal = a[sortKey as keyof T];
    const bVal = b[sortKey as keyof T];

    if (aVal === bVal) return 0;
    if (aVal === null || aVal === undefined) return 1;
    if (bVal === null || bVal === undefined) return -1;

    const result = aVal > bVal ? 1 : -1;
    return direction === 'asc' ? result : -result;
  });
}

export const Table = forwardRef<HTMLTableElement, TableProps<unknown, Column<unknown>>>(
  (
    {
      columns,
      data,
      keyExtractor,
      rowClassName,
      onRowClick,
      striped = true,
      hoverable = true,
      bordered = true,
      compact = false,
      stickyHeader = true,
      emptyMessage = '暂无数据',
      loading = false,
      onSort,
      sortKey,
      sortDirection = 'asc',
      className = '',
      style,
      children,
      ...props
    },
    ref
  ) => {
    const sortedData = useMemo(() => {
      if (sortKey && onSort) {
        return sortData(data, columns, sortKey, sortDirection);
      }
      return data;
    }, [data, columns, sortKey, sortDirection, onSort]);

    const handleSort = (key: string) => {
      if (!onSort) return;
      const column = columns.find((c) => c.key === key);
      if (!column || !column.sortable) return;
      const newDirection = sortKey === key && sortDirection === 'asc' ? 'desc' : 'asc';
      onSort(key, newDirection);
    };

    const handleRowClick = (row: unknown, index: number) => {
      if (onRowClick) {
        onRowClick(row, index);
      }
    };

    const getCellContent = (row: unknown, column: Column<unknown>) => {
      const value = (row as Record<string, unknown>)[column.key];
      if (column.render) {
        return column.render(value, row, data.indexOf(row));
      }
      if (value === null || value === undefined) {
        return <span className="mrf-table__empty">—</span>;
      }
      return String(value);
    };

    return (
      <div className={`mrf-table-wrapper ${className}`} style={style} ref={ref}>
        <div className="mrf-table__container">
          {loading && <div className="mrf-table__loading" aria-live="polite">加载中…</div>}
          <table ref={ref} className={`mrf-table ${striped ? 'mrf-table--striped' : ''} ${hoverable ? 'mrf-table--hoverable' : ''} ${bordered ? 'mrf-table--bordered' : ''} ${compact ? 'mrf-table--compact' : ''} ${stickyHeader ? 'mrf-table--sticky-header' : ''}`} {...props}>
            <thead className="mrf-table__thead">
              <tr className="mrf-table__header-row">
                {columns.map((column) => (
                  <th
                    key={column.key}
                    className={`mrf-table__th ${column.sortable ? 'mrf-table__th--sortable' : ''} ${column.align ? `mrf-table__th--align-${column.align}` : ''}`}
                    style={{
                      width: column.width,
                      minWidth: column.minWidth,
                    } as React.CSSProperties}
                    onClick={() => column.sortable && handleSort(column.key)}
                    scope="col"
                  >
                    <div className="mrf-table__th-content">
                      <span>{column.header}</span>
                      {column.sortable && (
                        <span className="mrf-table__sort-icon" aria-hidden="true">
                          {sortKey === column.key && (
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                              {sortDirection === 'asc' ? (
                                <path d="M18 15l-6-6-6 6" />
                              ) : (
                                <path d="M6 9l6 6 6-6" />
                              )}
                            </svg>
                          )}
                        </span>
                      )}
                    </div>
                  </th>
                ))}
              </tr>
            </thead>
            <tbody className="mrf-table__tbody">
              {sortedData.length === 0 && !loading ? (
                <tr className="mrf-table__empty-row">
                  <td colSpan={columns.length} className="mrf-table__empty-cell">
                    {emptyMessage}
                  </td>
                </tr>
              ) : (
                sortedData.map((row, rowIndex) => (
                  <tr
                    key={keyExtractor(row, rowIndex)}
                    className={`mrf-table__row ${rowClassName ? rowClassName(row, rowIndex) : ''}`}
                    onClick={() => handleRowClick(row, rowIndex)}
                    style={onRowClick ? { cursor: 'pointer' } : undefined}
                  >
                    {columns.map((column) => (
                      <td
                        key={column.key}
                        className={`mrf-table__td ${column.align ? `mrf-table__td--align-${column.align}` : ''}`}
                      >
                        {getCellContent(row, column)}
                      </td>
                    ))}
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>
    );
  }
);

Table.displayName = 'Table';

export interface ActionTableProps<T> extends TableProps<T> {
  actions: TableAction<T>[];
  actionColumnHeader?: string;
}

export const ActionTable = <T,>({
  actions,
  actionColumnHeader = '操作',
  columns,
  data,
  keyExtractor,
  ...props
}: ActionTableProps<T>) => {
  const actionColumn = useMemo<Column<T>>(
    () => ({
      key: '__actions__',
      header: actionColumnHeader,
      align: 'center',
      minWidth: '120px',
      render: (_, row: T, index: number) => (
        <div className="mrf-table__actions">
          {actions
            .filter((action) => !action.hidden?.(row))
            .map((action, actionIndex) => (
              <button
                key={actionIndex}
                type="button"
                className={`mrf-btn mrf-btn--sm mrf-btn--${action.variant || 'ghost'} mrf-table__action-btn`}
                onClick={(e) => {
                  e.stopPropagation();
                  action.onClick(row, index);
                }}
                disabled={action.disabled?.(row) || false}
              >
                {action.icon && <span className="mrf-table__action-icon">{action.icon}</span>}
                <span>{action.label}</span>
              </button>
            ))}
        </div>
      ),
    }),
    [actions, actionColumnHeader]
  );

  const allColumns = useMemo(() => [...columns, actionColumn], [columns, actionColumn]);

  return React.createElement(Table, {
    ...props,
    columns: allColumns as Column<unknown>[],
    data: data,
    keyExtractor: keyExtractor as (row: unknown, index: number) => string,
  } as TableProps<unknown, Column<unknown>> & typeof props);
};

export default Table;
