import { zodResolver } from '@hookform/resolvers/zod'
import { Controller, useForm } from 'react-hook-form'
import { z } from 'zod'
import Field from '../../components/Field'
import SkillInput from '../../components/SkillInput'
import { btn } from '../../lib/styles'
import { ApiError } from '../../lib/api'
import type { Job, JobInput } from './types'

const schema = z
  .object({
    title: z.string().trim().min(1, 'Enter a job title').max(160),
    description: z
      .string()
      .trim()
      .min(50, 'Paste the full job description (at least 50 characters)')
      .max(20000, 'The description is too long (20,000 characters max)'),
    location_type: z.enum(['', 'onsite', 'remote', 'hybrid']),
    location: z.string().trim().max(120),
    experience_min_years: z.string().regex(/^(\d|[1-3]\d|40)?$/, 'Enter whole years between 0 and 40'),
    required_skills: z.array(z.string()).max(30, 'At most 30 skills'),
    preferred_skills: z.array(z.string()).max(30, 'At most 30 skills'),
  })
  .refine(
    (v) => !v.preferred_skills.some((p) => v.required_skills.some((r) => r.toLowerCase() === p.toLowerCase())),
    { path: ['preferred_skills'], message: 'A skill cannot be both required and preferred' },
  )
type FormValues = z.infer<typeof schema>

const FIELDS = ['title', 'description', 'location_type', 'location', 'experience_min_years', 'required_skills', 'preferred_skills'] as const

interface JobFormProps {
  initial?: Job
  onSubmit: (input: JobInput) => Promise<unknown>
  submitLabel: string
  /** Recruiter postings show location/experience; personal targets keep the form short. */
  variant?: 'posting' | 'target'
}

export default function JobForm({ initial, onSubmit, submitLabel, variant = 'posting' }: JobFormProps) {
  const { register, control, handleSubmit, setError, formState } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      title: initial?.title ?? '',
      description: initial?.description ?? '',
      location_type: initial?.location_type ?? '',
      location: initial?.location ?? '',
      experience_min_years: initial?.experience_min_years?.toString() ?? '',
      required_skills: initial?.required_skills.map((s) => s.name) ?? [],
      preferred_skills: initial?.preferred_skills.map((s) => s.name) ?? [],
    },
  })
  const errors = formState.errors

  const submit = handleSubmit(async (v) => {
    try {
      await onSubmit({
        title: v.title,
        description: v.description,
        location_type: v.location_type || null,
        location: v.location || null,
        experience_min_years: v.experience_min_years === '' ? null : Number(v.experience_min_years),
        required_skills: v.required_skills,
        preferred_skills: v.preferred_skills,
      })
    } catch (e) {
      if (e instanceof ApiError && Object.keys(e.fieldErrors).length) {
        let matched = false
        for (const field of FIELDS) {
          const messages = e.messagesFor(field)
          if (messages.length) {
            setError(field, { message: messages[0] })
            matched = true
          }
        }
        if (!matched) setError('root', { message: Object.values(e.fieldErrors)[0]?.[0] ?? e.message })
      } else {
        setError('root', { message: e instanceof Error ? e.message : 'Could not save.' })
      }
    }
  })

  return (
    <form onSubmit={submit} className="space-y-5 rounded-3xl border border-slate-200/80 bg-white/90 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_8px_24px_-12px_rgb(15_23_42/0.08)] p-6 sm:p-8" noValidate>
      <Field label="Job title" {...register('title')} error={errors.title?.message} />

      <div className="space-y-1">
        <label htmlFor="description" className="block text-sm font-medium text-slate-700">
          Job description
        </label>
        <textarea
          id="description"
          rows={10}
          aria-invalid={!!errors.description}
          className="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm transition placeholder:text-slate-400 focus:border-brand-400 focus:outline-none focus:ring-4 focus:ring-brand-500/15 aria-invalid:border-red-400"
          placeholder="Responsibilities, requirements, nice-to-haves…"
          {...register('description')}
        />
        {errors.description && <p className="text-sm text-red-600">{errors.description.message}</p>}
      </div>

      {variant === 'posting' && (
        <div className="grid gap-4 sm:grid-cols-3">
          <div className="space-y-1">
            <label htmlFor="location_type" className="block text-sm font-medium text-slate-700">
              Work type
            </label>
            <select
              id="location_type"
              className="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm transition placeholder:text-slate-400 focus:border-brand-400 focus:outline-none focus:ring-4 focus:ring-brand-500/15 aria-invalid:border-red-400"
              {...register('location_type')}
            >
              <option value="">Not specified</option>
              <option value="onsite">On-site</option>
              <option value="remote">Remote</option>
              <option value="hybrid">Hybrid</option>
            </select>
          </div>
          <Field label="Location" placeholder="e.g. Ahmedabad" {...register('location')} error={errors.location?.message} />
          <Field
            label="Minimum experience (years)"
            inputMode="numeric"
            {...register('experience_min_years')}
            error={errors.experience_min_years?.message}
          />
        </div>
      )}

      <Controller
        control={control}
        name="required_skills"
        render={({ field }) => (
          <SkillInput
            label="Required skills"
            value={field.value}
            onChange={field.onChange}
            error={errors.required_skills?.message}
            hint={variant === 'posting' ? 'At least one is needed before publishing.' : 'Optional — add the skills the job asks for.'}
          />
        )}
      />
      <Controller
        control={control}
        name="preferred_skills"
        render={({ field }) => (
          <SkillInput
            label="Preferred skills (nice to have)"
            value={field.value}
            onChange={field.onChange}
            error={errors.preferred_skills?.message}
          />
        )}
      />

      {errors.root && (
        <p role="alert" className="text-sm text-red-600">
          {errors.root.message}
        </p>
      )}
      <div className="flex justify-end">
        <button type="submit" className={btn.primary} disabled={formState.isSubmitting}>
          {formState.isSubmitting ? 'Saving…' : submitLabel}
        </button>
      </div>
    </form>
  )
}
