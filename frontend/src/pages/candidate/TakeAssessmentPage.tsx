import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { Link, Navigate, useParams } from 'react-router'
import { FullPageMessage } from '../../auth/guards'
import { useMe } from '../../auth/useAuth'
import { Icon } from '../../components/icons'
import CameraPicture from '../../features/assessments/camera/CameraPicture'
import { CAMERA_HELP } from '../../features/assessments/camera/camera'
import { useCamera } from '../../features/assessments/camera/useCamera'
import { LogoMark } from '../../components/Logo'
import { formatCountdown, isAnswered, isChoice, QUESTION_TYPE_LABEL, timeTone } from '../../features/assessments/format'
import {
  useMyAssessment,
  useNextQuestion,
  useSubmitAssessment,
  type AnswerValue,
  type Attempt,
  type PaperQuestion,
} from '../../features/assessments/hooks'
import { windowId } from '../../features/assessments/monitoring'
import { leaveFullScreen, useMonitor } from '../../features/assessments/useMonitor'
import { useAutosave, type SaveState } from '../../features/assessments/useAutosave'
import { ApiError } from '../../lib/api'
import { formatDateTime } from '../../lib/format'
import { btn, input } from '../../lib/styles'

/**
 * Taking an assessment (/candidate/assessments/:id/take): one question at a time, on its own page
 * without the app's menus. The timer is the server's; answers save as they're given; when time
 * runs out, what's saved is submitted. In an interview round the server sends only the current
 * question, and there is no way back to an earlier one.
 */
export default function TakeAssessmentPage() {
  const id = Number(useParams().id)
  const { data, isLoading, error } = useMyAssessment(id)

  if (isLoading) return <FullPageMessage text="Loading your assessment…" loading />
  if (error) {
    return (
      <FullPageMessage
        text={error instanceof ApiError && error.status === 404 ? 'This assessment isn’t available.' : `Couldn’t load the assessment: ${error.message}`}
      />
    )
  }
  if (!data) return null
  const { attempt, offset } = data

  if (attempt.status === 'invited' || attempt.status === 'expired') return <Navigate to={`/candidate/assessments/${id}`} replace />
  if (attempt.status === 'submitted') return <Finished attempt={attempt} />
  return <Paper attempt={attempt} offset={offset} />
}

/** The server's time now, ticking. */
function useServerNow(offset: number) {
  const [now, setNow] = useState(() => Date.now() + offset)
  useEffect(() => {
    const tick = window.setInterval(() => setNow(Date.now() + offset), 250)
    return () => window.clearInterval(tick)
  }, [offset])
  return now
}

function Paper({ attempt, offset }: { attempt: Attempt; offset: number }) {
  const questions = attempt.questions ?? []
  const [answers, setAnswers] = useState<Record<number, AnswerValue>>(() =>
    Object.fromEntries((attempt.answers ?? []).map((a) => [a.position, { selected_options: a.selected_options, text: a.text }])),
  )
  const [current, setCurrent] = useState(0)
  const [reviewing, setReviewing] = useState(false)
  const [closedMessage, setClosedMessage] = useState<string | null>(null)
  const [submitError, setSubmitError] = useState<string | null>(null)
  const submit = useSubmitAssessment(attempt.id)
  const submitting = useRef(false)
  const onClosed = useCallback((message: string) => setClosedMessage(message), [])
  const monitor = useMonitor(attempt.id, attempt.monitored, reviewing ? undefined : questions[current]?.position)
  const { flush: flushMonitor } = monitor
  const camera = useCamera(attempt.monitored && attempt.camera, monitor.note, monitor.onPrompt)
  const { flush: flushCamera } = camera
  const thisWindow = attempt.monitored ? windowId(attempt.id) : undefined
  const autosave = useAutosave(attempt.id, onClosed, thisWindow, monitor.movedElsewhere)
  const now = useServerNow(offset)
  const deadline = attempt.deadline_at ? new Date(attempt.deadline_at).getTime() : now
  const left = deadline - now
  const tone = timeTone(left)
  const answeredCount = questions.filter((q) => isAnswered(q, answers[q.position])).length
  const question = questions[current]

  // An interview round: `questions` holds only the current one.
  const oneByOne = attempt.one_at_a_time
  const total = oneByOne ? (attempt.question_count ?? 1) : questions.length
  const index = oneByOne ? (question?.position ?? 0) : current
  const isLast = index >= total - 1
  const next = useNextQuestion(attempt.id)
  const [moving, setMoving] = useState(false)
  const [moveError, setMoveError] = useState<string | null>(null)

  const moveOn = async (position: number) => {
    if (moving || submitting.current) return
    setMoving(true)
    setMoveError(null)
    try {
      if (!(await autosave.flush())) {
        setMoveError('Your answer hasn’t saved yet. Check your connection, then try again.')
        return
      }
      await next.mutateAsync({ position, window: thisWindow })
      window.scrollTo({ top: 0 })
    } catch (e) {
      if (!(e instanceof ApiError)) setMoveError('Couldn’t reach the server. Check your connection, then try again.')
      else if (e.messagesFor('window').length) monitor.movedElsewhere()
      else if (e.messagesFor('answer').length) onClosed(e.messagesFor('answer')[0])
      // "position": it moved on already, and the page is loading where it is now.
      else if (!e.messagesFor('position').length) setMoveError(e.message)
    } finally {
      setMoving(false)
    }
  }

  const finish = useCallback(async () => {
    if (submitting.current) return
    submitting.current = true
    setSubmitError(null)
    const saved = await autosave.flush()
    if (!saved && Date.now() + offset < deadline) {
      submitting.current = false
      setSubmitError('Some answers haven’t saved yet. Check your connection, then try again.')
      return
    }
    flushCamera()
    await flushMonitor()
    submit.mutate(undefined, {
      onError: (e) => {
        submitting.current = false
        setSubmitError(e instanceof ApiError ? (Object.values(e.fieldErrors)[0]?.[0] ?? e.message) : 'Could not submit. Try again.')
      },
    })
  }, [autosave, submit, offset, deadline, flushMonitor, flushCamera])

  // Time's up: save what's waiting and submit, once.
  useEffect(() => {
    if (left <= 0 && !submitting.current) void finish()
  }, [left, finish])

  // The server closed it (time up, or submitted in another tab): show the result.
  useEffect(() => {
    if (closedMessage && !submitting.current) {
      submitting.current = true
      submit.mutate()
    }
  }, [closedMessage, submit])

  const change = (q: PaperQuestion, value: AnswerValue) => {
    setAnswers((a) => ({ ...a, [q.position]: value }))
    autosave.queue(q.position, value, isChoice(q.type) ? 0 : undefined)
  }

  const go = (index: number) => {
    setReviewing(false)
    setCurrent(Math.max(0, Math.min(questions.length - 1, index)))
    window.scrollTo({ top: 0 })
  }

  if (submit.isPending || (left <= 0 && !submit.isError)) {
    return <FullPageMessage text={left <= 0 ? 'Time is up. Submitting your answers…' : 'Submitting your answers…'} loading />
  }

  if (monitor.state === 'elsewhere') return <OpenElsewhere />
  const cameraOff = camera.needed && camera.state !== 'on'
  const gated = monitor.state !== 'ready' || cameraOff || camera.phoneInView || monitor.left || monitor.needsFullScreen

  return (
    <>
    {gated && <Gate monitor={monitor} camera={camera} left={left} tone={tone} />}
    {attempt.monitored && <Watermark />}
    {attempt.monitored && <Notice text={monitor.notice} />}
    <div
      className={`app-aurora min-h-screen text-slate-900 ${attempt.monitored ? 'print:hidden' : ''} ${gated || monitor.away ? 'blur-lg' : ''}`}
      inert={gated}
    >
      <header className="glass sticky top-0 z-40 border-b border-slate-200/60">
        <div className="mx-auto flex h-16 max-w-6xl items-center justify-between gap-3 px-4 sm:px-6">
          <div className="flex min-w-0 items-center gap-3">
            <LogoMark className="size-8 shrink-0" />
            <div className="min-w-0">
              <p className="truncate text-sm font-semibold text-ink-900">{attempt.round.title}</p>
              <p className="truncate text-xs text-slate-500">{[attempt.job?.title, attempt.job?.organization].filter(Boolean).join(' · ')}</p>
            </div>
          </div>
          <Timer left={left} tone={tone} />
          <div className="flex items-center gap-3">
            <SaveStatus states={autosave.states} lastSavedAt={autosave.lastSavedAt} />
            {(!oneByOne || isLast) && (
              <button className={`${btn.primary} px-3.5 py-2`} onClick={() => setReviewing(true)}>
                Submit
              </button>
            )}
          </div>
        </div>
        <div className="h-1 bg-slate-200/60" aria-hidden="true">
          <div className="h-full bg-linear-to-r from-match-400 to-brand-500 transition-all" style={{ width: `${((oneByOne ? index : answeredCount) / Math.max(1, total)) * 100}%` }} />
        </div>
      </header>

      <TimeAnnouncer left={left} />

      <main className="mx-auto grid max-w-6xl gap-6 px-4 py-8 sm:px-6 lg:grid-cols-[minmax(0,1fr)_16rem]">
        <div className="min-w-0 space-y-4">
          {submitError && !reviewing && (
            <p role="alert" className="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
              {submitError}{' '}
              <button className="font-semibold underline" onClick={() => void finish()}>
                Try again
              </button>
            </p>
          )}
          {reviewing ? (
            <Review
              questions={questions}
              answers={answers}
              onGo={go}
              onBack={() => setReviewing(false)}
              summary={
                oneByOne
                  ? 'This was the last question. Once you submit, you can’t change your answers.'
                  : `You’ve answered ${answeredCount} of ${questions.length} questions. Once you submit, you can’t change your answers.`
              }
              onSubmit={() => void finish()}
              error={submitError}
            />
          ) : (
            question && (
              <QuestionCard
                key={question.position}
                question={question}
                index={index}
                total={total}
                value={answers[question.position]}
                state={autosave.states[question.position]}
                onTyped={monitor.typed}
                monitored={attempt.monitored}
                onChange={(v) => change(question, v)}
                onPrevious={current > 0 ? () => go(current - 1) : undefined}
                onNext={isLast ? () => setReviewing(true) : oneByOne ? () => void moveOn(question.position) : () => go(current + 1)}
                isLast={isLast}
                oneWay={oneByOne ? { moving, error: moveError } : undefined}
              />
            )
          )}
        </div>
        <div className="h-fit space-y-4 lg:sticky lg:top-24">
          {oneByOne ? (
            <Progress index={index} total={total} />
          ) : (
            <Navigator
              questions={questions}
              answers={answers}
              states={autosave.states}
              current={reviewing ? -1 : current}
              onGo={go}
              answeredCount={answeredCount}
            />
          )}
          {camera.needed && (
            <aside className="max-w-64 rounded-3xl border border-slate-200/80 bg-white/80 p-3" aria-label="Your camera">
              <CameraPicture stream={camera.stream} />
              <p className="mt-2 px-1 text-xs leading-relaxed text-slate-500">
                Only you see this picture. It stays in this browser and isn’t saved.
              </p>
            </aside>
          )}
        </div>
      </main>
    </div>
    </>
  )
}

type GateReason = 'opening' | 'failed' | 'camera' | 'phone' | 'left' | 'screen'

const GATE_TITLE: Record<GateReason, string> = {
  opening: 'Opening your test…',
  failed: 'Couldn’t connect',
  camera: 'Turn on your camera to continue',
  phone: 'Put your phone away',
  left: 'You left the test',
  screen: 'Go full screen to continue',
}

/**
 * Covers the questions of a monitored test until it is connected, the camera it needs is on, no
 * phone is in view, they are back from another tab or program, and it is in full screen (or goes
 * on without it).
 */
function Gate({
  monitor,
  camera,
  left,
  tone,
}: {
  monitor: ReturnType<typeof useMonitor>
  camera: ReturnType<typeof useCamera>
  left: number
  tone: 'calm' | 'soon' | 'last'
}) {
  const [refused, setRefused] = useState(false)
  const heading = useRef<HTMLHeadingElement>(null)
  const why: GateReason =
    monitor.state !== 'ready'
      ? monitor.state === 'failed'
        ? 'failed'
        : 'opening'
      : camera.needed && camera.state !== 'on'
        ? 'camera'
        : camera.phoneInView
          ? 'phone'
          : monitor.left
            ? 'left'
            : 'screen'
  useEffect(() => heading.current?.focus(), [why])

  return (
    <div className="fixed inset-0 z-50 grid place-items-center overflow-y-auto bg-ink-950/60 p-6" role="dialog" aria-modal="true" aria-labelledby="gate-heading">
      <section className="w-full max-w-md rounded-[28px] bg-white p-8 text-center shadow-2xl">
        <div className="flex justify-center">
          <Timer left={left} tone={tone} />
        </div>
        <h1 id="gate-heading" ref={heading} tabIndex={-1} className="mt-5 font-display text-3xl text-ink-900 outline-none">
          {why === 'camera' && camera.state === 'starting' ? 'Starting your camera…' : GATE_TITLE[why]}
        </h1>
        {why === 'camera' && camera.state === 'starting' && (
          <p className="mt-3 text-slate-600">If your browser asks, allow the camera. The timer keeps running.</p>
        )}
        {why === 'camera' && camera.state === 'off' && (
          <>
            <p className="mt-3 text-slate-600">
              This test is taken with the camera on. Your saved answers are safe, and the timer keeps running.
            </p>
            {camera.problem && (
              <p role="alert" className="mt-3 rounded-xl bg-amber-50 px-3.5 py-2.5 text-sm text-amber-900 ring-1 ring-amber-200">
                {CAMERA_HELP[camera.problem]}
              </p>
            )}
            <button className={`${btn.primary} mt-6`} onClick={camera.turnOn}>
              Turn on the camera
            </button>
            <p className="mt-4 text-xs text-slate-500">
              If it won’t start again, what you saved is submitted when the time ends. Tell the hiring team what happened: they can allow
              a retest.
            </p>
          </>
        )}
        {why === 'phone' && (
          <>
            <p className="mt-3 text-slate-600">
              A phone seems to be in front of the camera. Phones and photos aren’t allowed in this test. The questions come back when it’s
              out of view. This is recorded for the hiring team, and the timer keeps running.
            </p>
            <p className="mt-5">
              <button className={btn.link} onClick={camera.notAPhone}>
                It isn’t a phone: go on
              </button>
              <span className="mt-1 block text-xs text-slate-500">The check can be wrong. This is recorded too.</span>
            </p>
          </>
        )}
        {why === 'left' && (
          <>
            <p className="mt-3 text-slate-600">
              Opening another tab, window or program isn’t allowed during this test. It was recorded for the hiring team, with how long you
              were away. The timer keeps running.
            </p>
            <button
              className={`${btn.primary} mt-6`}
              onClick={() => {
                monitor.comeBack()
                if (monitor.needsFullScreen) void monitor.enterFullScreen().then((ok) => setRefused(!ok))
              }}
            >
              Back to my test
            </button>
          </>
        )}
        {why === 'failed' && (
          <>
            <p className="mt-3 text-slate-600">Check your internet connection. The timer keeps running, and saved answers are safe.</p>
            <button className={`${btn.primary} mt-6`} onClick={() => void monitor.open()}>
              Try again
            </button>
          </>
        )}
        {why === 'screen' && (
          <>
            <p className="mt-3 text-slate-600">
              This test is taken in full screen. Leaving it is recorded for the hiring team, and you can always come back. The timer keeps
              running.
            </p>
            <button className={`${btn.primary} mt-6`} onClick={() => void monitor.enterFullScreen().then((ok) => setRefused(!ok))}>
              Go full screen
            </button>
            {refused && (
              <p role="alert" className="mt-3 text-sm text-amber-800">
                This browser didn’t allow full screen.
              </p>
            )}
            <p className="mt-4">
              <button className={btn.link} onClick={monitor.continueWithout}>
                Continue without full screen
              </button>
              <span className="mt-1 block text-xs text-slate-500">This is recorded too.</span>
            </p>
          </>
        )}
      </section>
    </div>
  )
}

/** Says why copying, pasting or printing did nothing. */
function Notice({ text }: { text: string | null }) {
  return (
    <div className="pointer-events-none fixed inset-x-0 bottom-6 z-40 flex justify-center px-4 print:hidden" role="status">
      {text && <p className="rounded-full bg-ink-950 px-5 py-2.5 text-center text-sm font-medium text-white shadow-xl">{text}</p>}
    </div>
  )
}

/** The candidate's name, faintly across the page, so a photo or screenshot of the test says whose it was. */
function Watermark() {
  const { data: me } = useMe()
  if (!me) return null
  return (
    <div className="pointer-events-none fixed inset-0 z-30 select-none overflow-hidden print:hidden" aria-hidden="true" data-testid="watermark">
      <div className="absolute -inset-1/4 flex -rotate-[24deg] flex-wrap content-around justify-around gap-x-20 gap-y-24">
        {Array.from({ length: 60 }, (_, i) => (
          <span key={i} className="whitespace-nowrap text-sm font-semibold text-ink-900/[0.07]">
            {me.name} · {me.email}
          </span>
        ))}
      </div>
    </div>
  )
}

function OpenElsewhere() {
  return (
    <div className="app-aurora grid min-h-screen place-items-center px-6 py-12">
      <section className="w-full max-w-lg rounded-[28px] border border-slate-200/80 bg-white/95 p-8 text-center shadow-xl">
        <h1 className="font-display text-3xl text-ink-900">Your test is open in another window</h1>
        <p className="mt-3 text-slate-600">
          A monitored test can be answered in one window at a time. Go on in the other one, or bring it back here. Saved answers are safe,
          and the timer keeps running.
        </p>
        <button className={`${btn.primary} mt-6`} onClick={() => window.location.reload()}>
          Continue here
        </button>
      </section>
    </div>
  )
}

function Timer({ left, tone }: { left: number; tone: 'calm' | 'soon' | 'last' }) {
  const style =
    tone === 'last'
      ? 'bg-red-600 text-white ring-red-700 animate-pulse'
      : tone === 'soon'
        ? 'bg-amber-100 text-amber-900 ring-amber-300'
        : 'bg-white text-ink-900 ring-slate-200'
  return (
    <div
      className={`flex shrink-0 items-center gap-2 rounded-full px-4 py-1.5 font-mono text-lg font-semibold tabular-nums shadow-sm ring-1 ${style}`}
      role="timer"
      aria-label={`Time left: ${formatCountdown(left)}`}
    >
      <Icon name="history" className="size-4" />
      {formatCountdown(left)}
    </div>
  )
}

/** Tells screen readers when 5 minutes and 1 minute are left. */
function TimeAnnouncer({ left }: { left: number }) {
  const message = left <= 60_000 ? 'One minute left.' : left <= 5 * 60_000 ? 'Five minutes left.' : ''
  return (
    <p className="sr-only" aria-live="polite">
      {message}
    </p>
  )
}

function SaveStatus({ states, lastSavedAt }: { states: Record<number, SaveState>; lastSavedAt: Date | null }) {
  const values = Object.values(states)
  const text = values.includes('error')
    ? 'Not saved: retrying'
    : values.some((s) => s === 'saving' || s === 'pending')
      ? 'Saving…'
      : lastSavedAt
        ? 'All answers saved'
        : ''
  if (!text) return null
  return (
    <p className={`hidden text-xs sm:block ${values.includes('error') ? 'font-semibold text-red-600' : 'text-slate-500'}`} aria-live="polite">
      {text}
    </p>
  )
}

function QuestionCard({
  question: q,
  index,
  total,
  value,
  state,
  onTyped,
  monitored,
  onChange,
  onPrevious,
  onNext,
  isLast,
  oneWay,
}: {
  question: PaperQuestion
  index: number
  total: number
  value: AnswerValue | undefined
  state: SaveState | undefined
  onTyped: (before: string, after: string) => void
  monitored: boolean
  onChange: (v: AnswerValue) => void
  onPrevious?: () => void
  onNext: () => void
  isLast: boolean
  /** Set when there is no way back to this question once they go on. */
  oneWay?: { moving: boolean; error: string | null }
}) {
  // Asked on the page, not in a browser dialog: a dialog would take the test out of full screen.
  const [askedAboutBlank, setAskedAboutBlank] = useState(false)
  const blank = !isAnswered(q, value)
  const askFirst = !!oneWay && !isLast && blank
  const goOn = () => (askFirst && !askedAboutBlank ? setAskedAboutBlank(true) : onNext())

  return (
    <section className={`rounded-[28px] border border-slate-200/80 bg-white/95 p-6 shadow-[0_1px_2px_rgb(15_23_42/0.04),0_20px_50px_-30px_rgb(15_23_42/0.25)] sm:p-8 ${monitored ? 'select-none' : ''}`} aria-labelledby="question-heading">
      <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
        <p className="font-semibold uppercase tracking-[0.16em] text-brand-600">
          Question {index + 1} of {total}
        </p>
        <p className="text-slate-500">
          {QUESTION_TYPE_LABEL[q.type]}
          {q.topic ? ` · ${q.topic}` : ''} · {q.marks} {q.marks === 1 ? 'mark' : 'marks'}
        </p>
      </div>
      <h1 id="question-heading" className="mt-4 whitespace-pre-line text-xl leading-relaxed text-ink-900">
        {q.body}
      </h1>

      <div className="mt-6">
        {isChoice(q.type) ? (
          <Choices question={q} chosen={value?.selected_options ?? []} onChange={(selected_options) => onChange({ selected_options })} />
        ) : (
          <Written question={q} text={value?.text ?? ''} onTyped={onTyped} onChange={(text) => onChange({ text })} />
        )}
      </div>

      {askFirst && askedAboutBlank && (
        <p role="alert" className="mt-6 rounded-xl bg-amber-50 px-3.5 py-2.5 text-sm text-amber-900 ring-1 ring-amber-200">
          You haven’t answered this question, and you can’t come back to it. Write an answer, or go on without one.
        </p>
      )}
      {oneWay?.error && (
        <p role="alert" className="mt-6 rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
          {oneWay.error}
        </p>
      )}
      <div className="mt-8 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-5">
        {oneWay ? (
          <p className="text-xs text-slate-500">{isLast ? 'This is the last question.' : 'You can’t come back to this question.'}</p>
        ) : (
          <button className={btn.secondary} onClick={onPrevious} disabled={!onPrevious}>
            Previous
          </button>
        )}
        <p className="text-xs text-slate-400" aria-live="polite">
          {state === 'saved' ? 'Saved' : state === 'error' ? 'Not saved yet: retrying' : state ? 'Saving…' : ''}
        </p>
        <button className={btn.primary} onClick={goOn} disabled={oneWay?.moving}>
          {oneWay?.moving ? 'Saving…' : isLast ? 'Review and submit' : askFirst && askedAboutBlank ? 'Go on without an answer' : 'Next'}{' '}
          <Icon name="arrowRight" className="size-4" />
        </button>
      </div>
    </section>
  )
}

function Choices({ question: q, chosen, onChange }: { question: PaperQuestion; chosen: string[]; onChange: (ids: string[]) => void }) {
  const multiple = q.type === 'multiple_choice'
  const toggle = (id: string) => onChange(multiple ? (chosen.includes(id) ? chosen.filter((c) => c !== id) : [...chosen, id]) : [id])

  return (
    <fieldset>
      <legend className="mb-3 text-sm text-slate-500">{multiple ? 'Select every answer that applies.' : 'Select one answer.'}</legend>
      <div className="space-y-2.5">
        {(q.options ?? []).map((o, i) => {
          const on = chosen.includes(o.id)
          return (
            <label
              key={o.id}
              className={`flex cursor-pointer items-start gap-3 rounded-2xl border p-4 transition ${on ? 'border-brand-400 bg-brand-50/70 ring-2 ring-brand-200' : 'border-slate-200 hover:border-slate-300 hover:bg-slate-50'}`}
            >
              <input
                type={multiple ? 'checkbox' : 'radio'}
                name={`q-${q.position}`}
                className="mt-0.5 size-4 accent-brand-600"
                checked={on}
                onChange={() => toggle(o.id)}
              />
              <span className="w-5 shrink-0 text-sm font-semibold text-slate-400">{String.fromCharCode(65 + i)}</span>
              <span className="text-[15px] text-ink-900">{o.text}</span>
            </label>
          )
        })}
      </div>
      {multiple && chosen.length > 0 && (
        <button type="button" className={`${btn.link} mt-3`} onClick={() => onChange([])}>
          Clear my choices
        </button>
      )}
    </fieldset>
  )
}

const LIMIT: Record<string, number> = { short_text: 2000, long_text: 10000, code: 20000 }

function Written({
  question: q,
  text,
  onTyped,
  onChange,
}: {
  question: PaperQuestion
  text: string
  onTyped: (before: string, after: string) => void
  onChange: (t: string) => void
}) {
  const escaped = useRef(false)
  const code = q.type === 'code'
  const limit = LIMIT[q.type] ?? 2000

  return (
    <div>
      <label htmlFor={`answer-${q.position}`} className="mb-2 block text-sm text-slate-500">
        {code ? `Your code${q.code_language ? ` (${q.code_language})` : ''}` : 'Your answer'}
      </label>
      <textarea
        id={`answer-${q.position}`}
        className={`${input} ${code ? 'min-h-80 font-mono text-[13px] leading-6' : q.type === 'long_text' ? 'min-h-64 text-[15px] leading-7' : 'min-h-28 text-[15px]'}`}
        value={text}
        maxLength={limit}
        spellCheck={!code}
        autoCapitalize={code ? 'off' : undefined}
        autoCorrect={code ? 'off' : undefined}
        aria-describedby={code ? `answer-${q.position}-hint` : undefined}
        onInput={() => (escaped.current = false)}
        onChange={(e) => {
          onTyped(text, e.target.value)
          onChange(e.target.value)
        }}
        onKeyDown={(e) => {
          if (!code) return
          // Ctrl+M as in code editors; Esc as well, but in full screen the browser takes that one.
          if (e.key === 'Escape' || (e.ctrlKey && e.key.toLowerCase() === 'm')) escaped.current = true
          if (e.key === 'Tab' && !e.shiftKey && !escaped.current) {
            e.preventDefault()
            const el = e.currentTarget
            const { selectionStart: start, selectionEnd: end } = el
            onChange(`${text.slice(0, start)}    ${text.slice(end)}`)
            requestAnimationFrame(() => el.setSelectionRange(start + 4, start + 4))
          }
        }}
      />
      <div className="mt-1.5 flex justify-between gap-3 text-xs text-slate-400">
        <span id={`answer-${q.position}-hint`}>{code ? 'Tab indents. To move on with the keyboard, press Ctrl+M, then Tab.' : ''}</span>
        <span>
          {text.length.toLocaleString()} / {limit.toLocaleString()}
        </span>
      </div>
    </div>
  )
}

function Navigator({
  questions,
  answers,
  states,
  current,
  onGo,
  answeredCount,
}: {
  questions: PaperQuestion[]
  answers: Record<number, AnswerValue>
  states: Record<number, SaveState>
  current: number
  onGo: (i: number) => void
  answeredCount: number
}) {
  return (
    <aside className="rounded-3xl border border-slate-200/80 bg-white/80 p-4" aria-label="Questions">
      <p className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
        {answeredCount} of {questions.length} answered
      </p>
      <ol className="mt-3 grid grid-cols-6 gap-1.5 sm:grid-cols-10 lg:grid-cols-5">
        {questions.map((q, i) => {
          const done = isAnswered(q, answers[q.position])
          const failed = states[q.position] === 'error'
          return (
            <li key={q.position}>
              <button
                className={`grid aspect-square w-full place-items-center rounded-xl text-sm font-semibold transition ${
                  i === current
                    ? 'bg-ink-900 text-white shadow-md'
                    : failed
                      ? 'bg-red-50 text-red-700 ring-1 ring-red-300'
                      : done
                        ? 'bg-brand-100 text-brand-800 hover:bg-brand-200'
                        : 'bg-slate-100 text-slate-500 hover:bg-slate-200'
                }`}
                onClick={() => onGo(i)}
                aria-current={i === current ? 'step' : undefined}
                aria-label={`Question ${i + 1}${done ? ', answered' : ', not answered'}${failed ? ', not saved' : ''}`}
              >
                {i + 1}
              </button>
            </li>
          )
        })}
      </ol>
      <p className="mt-4 text-xs leading-relaxed text-slate-500">
        Answers save as you go. You can move between questions and change answers until you submit or time runs out.
      </p>
    </aside>
  )
}

/** Where they are in a one-at-a-time interview. Nothing to click: there is no way back. */
function Progress({ index, total }: { index: number; total: number }) {
  return (
    <aside className="rounded-3xl border border-slate-200/80 bg-white/80 p-4" aria-label="Progress">
      <p className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
        Question {index + 1} of {total}
      </p>
      <div className="mt-3 flex gap-1.5" aria-hidden="true">
        {Array.from({ length: total }, (_, i) => (
          <span key={i} className={`h-1.5 flex-1 rounded-full ${i < index ? 'bg-brand-300' : i === index ? 'bg-ink-900' : 'bg-slate-200'}`} />
        ))}
      </div>
      <p className="mt-4 text-xs leading-relaxed text-slate-500">
        One question at a time. Your answer saves as you type. Once you go on, you can’t go back.
      </p>
    </aside>
  )
}

function Review({
  questions,
  answers,
  summary,
  onGo,
  onBack,
  onSubmit,
  error,
}: {
  questions: PaperQuestion[]
  answers: Record<number, AnswerValue>
  summary: ReactNode
  onGo: (i: number) => void
  onBack: () => void
  onSubmit: () => void
  error: string | null
}) {
  const unanswered = questions.map((q, i) => ({ q, i })).filter(({ q }) => !isAnswered(q, answers[q.position]))
  return (
    <section className="rounded-[28px] border border-slate-200/80 bg-white/95 p-6 shadow-[0_20px_50px_-30px_rgb(15_23_42/0.25)] sm:p-8" aria-labelledby="review-heading">
      <h1 id="review-heading" className="font-display text-4xl text-ink-900">
        Ready to submit?
      </h1>
      <p className="mt-2 text-slate-600">{summary}</p>
      {unanswered.length > 0 && (
        <div className="mt-5 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">
          <p className="font-semibold">Not answered yet:</p>
          <div className="mt-2 flex flex-wrap gap-1.5">
            {unanswered.map(({ q, i }) => (
              <button key={i} className="rounded-lg bg-white px-2.5 py-1 font-semibold ring-1 ring-amber-300 hover:bg-amber-100" onClick={() => onGo(i)}>
                Question {q.position + 1}
              </button>
            ))}
          </div>
        </div>
      )}
      {error && (
        <p role="alert" className="mt-4 rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
          {error}
        </p>
      )}
      <div className="mt-6 flex flex-wrap justify-between gap-3">
        <button className={btn.secondary} onClick={onBack}>
          Keep working
        </button>
        <button className={btn.primary} onClick={onSubmit}>
          <Icon name="check" className="size-4" /> Submit my answers
        </button>
      </div>
    </section>
  )
}

function Finished({ attempt }: { attempt: Attempt }) {
  useEffect(leaveFullScreen, [])
  return (
    <div className="app-aurora grid min-h-screen place-items-center px-6 py-12">
      <section className="w-full max-w-lg rounded-[28px] border border-slate-200/80 bg-white/95 p-8 text-center shadow-[0_30px_80px_-40px_rgb(57_37_139/0.45)]">
        <div className="mx-auto grid size-14 place-items-center rounded-full bg-emerald-100 text-emerald-700">
          <Icon name="check" className="size-7" />
        </div>
        <h1 className="mt-5 font-display text-4xl text-ink-900">Answers submitted</h1>
        <p className="mt-3 text-slate-600">
          {attempt.round.title} was submitted {formatDateTime(attempt.submitted_at)}
          {attempt.submitted_by === 'time_up' ? ', when the time ran out' : ''}. Every answer you saved went in.
        </p>
        <p className="mt-3 text-sm text-slate-500">
          The hiring team reads your answers and decides the next step. Marks aren’t shown here; they’ll contact you.
        </p>
        <Link to={`/candidate/applications/${attempt.application_id}`} className={`${btn.primary} mt-6`}>
          Back to your application
        </Link>
      </section>
    </div>
  )
}
