import type { ComponentProps } from 'react'
import { input as inputClass } from '../lib/styles'

// ComponentProps<'input'> includes `ref` (React 19), which react-hook-form's register() needs.
interface FieldProps extends ComponentProps<'input'> {
  label: string
  error?: string
}

export default function Field({ label, error, id, ...input }: FieldProps) {
  const fieldId = id ?? input.name
  return (
    <div className="space-y-1.5">
      <label htmlFor={fieldId} className="block text-sm font-medium text-slate-700">
        {label}
      </label>
      <input
        id={fieldId}
        aria-invalid={!!error}
        aria-describedby={error ? `${fieldId}-error` : undefined}
        className={inputClass}
        {...input}
      />
      {error && (
        <p id={`${fieldId}-error`} className="text-sm text-red-600">
          {error}
        </p>
      )}
    </div>
  )
}
