import { zodResolver } from '@hookform/resolvers/zod'
import { useForm, useWatch } from 'react-hook-form'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { z } from 'zod'
import { homeFor } from '../auth/types'
import { useRegister } from '../auth/useAuth'
import AuthCard from '../components/AuthCard'
import Field from '../components/Field'
import { Icon, type IconName } from '../components/icons'
import { ApiError } from '../lib/api'
import { btn } from '../lib/styles'

const schema = z
  .object({
    role: z.enum(['candidate', 'recruiter']),
    name: z.string().trim().min(1, 'Enter your name').max(120),
    email: z.email('Enter a valid email'),
    organization_name: z.string().trim().max(160).optional(),
    password: z.string().min(8, 'At least 8 characters'),
    password_confirmation: z.string(),
  })
  .refine((v) => v.password === v.password_confirmation, {
    path: ['password_confirmation'],
    message: 'Passwords do not match',
  })
  .refine((v) => v.role !== 'recruiter' || !!v.organization_name, {
    path: ['organization_name'],
    message: 'Enter your organization name',
  })
type FormValues = z.infer<typeof schema>

const ROLES: { value: FormValues['role']; title: string; hint: string; icon: IconName }[] = [
  { value: 'candidate', title: 'I’m job hunting', hint: 'Match my resume to jobs', icon: 'target' },
  { value: 'recruiter', title: 'I’m hiring', hint: 'Post jobs, review applicants', icon: 'users' },
]

export default function RegisterPage() {
  const registerUser = useRegister()
  const navigate = useNavigate()
  // Still busy after success: the dashboard may take a moment to download (App.tsx).
  const busy = registerUser.isPending || registerUser.isSuccess
  const [params] = useSearchParams()
  const { register, handleSubmit, setError, control, formState } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { role: params.get('role') === 'recruiter' ? 'recruiter' : 'candidate' },
  })
  const role = useWatch({ control, name: 'role' })
  const errors = formState.errors

  const onSubmit = handleSubmit((values) =>
    registerUser.mutate(values, {
      onSuccess: (res) => navigate(homeFor(res.data.role), { replace: true }),
      onError: (e) => {
        if (e instanceof ApiError && Object.keys(e.fieldErrors).length) {
          for (const [field, messages] of Object.entries(e.fieldErrors)) {
            setError(field as keyof FormValues, { message: messages[0] })
          }
        } else setError('root', { message: e.message })
      },
    }),
  )

  return (
    <AuthCard
      title="Create your account"
      subtitle="Free, private by default, and ready in a minute."
      footer={
        <>
          Already have an account?{' '}
          <Link to="/login" className={btn.link}>
            Sign in
          </Link>
        </>
      }
    >
      <form onSubmit={onSubmit} className="space-y-5" noValidate>
        <fieldset className="grid grid-cols-2 gap-3">
          <legend className="sr-only">I am</legend>
          {ROLES.map((r) => {
            const active = role === r.value
            return (
              <label
                key={r.value}
                className={`group relative cursor-pointer rounded-2xl border p-4 transition duration-300 ease-out-expo has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-brand-500/20 ${
                  active
                    ? 'border-brand-400 bg-brand-50/80 shadow-[0_10px_30px_-15px_rgb(100_64_246/0.6)]'
                    : 'border-slate-200 bg-white hover:-translate-y-0.5 hover:border-slate-300'
                }`}
              >
                <input type="radio" value={r.value} className="sr-only" {...register('role')} />
                <span
                  className={`grid size-9 place-items-center rounded-xl transition ${
                    active ? 'bg-brand-600 text-white' : 'bg-slate-100 text-slate-500'
                  }`}
                >
                  <Icon name={r.icon} className="size-4.5" />
                </span>
                <span className="mt-3 block text-sm font-semibold text-ink-900">{r.title}</span>
                <span className="mt-0.5 block text-xs text-slate-500">{r.hint}</span>
                {active && (
                  <span className="absolute right-3 top-3 grid size-5 place-items-center rounded-full bg-brand-600 text-white">
                    <Icon name="check" className="size-3" />
                  </span>
                )}
              </label>
            )
          })}
        </fieldset>

        <Field label="Full name" autoComplete="name" {...register('name')} error={errors.name?.message} />
        <Field label="Email" type="email" autoComplete="email" {...register('email')} error={errors.email?.message} />
        {role === 'recruiter' && (
          <div className="animate-fade-up">
            <Field
              label="Organization name"
              autoComplete="organization"
              {...register('organization_name')}
              error={errors.organization_name?.message}
            />
          </div>
        )}
        <div className="grid gap-5 sm:grid-cols-2">
          <Field
            label="Password"
            type="password"
            autoComplete="new-password"
            {...register('password')}
            error={errors.password?.message}
          />
          <Field
            label="Confirm password"
            type="password"
            autoComplete="new-password"
            {...register('password_confirmation')}
            error={errors.password_confirmation?.message}
          />
        </div>
        {errors.root && (
          <p role="alert" className="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
            {errors.root.message}
          </p>
        )}
        <button type="submit" disabled={busy} className={`${btn.primary} w-full py-3`}>
          {busy ? 'Creating account…' : 'Create account'}
          {!busy && <Icon name="arrowRight" className="size-4" />}
        </button>
        <p className="text-center text-xs leading-relaxed text-slate-500">
          Matching never uses your name, photo, age, gender or address. See{' '}
          <Link to="/privacy" className="font-medium text-brand-600 underline-offset-4 hover:underline">
            how your data is handled
          </Link>
          .
        </p>
      </form>
    </AuthCard>
  )
}
