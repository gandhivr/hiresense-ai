import { useEffect, useRef } from 'react'
import { Link, useSearchParams } from 'react-router'
import { homeFor } from '../auth/types'
import { useMe } from '../auth/useAuth'
import AuthCard from '../components/AuthCard'
import { Icon } from '../components/icons'
import { useVerifyEmail, verifyLinkFrom } from '../features/account/hooks'
import { btn } from '../lib/styles'

/**
 * Opened from the "Confirm my email" link: /verify-email?id=…&hash=…&expires=…&signature=…
 * It works signed in or not, on any browser; confirming never signs anyone in.
 */
export default function VerifyEmailPage() {
  const [params] = useSearchParams()
  const link = verifyLinkFrom(params)
  const verify = useVerifyEmail()
  const { data: user } = useMe()
  const sent = useRef(false)

  useEffect(() => {
    // Once, even when React runs effects twice in development.
    if (!link || sent.current) return
    sent.current = true
    verify.mutate(link)
  }, [link, verify])

  const onward = user ? (
    <Link to="/account" className={btn.link}>
      Go to your account
    </Link>
  ) : (
    <Link to="/login" className={btn.link}>
      Sign in
    </Link>
  )

  if (!link) {
    return (
      <AuthCard title="This link isn’t complete" subtitle="Open the link from the email again." footer={onward}>
        <p className="text-sm text-slate-600">
          Some email apps cut long links in two. Copy the whole link into the address bar, or ask for a new email from your
          account page.
        </p>
      </AuthCard>
    )
  }

  if (verify.isError) {
    return (
      <AuthCard title="This link didn’t work" footer={onward}>
        <p role="alert" className="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-sm text-amber-900">
          {verify.error.message}
        </p>
        <p className="mt-4 text-sm text-slate-600">
          Links last 24 hours. Sign in and use <span className="font-medium text-ink-900">Send a new link</span> on your account
          page.
        </p>
      </AuthCard>
    )
  }

  if (verify.isSuccess) {
    return (
      <AuthCard title="Email confirmed" footer={onward}>
        <div role="status" className="flex items-start gap-4">
          <span className="grid size-11 shrink-0 place-items-center rounded-2xl bg-emerald-50 text-emerald-600">
            <Icon name="check" className="size-5" />
          </span>
          <div className="space-y-2 text-sm text-slate-600">
            <p className="text-base text-ink-900">{verify.data.message}</p>
            <p>Account emails, such as password links, will go to this address.</p>
          </div>
        </div>
        {user && (
          <Link to={homeFor(user.role)} className={`${btn.primary} mt-6 w-full py-3`}>
            Continue to HireSense
            <Icon name="arrowRight" className="size-4" />
          </Link>
        )}
      </AuthCard>
    )
  }

  return (
    <AuthCard title="Confirming your email…">
      <p role="status" className="text-sm text-slate-600">
        One moment.
      </p>
    </AuthCard>
  )
}
