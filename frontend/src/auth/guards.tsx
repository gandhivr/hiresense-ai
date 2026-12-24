import { useState } from 'react'
import { Navigate, Outlet, useLocation } from 'react-router'
import { LogoMark } from '../components/Logo'
import LandingPage from '../pages/LandingPage'
import { homeFor, type Role } from './types'
import { useMe } from './useAuth'

export function FullPageMessage({ text, loading = false }: { text: string; loading?: boolean }) {
  return (
    <div className="app-aurora grid min-h-screen place-items-center px-6 text-center text-slate-500">
      <div className="flex flex-col items-center gap-4">
        <LogoMark className={`size-12 ${loading ? 'animate-pulse' : ''}`} />
        <p role={loading ? 'status' : 'alert'}>{text}</p>
      </div>
    </div>
  )
}

/** Only signed-in users with one of `roles`. Others go to login or their own dashboard. */
export function RequireRole({ roles }: { roles: Role[] }) {
  const { data: user, isLoading, isError } = useMe()
  const location = useLocation()

  if (isLoading) return <FullPageMessage text="Loading…" loading />
  if (isError) return <FullPageMessage text="Can't reach the server. Is the Laravel API running?" />
  if (!user) return <Navigate to="/login" replace state={{ from: location.pathname }} />
  if (!roles.includes(user.role)) return <Navigate to={homeFor(user.role)} replace />
  return <Outlet />
}

/**
 * Sends a signed-in user to their dashboard. Pages download per area (App.tsx), so the move can
 * take a moment: show the loading screen meanwhile rather than an empty page.
 */
function SendHome({ role }: { role: Role }) {
  return (
    <>
      <FullPageMessage text="Loading…" loading />
      <Navigate to={homeFor(role)} replace />
    </>
  )
}

/** Login/register pages: users who are already signed in are sent to their dashboard. */
export function GuestOnly() {
  const { data: user, isLoading } = useMe()
  // Once the form has been shown, signing in is the form's to finish: it moves on to the page the
  // visitor came from (or their dashboard) and stays up, button busy, while that page downloads.
  // Redirecting here too would start a second move that replaces the first.
  const [formShown, setFormShown] = useState(false)
  if (!isLoading && !user && !formShown) setFormShown(true) // remembered from this render on

  if (isLoading) return <FullPageMessage text="Loading…" loading />
  if (user && !formShown) return <SendHome role={user.role} />
  return <Outlet />
}

/** "/": the public landing page for visitors, the dashboard for signed-in users. */
export function HomeRedirect() {
  const { data: user, isLoading } = useMe()
  if (isLoading) return <FullPageMessage text="Loading…" loading />
  if (user) return <SendHome role={user.role} />
  return <LandingPage />
}
