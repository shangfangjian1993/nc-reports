import { HTMLAttributes, forwardRef, useEffect } from 'react';
import { createPortal } from 'react-dom';

export interface ModalProps extends HTMLAttributes<HTMLDivElement> {
  /** 是否打开 */
  open: boolean;
  /** 关闭回调 */
  onClose: () => void;
  /** 标题 */
  title?: string;
  /** 描述 */
  description?: string;
  /** 尺寸 */
  size?: 'sm' | 'md' | 'lg' | 'xl' | 'full';
  /** 是否显示关闭按钮 */
  showCloseButton?: boolean;
  /** 点击遮罩关闭 */
  closeOnOverlayClick?: boolean;
  /** 按 ESC 关闭 */
  closeOnEscape?: boolean;
  /** 底部操作区 */
  footer?: React.ReactNode;
  /** 是否销毁而非隐藏 */
  unmountOnClose?: boolean;
  /** z-index 层级 */
  zIndex?: number;
}

export const Modal = forwardRef<HTMLDivElement, ModalProps>(
  (
    {
      open,
      onClose,
      title,
      description,
      size = 'md',
      showCloseButton = true,
      closeOnOverlayClick = true,
      closeOnEscape = true,
      footer,
      unmountOnClose = false,
      zIndex = 1000,
      children,
      className = '',
      style,
      ...props
    },
    ref
  ) => {
    const modalRef = ref as React.RefObject<HTMLDivElement>;

    // Handle escape key
    useEffect(() => {
      if (!open || !closeOnEscape) return;

      const handleKeyDown = (e: KeyboardEvent) => {
        if (e.key === 'Escape') {
          onClose();
        }
      };

      document.addEventListener('keydown', handleKeyDown);
      return () => document.removeEventListener('keydown', handleKeyDown);
    }, [open, closeOnEscape, onClose]);

    // Trap focus
    useEffect(() => {
      if (!open) return;

      const modal = modalRef.current;
      if (!modal) return;

      const focusableElements = modal.querySelectorAll<HTMLElement>(
        'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
      );
      const firstElement = focusableElements[0];
      const lastElement = focusableElements[focusableElements.length - 1];

      const handleTab = (e: KeyboardEvent) => {
        if (e.key !== 'Tab') return;

        if (e.shiftKey) {
          if (document.activeElement === firstElement) {
            e.preventDefault();
            lastElement?.focus();
          }
        } else {
          if (document.activeElement === lastElement) {
            e.preventDefault();
            firstElement?.focus();
          }
        }
      };

      modal.addEventListener('keydown', handleTab);
      firstElement?.focus();

      return () => modal.removeEventListener('keydown', handleTab);
    }, [open]);

    // Prevent body scroll
    useEffect(() => {
      if (open) {
        document.body.style.overflow = 'hidden';
      }
      return () => {
        document.body.style.overflow = '';
      };
    }, [open]);

    if (!open) {
      if (unmountOnClose) return null;
      return (
        <div
          ref={ref}
          className="mrf-modal mrf-modal--hidden"
          style={{ ...style, display: 'none' }}
          {...props}
        />
      );
    }

    const modalContent = (
      <div
        ref={ref}
        className={`mrf-modal ${className}`}
        style={{ ...style, zIndex }}
        role="dialog"
        aria-modal="true"
        aria-labelledby={title ? 'mrf-modal-title' : undefined}
        aria-describedby={description ? 'mrf-modal-description' : undefined}
        {...props}
      >
        <div
          className="mrf-modal__backdrop"
          onClick={closeOnOverlayClick ? onClose : undefined}
          aria-hidden="true"
        />
        <div
          className={`mrf-modal__dialog mrf-modal--${size}`}
          role="document"
        >
          {(title || showCloseButton) && (
            <div className="mrf-modal__header">
              {title && (
                <h2 id="mrf-modal-title" className="mrf-modal__title">
                  {title}
                </h2>
              )}
              {description && (
                <p id="mrf-modal-description" className="mrf-modal__description">
                  {description}
                </p>
              )}
              {showCloseButton && (
                <button
                  type="button"
                  className="mrf-modal__close"
                  onClick={onClose}
                  aria-label="关闭"
                >
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                    <line x1="18" y1="6" x2="6" y2="18" />
                    <line x1="6" y1="6" x2="18" y2="18" />
                  </svg>
                </button>
              )}
            </div>
          )}
          <div className="mrf-modal__body">
            {children}
          </div>
          {footer && (
            <div className="mrf-modal__footer">
              {footer}
            </div>
          )}
        </div>
      </div>
    );

    if (typeof window === 'undefined') {
      return null;
    }

    return createPortal(modalContent, document.body);
  }
);

Modal.displayName = 'Modal';

export interface ConfirmModalProps {
  open: boolean;
  onClose: () => void;
  onConfirm: () => void;
  title: string;
  message: string;
  confirmText?: string;
  cancelText?: string;
  variant?: 'danger' | 'primary' | 'warning';
  loading?: boolean;
}

export const ConfirmModal = ({
  open,
  onClose,
  onConfirm,
  title,
  message,
  confirmText = '确认',
  cancelText = '取消',
  variant = 'danger',
  loading = false,
}: ConfirmModalProps) => (
  <Modal
    open={open}
    onClose={onClose}
    title={title}
    size="sm"
    footer={
      <>
        <button type="button" className="mrf-btn mrf-btn--ghost" onClick={onClose} disabled={loading}>
          {cancelText}
        </button>
        <button
          type="button"
          className={`mrf-btn mrf-btn--${variant}`}
          onClick={onConfirm}
          disabled={loading}
        >
          {loading ? '处理中…' : confirmText}
        </button>
      </>
    }
  >
    <p className="mrf-modal__message">{message}</p>
  </Modal>
);

export default Modal;