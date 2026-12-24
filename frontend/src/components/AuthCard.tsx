import type { ReactNode } from 'react'
import { Link } from 'react-router'
import Logo from './Logo'
import Scene from './Scene'

const LEGEND = [
  { dot: 'bg-match-400 shadow-[0_0_10px_var(--color-match-400)]', label: 'Evidence in your resume' },
  { dot: 'bg-brand-400 shadow-[0_0_10px_var(--color-brand-400)]', label: 'What the job asks for' },
  { dot: 'bg-gap-400 shadow-[0_0_10px_var(--color-gap-400)]', label: 'Gap to close' },
]

/** Split auth layout: a live 3D panel on the left (large screens), the form on the right. */
export default function AuthCard({
  title,
  subtitle,
  children,
  footer,
}: {
  title: string
  subtitle?: ReactNode
  children: ReactNode
  footer?: ReactNode
}) {
  return (
    <div className="grid min-h-screen lg:grid-cols-[1.05fr_1fr]">
      <aside className="grain relative isolate hidden overflow-hidden bg-ink-950 text-white lg:block">
        <div
          className="absolute inset-0 -z-10 bg-[radial-gradient(60%_50%_at_50%_45%,rgb(118_89_255/0.32),transparent_70%),radial-gradient(40%_40%_at_80%_90%,rgb(45_212_191/0.14),transparent_70%)]"
          aria-hidden="true"
        />
        <div className="absolute inset-0 -z-10">
          <Scene variant="panel" />
        </div>
        <div className="relative z-10 flex h-full flex-col justify-between p-10 xl:p-14">
          <Link to="/" aria-label="HireSense AI home" className="w-fit">
            <Logo tone="light" />
          </Link>
          <div className="max-w-md">
            <p className="font-display text-5xl leading-[1.02] tracking-tight xl:text-6xl">
              Every match, <em className="text-gradient pr-2">explained.</em>
            </p>
            <p className="mt-4 text-white/60">
              See the resume line behind each matched skill, and the gaps worth closing next.
            </p>
            <ul className="mt-8 flex flex-wrap gap-x-5 gap-y-2 text-xs text-white/55">
              {LEGEND.map((l) => (
                <li key={l.label} className="flex items-center gap-2">
                  <span className={`size-2 rounded-full ${l.dot}`} />
                  {l.label}
                </li>
              ))}
            </ul>
          </div>
        </div>
      </aside>

      <main className="app-aurora relative flex items-center justify-center px-5 py-12 sm:px-8">
        <div className="w-full max-w-md animate-fade-up">
          <Link to="/" aria-label="HireSense AI home" className="mb-10 inline-block lg:hidden">
            <Logo />
          </Link>
          <h1 className="font-display text-5xl leading-none tracking-tight text-ink-900">{title}</h1>
          {subtitle && <p className="mt-3 text-slate-600">{subtitle}</p>}
          <div className="mt-8 rounded-3xl border border-white bg-white/80 p-6 shadow-[0_30px_80px_-40px_rgb(57_37_139/0.35)] backdrop-blur-xl sm:p-8">
            {children}
          </div>
          {footer && <div className="mt-6 text-center text-sm text-slate-600">{footer}</div>}
        </div>
      </main>
    </div>
  )
}
