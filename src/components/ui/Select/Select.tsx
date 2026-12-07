import { SelectHTMLAttributes, forwardRef, useState, useRef, useEffect, useMemo } from 'react';

export interface SelectOption {
  value: string;
  label: string;
  disabled?: boolean;
  group?: string;
}

export interface SelectProps extends SelectHTMLAttributes<HTMLSelectElement> {
  label?: string;
  hint?: string;
  error?: string;
  fullWidth?: boolean;
  placeholder?: string;
  options: SelectOption[];
  searchable?: boolean;
  multiple?: boolean;
  clearable?: boolean;
}

export const Select = forwardRef<HTMLSelectElement, SelectProps>(
  (
    {
      label,
      hint,
      error,
      fullWidth = false,
      placeholder,
      options,
      searchable = false,
      multiple = false,
      clearable = false,
      className = '',
      id,
      disabled = false,
      ...props
    },
    ref
  ) => {
    const selectId = id || `mrf-select-${Math.random().toString(36).slice(2, 9)}`;
    const hintId = hint ? `${selectId}-hint` : undefined;
    const errorId = error ? `${selectId}-error` : undefined;
    const [isOpen, setIsOpen] = useState(false);
    const [searchValue, setSearchValue] = useState('');
    const selectRef = ref as React.RefObject<HTMLSelectElement>;
    const wrapperRef = useRef<HTMLDivElement>(null);

    // Filter options based on search
    const filteredOptions = useMemo(() => {
      if (!searchable || !searchValue) return options;
      return options.filter(
        (opt) =>
          opt.label.toLowerCase().includes(searchValue.toLowerCase()) ||
          opt.value.toLowerCase().includes(searchValue.toLowerCase())
      );
    }, [options, searchable, searchValue]);

    // Group options if grouped
    const groupedOptions = useMemo(() => {
      const groups: Record<string, SelectOption[]> = {};
      filteredOptions.forEach((opt) => {
        const group = opt.group || '__ungrouped__';
        if (!groups[group]) groups[group] = [];
        groups[group].push(opt);
      });
      return groups;
    }, [filteredOptions]);

    useEffect(() => {
      const handleClickOutside = (e: MouseEvent) => {
        if (wrapperRef.current && !wrapperRef.current.contains(e.target as Node)) {
          setIsOpen(false);
        }
      };
      document.addEventListener('mousedown', handleClickOutside);
      return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const handleToggle = () => {
      if (!disabled) setIsOpen(!isOpen);
    };

    const handleKeyDown = (e: React.KeyboardEvent) => {
      if (e.key === 'Escape') {
        setIsOpen(false);
        selectRef.current?.blur();
      }
    };

    const handleChange = (e: React.ChangeEvent<HTMLSelectElement>) => {
      if (props.onChange) {
        props.onChange(e);
      }
      if (!multiple) {
        setIsOpen(false);
      }
    };

    const handleClear = (e: React.MouseEvent) => {
      e.stopPropagation();
      if (props.onChange) {
        props.onChange({ target: { value: multiple ? [] : '' } } as React.ChangeEvent<HTMLSelectElement>);
      }
      selectRef.current?.focus();
    };

    const selectedValues = multiple
      ? (props.value as string[]) || []
      : [props.value as string].filter(Boolean);

    return (
      <div
        ref={wrapperRef}
        className={`mrf-select-wrapper${fullWidth ? ' mrf-select-wrapper--full-width' : ''} ${isOpen ? 'mrf-select-wrapper--open' : ''} ${error ? 'mrf-select-wrapper--error' : ''} ${disabled ? 'mrf-select-wrapper--disabled' : ''} ${className}`}
        onClick={handleToggle}
        onKeyDown={handleKeyDown}
      >
        {label && <label htmlFor={id || `mrf-select-${Math.random().toString(36).slice(2, 9)}`} className="mrf-select__label">{label}</label>}
        <div className="mrf-select__control" role="combobox" aria-expanded={isOpen} aria-haspopup="listbox" aria-disabled={disabled}>
          <select
            ref={ref}
            id={id}
            className="mrf-select__native"
            multiple={multiple}
            disabled={disabled}
            onChange={handleChange}
            {...props}
          >
            {placeholder && !multiple && !props.value && (
              <option value="" disabled>
                {placeholder}
              </option>
            )}
            {Object.entries(groupedOptions).map(([group, opts]) => (
              group !== '__ungrouped__' ? (
                <optgroup key={group} label={group}>
                  {opts.map((opt) => (
                    <option key={opt.value} value={opt.value} disabled={opt.disabled}>
                      {opt.label}
                    </option>
                  ))}
                </optgroup>
              ) : (
                opts.map((opt) => (
                  <option key={opt.value} value={opt.value} disabled={opt.disabled}>
                    {opt.label}
                  </option>
                ))
              )
            ))}
          </select>
          <div className="mrf-select__display" aria-hidden="true">
            {selectedValues.length === 0 ? (
              <span className="mrf-select__placeholder">{placeholder || '请选择'}</span>
            ) : (
              <span className="mrf-select__selected-values">
                {selectedValues
                  .map((val) => {
                    const opt = options.find((o) => o.value === val);
                    return opt ? opt.label : val;
                  })
                  .join(', ')}
              </span>
            )}
            {clearable && selectedValues.length > 0 && !disabled && (
              <button
                type="button"
                className="mrf-select__clear"
                onClick={handleClear}
                aria-label="清除选择"
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                  <line x1="18" y1="6" x2="6" y2="18" />
                  <line x1="6" y1="6" x2="18" y2="18" />
                </svg>
              </button>
            )}
          </div>
          <div className="mrf-select__arrow" aria-hidden="true">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
              <path d="M6 9l6 6 6-6" />
            </svg>
          </div>
          {searchable && isOpen && (
            <input
              type="text"
              className="mrf-select__search"
              placeholder="搜索…"
              value={searchValue}
              onChange={(e) => setSearchValue(e.target.value)}
              onClick={(e) => e.stopPropagation()}
              autoFocus
            />
          )}
        </div>
        <div className={`mrf-select__dropdown ${isOpen ? 'mrf-select__dropdown--open' : ''}`} role="listbox" aria-label="选项列表">
          {searchable && <input type="text" className="mrf-select__search" placeholder="搜索…" value={searchValue} onChange={(e) => setSearchValue(e.target.value)} autoFocus />}
          <div className="mrf-select__options" role="listbox">
            {Object.entries(groupedOptions).map(([group, opts]: [string, SelectOption[]]) => (
              <div key={group} className="mrf-select__group">
                {group !== '__ungrouped__' && <div className="mrf-select__group-label">{group}</div>}
                {opts.map((opt: SelectOption) => (
                  <div
                    key={opt.value}
                    className={`mrf-select__option ${selectedValues.includes(opt.value) ? 'mrf-select__option--selected' : ''} ${opt.disabled ? 'mrf-select__option--disabled' : ''}`}
                    role="option"
                    aria-selected={selectedValues.includes(opt.value)}
                    aria-disabled={opt.disabled}
                    onClick={(e) => {
                      e.stopPropagation();
                      if (opt.disabled) return;
                      if (multiple) {
                        const newValues = selectedValues.includes(opt.value)
                          ? selectedValues.filter((v) => v !== opt.value)
                          : [...selectedValues, opt.value];
                        props.onChange?.({ target: { value: newValues } } as unknown as React.ChangeEvent<HTMLSelectElement>);
                      } else {
                        props.onChange?.({ target: { value: opt.value } } as React.ChangeEvent<HTMLSelectElement>);
                        setIsOpen(false);
                      }
                    }}
                  >
                    {opt.label}
                  </div>
                ))}
              </div>
            ))}
          </div>
        </div>
        {hint && !error && <span className="mrf-select__hint">{hint}</span>}
        {error && <span className="mrf-select__error" role="alert">{error}</span>}
      </div>
    );
  }
);

Select.displayName = 'Select';

export default Select;