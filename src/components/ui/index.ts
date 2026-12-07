/**
 * UI Component Library
 * 可复用的基础组件：Button, Input, Modal, Table, Select 等
 */

export { Button, type ButtonProps } from './Button';
export { Input, Textarea, Select, type InputProps, type TextareaProps, type SelectProps } from './Input';
export { type SelectOption } from './Select';
export { Modal, ConfirmModal, type ModalProps, type ConfirmModalProps } from './Modal';
export { Table, ActionTable, type TableProps, type Column, type TableAction } from './Table';

// 样式导出
export { default as ButtonStyles } from './Button/Button.css';
export { default as InputStyles } from './Input/Input.css';
export { default as ModalStyles } from './Modal/Modal.css';
export { default as TableStyles } from './Table/Table.css';
export { default as SelectStyles } from './Select/Select.css';