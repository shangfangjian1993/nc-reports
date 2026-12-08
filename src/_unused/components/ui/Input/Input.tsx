import { InputHTMLAttributes, TextareaHTMLAttributes, SelectHTMLAttributes, forwardRef } from 'react';

type InputBaseProps = Omit<InputHTMLAttributes<HTMLInputElement>, 'prefix' | 'suffix'>;

export interface InputProps extends InputBaseProps {
  label?: string;
  hint?: string;
  error?: string;
  prefix?: React.ReactNode;
  suffix?: React.ReactNode;
  fullWidth?: boolean;
}

export const Input = forwardRef<HTMLInputElement, InputProps>(
  ({ label, hint, error, prefix, suffix, fullWidth = false, className = '', id, ...props }, ref) => {
    const inputId = id || `mrf-input-${Math.random().toString(36).slice(2, 9)}`;
    const hintId = hint ? `${inputId}-hint` : undefined;
    const errorId = error ? `${inputId}-error` : undefined;

    return (
      <div className={`mrf-field${fullWidth ? ' mrf-field--full-width' : ''} ${error ? 'mrf-field--error' : ''} ${className}`}>
        {label && (
          <label htmlFor={inputId} className="mrf-field__label">
            {label}
          </label>
        )}
        <div className="mrf-field__control">
          {prefix && <span className="mrf-field__prefix" aria-hidden="true">{prefix}</span>}
          <input
            ref={ref}
            id={inputId}
            className="mrf-input"
            aria-describedby={`${hintId || ''} ${errorId || ''}`.trim() || undefined}
            aria-invalid={error ? 'true' : 'false'}
            {...props}
          />
          {suffix && <span className="mrf-field__suffix" aria-hidden="true">{suffix}</span>}
        </div>
        {hint && !error && <span id={hintId} className="mrf-field__hint">{hint}</span>}
        {error && <span id={errorId} className="mrf-field__error" role="alert">{error}</span>}
      </div>
    );
  }
);

Input.displayName = 'Input';

export interface TextareaProps extends TextareaHTMLAttributes<HTMLTextAreaElement> {
  label?: string;
  hint?: string;
  error?: string;
  fullWidth?: boolean;
  rows?: number;
}

export const Textarea = forwardRef<HTMLTextAreaElement, TextareaProps>(
  ({ label, hint, error, fullWidth = false, rows = 4, className = '', id, ...props }, ref) => {
    const textareaId = id || `mrf-textarea-${Math.random().toString(36).slice(2, 9)}`;
    const hintId = hint ? `${textareaId}-hint` : undefined;
    const errorId = error ? `${textareaId}-error` : undefined;

    return (
      <div className={`mrf-field${fullWidth ? ' mrf-field--full-width' : ''} ${error ? 'mrf-field--error' : ''} ${className}`}>
        {label && (
          <label htmlFor={textareaId} className="mrf-field__label">
            {label}
          </label>
        )}
        <div className="mrf-field__control">
          <textarea
            ref={ref}
            id={textareaId}
            className="mrf-textarea"
            rows={rows}
            aria-describedby={`${hintId || ''} ${errorId || ''}`.trim() || undefined}
            aria-invalid={error ? 'true' : 'false'}
            {...props}
          />
        </div>
        {hint && !error && <span id={hintId} className="mrf-field__hint">{hint}</span>}
        {error && <span id={errorId} className="mrf-field__error" role="alert">{error}</span>}
      </div>
    );
  }
);

Textarea.displayName = 'Textarea';

export interface SelectProps extends SelectHTMLAttributes<HTMLSelectElement> {
  label?: string;
  hint?: string;
  error?: string;
  fullWidth?: boolean;
  placeholder?: string;
  options: Array<{ value: string; label: string; disabled?: boolean }>;
}

export const Select = forwardRef<HTMLSelectElement, SelectProps>(
  ({ label, hint, error, fullWidth = false, placeholder, options, className = '', id, ...props }, ref) => {
    const selectId = id || `mrf-select-${Math.random().toString(36).slice(2, 9)}`;
    const hintId = hint ? `${selectId}-hint` : undefined;
    const errorId = error ? `${selectId}-error` : undefined;

    return (
      <div className={`mrf-field${fullWidth ? ' mrf-field--full-width' : ''} ${error ? 'mrf-field--error' : ''} ${className}`}>
        {label && (
          <label htmlFor={selectId} className="mrf-field__label">
            {label}
          </label>
        )}
        <div className="mrf-field__control">
          <select
            ref={ref}
            id={selectId}
            className="mrf-select"
            aria-describedby={`${hintId || ''} ${errorId || ''}`.trim() || undefined}
            aria-invalid={error ? 'true' : 'false'}
            {...props}
          >
            {placeholder && (
              <option value="" disabled>
                {placeholder}
              </option>
            )}
            {options.map((opt) => (
              <option key={opt.value} value={opt.value} disabled={opt.disabled}>
                {opt.label}
              </option>
            ))}
          </select>
        </div>
        {hint && !error && <span id={hintId} className="mrf-field__hint">{hint}</span>}
        {error && <span id={errorId} className="mrf-field__error" role="alert">{error}</span>}
      </div>
    );
  }
);

Select.displayName = 'Select';

export default Input;