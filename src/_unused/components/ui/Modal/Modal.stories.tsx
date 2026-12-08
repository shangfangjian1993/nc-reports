import type { Meta, StoryObj } from '@storybook/react';
import { Modal, ConfirmModal } from './Modal';
import { Button } from '../Button/Button';
import { useState } from 'react';
import './Modal.css';
import '../Button/Button.css';

const meta: Meta<typeof Modal> = {
  title: 'UI/Modal',
  component: Modal,
  parameters: {
    layout: 'centered',
  },
  tags: ['autodocs'],
  argTypes: {
    open: { control: 'boolean' },
    size: { control: 'select', options: ['sm', 'md', 'lg', 'xl', 'full'] },
    showCloseButton: { control: 'boolean' },
    closeOnOverlayClick: { control: 'boolean' },
    closeOnEscape: { control: 'boolean' },
  },
};

export default meta;
type Story = StoryObj<typeof Modal>;

const ModalDemo = ({ size = 'md', ...props }: typeof Modal) => {
  const [open, setOpen] = useState(false);
  return (
    <>
      <Button onClick={() => setOpen(true)}>打开弹窗</Button>
      <Modal
        open={open}
        onClose={() => setOpen(false)}
        size={size}
        title="弹窗标题"
        description="这是弹窗的描述信息，可以在这里放置详细说明。"
        footer={
          <>
            <Button variant="ghost" onClick={() => setOpen(false)}>取消</Button>
            <Button onClick={() => setOpen(false)}>确认</Button>
          </>
        }
        {...props}
      >
        <p>这是弹窗的内容区域。可以放置表单、表格、文本等任意内容。</p>
        <p style={{ marginTop: '16px', color: 'var(--mrf-muted)' }}>
          弹窗尺寸: <strong>{size}</strong>
        </p>
      </Modal>
    </>
  );

const ModalWithSize = (props: typeof Modal) => <ModalDemo {...props} />;

export const Default: Story = {
  render: () => <ModalDemo />,
};

export const Small: Story = {
  render: () => <ModalDemo size="sm" />,
};

export const Large: Story = {
  render: () => <ModalDemo size="lg" />,
};

export const ExtraLarge: Story = {
  render: () => <ModalDemo size="xl" />,
};

export const Fullscreen: Story = {
  render: () => <ModalDemo size="full" />,
};

export const WithForm: Story = {
  render: () => (
    <ModalDemo
      size="md"
      title="用户信息编辑"
      footer={
        <>
          <Button variant="ghost" onClick={() => {}}>取消</Button>
          <Button onClick={() => {}}>保存</Button>
        </>
      }
    >
      <div style={{ display: 'flex', flexDirection: 'column', gap: '16px' }}>
        <label style={{ display: 'flex', flexDirection: 'column', gap: '4px' }}>
          <span style={{ fontSize: '12px', color: 'var(--mrf-muted)' }}>用户名</span>
          <input type="text" placeholder="请输入用户名" style={{ padding: '8px 12px', border: '1px solid var(--mrf-line)', borderRadius: '4px' }} />
        </label>
        <label style={{ display: 'flex', flexDirection: 'column', gap: '4px' }}>
          <span style={{ fontSize: '12px', color: 'var(--mrf-muted)' }}>邮箱</span>
          <input type="email" placeholder="请输入邮箱" style={{ padding: '8px 12px', border: '1px solid var(--mrf-line)', borderRadius: '4px' }} />
        </label>
      </div>
    </ModalDemo>
  ),
};

export const ConfirmDialog: Story = {
  render: () => {
    const [open, setOpen] = useState(false);
    return (
      <>
        <Button variant="danger" onClick={() => setOpen(true)}>删除操作</Button>
        <ConfirmModal
          open={open}
          onClose={() => setOpen(false)}
          onConfirm={() => { setOpen(false); alert('已确认删除'); }}
          title="确认删除"
          message="确定要删除此项目吗？此操作不可恢复。"
          confirmText="删除"
          cancelText="取消"
          variant="danger"
        />
      </>
    );
  },
};

export const ConfirmWarning: Story = {
  render: () => {
    const [open, setOpen] = useState(false);
    return (
      <>
        <Button variant="warning" onClick={() => setOpen(true)}>警告确认</Button>
        <ConfirmModal
          open={open}
          onClose={() => setOpen(false)}
          onConfirm={() => { setOpen(false); alert('已确认'); }}
          title="重要提示"
          message="此操作将影响所有关联数据，请谨慎操作。"
          confirmText="继续"
          cancelText="取消"
          variant="warning"
        />
      </>
    );
  },
};

export const LoadingConfirm: Story = {
  render: () => {
    const [open, setOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const handleConfirm = async () => {
      setLoading(true);
      await new Promise(resolve => setTimeout(resolve, 2000));
      setLoading(false);
      setOpen(false);
      alert('操作完成');
    };
    return (
      <>
        <Button variant="primary" onClick={() => setOpen(true)}>异步确认</Button>
        <ConfirmModal
          open={open}
          onClose={() => setOpen(false)}
          onConfirm={handleConfirm}
          title="处理中"
          message="正在执行耗时操作，请稍候..."
          confirmText="执行"
          loading={loading}
        />
      </>
    );
  },
};