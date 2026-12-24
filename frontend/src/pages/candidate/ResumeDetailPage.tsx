import { useState } from 'react'
import { Link, useParams } from 'react-router'
import SkillInput from '../../components/SkillInput'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton, StatusBadge } from '../../components/ui'
import { EvidenceQuote, WorkingCard } from '../../features/analyses/components'
import {
  LEVEL_LABEL,
  SECTION_LABEL,
  WARNING_TEXT,
  isReading,
  isStuck,
  useAddSkill,
  useRemoveSkill,
  useRestoreAllSkills,
  useResume,
  useRetryParse,
  useSetSkillHidden,
  type Resume,
  type ResumeSkill,
} from '../../features/resumes/hooks'
import { ApiError } from '../../lib/api'
import { formatDate } from '../../lib/format'
import { btn, card } from '../../lib/styles'

/** One resume (/candidate/resumes/:id): what was read from it, and the candidate's corrections. */
export default function ResumeDetailPage() {
  const id = Number(useParams().id)
  const { data: resume, isLoading, error } = useResume(id)

  if (isLoading) {
    return (
      <div className="space-y-6" aria-busy="true">
        <Skeleton className="h-12 w-1/2" />
        <Skeleton className="h-64 w-full rounded-[28px]" />
      </div>
    )
  }
  if (error) {
    return error instanceof ApiError && error.status === 404 ? (
      <EmptyState title="This resume isn’t available">It may have been deleted.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!resume) return null

  return (
    <article className="space-y-8">
      <PageHeader
        eyebrow="Resume"
        title={resume.original_filename.replace(/\.pdf$/i, '')}
        subtitle={
          <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <StatusBadge status={resume.parse_status} />
            <span>
              {resume.page_count ? `${resume.page_count} ${resume.page_count === 1 ? 'page' : 'pages'} · ` : ''}uploaded{' '}
              {formatDate(resume.updated_at)}
            </span>
          </span>
        }
        actions={
          <>
            <Link to="/candidate/resumes" className={btn.secondary}>
              All resumes
            </Link>
            <a href={resume.file_url} target="_blank" rel="noopener" referrerPolicy="same-origin" className={btn.secondary}>
              <Icon name="file" className="size-4" /> View PDF
            </a>
          </>
        }
      />

      {isReading(resume) ? (
        <WorkingCard
          title={
            <>
              Reading your <em className="text-gradient pr-1">resume</em>
            </>
          }
          steps={['Taking the text out of your PDF', 'Finding sections and skills', 'Keeping a quote for every skill']}
        >
          <p className="mt-4 text-xs text-white/45">Usually a few seconds. The page updates by itself.</p>
          {isStuck(resume) && <ReadNow resume={resume} />}
        </WorkingCard>
      ) : resume.parse_status === 'failed' ? (
        <ReadFailed resume={resume} />
      ) : (
        <Parsed resume={resume} />
      )}
    </article>
  )
}

function ReadNow({ resume }: { resume: Resume }) {
  const retry = useRetryParse()
  return (
    <div className="mt-5 rounded-xl border border-white/10 bg-white/5 p-3 text-sm text-white/70">
      <p>This is taking longer than usual.</p>
      <button
        className={`${btn.glow} mt-3 px-4! py-2!`}
        disabled={retry.isPending}
        onClick={() => retry.mutate(resume.id)}
      >
        <Icon name="refresh" className="size-4" /> Read it now
      </button>
    </div>
  )
}

function ReadFailed({ resume }: { resume: Resume }) {
  const retry = useRetryParse()
  return (
    <div className={`flex flex-col items-start gap-5 p-6 sm:flex-row sm:p-8 ${card}`}>
      <span className="grid size-12 shrink-0 place-items-center rounded-2xl bg-amber-50 text-amber-600 ring-1 ring-amber-200">
        <Icon name="info" />
      </span>
      <div className="space-y-4">
        <div>
          <h2 className="font-display text-2xl text-ink-900">We couldn’t read this file</h2>
          <p className="mt-1 max-w-2xl text-slate-600">{resume.parse_error}</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <button className={btn.primary} disabled={retry.isPending} onClick={() => retry.mutate(resume.id)}>
            <Icon name="refresh" className="size-4" /> {retry.isPending ? 'Starting…' : 'Try again'}
          </button>
          <Link to="/candidate/resumes" className={btn.secondary}>
            Replace the file
          </Link>
        </div>
        <ErrorNote error={retry.error} />
      </div>
    </div>
  )
}

function Parsed({ resume }: { resume: Resume }) {
  const facts = [
    { label: 'Highest education', value: resume.education_level ? LEVEL_LABEL[resume.education_level] : 'Not found' },
    { label: 'Certifications', value: resume.certifications.length ? resume.certifications.join(', ') : 'None found' },
    { label: 'Skills used for matching', value: String(resume.skills?.filter((s) => !s.hidden).length ?? 0) },
  ]
  return (
    <div className="space-y-8">
      {resume.warnings.length > 0 && (
        <ul className="space-y-2">
          {resume.warnings.map((w) => (
            <li key={w} className="flex gap-2 rounded-xl border border-brand-200/70 bg-brand-50/60 px-3.5 py-2.5 text-sm text-brand-900">
              <Icon name={w === 'personal_details_removed' ? 'shield' : 'info'} className="mt-0.5 size-4 shrink-0 text-brand-500" />
              {WARNING_TEXT[w] ?? w}
            </li>
          ))}
        </ul>
      )}

      <dl className="grid gap-px overflow-hidden rounded-2xl border border-slate-200 bg-slate-200 sm:grid-cols-3">
        {facts.map((f) => (
          <div key={f.label} className="bg-white/90 px-5 py-4">
            <dt className="text-xs uppercase tracking-[0.14em] text-slate-400">{f.label}</dt>
            <dd className="mt-1 font-medium text-ink-900">{f.value}</dd>
          </div>
        ))}
      </dl>

      <SkillReview resume={resume} />

      {resume.sections && resume.sections.length > 0 && (
        <details className={`group p-5 sm:p-6 ${card}`}>
          <summary className="flex cursor-pointer list-none items-center justify-between gap-3 font-semibold text-ink-900">
            What we read from the PDF
            <Icon name="chevronDown" className="size-4 text-slate-400 transition group-open:rotate-180" />
          </summary>
          <div className="mt-5 space-y-5">
            {resume.sections.map((s, i) => (
              <section key={`${s.type}-${i}`}>
                <h3 className="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">
                  {s.heading ?? SECTION_LABEL[s.type] ?? s.type}
                  <span className="ml-2 font-normal normal-case tracking-normal text-slate-400">
                    read as {SECTION_LABEL[s.type] ?? s.type}
                    {s.page ? ` · page ${s.page}` : ''}
                  </span>
                </h3>
                <p className="mt-1.5 whitespace-pre-line text-sm leading-6 text-slate-700">{s.text}</p>
              </section>
            ))}
          </div>
        </details>
      )}

      <div className="relative overflow-hidden rounded-2xl bg-ink-950 p-6 text-white sm:flex sm:items-center sm:justify-between sm:gap-6">
        <div className="pointer-events-none absolute -left-10 -top-16 size-44 rounded-full bg-brand-500/40 blur-3xl" aria-hidden="true" />
        <div className="relative">
          <p className="font-display text-2xl">Ready to compare?</p>
          <p className="mt-1 text-sm text-white/60">Open a job or one of your targets and choose “Analyse my resume”.</p>
        </div>
        <div className="relative mt-4 flex flex-wrap gap-2 sm:mt-0">
          <Link to="/candidate/jobs" className={`${btn.glow} px-5! py-2.5!`}>
            Browse jobs
          </Link>
          <Link to="/candidate/targets" className={`${btn.ghostDark} px-5! py-2.5!`}>
            My targets
          </Link>
        </div>
      </div>
    </div>
  )
}

type Group = { key: string; title: string; hint: string; skills: ResumeSkill[]; chip: string }

function SkillReview({ resume }: { resume: Resume }) {
  const skills = resume.skills ?? []
  const add = useAddSkill(resume.id)
  const [selectedId, setSelectedId] = useState<number | null>(null)

  const visible = skills.filter((s) => !s.hidden)
  const groups: Group[] = [
    {
      key: 'strong',
      title: 'Shown with evidence',
      hint: 'Used in work experience, a project or a certification. Counts fully.',
      skills: visible.filter((s) => s.source === 'extracted' && s.strength === 'strong'),
      chip: 'border-match-400/40 bg-teal-50 text-ink-900',
    },
    {
      key: 'weak',
      title: 'Listed only',
      hint: 'Only in a skills list or summary. Counts half until a line shows where you used it.',
      skills: visible.filter((s) => s.source === 'extracted' && s.strength !== 'strong'),
      chip: 'border-brand-200 bg-brand-50 text-brand-900',
    },
    {
      key: 'added',
      title: 'Added by you',
      hint: 'Not found in the text, so they count as listed.',
      skills: visible.filter((s) => s.source === 'candidate'),
      chip: 'border-dashed border-slate-300 bg-white text-slate-700',
    },
    {
      key: 'hidden',
      title: 'Left out by you',
      hint: 'Not counted in any match. Your PDF isn’t changed. Select one to put it back.',
      skills: skills.filter((s) => s.hidden),
      chip: 'border-slate-200 bg-slate-50 text-slate-400 line-through',
    },
  ]
  const fallback = groups[0].skills[0] ?? groups[1].skills[0] ?? groups[2].skills[0]
  const selected = skills.find((s) => s.id === selectedId) ?? fallback
  const addError = add.error instanceof ApiError ? (add.error.messagesFor('name')[0] ?? add.error.message) : undefined

  return (
    <section className={`overflow-hidden ${card}`}>
      <div className="border-b border-slate-200/70 p-5 sm:p-6">
        <h2 className="font-display text-3xl text-ink-900">Check your skills</h2>
        <p className="mt-1 max-w-2xl text-sm text-slate-600">
          Select a skill to see the line it came from. Nothing to do if they look right. If we picked something up by mistake,
          leave it out of matching. Add anything we missed.
        </p>
      </div>
      <div className="grid lg:grid-cols-[1.4fr_1fr]">
        <div className="space-y-6 p-5 sm:p-6">
          {groups
            .filter((g) => g.skills.length > 0 || g.key === 'strong')
            .map((g) => (
              <div key={g.key}>
                <div className="flex items-baseline justify-between gap-3">
                  <h3 className="flex items-baseline gap-2 text-sm font-semibold text-ink-900">
                    {g.title} <span className="text-xs font-normal text-slate-400">{g.skills.length}</span>
                  </h3>
                  {g.key === 'hidden' && g.skills.length > 1 && <PutAllBack resumeId={resume.id} />}
                </div>
                <p className="mt-0.5 text-xs text-slate-500">{g.hint}</p>
                {g.skills.length === 0 ? (
                  <p className="mt-2 text-sm text-slate-400">None found.</p>
                ) : (
                  <ul className="mt-3 flex flex-wrap gap-1.5">
                    {g.skills.map((s) => (
                      <li key={s.id}>
                        <button
                          type="button"
                          onClick={() => setSelectedId(s.id)}
                          aria-pressed={selected?.id === s.id}
                          className={`rounded-lg border px-2.5 py-1 text-sm font-medium transition duration-200 hover:-translate-y-0.5 ${g.chip} ${
                            selected?.id === s.id ? 'ring-2 ring-brand-500 ring-offset-1' : ''
                          }`}
                        >
                          {s.name}
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            ))}
          <SkillInput
            label="Add a skill we missed"
            value={[]}
            max={1}
            onChange={(names) => names[0] && add.mutate(names[0], { onSuccess: (s) => setSelectedId(s.id) })}
            error={addError}
            hint="Pick a suggestion or type your own and press Enter."
          />
        </div>
        <div className="border-t border-slate-200/70 bg-slate-50/70 p-5 sm:p-6 lg:border-l lg:border-t-0">
          {selected ? (
            // onKeep pins the panel to this skill, so after "Leave out" the same spot offers "Put it back"
            // instead of moving on to the next skill (which made repeat clicks hide one skill after another).
            <SkillDetail resumeId={resume.id} skill={selected} onKeep={setSelectedId} />
          ) : (
            <p className="text-sm text-slate-500">No skills yet.</p>
          )}
        </div>
      </div>
    </section>
  )
}

function PutAllBack({ resumeId }: { resumeId: number }) {
  const restore = useRestoreAllSkills(resumeId)
  return (
    <button
      type="button"
      className="inline-flex items-center gap-1 text-xs font-semibold text-brand-700 hover:text-brand-900 disabled:opacity-50"
      disabled={restore.isPending}
      onClick={() => restore.mutate()}
    >
      <Icon name="refresh" className="size-3.5" /> {restore.isPending ? 'Putting back…' : 'Put them all back'}
    </button>
  )
}

function SkillDetail({ resumeId, skill, onKeep }: { resumeId: number; skill: ResumeSkill; onKeep: (id: number) => void }) {
  const setHidden = useSetSkillHidden(resumeId)
  const remove = useRemoveSkill(resumeId)
  const busy = setHidden.isPending || remove.isPending
  const toggle = (hidden: boolean) => {
    onKeep(skill.id)
    setHidden.mutate({ id: skill.id, hidden })
  }

  const explain = skill.hidden
    ? 'You left this out, so it isn’t counted in any match. Your PDF isn’t changed.'
    : skill.source === 'candidate'
      ? 'You added this. There’s no quote from your resume, so matching counts it as listed. Mention it in a line about your work for full credit.'
      : skill.strength === 'strong'
        ? `Found ${skill.mentions} ${skill.mentions === 1 ? 'time' : 'times'}, including in a line that shows you used it.`
        : 'Found only in a list or summary. A line about where you used it would count fully.'

  return (
    <div key={skill.id} className="animate-fade-up space-y-4">
      <div>
        <p className="text-xs uppercase tracking-[0.14em] text-slate-400">{skill.category ?? 'skill'}</p>
        <h3 className="font-display text-3xl text-ink-900">{skill.name}</h3>
        <p className="mt-1 text-sm text-slate-600">{explain}</p>
      </div>
      {skill.evidence.length > 0 && (
        <div className="space-y-3">
          {skill.evidence.map((e) => (
            <EvidenceQuote key={e.text} evidence={e} tone={skill.strength === 'strong' ? 'border-match-400' : 'border-brand-300'} />
          ))}
        </div>
      )}
      <div className="flex flex-wrap gap-2 pt-1">
        {skill.source === 'candidate' ? (
          <button className={btn.danger} disabled={busy} onClick={() => remove.mutate(skill.id)}>
            <Icon name="trash" className="size-4" /> Remove
          </button>
        ) : skill.hidden ? (
          <button className={btn.primary} disabled={busy} onClick={() => toggle(false)}>
            <Icon name="refresh" className="size-4" /> Put it back
          </button>
        ) : (
          <button className={btn.secondary} disabled={busy} onClick={() => toggle(true)}>
            <Icon name="x" className="size-4" /> Leave out of matching
          </button>
        )}
      </div>
      {skill.source !== 'candidate' && !skill.hidden && (
        <p className="text-xs leading-5 text-slate-500">
          Only if this was picked up by mistake, for example a word that isn’t really a skill, or a skill you don’t have. Skills
          you really have should stay in: leaving one out lowers your match.
        </p>
      )}
      <ErrorNote error={setHidden.error ?? remove.error} />
    </div>
  )
}
