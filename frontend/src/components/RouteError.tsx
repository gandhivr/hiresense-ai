import { useRouteError } from 'react-router'
import { btn } from '../lib/styles'
import { LogoMark } from './Logo'

/**
 * After a new release, a tab opened before it asks for page files that the server no longer has
 * (their names change with every build). Reloading fetches the new ones.
 */
function isStaleDownload(error: unknown) {
  return (
    error instanceof TypeError &&
    /dynamically imported module|module script failed|error loading dynamically/i.test(error.message)
  )
}

/** Shown instead of a page that failed to download or crashed while rendering. */
export default function RouteError() {
  const error = useRouteError()
  const stale = isStaleDownload(error)

  return (
    <div className="app-aurora grid min-h-screen place-items-center px-6 text-center">
      <div role="alert" className="flex max-w-md flex-col items-center gap-4">
        <LogoMark className="size-12" />
        <h1 className="font-display text-4xl text-ink-900">
          {stale ? 'HireSense has been updated' : 'This page ran into a problem'}
        </h1>
        <p className="text-slate-600">
          {stale
            ? 'Reload to get the latest version. Everything you saved is kept.'
            : 'Reloading usually fixes it. Everything you saved is kept.'}
        </p>
        <div className="mt-2 flex flex-wrap justify-center gap-3">
          <button type="button" className={btn.primary} onClick={() => window.location.reload()}>
            Reload page
          </button>
          {/* A full page load, not a router link: the router may be what failed. */}
          <a href="/" className={btn.secondary}>
            Go home
          </a>
        </div>
        {import.meta.env.DEV && error instanceof Error && (
          <pre className="mt-4 max-w-full overflow-x-auto rounded-xl bg-slate-100 p-3 text-left text-xs text-slate-600">
            {error.message}
          </pre>
        )}
      </div>
    </div>
  )
}
