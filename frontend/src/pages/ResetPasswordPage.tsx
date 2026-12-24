import { zodResolver } from '@hookform/resolvers/zod'
import { useForm } from 'react-hook-form'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { z } from 'zod'
import AuthCard from '../components/AuthCard'
import Field from '../components/Field'
import { Icon } from '../components/icons'
import { useResetPassword } from '../features/account/hooks'
import { ApiError } from '../lib/api'
import { btn } from '../lib/styles'

const schema = z
  .object({
    password: z.string().min(8, 'At least 8 characters').max(255),
    password_confirmation: z.string(),
  })
  .refine((v) => v.password === v.password_confirmation, { path: ['password_confirmation'], message: 'Passwords do not match' })
type FormValues = z.infer<typeof schema>

/** Opened from the "Choose a new password" email: /reset-password?token=…&email=… */
export default function ResetPasswordPage() {
  const [params] = useSearchParams()
  const token = params.get('token') ?? ''
  const email = params.get('email') ?? ''
  const reset = useResetPassword()
  const navigate = useNavigate()
  const { register, handleSubmit, setError, formState } = useForm<FormValues>({ resolver: zodResolver(schema) })

  const askAgain = (
    <Link to="/forgot-password" state={{ email }} className={btn.link}>
      Ask for a new link
    </Link>
  )

  if (!token || !email) {
    return (
      <AuthCard title="This link isn’t complete" subtitle="Open the link from the email again, or ask for a new one." footer={askAgain}>
        <p className="text-sm text-slate-600">
          Some email apps cut long links in two. If that happened, copy the whole link into the address bar.
        </p>
      </AuthCard>
    )
  }

  const onSubmit = handleSubmit((values) =>
    reset.mutate(
      { token, email, ...values },
      {
        onSuccess: (res) => navigate('/login', { replace: true, state: { notice: res.message, email } }),
        onError: (e) => {
          const fields = e instanceof ApiError ? e.fieldErrors : {}
          if (fields.password) setError('password', { message: fields.password[0] })
          else setError('root', { message: fields.token?.[0] ?? fields.email?.[0] ?? e.message })
        },
      },
    ),
  )

  const linkProblem = !!formState.errors.root

  return (
    <AuthCard
      title="Choose a new password"
      subtitle={
        <>
          For <span className="font-medium text-ink-900">{email}</span>. Every device signed in to this account will be signed out.
        </>
      }
      footer={askAgain}
    >
      <form onSubmit={onSubmit} className="space-y-5" noValidate>
        <Field
          label="New password"
          type="password"
          autoComplete="new-password"
          {...register('password')}
          error={formState.errors.password?.message}
        />
        <Field
          label="Confirm new password"
          type="password"
          autoComplete="new-password"
          {...register('password_confirmation')}
          error={formState.errors.password_confirmation?.message}
        />
        {linkProblem && (
          <p role="alert" className="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
            {formState.errors.root?.message}
          </p>
        )}
        <button type="submit" disabled={reset.isPending} className={`${btn.primary} w-full py-3`}>
          {reset.isPending ? 'Saving…' : 'Save new password'}
          {!reset.isPending && <Icon name="lock" className="size-4" />}
        </button>
      </form>
    </AuthCard>
  )
}
