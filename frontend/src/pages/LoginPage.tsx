import { zodResolver } from '@hookform/resolvers/zod'
import { useEffect, useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { Link, useLocation, useNavigate } from 'react-router'
import { z } from 'zod'
import { homeFor } from '../auth/types'
import { useLogin } from '../auth/useAuth'
import AuthCard from '../components/AuthCard'
import Field from '../components/Field'
import { Icon } from '../components/icons'
import { ApiError } from '../lib/api'
import { clearSignOutReason, peekSignOutReason } from '../lib/session'
import { btn } from '../lib/styles'

const schema = z.object({
  email: z.email('Enter a valid email'),
  password: z.string().min(1, 'Enter your password'),
})
type FormValues = z.infer<typeof schema>

// Seeded, fictional demo accounts (see backend DatabaseSeeder). Shown only in development builds.
const DEMO_ACCOUNTS = import.meta.env.DEV
  ? [
      { label: 'Job seeker demo', email: 'candidate@hiresense.test' },
      { label: 'Recruiter demo', email: 'recruiter@hiresense.test' },
      { label: 'Admin demo', email: 'admin@hiresense.test' },
    ]
  : []

export default function LoginPage() {
  const login = useLogin()
  const navigate = useNavigate()
  // `from`: the page that asked for sign-in. `notice`/`email`: after a new password or a deleted account.
  const state = useLocation().state as { from?: string; notice?: string; email?: string } | null
  const from = state?.from
  // Still busy after success: the next page may take a moment to download (App.tsx).
  const busy = login.isPending || login.isSuccess
  const { register, handleSubmit, setError, setValue, control, formState } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { email: state?.email ?? '' },
  })
  const typedEmail = useWatch({ control, name: 'email' })
  // Shown once, after the app signed this tab out (an expired session or a suspended account).
  const [signedOut] = useState(peekSignOutReason)
  useEffect(() => clearSignOutReason(), [])

  const onSubmit = handleSubmit((values) =>
    login.mutate(values, {
      onSuccess: (res) => navigate(from ?? homeFor(res.data.role), { replace: true }),
      onError: (e) => {
        if (e instanceof ApiError && e.fieldErrors.email) setError('email', { message: e.fieldErrors.email[0] })
        else setError('root', { message: e.message })
      },
    }),
  )

  return (
    <AuthCard
      title="Welcome back"
      subtitle="Sign in to see your matches and keep going."
      footer={
        <>
          New here?{' '}
          <Link to="/register" className={btn.link}>
            Create an account
          </Link>
        </>
      }
    >
      {state?.notice ? (
        <p role="status" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-sm text-emerald-800">
          {state.notice}
        </p>
      ) : (
        signedOut && (
          <p role="status" className="mb-5 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-sm text-amber-900">
            {signedOut}
          </p>
        )
      )}
      <form onSubmit={onSubmit} className="space-y-5" noValidate>
        <Field label="Email" type="email" autoComplete="email" {...register('email')} error={formState.errors.email?.message} />
        <div className="space-y-1.5">
          <Field
            label="Password"
            type="password"
            autoComplete="current-password"
            {...register('password')}
            error={formState.errors.password?.message}
          />
          <p className="text-right">
            {/* Carries over the address already typed, so it needn't be typed twice. */}
            <Link to="/forgot-password" state={{ email: typedEmail }} className={`${btn.link} text-xs`}>
              Forgot your password?
            </Link>
          </p>
        </div>
        {formState.errors.root && (
          <p role="alert" className="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
            {formState.errors.root.message}
          </p>
        )}
        <button type="submit" disabled={busy} className={`${btn.primary} w-full py-3`}>
          {busy ? 'Signing in…' : 'Sign in'}
          {!busy && <Icon name="arrowRight" className="size-4" />}
        </button>
      </form>

      {DEMO_ACCOUNTS.length > 0 && (
        <div className="mt-6 border-t border-slate-200/80 pt-5">
          <p className="text-xs font-medium uppercase tracking-[0.16em] text-slate-400">Try a demo account</p>
          <div className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3">
            {DEMO_ACCOUNTS.map((d) => (
              <button
                key={d.email}
                type="button"
                className={`${btn.secondary} px-3 text-xs`}
                onClick={() => {
                  setValue('email', d.email, { shouldValidate: true })
                  setValue('password', 'password', { shouldValidate: true })
                }}
              >
                {d.label}
              </button>
            ))}
          </div>
        </div>
      )}
    </AuthCard>
  )
}
