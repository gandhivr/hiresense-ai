import { useId } from 'react'

/** Two crossing orbits around a core: a resume and a job, meeting in the middle. */
export function LogoMark({ className = 'size-7' }: { className?: string }) {
  const id = `logo-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`
  return (
    <svg viewBox="0 0 32 32" className={className} aria-hidden="true">
      <defs>
        <linearGradient id={id} x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#5eead4" />
          <stop offset="0.55" stopColor="#937dff" />
          <stop offset="1" stopColor="#6440f6" />
        </linearGradient>
      </defs>
      <ellipse cx="16" cy="16" rx="13.5" ry="5.8" transform="rotate(-32 16 16)" fill="none" stroke={`url(#${id})`} strokeWidth="2.2" />
      <ellipse
        cx="16"
        cy="16"
        rx="13.5"
        ry="5.8"
        transform="rotate(32 16 16)"
        fill="none"
        stroke={`url(#${id})`}
        strokeWidth="2.2"
        opacity="0.8"
      />
      <circle cx="16" cy="16" r="3.4" fill={`url(#${id})`} />
    </svg>
  )
}

export default function Logo({ tone = 'dark', className = '' }: { tone?: 'dark' | 'light'; className?: string }) {
  return (
    <span className={`inline-flex items-center gap-2 whitespace-nowrap ${className}`}>
      <LogoMark />
      <span className={`text-[1.05rem] font-semibold tracking-tight ${tone === 'light' ? 'text-white' : 'text-ink-900'}`}>
        HireSense <span className={tone === 'light' ? 'text-gradient' : 'text-brand-600'}>AI</span>
      </span>
    </span>
  )
}
