import { zodResolver } from '@hookform/resolvers/zod'
import { useForm } from 'react-hook-form'
import { Link, useLocation } from 'react-router'
import { z } from 'zod'
import AuthCard from '../components/AuthCard'
import Field from '../components/Field'
import { Icon } from '../components/icons'
import { useForgotPassword } from '../features/account/hooks'
import { ApiError } from '../lib/api'
import { btn } from '../lib/styles'

const schema = z.object({ email: z.email('Enter a valid email') })
type FormValues = z.infer<typeof schema>

export default function ForgotPasswordPage() {
  const forgot = useForgotPassword()
  // From the sign-in page, the address typed there.
  const typed = (useLocation().state as { email?: string } | null)?.email ?? ''
  const { register, handleSubmit, setError, formState, getValues } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { email: typed },
  })

  const onSubmit = handleSubmit(({ email }) =>
    forgot.mutate(email, {
      onError: (e) => {
        if (e instanceof ApiError && e.fieldErrors.email) setError('email', { message: e.fieldErrors.email[0] })
        else setError('root', { message: e.message })
      },
    }),
  )

  const backToSignIn = (
    <Link to="/login" className={btn.link}>
      Back to sign in
    </Link>
  )

  if (forgot.isSuccess) {
    return (
      <AuthCard title="Check your email" footer={backToSignIn}>
        <div role="status" className="space-y-4 text-sm leading-relaxed text-slate-600">
          <span className="grid size-11 place-items-center rounded-2xl bg-emerald-50 text-emerald-600">
            <Icon name="check" className="size-5" />
          </span>
          <p className="text-base text-ink-900">{forgot.data.message}</p>
          <p>
            The link works for an hour, once. Nothing after a few minutes? Check that{' '}
            <span className="font-medium text-ink-900">{getValues('email')}</span> is the address you signed up with, or{' '}
            <button type="button" className={btn.link} onClick={() => forgot.reset()}>
              ask again
            </button>
            .
          </p>
        </div>
      </AuthCard>
    )
  }

  return (
    <AuthCard
      title="Forgot your password?"
      subtitle="Enter the email you signed up with. We’ll send a link to choose a new password."
      footer={backToSignIn}
    >
      <form onSubmit={onSubmit} className="space-y-5" noValidate>
        <Field label="Email" type="email" autoComplete="email" {...register('email')} error={formState.errors.email?.message} />
        {formState.errors.root && (
          <p role="alert" className="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
            {formState.errors.root.message}
          </p>
        )}
        <button type="submit" disabled={forgot.isPending} className={`${btn.primary} w-full py-3`}>
          {forgot.isPending ? 'Sending…' : 'Send the link'}
          {!forgot.isPending && <Icon name="arrowRight" className="size-4" />}
        </button>
      </form>
    </AuthCard>
  )
}
