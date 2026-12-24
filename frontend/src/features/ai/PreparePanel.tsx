import { useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { Icon } from '../../components/icons'
import { formatDate } from '../../lib/format'
import { btn, card } from '../../lib/styles'
import type { Analysis } from '../analyses/hooks'
import { SECTION_LABEL } from '../resumes/hooks'
import { AiFailedNote, AiLabel, AiNotReady, AiWriting } from './components'
import {
  aiErrorMessage,
  isWritingAi,
  useAiStatus,
  useAnalysisAi,
  useCreateGeneration,
  useDismissSuggestions,
  type AiGeneration,
  type AiStatus,
  type Suggestion,
} from './hooks'

/**
 * "Prepare with AI" under a finished analysis: practice questions and clearer resume wording.
 * Hidden when AI writing is switched off, unless something was already written for this analysis.
 */
export default function PreparePanel({ run }: { run: Analysis }) {
  const { data: status } = useAiStatus()
  const { data } = useAnalysisAi(run.id, status !== undefined)
  if (!status || !data) return null

  const sets = data.interview_sets
  const ownResume = run.resume.id !== null
  if (!status.enabled && sets.length === 0 && !data.suggestions) return null

  return (
    <section aria-labelledby="prepare-title" className="space-y-5">
      <div>
        <p className="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-[0.18em] text-brand-600">
          <Icon name="sparkles" className="size-3.5" /> Prepare with AI
        </p>
        <h2 id="prepare-title" className="font-display text-3xl text-ink-900">
          Get ready for this job
        </h2>
        <p className="mt-1 max-w-3xl text-slate-600">
          A language model writes these from the analysis above: what the job asks for, what your resume shows, and what it
          doesn’t. It only words things and adds no facts about you. Read everything before you use it.
        </p>
      </div>
      <div className={`grid gap-5 ${ownResume ? 'lg:grid-cols-2' : ''}`}>
        <PracticeCard run={run} status={status} sets={sets} />
        {ownResume && <WordingCard run={run} status={status} generation={data.suggestions} />}
      </div>
      {data.suggestions?.status === 'completed' && <SuggestionList generation={data.suggestions} />}
    </section>
  )
}

/** Just the practice card, for an application at the interview stage. Hidden when AI writing is off and no set exists. */
export function InterviewPrep({ run }: { run: Analysis }) {
  const { data: status } = useAiStatus()
  const { data } = useAnalysisAi(run.id, status !== undefined)
  if (!status || !data) return null
  if (!status.enabled && data.interview_sets.length === 0) return null
  return <PracticeCard run={run} status={status} sets={data.interview_sets} />
}

function PracticeCard({ run, status, sets }: { run: Analysis; status: AiStatus; sets: AiGeneration[] }) {
  const navigate = useNavigate()
  const create = useCreateGeneration()
  const error = aiErrorMessage(create.error)

  return (
    <div className="grain relative isolate overflow-hidden rounded-2xl bg-ink-950 p-5 text-white sm:p-6">
      <div
        className="pointer-events-none absolute -right-12 -top-12 -z-10 size-44 rounded-full bg-brand-500/40 blur-3xl"
        aria-hidden="true"
      />
      <div className="pointer-events-none absolute -bottom-16 left-6 -z-10 size-40 rounded-full bg-match-400/15 blur-3xl" aria-hidden="true" />
      <p className="flex items-center gap-2 font-semibold">
        <Icon name="users" className="size-4 text-match-300" /> Practise for the interview
      </p>
      <p className="mt-2 text-sm leading-relaxed text-white/65">
        Seven questions for this job: technical, behavioural and scenario. They aim at what the job asks for and what your
        resume doesn’t show yet, each with what a strong answer covers.
      </p>

      {sets.length > 0 && (
        <ul className="mt-4 space-y-2">
          {sets.slice(0, 3).map((s) => (
            <li key={s.id}>
              <Link
                to={`/candidate/practice/${s.id}`}
                className="flex items-center justify-between gap-3 rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-xs text-white/70 transition hover:border-white/25 hover:text-white"
              >
                <span>
                  Set from {formatDate(s.created_at)} ·{' '}
                  {isWritingAi(s) ? (
                    <span className="text-match-300">being written…</span>
                  ) : s.status === 'failed' ? (
                    <span className="text-amber-300">nothing written</span>
                  ) : (
                    <>
                      <span className="font-semibold text-white">{s.practiced_count ?? 0}</span> of {s.questions_count ?? 0} practised
                    </>
                  )}
                </span>
                <Icon name="arrowRight" className="size-3.5 shrink-0" />
              </Link>
            </li>
          ))}
        </ul>
      )}

      <div className="mt-5">
        {status.ready ? (
          <button
            className={`${btn.glow} px-5! py-2.5!`}
            disabled={create.isPending}
            onClick={() =>
              create.mutate(
                { kind: 'interview_questions', analysisId: run.id },
                { onSuccess: (g) => navigate(`/candidate/practice/${g.id}`) },
              )
            }
          >
            {create.isPending ? 'Starting…' : sets.length > 0 ? 'Write a new set' : 'Write practice questions'}
            <Icon name="arrowRight" className="size-4" />
          </button>
        ) : status.enabled ? (
          <p className="rounded-xl border border-white/10 bg-white/5 p-3 text-xs text-white/70">{status.message}</p>
        ) : null}
        {error && (
          <p role="alert" className="mt-2 text-xs text-red-300">
            {error}
          </p>
        )}
      </div>
    </div>
  )
}

function WordingCard({ run, status, generation }: { run: Analysis; status: AiStatus; generation: AiGeneration | null }) {
  const create = useCreateGeneration()
  const error = aiErrorMessage(create.error)
  const start = () => create.mutate({ kind: 'resume_suggestions', analysisId: run.id })

  return (
    <div className={`flex flex-col p-5 sm:p-6 ${card}`}>
      <p className="flex items-center gap-2 font-semibold text-ink-900">
        <Icon name="text" className="size-4 text-brand-500" /> Clearer wording for your resume
      </p>
      <p className="mt-2 text-sm leading-relaxed text-slate-600">
        Up to five lines from your experience and projects, reworded to lead with what you did and the skills this job asks for.
        Numbers and skills stay as you wrote them. A placeholder like <span className="font-medium">[number of users]</span> is
        yours to fill in or delete.
      </p>
      <div className="mt-auto space-y-3 pt-5">
        {isWritingAi(generation) && <AiWriting title="Rewording your lines…" />}
        {generation?.status === 'failed' && <AiFailedNote message={generation.error_message} />}
        {generation?.status === 'completed' && (
          <p className="text-sm text-slate-500">
            {(generation.suggestions?.length ?? 0) === 0
              ? 'No suggestions this time: your lines may already be clear, or none could be reworded without changing the facts.'
              : 'Suggestions are below.'}
          </p>
        )}
        {status.ready ? (
          !isWritingAi(generation) && (
            <button className={generation ? btn.secondary : btn.primary} disabled={create.isPending} onClick={start}>
              <Icon name={generation ? 'refresh' : 'sparkles'} className="size-4" />
              {create.isPending ? 'Starting…' : generation ? 'Suggest again' : 'Suggest clearer wording'}
            </button>
          )
        ) : status.enabled ? (
          <AiNotReady status={status} />
        ) : null}
        {error && (
          <p role="alert" className="text-xs text-red-600">
            {error}
          </p>
        )}
      </div>
    </div>
  )
}

function SuggestionList({ generation }: { generation: AiGeneration }) {
  const dismiss = useDismissSuggestions()
  const [showDismissed, setShowDismissed] = useState(false)
  const all = generation.suggestions ?? []
  const shown = all.filter((s) => !s.dismissed)
  const hidden = all.filter((s) => s.dismissed)
  const dismissedIndexes = hidden.map((s) => s.index)
  const setDismissed = (index: number, on: boolean) =>
    dismiss.mutate({
      id: generation.id,
      dismissed: on ? [...dismissedIndexes, index] : dismissedIndexes.filter((i) => i !== index),
    })

  if (all.length === 0) return null

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h3 className="font-display text-2xl text-ink-900">Suggested wording</h3>
        <AiLabel generation={generation} />
      </div>
      <p className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50/70 p-3 text-sm text-amber-900">
        <Icon name="info" className="mt-0.5 size-4 shrink-0" />
        Check that each one still says exactly what you did. A model can make a role sound bigger than it was, for example
        “designed” where you “worked on a team that made”. Edit it before you copy it, or dismiss it.
      </p>
      {shown.length === 0 ? (
        <p className="text-sm text-slate-500">You’ve dismissed every suggestion.</p>
      ) : (
        <ul className="space-y-4">
          {shown.map((s) => (
            <SuggestionCard key={s.index} suggestion={s} onDismiss={() => setDismissed(s.index, true)} busy={dismiss.isPending} />
          ))}
        </ul>
      )}
      <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-500">
        {(generation.dropped ?? 0) > 0 && (
          <span>
            {generation.dropped} {generation.dropped === 1 ? 'suggestion was' : 'suggestions were'} left out because{' '}
            {generation.dropped === 1 ? 'it' : 'they'} changed a number or a skill.
          </span>
        )}
        {hidden.length > 0 && (
          <button type="button" className={`${btn.link} text-xs!`} onClick={() => setShowDismissed((v) => !v)} aria-expanded={showDismissed}>
            {showDismissed ? 'Hide dismissed' : `Show dismissed (${hidden.length})`}
          </button>
        )}
      </div>
      {showDismissed && hidden.length > 0 && (
        <ul className="space-y-2">
          {hidden.map((s) => (
            <li key={s.index} className="flex items-center justify-between gap-3 rounded-xl bg-slate-50 px-3 py-2 text-sm text-slate-500">
              <span className="min-w-0 truncate">{s.rewrite}</span>
              <button type="button" className={`${btn.link} shrink-0 text-xs!`} disabled={dismiss.isPending} onClick={() => setDismissed(s.index, false)}>
                Bring back
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

function SuggestionCard({ suggestion: s, onDismiss, busy }: { suggestion: Suggestion; onDismiss: () => void; busy: boolean }) {
  const [text, setText] = useState(s.rewrite)
  const [copied, setCopied] = useState(false)
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(text)
      setCopied(true)
      window.setTimeout(() => setCopied(false), 2000)
    } catch {
      setCopied(false)
    }
  }
  const id = `suggestion-${s.index}`

  return (
    <li className={`p-4 sm:p-5 ${card}`}>
      <p className="text-[11px] font-medium uppercase tracking-[0.12em] text-slate-400">{SECTION_LABEL[s.section] ?? s.section}</p>
      <div className="mt-3 grid gap-4 md:grid-cols-2">
        <div>
          <p className="text-xs font-medium text-slate-500">Your line</p>
          <p className="mt-1 border-l-2 border-slate-200 pl-3 text-sm leading-relaxed text-slate-600">{s.original}</p>
        </div>
        <div>
          <label htmlFor={id} className="text-xs font-medium text-brand-700">
            Suggested <span className="font-normal text-slate-400">(edit it here before copying)</span>
          </label>
          <textarea
            id={id}
            className="mt-1 block w-full resize-y rounded-xl border border-brand-200 bg-brand-50/40 px-3 py-2 text-sm leading-relaxed text-ink-900 focus:border-brand-400 focus:outline-none focus:ring-4 focus:ring-brand-500/15"
            rows={3}
            maxLength={600}
            value={text}
            onChange={(e) => setText(e.target.value)}
          />
        </div>
      </div>
      {s.why && <p className="mt-3 text-sm text-slate-500">{s.why}</p>}
      <div className="mt-4 flex flex-wrap items-center gap-2">
        <button type="button" className={btn.secondary} onClick={copy}>
          <Icon name={copied ? 'check' : 'file'} className="size-4" /> {copied ? 'Copied' : 'Copy'}
        </button>
        {text !== s.rewrite && (
          <button type="button" className={`${btn.link} text-xs!`} onClick={() => setText(s.rewrite)}>
            Undo my edits
          </button>
        )}
        <button type="button" className={`${btn.link} ml-auto text-xs! text-slate-500!`} disabled={busy} onClick={onDismiss}>
          Dismiss
        </button>
      </div>
      <span className="sr-only" aria-live="polite">
        {copied ? 'Copied to the clipboard' : ''}
      </span>
    </li>
  )
}
