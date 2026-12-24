import { useEffect, useId, useState, type KeyboardEvent } from 'react'
import { useSkillSuggestions } from '../features/jobs/hooks'

interface SkillInputProps {
  label: string
  value: string[]
  onChange: (skills: string[]) => void
  error?: string
  hint?: string
  max?: number
}

function useDebounced<T>(value: T, ms = 200): T {
  const [debounced, setDebounced] = useState(value)
  useEffect(() => {
    const t = setTimeout(() => setDebounced(value), ms)
    return () => clearTimeout(t)
  }, [value, ms])
  return debounced
}

/** Tag input: type a skill, pick a suggestion or press Enter/comma. Unknown skills are allowed. */
export default function SkillInput({ label, value, onChange, error, hint, max = 30 }: SkillInputProps) {
  const id = useId()
  const [text, setText] = useState('')
  const [open, setOpen] = useState(false)
  const [active, setActive] = useState(-1)
  const query = useDebounced(text)
  const { data: suggestions = [] } = useSkillSuggestions(query)

  const has = (name: string) => value.some((v) => v.toLowerCase() === name.toLowerCase())
  const options = suggestions.filter((s) => !has(s.name)).slice(0, 8)

  const add = (raw: string) => {
    const name = raw.trim().replace(/\s+/g, ' ').slice(0, 60)
    if (name && !has(name) && value.length < max) onChange([...value, name])
    setText('')
    setActive(-1)
  }

  const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'ArrowDown' && options.length) {
      e.preventDefault()
      setOpen(true)
      setActive((i) => (i + 1) % options.length)
    } else if (e.key === 'ArrowUp' && options.length) {
      e.preventDefault()
      setActive((i) => (i <= 0 ? options.length - 1 : i - 1))
    } else if (e.key === 'Enter' || e.key === ',') {
      e.preventDefault()
      add(active >= 0 && options[active] ? options[active].name : text)
    } else if (e.key === 'Backspace' && text === '' && value.length) {
      onChange(value.slice(0, -1))
    } else if (e.key === 'Escape') {
      setOpen(false)
    }
  }

  return (
    <div className="space-y-1">
      <label htmlFor={id} className="block text-sm font-medium text-slate-700">
        {label}
      </label>
      <div
        className={`relative flex flex-wrap items-center gap-1.5 rounded-xl border bg-white px-2.5 py-2 shadow-sm transition focus-within:border-brand-400 focus-within:ring-4 focus-within:ring-brand-500/15 ${
          error ? 'border-red-400' : 'border-slate-200'
        }`}
      >
        {value.map((skill) => (
          <span key={skill} className="inline-flex items-center gap-1 rounded-lg border border-brand-200/80 bg-brand-50 px-2.5 py-0.5 text-sm font-medium text-brand-800">
            {skill}
            <button
              type="button"
              className="text-brand-500 hover:text-brand-800"
              aria-label={`Remove ${skill}`}
              onClick={() => onChange(value.filter((v) => v !== skill))}
            >
              ×
            </button>
          </span>
        ))}
        <input
          id={id}
          value={text}
          onChange={(e) => {
            setText(e.target.value)
            setOpen(true)
            setActive(-1)
          }}
          onKeyDown={onKeyDown}
          onFocus={() => setOpen(true)}
          onBlur={() => setTimeout(() => setOpen(false), 120)}
          placeholder={value.length ? '' : 'Type a skill and press Enter'}
          className="min-w-[10rem] flex-1 border-0 px-1 py-0.5 text-sm outline-none"
          role="combobox"
          aria-expanded={open && options.length > 0}
          aria-controls={`${id}-list`}
          aria-invalid={!!error}
          autoComplete="off"
        />
        {open && text.trim() && options.length > 0 && (
          <ul
            id={`${id}-list`}
            role="listbox"
            className="absolute left-0 right-0 top-full z-10 mt-1 max-h-60 overflow-auto rounded-xl border border-slate-200 bg-white/95 py-1.5 shadow-xl shadow-slate-900/10 backdrop-blur"
          >
            {options.map((s, i) => (
              <li
                key={s.id}
                role="option"
                aria-selected={i === active}
                className={`flex cursor-pointer justify-between px-3 py-1.5 text-sm ${i === active ? 'bg-brand-50' : 'hover:bg-slate-50'}`}
                onMouseDown={(e) => {
                  e.preventDefault()
                  add(s.name)
                }}
              >
                <span>{s.name}</span>
                <span className="text-xs text-slate-400">{s.category}</span>
              </li>
            ))}
          </ul>
        )}
      </div>
      {error ? <p className="text-sm text-red-600">{error}</p> : hint && <p className="text-xs text-slate-500">{hint}</p>}
    </div>
  )
}
