import { ButtonHTMLAttributes, forwardRef } from 'react';

export interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> {
  /** 按钮变体 */
  variant?: 'primary' | 'secondary' | 'ghost' | 'danger' | 'text';
  /** 按钮尺寸 */
  size?: 'sm' | 'md' | 'lg';
  /** 是否加载中 */
  loading?: boolean;
  /** 是否禁用 */
  disabled?: boolean;
  /** 是否全宽 */
  fullWidth?: boolean;
  /** 左侧图标 */
  leftIcon?: React.ReactNode;
  /** 右侧图标 */
  rightIcon?: React.ReactNode;
}

export const Button = forwardRef<HTMLButtonElement, ButtonProps>(
  (
    {
      children,
      variant = 'primary',
      size = 'md',
      loading = false,
      disabled = false,
      fullWidth = false,
      leftIcon,
      rightIcon,
      className = '',
      style,
      ...props
    },
    ref
  ) => {
    const baseClasses = 'mrf-btn';
    const variantClasses = {
      primary: 'mrf-btn--primary',
      secondary: 'mrf-btn--secondary',
      ghost: 'mrf-btn--ghost',
      danger: 'mrf-btn--danger',
      text: 'mrf-btn--text',
    };
    const sizeClasses = {
      sm: 'mrf-btn--sm',
      md: '',
      lg: 'mrf-btn--lg',
    };
    const stateClasses = {
      loading: 'mrf-btn--loading',
      disabled: 'mrf-btn--disabled',
      fullWidth: 'mrf-btn--full-width',
    };

    const classNames = [
      baseClasses,
      variantClasses[variant],
      sizeClasses[size],
      loading && stateClasses.loading,
      disabled && stateClasses.disabled,
      fullWidth && stateClasses.fullWidth,
      className,
    ]
      .filter(Boolean)
      .join(' ');

    return (
      <button
        ref={ref}
        className={classNames}
        style={style}
        disabled={disabled || loading}
        aria-busy={loading}
        {...props}
      >
        {loading && (
          <span className="mrf-btn__spinner" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="16" height="16">
              <circle
                cx="12"
                cy="12"
                r="10"
                stroke="currentColor"
                strokeWidth="3"
                fill="none"
                strokeDasharray="31.4 31.4"
                strokeLinecap="round"
              >
                <animateTransform
                  attributeName="transform"
                  type="rotate"
                  from="0 12 12"
                  to="360 12 12"
                  dur="1s"
                  repeatCount="indefinite"
                />
              </circle>
            </svg>
          </span>
        )}
        {!loading && leftIcon && <span className="mrf-btn__icon mrf-btn__icon--left">{leftIcon}</span>}
        <span className="mrf-btn__content">{children}</span>
        {!loading && rightIcon && <span className="mrf-btn__icon mrf-btn__icon--right">{rightIcon}</span>}
      </button>
    );
  }
);

Button.displayName = 'Button';

export default Button;