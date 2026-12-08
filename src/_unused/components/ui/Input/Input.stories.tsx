import type { Meta, StoryObj } from '@storybook/react';
import { Input, Textarea, Select } from './Input';
import './Input.css';

const meta: Meta<typeof Input> = {
  title: 'UI/Input',
  component: Input,
  parameters: {
    layout: 'centered',
  },
  tags: ['autodocs'],
  argTypes: {
    label: { control: 'text', description: '标签文本' },
    placeholder: { control: 'text', description: '占位符' },
    hint: { control: 'text', description: '提示文本' },
    error: { control: 'text', description: '错误信息' },
    disabled: { control: 'boolean', description: '是否禁用' },
    fullWidth: { control: 'boolean', description: '是否全宽' },
    prefix: { control: 'text', description: '前缀内容' },
    suffix: { control: 'text', description: '后缀内容' },
  },
};

export default meta;
type Story = StoryObj<typeof Input>;

export const Default: Story = {
  args: {
    label: '用户名',
    placeholder: '请输入用户名',
  },
};

export const WithHint: Story = {
  args: {
    label: '邮箱',
    placeholder: '请输入邮箱',
    hint: '我们不会将您的邮箱分享给第三方',
  },
};

export const WithError: Story = {
  args: {
    label: '手机号',
    placeholder: '请输入手机号',
    error: '手机号格式不正确',
    value: '123',
  },
};

export const Disabled: Story = {
  args: {
    label: '只读字段',
    value: '不可修改',
    disabled: true,
  },
};

export const WithPrefix: Story = {
  args: {
    label: '金额',
    placeholder: '0.00',
    prefix: '¥',
    suffix: '元',
  },
};

export const FullWidth: Story = {
  args: {
    label: '全宽输入框',
    placeholder: '全宽显示',
    fullWidth: true,
  },
  decorators: [
    (Story) => (
      <div style={{ width: '300px' }}>
        <Story />
      </div>
    ),
  ],
};

const TextareaMeta: Meta<typeof Textarea> = {
  title: 'UI/Textarea',
  component: Textarea,
  parameters: { layout: 'centered' },
  tags: ['autodocs'],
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

const SelectMeta: Meta<typeof Select> = {
  title: 'UI/Select',
  component: Select,
  parameters: { layout: 'centered' },
  tags: ['autodocs'],
  argTypes: {
    options: { control: 'object' },
    placeholder: { control: 'text' },
    searchable: { control: 'boolean' },
    multiple: { control: 'boolean' },
    clearable: { control: 'boolean' },
  },
};

export default SelectMeta;
type SelectStory = StoryObj<typeof Select>;

const defaultOptions = [
  { value: 'option1', label: '选项 1' },
  { value: 'option2', label: '选项 2' },
  { value: 'option3', label: '选项 3' },
];

export const SelectDefault: SelectStory = {
  args: {
    label: '选择选项',
    placeholder: '请选择',
    options: defaultOptions,
  },
};

export const SelectSearchable: SelectStory = {
  args: {
    label: '可搜索下拉',
    placeholder: '搜索选择...',
    options: Array.from({ length: 20 }, (_, i) => ({ value: `opt${i}`, label: `选项 ${i + 1}` })),
    searchable: true,
  },
};

export const SelectMultiple: SelectStory = {
  args: {
    label: '多选',
    placeholder: '选择多个',
    options: defaultOptions,
    multiple: true,
    clearable: true,
  },
};

export const SelectWithGroups: SelectStory = {
  args: {
    label: '分组选项',
    placeholder: '请选择',
    options: [
      { value: 'a1', label: '北京', group: '华北' },
      { value: 'a2', label: '天津', group: '华北' },
      { value: 'b1', label: '上海', group: '华东' },
      { value: 'b2', label: '江苏', group: '华东' },
    ],
  },
};

export const SelectWithError: SelectStory = {
  args: {
    label: '必选项',
    placeholder: '请选择',
    options: defaultOptions,
    error: '请至少选择一项',
  },
};