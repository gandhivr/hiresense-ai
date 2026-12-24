import { useEffect, useRef } from 'react'
import { Link, NavLink, Outlet, useLocation, useNavigate, useNavigation } from 'react-router'
import { homeFor, type Role } from '../auth/types'
import { useLogout, useMe } from '../auth/useAuth'
import { Icon } from './icons'
import Logo from './Logo'

const NAV: Record<Role, { to: string; label: string; end?: boolean }[]> = {
  candidate: [
    { to: '/candidate', label: 'Dashboard', end: true },
    { to: '/candidate/resumes', label: 'Resumes' },
    { to: '/candidate/jobs', label: 'Jobs' },
    { to: '/candidate/targets', label: 'My targets' },
    { to: '/candidate/analyses', label: 'Analyses' },
    { to: '/candidate/applications', label: 'Applications' },
    { to: '/candidate/practice', label: 'Practice' },
  ],
  recruiter: [
    { to: '/recruiter', label: 'Dashboard', end: true },
    { to: '/recruiter/jobs', label: 'Jobs' },
  ],
  admin: [
    { to: '/admin', label: 'Overview', end: true },
    { to: '/admin/users', label: 'Accounts' },
    { to: '/admin/activity', label: 'Activity' },
  ],
}

function initials(name: string) {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join('')
}

const pill = (active: boolean) =>
  `whitespace-nowrap rounded-full px-4 py-1.5 text-sm font-medium transition duration-300 ease-out-expo ${
    active ? 'bg-ink-900 text-white shadow-md shadow-ink-900/20' : 'text-slate-600 hover:bg-white hover:text-ink-900'
  }`

export default function AppLayout() {
  const { data: user } = useMe()
  const logout = useLogout()
  const navigate = useNavigate()
  const { pathname } = useLocation()
  // "loading" while the next page's code downloads (first visit to an area; see App.tsx).
  const changingPage = useNavigation().state === 'loading'
  const nav = user ? NAV[user.role] : []
  const compactNav = useRef<HTMLElement>(null)

  // On narrow screens the menu scrolls sideways: keep the current page's item in view.
  useEffect(() => {
    compactNav.current
      ?.querySelector<HTMLElement>('[aria-current="page"]')
      ?.scrollIntoView({ block: 'nearest', inline: 'center' })
  }, [pathname, nav.length])

  return (
    <div className="app-aurora min-h-screen text-slate-900">
      <a
        href="#main"
        className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[60] focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:shadow-lg"
      >
        Skip to content
      </a>
      <header className="glass sticky top-0 z-40 border-b border-slate-200/60">
        <div className="mx-auto flex h-16 max-w-6xl items-center justify-between gap-4 px-4 sm:px-6">
          <div className="flex items-center gap-8">
            <Link to={user ? homeFor(user.role) : '/'} aria-label="HireSense AI home">
              <Logo />
            </Link>
            {nav.length > 0 && (
              <nav className="hidden items-center gap-1 rounded-full border border-slate-200/70 bg-slate-100/60 p-1 lg:flex" aria-label="Main">
                {nav.map((item) => (
                  <NavLink key={item.to} to={item.to} end={item.end} className={({ isActive }) => pill(isActive)}>
                    {item.label}
                  </NavLink>
                ))}
              </nav>
            )}
          </div>
          {user && (
            <div className="flex items-center gap-3 text-sm">
              <span
                className="hidden size-9 place-items-center rounded-full bg-linear-to-br from-match-400 via-brand-500 to-brand-700 text-xs font-semibold text-white shadow-md shadow-brand-700/30 sm:grid"
                role="img"
                aria-label={`Signed in as ${user.name} (${user.role})`}
                title={`${user.name} · ${user.role}`}
              >
                {initials(user.name)}
              </span>
              <button
                className="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full border border-slate-200 bg-white/70 px-3.5 py-1.5 text-sm font-medium text-slate-600 transition hover:border-slate-300 hover:text-ink-900 disabled:opacity-50"
                disabled={logout.isPending}
                onClick={() => logout.mutate(undefined, { onSuccess: () => navigate('/login') })}
              >
                <Icon name="logOut" className="size-4" />
                <span>Sign out</span>
              </button>
            </div>
          )}
        </div>
        {nav.length > 0 && (
          <nav
            ref={compactNav}
            className="flex gap-1 overflow-x-auto border-t border-slate-200/50 px-4 py-2 lg:hidden"
            aria-label="Main (compact)"
          >
            {nav.map((item) => (
              <NavLink key={item.to} to={item.to} end={item.end} className={({ isActive }) => pill(isActive)}>
                {item.label}
              </NavLink>
            ))}
          </nav>
        )}
        {changingPage && (
          <div
            className="pointer-events-none absolute inset-x-0 bottom-0 h-0.5 overflow-hidden"
            role="progressbar"
            aria-label="Loading page"
          >
            <div className="sweep h-full w-1/3 bg-linear-to-r from-transparent via-brand-500 to-transparent" />
          </div>
        )}
      </header>
      <main id="main" className="mx-auto max-w-6xl px-4 py-10 sm:px-6 sm:py-12">
        <div key={pathname} className="animate-fade-up">
          <Outlet />
        </div>
      </main>
    </div>
  )
}
