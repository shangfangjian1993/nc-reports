import type { Meta, StoryObj } from '@storybook/react';
import { Table, ActionTable } from './Table';
import { Button } from '../Button/Button';
import './Table.css';
import '../Button/Button.css';

const meta: Meta<typeof Table> = {
  title: 'UI/Table',
  component: Table,
  parameters: {
    layout: 'centered',
  },
  tags: ['autodocs'],
  argTypes: {
    striped: { control: 'boolean' },
    hoverable: { control: 'boolean' },
    bordered: { control: 'boolean' },
    compact: { control: 'boolean' },
    stickyHeader: { control: 'boolean' },
    loading: { control: 'boolean' },
  },
};

export default meta;
type Story = StoryObj<typeof Table>;

interface User {
  id: number;
  name: string;
  email: string;
  role: string;
  status: 'active' | 'inactive' | 'pending';
  createdAt: string;
}

const columns = [
  { key: 'id', header: 'ID', width: '60px', align: 'center' as const },
  { key: 'name', header: '姓名', minWidth: '120px' },
  { key: 'email', header: '邮箱', minWidth: '200px' },
  { key: 'role', header: '角色', width: '100px', align: 'center' as const },
  {
    key: 'status',
    header: '状态',
    width: '100px',
    align: 'center' as const,
    render: (value: string) => (
      <span className={`mrf-tag mrf-tag--${value === 'active' ? 'success' : value === 'inactive' ? 'muted' : 'warning'}`}>
        {value === 'active' ? '活跃' : value === 'inactive' ? '禁用' : '待审核'}
      </span>
    ),
  },
  {
    key: 'createdAt',
    header: '创建时间',
    width: '160px',
    align: 'center' as const,
  },
];

const mockData: User[] = Array.from({ length: 10 }, (_, i) => ({
  id: i + 1,
  name: `用户 ${i + 1}`,
  email: `user${i + 1}@example.com`,
  role: i % 3 === 0 ? '管理员' : i % 3 === 1 ? '编辑' : '查看者',
  status: i % 3 === 0 ? 'active' : i % 3 === 1 ? 'inactive' : 'pending',
  createdAt: `2024-01-${String(i + 1).padStart(2, '0')}`,
}));

export default {
  title: 'UI/Table',
  component: Table,
  parameters: {
    layout: 'centered',
  },
  tags: ['autodocs'],
  decorators: [
    (Story) => (
      <div style={{ width: '800px' }}>
        <Story />
      </div>
    ),
  ],
};

const DefaultStory: StoryObj<typeof Table> = {
  args: {
    columns,
    data: mockData,
    keyExtractor: (row) => String(row.id),
    striped: true,
    hoverable: true,
    bordered: true,
  },
};

export const Default = DefaultStory;

export const Compact: Story = {
  args: {
    ...DefaultStory.args,
    compact: true,
  },
};

export const Striped: Story = {
  args: {
    ...DefaultStory.args,
    striped: true,
    hoverable: false,
  },
};

export const WithSorting: Story = {
  args: {
    ...DefaultStory.args,
    sortKey: 'name',
    sortDirection: 'asc',
    onSort: (key, direction) => {
      console.log('Sort:', key, direction);
    },
  },
};

export const WithRowClick: Story = {
  args: {
    ...DefaultStory.args,
    onRowClick: (row) => {
      alert(`点击了: ${row.name}`);
    },
  },
};

export const Loading: Story = {
  args: {
    ...DefaultStory.args,
    loading: true,
  },
};

export const Empty: Story = {
  args: {
    ...DefaultStory.args,
    data: [],
    emptyMessage: '没有找到任何用户',
  },
};

export const CustomRowClass: Story = {
  args: {
    ...DefaultStory.args,
    rowClassName: (row) => row.status === 'inactive' ? 'mrf-table__row--inactive' : '',
  },
};

// Action Table Stories
const actions = [
  {
    label: '编辑',
    onClick: (row: User) => alert(`编辑: ${row.name}`),
    variant: 'ghost' as const,
    icon: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7" /><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5a2.121 2.121 0 0 1 3 3z" /></svg>,
  },
  {
    label: '删除',
    onClick: (row: User) => alert(`删除: ${row.name}`),
    variant: 'danger' as const,
    icon: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>,
  },
];

const actionColumns = [
  { key: 'id', header: 'ID', width: '60px', align: 'center' as const },
  { key: 'name', header: '姓名', minWidth: '120px' },
  { key: 'email', header: '邮箱', minWidth: '200px' },
  { key: 'role', header: '角色', width: '100px', align: 'center' as const },
];

export const ActionTable: Story = {
  render: () => (
    <div style={{ width: '800px' }}>
      <ActionTable<User>
        columns={actionColumns}
        data={mockData}
        keyExtractor={(row) => String(row.id)}
        actions={actions}
        actionColumnHeader="操作"
        striped={true}
        hoverable={true}
        bordered={true}
      />
    </div>
  ),
};

export const ActionTableCompact: Story = {
  render: () => (
    <div style={{ width: '800px' }}>
      <ActionTable<User>
        columns={actionColumns}
        data={mockData}
        keyExtractor={(row) => String(row.id)}
        actions={actions}
        actionColumnHeader="操作"
        compact={true}
      />
    </div>
  ),
};

export const CustomRender: Story = {
  args: {
    columns: [
      { key: 'name', header: '产品', minWidth: '150px' },
      {
        key: 'price',
        header: '价格',
        width: '100px',
        align: 'right' as const,
        render: (value: number) => `¥${value.toLocaleString()}`,
      },
      {
        key: 'stock',
        header: '库存',
        width: '100px',
        align: 'center' as const,
        render: (value: number) => (
          <span className={value > 100 ? 'text-success' : value > 10 ? 'text-warning' : 'text-danger'}>
            {value}
          </span>
        ),
      },
      {
        key: 'tags',
        header: '标签',
        minWidth: '150px',
        render: (value: string[]) => (
          <span style={{ display: 'flex', gap: '4px', flexWrap: 'wrap' }}>
            {value.map((tag) => (
              <span key={tag} style={{
                padding: '2px 8px',
                borderRadius: '12px',
                background: 'var(--mrf-primary-soft)',
                color: 'var(--mrf-primary)',
                fontSize: '11px',
              }}>
                {tag}
              </span>
            ))}
          </span>
        ),
      },
    ],
    data: [
      { name: 'iPhone 15 Pro', price: 7999, stock: 150, tags: ['热门', '新品'] },
      { name: 'MacBook Pro 14', price: 14999, stock: 23, tags: ['专业'] },
      { name: 'AirPods Pro 2', price: 1899, stock: 0, tags: ['热门', '促销'] },
      { name: 'iPad Air', price: 4399, stock: 89, tags: [] },
    ],
    keyExtractor: (row, i) => String(i),
    striped: true,
    hoverable: true,
    bordered: true,
  },
};

export default {
  title: 'UI/Table',
  component: Table,
  parameters: {
    layout: 'centered',
  },
  tags: ['autodocs'],
  decorators: [
    (Story) => (
      <div style={{ width: '800px' }}>
        <Story />
      </div>
    ),
  ],
};