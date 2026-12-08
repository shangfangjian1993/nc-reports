import type { Meta, StoryObj } from '@storybook/react';
import { Select, Input, Textarea } from './Input';
import { useState } from 'react';
import './Input.css';

const meta: Meta<typeof Select> = {
  title: 'UI/Select',
  component: Select,
  parameters: {
    layout: 'centered',
  },
  tags: ['autodocs'],
  decorators: [
    (Story) => (
      <div style={{ width: '320px' }}>
        <Story />
      </div>
    ),
  ],
};

export default meta;
type Story = StoryObj<typeof Select>;

const defaultOptions = [
  { value: 'option1', label: '选项 1' },
  { value: 'option2', label: '选项 2' },
  { value: 'option3', label: '选项 3' },
];

export const Default: Story = {
  args: {
    label: '选择选项',
    placeholder: '请选择',
    options: defaultOptions,
  },
};

export const WithHint: Story = {
  args: {
    label: '部门',
    placeholder: '请选择部门',
    hint: '选择您所属的部门',
    options: [
      { value: 'dept1', label: '技术部' },
      { value: 'dept2', label: '产品部' },
      { value: 'dept3', label: '运营部' },
      { value: 'dept4', label: '市场部' },
    ],
  },
};

export const WithError: Story = {
  args: {
    label: '必选项',
    placeholder: '请选择',
    options: defaultOptions,
    error: '请至少选择一项',
  },
};

export const Searchable: Story = {
  args: {
    label: '可搜索下拉',
    placeholder: '搜索选择...',
    options: Array.from({ length: 20 }, (_, i) => ({ value: `opt${i}`, label: `选项 ${i + 1}` })),
    searchable: true,
  },
};

export const Multiple: Story = {
  args: {
    label: '多选',
    placeholder: '选择多个',
    options: [
      { value: 'tag1', label: '标签 1' },
      { value: 'tag2', label: '标签 2' },
      { value: 'tag3', label: '标签 3' },
      { value: 'tag4', label: '标签 4' },
      { value: 'tag5', label: '标签 5' },
    ],
    multiple: true,
    clearable: true,
  },
};

export const WithGroups: Story = {
  args: {
    label: '分组选项',
    placeholder: '请选择',
    options: [
      { value: 'a1', label: '北京', group: '华北' },
      { value: 'a2', label: '天津', group: '华北' },
      { value: 'b1', label: '上海', group: '华东' },
      { value: 'b2', label: '江苏', group: '华东' },
      { value: 'c1', label: '广州', group: '华南' },
      { value: 'c2', label: '深圳', group: '华南' },
    ],
  },
};

export const Disabled: Story = {
  args: {
    label: '禁用状态',
    placeholder: '不可选择',
    options: defaultOptions,
    disabled: true,
  },
};

export const Clearable: Story = {
  args: {
    label: '可清除',
    placeholder: '选择后可清除',
    options: defaultOptions,
    clearable: true,
  },
};

const InputMeta: Meta<typeof Input> = {
  title: 'UI/Input',
  component: Input,
  parameters: { layout: 'centered' },
  tags: ['autodocs'],
  decorators: [
    (Story) => (
      <div style={{ width: '320px' }}>
        <Story />
      </div>
    ),
  ],
};

export default InputMeta;
type InputStory = StoryObj<typeof Input>;

export const InputDefault: InputStory = {
  args: {
    label: '用户名',
    placeholder: '请输入用户名',
  },
};

export const InputWithHint: InputStory = {
  args: {
    label: '邮箱',
    placeholder: '请输入邮箱',
    hint: '我们不会将您的邮箱分享给第三方',
  },
};

export const InputWithError: InputStory = {
  args: {
    label: '手机号',
    placeholder: '请输入手机号',
    error: '手机号格式不正确',
    value: '123',
  },
};

export const InputDisabled: InputStory = {
  args: {
    label: '只读字段',
    value: '不可修改',
    disabled: true,
  },
};

export const InputWithPrefix: InputStory = {
  args: {
    label: '金额',
    placeholder: '0.00',
    prefix: '¥',
    suffix: '元',
  },
};

const TextareaMeta: Meta<typeof Textarea> = {
  title: 'UI/Textarea',
  component: Textarea,
  parameters: { layout: 'centered' },
  tags: ['autodocs'],
  decorators: [
    (Story) => (
      <div style={{ width: '400px' }}>
        <Story />
      </div>
    ),
  ],
};

export default TextareaMeta;
type TextareaStory = StoryObj<typeof Textarea>;

export const TextareaDefault: TextareaStory = {
  args: {
    label: '备注',
    placeholder: '请输入备注信息',
    rows: 4,
  },
};

export const TextareaWithHint: TextareaStory = {
  args: {
    label: '详细描述',
    placeholder: '请详细描述...',
    hint: '最多 500 字',
    rows: 5,
  },
};

export const TextareaWithError: TextareaStory = {
  args: {
    label: '反馈内容',
    placeholder: '请输入反馈...',
    error: '内容不能为空',
    rows: 4,
  },
};

export const TextareaDisabled: TextareaStory = {
  args: {
    label: '只读内容',
    value: '这是一段只读的文本内容，用户无法修改。',
    disabled: true,
    rows: 3,
  },
};