import { zodResolver } from '@hookform/resolvers/zod'
import { useState, type ReactNode } from 'react'
import { useForm } from 'react-hook-form'
import { Link, useNavigate } from 'react-router'
import { z } from 'zod'
import type { User } from '../auth/types'
import Field from '../components/Field'
import { Icon, type IconName } from '../components/icons'
import { ErrorNote, PageHeader, Skeleton } from '../components/ui'
import { deletionSummary } from '../features/account/describe'
import {
  useAccount,
  useChangePassword,
  useDeleteAccount,
  useDownloadData,
  useResendVerification,
  useUpdateName,
  type Holdings,
} from '../features/account/hooks'
import { ApiError } from '../lib/api'
import { formatDate } from '../lib/format'
import { btn, card } from '../lib/styles'

const ROLE_LABEL = { candidate: 'Job seeker', recruiter: 'Recruiter', admin: 'Admin' } as const

/** Fields the API rejected, onto the form; anything else as one message at the bottom. */
function showErrors<T extends string>(e: unknown, fields: readonly T[], set: (field: T | 'root', message: string) => void) {
  const errors = e instanceof ApiError ? e.fieldErrors : {}
  const known = fields.filter((f) => errors[f]?.length)
  for (const f of known) set(f, errors[f][0])
  if (known.length === 0) set('root', e instanceof Error ? e.message : 'That didn’t work.')
}

function Section({ icon, title, intro, tone = 'plain', children }: {
  icon: IconName
  title: string
  intro?: ReactNode
  tone?: 'plain' | 'danger'
  children: ReactNode
}) {
  const id = `account-${title.toLowerCase().replace(/[^a-z]+/g, '-')}`
  return (
    <section aria-labelledby={id} className={`${card} p-6 sm:p-8 ${tone === 'danger' ? 'border-red-200/80' : ''}`}>
      <div className="flex items-start gap-4">
        <span
          className={`grid size-10 shrink-0 place-items-center rounded-xl ${tone === 'danger' ? 'bg-red-50 text-red-600' : 'bg-brand-50 text-brand-600'}`}
        >
          <Icon name={icon} className="size-5" />
        </span>
        <div className="min-w-0 flex-1">
          <h2 id={id} className="text-lg font-semibold text-ink-900">
            {title}
          </h2>
          {intro && <p className="mt-1 text-sm leading-relaxed text-slate-600">{intro}</p>}
          <div className="mt-6">{children}</div>
        </div>
      </div>
    </section>
  )
}

const Done = ({ children }: { children: ReactNode }) => (
  <p role="status" className="flex items-center gap-2 text-sm text-emerald-700">
    <Icon name="check" className="size-4" />
    {children}
  </p>
)

const RootError = ({ message }: { message?: string }) =>
  message ? (
    <p role="alert" className="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
      {message}
    </p>
  ) : null

export default function AccountPage() {
  const { data, isLoading, error } = useAccount()

  return (
    <div className="space-y-8">
      <PageHeader
        eyebrow="Your account"
        title="Account and privacy"
        subtitle={
          <>
            Your details, your password and your data. How HireSense handles data is on the{' '}
            <Link to="/privacy" className={btn.link}>
              privacy page
            </Link>
            .
          </>
        }
      />
      <ErrorNote error={error} />
      {isLoading && <Skeleton className="h-72 w-full rounded-2xl" />}
      {data && (
        <div className="grid gap-6">
          <ProfileSection user={data.user} />
          <PasswordSection />
          <DataSection role={data.user.role} />
          <DeleteSection holdings={data.holdings} />
        </div>
      )}
    </div>
  )
}

function ProfileSection({ user }: { user: User }) {
  const update = useUpdateName()
  const resend = useResendVerification()
  const schema = z.object({ name: z.string().trim().min(1, 'Enter your name').max(120) })
  const { register, handleSubmit, setError, formState, reset } = useForm<{ name: string }>({
    resolver: zodResolver(schema),
    defaultValues: { name: user.name },
  })

  const onSubmit = handleSubmit(({ name }) =>
    update.mutate(name, {
      onSuccess: (res) => reset({ name: res.data.name }),
      onError: (e) => showErrors(e, ['name'], (f, message) => setError(f, { message })),
    }),
  )

  return (
    <Section icon="userCheck" title="Profile" intro={`${ROLE_LABEL[user.role]} account, since ${formatDate(user.created_at)}.`}>
      <form onSubmit={onSubmit} className="grid gap-5 sm:max-w-md" noValidate>
        <Field id="account-name" label="Name" autoComplete="name" {...register('name')} error={formState.errors.name?.message} />
        <RootError message={formState.errors.root?.message} />
        <div className="flex flex-wrap items-center gap-3">
          <button type="submit" className={btn.secondary} disabled={update.isPending || !formState.isDirty}>
            {update.isPending ? 'Saving…' : 'Save name'}
          </button>
          {update.isSuccess && !formState.isDirty && <Done>Saved.</Done>}
        </div>
      </form>

      <div className="mt-8 border-t border-slate-100 pt-6">
        <p className="text-sm font-medium text-slate-700">Email</p>
        <div className="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-2">
          <span className="text-ink-900">{user.email}</span>
          {user.email_verified ? (
            <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700">
              <Icon name="check" className="size-3" />
              Confirmed
            </span>
          ) : (
            <span className="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-800">Not confirmed yet</span>
          )}
        </div>
        {!user.email_verified && (
          <div className="mt-3 space-y-2">
            <p className="text-sm text-slate-600">
              Confirming makes sure password links reach you. Nothing else depends on it.
            </p>
            {resend.isSuccess ? (
              <Done>{resend.data.message}</Done>
            ) : (
              <button type="button" className={`${btn.secondary} px-3 py-1.5 text-xs`} disabled={resend.isPending} onClick={() => resend.mutate()}>
                {resend.isPending ? 'Sending…' : 'Send a new link'}
              </button>
            )}
            <ErrorNote error={resend.error} />
          </div>
        )}
        <p className="mt-3 text-xs text-slate-500">Changing the email address of an account isn’t possible yet.</p>
      </div>
    </Section>
  )
}

const passwordSchema = z
  .object({
    current_password: z.string().min(1, 'Enter your current password'),
    password: z.string().min(8, 'At least 8 characters').max(255),
    password_confirmation: z.string(),
  })
  .refine((v) => v.password === v.password_confirmation, { path: ['password_confirmation'], message: 'Passwords do not match' })
type PasswordValues = z.infer<typeof passwordSchema>

function PasswordSection() {
  const change = useChangePassword()
  const { register, handleSubmit, setError, formState, reset } = useForm<PasswordValues>({ resolver: zodResolver(passwordSchema) })

  const onSubmit = handleSubmit((values) =>
    change.mutate(values, {
      onSuccess: () => reset(),
      onError: (e) =>
        showErrors(e, ['current_password', 'password', 'password_confirmation'] as const, (f, message) => setError(f, { message })),
    }),
  )

  return (
    <Section icon="lock" title="Password" intro="A new password signs this account out on every other device. This browser stays signed in.">
      <form onSubmit={onSubmit} className="grid gap-5 sm:max-w-md" noValidate>
        <Field
          id="current-password"
          label="Current password"
          type="password"
          autoComplete="current-password"
          {...register('current_password')}
          error={formState.errors.current_password?.message}
        />
        <Field
          id="new-password"
          label="New password"
          type="password"
          autoComplete="new-password"
          {...register('password')}
          error={formState.errors.password?.message}
        />
        <Field
          id="new-password-confirmation"
          label="Confirm new password"
          type="password"
          autoComplete="new-password"
          {...register('password_confirmation')}
          error={formState.errors.password_confirmation?.message}
        />
        <RootError message={formState.errors.root?.message} />
        <div className="flex flex-wrap items-center gap-3">
          <button type="submit" className={btn.primary} disabled={change.isPending}>
            {change.isPending ? 'Changing…' : 'Change password'}
          </button>
          {change.isSuccess && !formState.isDirty && <Done>{change.data.message}</Done>}
        </div>
      </form>
    </Section>
  )
}

function DataSection({ role }: { role: User['role'] }) {
  const download = useDownloadData()
  const what =
    role === 'candidate'
      ? 'your resumes (the files and what was read from them), saved job descriptions, analyses, applications with their stage history, AI writing, and your activity log'
      : role === 'recruiter'
        ? 'your organization, the jobs you created, the notes you wrote, and your activity log'
        : 'your account details and your activity log'

  return (
    <Section
      icon="arrowDown"
      title="Your data"
      intro={
        <>
          Download a copy of everything HireSense keeps for you: {what}. It’s a zip with a JSON file and the original files.
        </>
      }
    >
      <div className="flex flex-wrap items-center gap-3">
        <button type="button" className={btn.secondary} disabled={download.isPending} onClick={() => download.mutate()}>
          <Icon name="arrowDown" className="size-4" />
          {download.isPending ? 'Preparing…' : 'Download my data'}
        </button>
        {download.isSuccess && <Done>Downloaded {download.data}.</Done>}
      </div>
      <div className="mt-3">
        <ErrorNote error={download.error} />
      </div>
    </Section>
  )
}

function DeleteSection({ holdings }: { holdings: Holdings }) {
  const remove = useDeleteAccount()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const { goes, stays } = deletionSummary(holdings)
  const schema = z.object({
    password: z.string().min(1, 'Enter your password'),
    understood: z.literal(true, { error: 'Tick this to confirm' }),
  })
  type Values = z.infer<typeof schema>
  const { register, handleSubmit, setError, formState } = useForm<Values>({ resolver: zodResolver(schema) })

  const onSubmit = handleSubmit(({ password }) =>
    remove.mutate(password, {
      onSuccess: () => navigate('/login', { replace: true, state: { notice: 'Your account and its data have been deleted.' } }),
      onError: (e) => showErrors(e, ['password', 'account'] as const, (f, message) => setError(f === 'account' ? 'root' : f, { message })),
    }),
  )

  return (
    <Section
      icon="trash"
      tone="danger"
      title="Delete account"
      intro="Deleting is permanent and happens at once. Download your data first if you want to keep a copy."
    >
      {!holdings.can_delete ? (
        <p className="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-sm text-amber-900">{holdings.blocked_reason}</p>
      ) : (
        <>
          <div className="grid gap-6 md:grid-cols-2">
            {goes.length > 0 && (
              <div>
                <h3 className="text-xs font-semibold uppercase tracking-wider text-red-700">Deleted with it</h3>
                <ul className="mt-2 space-y-1.5 text-sm text-slate-700">
                  {goes.map((g) => (
                    <li key={g} className="flex gap-2">
                      <Icon name="x" className="mt-0.5 size-4 shrink-0 text-red-500" />
                      <span>{g}</span>
                    </li>
                  ))}
                </ul>
              </div>
            )}
            <div>
              <h3 className="text-xs font-semibold uppercase tracking-wider text-slate-500">What stays</h3>
              <ul className="mt-2 space-y-1.5 text-sm text-slate-700">
                {stays.map((s) => (
                  <li key={s} className="flex gap-2">
                    <Icon name="info" className="mt-0.5 size-4 shrink-0 text-slate-400" />
                    <span>{s}</span>
                  </li>
                ))}
              </ul>
            </div>
          </div>

          {!open ? (
            <button type="button" className={`${btn.danger} mt-6`} onClick={() => setOpen(true)}>
              Delete my account…
            </button>
          ) : (
            <form onSubmit={onSubmit} className="mt-6 grid gap-4 border-t border-red-100 pt-6 sm:max-w-md" noValidate>
              <Field
                id="delete-password"
                label="Your password"
                type="password"
                autoComplete="current-password"
                {...register('password')}
                error={formState.errors.password?.message}
              />
              <div>
                <label className="flex items-start gap-2.5 text-sm text-slate-700">
                  <input type="checkbox" className="mt-0.5 size-4 accent-red-600" {...register('understood')} />
                  <span>I understand this deletes my account and the data listed above, and can’t be undone.</span>
                </label>
                {formState.errors.understood && <p className="mt-1 text-sm text-red-600">{formState.errors.understood.message}</p>}
              </div>
              <RootError message={formState.errors.root?.message} />
              <div className="flex flex-wrap gap-3">
                <button type="submit" className={btn.dangerSolid} disabled={remove.isPending}>
                  {remove.isPending ? 'Deleting…' : 'Delete my account'}
                </button>
                <button type="button" className={btn.secondary} onClick={() => setOpen(false)} disabled={remove.isPending}>
                  Keep my account
                </button>
              </div>
            </form>
          )}
        </>
      )}
    </Section>
  )
}
