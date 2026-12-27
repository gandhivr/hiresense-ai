import { useEffect, useRef, type ReactNode } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Skeleton } from '../../components/ui'
import CameraPicture from '../../features/assessments/camera/CameraPicture'
import { CAMERA_HELP, releaseCamera } from '../../features/assessments/camera/camera'
import { stopDetector } from '../../features/assessments/camera/detector'
import { useCameraStream, useFinder } from '../../features/assessments/camera/useCamera'
import { AttemptStatusChip } from '../../features/assessments/components'
import { useMyAssessment, useStartAssessment, type Attempt } from '../../features/assessments/hooks'
import { ApiError } from '../../lib/api'
import { formatDateTime } from '../../lib/format'
import { btn, card } from '../../lib/styles'

/** An assessment before (and after) it's taken (/candidate/assessments/:id): what it is, the rules, and Start. */
export default function AssessmentIntroPage() {
  const id = Number(useParams().id)
  const { data, isLoading, error } = useMyAssessment(id)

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
      <EmptyState title="This assessment isn’t available">The invitation may have been cancelled, or the link may be wrong.</EmptyState>
    ) : (
      <ErrorNote error={error} />
    )
  }
  if (!data) return null
  const a = data.attempt

  return (
    <article className="space-y-8">
      <PageHeader
        eyebrow={[a.job?.title, a.job?.organization].filter(Boolean).join(' · ') || 'Assessment'}
        title={a.round.title}
        subtitle={<AttemptStatusChip status={a.status} viewer="candidate" />}
        actions={
          <>
            <Link to="/candidate/assessments" className={btn.secondary}>
              All assessments
            </Link>
            <Link to={`/candidate/applications/${a.application_id}`} className={btn.secondary}>
              Your application
            </Link>
          </>
        }
      />

      <div className="grid gap-6 lg:grid-cols-[1.3fr_1fr] lg:items-start">
        <section
          className="grain relative isolate overflow-hidden rounded-[28px] bg-ink-950 px-6 py-8 text-white shadow-[0_30px_80px_-40px_rgb(57_37_139/0.7)] sm:px-10"
          aria-label="This assessment"
        >
          <div
            className="absolute inset-0 -z-10 bg-[radial-gradient(50%_80%_at_90%_20%,rgb(118_89_255/0.4),transparent_70%),radial-gradient(35%_60%_at_0%_100%,rgb(45_212_191/0.18),transparent_70%)]"
            aria-hidden="true"
          />
          <div className="relative z-10">
            <p className="text-xs font-semibold uppercase tracking-[0.2em] text-match-300">{a.round.type_label} round</p>
            <div className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-3">
              <Big value={`${a.round.minutes}`} unit="minutes" />
              <Big value={a.question_count ? `${a.question_count}` : '—'} unit="questions" />
              <Big value="1" unit="attempt" />
            </div>
            {a.try_number > 1 && (a.status === 'invited' || a.status === 'in_progress') && (
              <p className="mt-6 text-sm leading-relaxed text-white/85">
                This is a retest (try {a.try_number}). It starts from the beginning. The hiring team keeps your earlier answers and can read both.
              </p>
            )}
            {a.round.instructions && (
              <div className="mt-6 rounded-2xl bg-white/5 p-4 ring-1 ring-white/10">
                <p className="text-[11px] font-semibold uppercase tracking-[0.16em] text-white/50">From the hiring team</p>
                <p className="mt-1.5 whitespace-pre-line text-sm leading-relaxed text-white/85">{a.round.instructions}</p>
              </div>
            )}
            <div className="mt-6">
              <Action attempt={a} />
            </div>
          </div>
        </section>

        <section className={`p-6 ${card}`} aria-labelledby="rules-heading">
          <h2 id="rules-heading" className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">
            Before you start
          </h2>
          <ul className="mt-4 space-y-3 text-sm leading-relaxed text-slate-700">
            <Rule icon="history">
              The timer starts when you press Start and keeps running if you close the page. Allow {a.round.minutes} minutes without
              interruptions.
            </Rule>
            {a.one_at_a_time ? (
              <>
                <Rule icon="check">
                  You see one question at a time. Answers save as you type. Once you go to the next question, you can’t go back.
                </Rule>
                <Rule icon="file">
                  Some questions may be about your resume or this job. An AI model may have helped to write them; a person on the hiring
                  team chose each one.
                </Rule>
              </>
            ) : (
              <Rule icon="check">Answers save as you go. You can move between questions and change them until you submit.</Rule>
            )}
            <Rule icon="lock">When time runs out, the answers you’ve saved are submitted for you.</Rule>
            <Rule icon="info">
              A person on the hiring team marks your written answers. An AI model may suggest marks to them, but it never decides, and it isn’t
              given your name.
            </Rule>
            <Rule icon="userCheck">Work on your own, without other people, AI tools or answers from the web. The hiring team wants to see how you think.</Rule>
            {a.monitored && (
              <>
                <Rule icon="eyeOff">
                  This test is monitored. It asks for full screen, and opening another tab, window or program isn’t allowed: the questions
                  are covered until you come back. Copying, pasting, printing and right-click are off, in your own answers too. Your name
                  appears faintly across the page.
                </Rule>
                <Rule icon="info">
                  The page records when you leave it or full screen and for how long, blocked copying, pasting or printing, the Print Screen
                  key, text that appears all at once, a second screen, and opening the test in another window. The hiring team sees this next
                  to your answers and decides what it means. Your {a.camera ? 'microphone' : 'camera, microphone'} and other tabs are never
                  used or seen, and what you tried to paste isn’t kept.
                </Rule>
                {a.camera && (
                  <Rule icon="shield">
                    <strong>Your camera has to be on the whole time.</strong> A program in your own browser looks at the picture for a phone, a
                    second person, or nobody being there. If it sees a phone, the questions are covered until it’s gone. The picture is never
                    sent, saved or shown to anyone, and nobody’s face is recognised. The hiring team only gets notes such as “a phone seemed to
                    be in view”, and is told that these can be wrong.
                  </Rule>
                )}
              </>
            )}
            <Rule icon="shield">
              We record when you start and submit, and your answers. The hiring team sees your answers and marks them; you don’t see
              marks here.
            </Rule>
          </ul>
          <p className="mt-5 text-xs text-slate-500">
            Need adjustments, such as extra time{a.camera ? ', or a test without the camera or monitoring' : a.monitored ? ' or a test without monitoring' : ''}? Ask the hiring team before you start; they can give it with the invitation.
          </p>
        </section>
      </div>
    </article>
  )
}

function Big({ value, unit }: { value: string; unit: string }) {
  return (
    <div>
      <p className="font-display text-5xl leading-none">{value}</p>
      <p className="mt-1 text-xs uppercase tracking-[0.16em] text-white/50">{unit}</p>
    </div>
  )
}

function Rule({ icon, children }: { icon: 'history' | 'check' | 'file' | 'lock' | 'userCheck' | 'shield' | 'eyeOff' | 'info'; children: ReactNode }) {
  return (
    <li className="flex gap-3">
      <Icon name={icon} className="mt-0.5 size-4 shrink-0 text-brand-500" />
      <span>{children}</span>
    </li>
  )
}

/** Turns the camera on and shows the picture, before the timer starts. */
function CameraCheck({ camera, finder }: { camera: ReturnType<typeof useCameraStream>; finder: ReturnType<typeof useFinder> }) {
  if (camera.state !== 'on') {
    return (
      <div className="max-w-md rounded-2xl bg-white/5 p-4 ring-1 ring-white/10">
        <p className="text-sm font-semibold">First, check your camera</p>
        <p className="mt-1 text-sm text-white/70">This test is taken with the camera on. Your browser will ask you to allow it.</p>
        {camera.problem && (
          <p role="alert" className="mt-3 text-sm text-amber-200">
            {CAMERA_HELP[camera.problem]}
          </p>
        )}
        <button className={`${btn.secondary} mt-4`} disabled={camera.state === 'starting'} onClick={camera.turnOn}>
          {camera.state === 'starting' ? 'Starting the camera…' : camera.problem ? 'Try again' : 'Turn on my camera'}
        </button>
      </div>
    )
  }
  return (
    <div className="flex max-w-md flex-wrap items-center gap-4 rounded-2xl bg-white/5 p-4 ring-1 ring-white/10">
      <div className="w-36 shrink-0">
        <CameraPicture stream={camera.stream} />
      </div>
      <div className="min-w-40 flex-1 text-sm">
        <p className="flex items-center gap-2 font-semibold">
          <Icon name="check" className="size-4 text-match-300" /> Your camera is on
        </p>
        <p className="mt-1 text-white/70">Sit where your face is in the picture, with light in front of you. Put your phone out of view.</p>
        <p className="mt-2 text-xs text-white/50" role="status">
          {finder === 'loading' && 'Getting the picture check ready. The first time, it downloads about 25 MB…'}
          {finder === 'ready' && 'The picture check is ready.'}
          {finder === 'failed' && 'The picture check hasn’t loaded. You can still start: the hiring team sees a note that the picture wasn’t checked.'}
        </p>
      </div>
    </div>
  )
}

function Action({ attempt: a }: { attempt: Attempt }) {
  const start = useStartAssessment(a.id)
  const navigate = useNavigate()
  const needsCamera = a.camera && a.status === 'invited'
  const camera = useCameraStream(needsCamera, false)
  const finder = useFinder(needsCamera && camera.state === 'on')
  const cameraReady = !needsCamera || (camera.state === 'on' && finder !== 'loading')
  // The test page takes the camera over; leaving any other way turns it off.
  const started = useRef(false)
  useEffect(() => {
    if (!needsCamera) return
    return () => {
      releaseCamera(started.current ? 15_000 : 0)
      if (!started.current) stopDetector()
    }
  }, [needsCamera])
  const error = start.error instanceof ApiError ? (Object.values(start.error.fieldErrors)[0]?.[0] ?? start.error.message) : null

  if (a.status === 'in_progress') {
    return (
      <div className="space-y-2">
        <p className="text-sm text-white/70">You started {formatDateTime(a.started_at)}. Time ends {formatDateTime(a.deadline_at)}.</p>
        <Link to={`/candidate/assessments/${a.id}/take`} className={btn.glow}>
          Continue <Icon name="arrowRight" className="size-4" />
        </Link>
      </div>
    )
  }
  if (a.status === 'submitted') {
    return (
      <p className="text-sm text-white/75">
        Submitted {formatDateTime(a.submitted_at)}
        {a.submitted_by === 'time_up' ? ', when the time ran out' : ''}. The hiring team reads your answers and decides the next step.
      </p>
    )
  }
  if (a.status === 'expired') {
    return (
      <p className="text-sm text-white/75">
        This invitation expired {formatDateTime(a.available_until)} without being started. If you’d still like to take it, ask the hiring
        team to send a new one.
      </p>
    )
  }

  return (
    <div className="space-y-3">
      <p className="text-sm text-white/70">Start by {formatDateTime(a.available_until)}.</p>
      {needsCamera && <CameraCheck camera={camera} finder={finder} />}
      <button
        className={btn.glow}
        disabled={start.isPending || !cameraReady}
        onClick={() => {
          if (!window.confirm(`Start now? You’ll have ${a.round.minutes} minutes, and the timer can’t be paused.`)) return
          started.current = true
          start.mutate(undefined, {
            onSuccess: () => navigate(`/candidate/assessments/${a.id}/take`),
            onError: () => (started.current = false),
          })
        }}
      >
        {start.isPending ? 'Starting…' : `Start: ${a.round.minutes} minutes`}
      </button>
      {error && (
        <p role="alert" className="text-sm text-red-300">
          {error}
        </p>
      )}
    </div>
  )
}
