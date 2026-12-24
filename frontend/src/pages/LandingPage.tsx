import { useEffect, useState, type CSSProperties, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Icon, type IconName } from '../components/icons'
import Logo from '../components/Logo'
import Orb from '../components/Orb'
import Reveal from '../components/Reveal'
import Scene from '../components/Scene'
import TiltCard from '../components/TiltCard'
import { btn } from '../lib/styles'

// Real aliases from ai-service/data/skills.json.
const ALIASES = [
  ['JS', 'JavaScript'],
  ['k8s', 'Kubernetes'],
  ['postgres', 'PostgreSQL'],
  ['golang', 'Go'],
  ['sklearn', 'scikit-learn'],
  ['gcp', 'Google Cloud Platform'],
  ['reactjs', 'React'],
  ['nodejs', 'Node.js'],
  ['MS Excel', 'Microsoft Excel'],
  ['ML', 'Machine Learning'],
  ['NLP', 'Natural Language Processing'],
  ['gh actions', 'GitHub Actions'],
]

const LEGEND = [
  { dot: 'bg-match-400 shadow-[0_0_10px_var(--color-match-400)]', label: 'Evidence in your resume' },
  { dot: 'bg-brand-400 shadow-[0_0_10px_var(--color-brand-400)]', label: 'What the job asks for' },
  { dot: 'bg-gap-400 shadow-[0_0_10px_var(--color-gap-400)]', label: 'Gap to close' },
]

function Eyebrow({ children, dark = false }: { children: ReactNode; dark?: boolean }) {
  return (
    <p className={`text-xs font-semibold uppercase tracking-[0.22em] ${dark ? 'text-match-300' : 'text-brand-600'}`}>
      {children}
    </p>
  )
}

/* ------------------------------------------------------------------ nav */

function LandingNav() {
  const [scrolled, setScrolled] = useState(false)
  useEffect(() => {
    const onScroll = () => setScrolled(window.scrollY > 24)
    onScroll()
    window.addEventListener('scroll', onScroll, { passive: true })
    return () => window.removeEventListener('scroll', onScroll)
  }, [])

  return (
    <header
      className={`fixed inset-x-0 top-0 z-50 transition-all duration-500 ${
        scrolled ? 'border-b border-white/10 bg-ink-950/90 py-3 backdrop-blur-xl' : 'py-5'
      }`}
    >
      <div className="mx-auto flex max-w-7xl items-center justify-between gap-4 px-5 sm:px-6">
        <Link to="/" aria-label="HireSense AI home">
          <Logo tone="light" />
        </Link>
        <nav className="hidden items-center gap-8 text-sm text-white/65 md:flex" aria-label="Sections">
          <a href="#how" className="transition hover:text-white">
            How it works
          </a>
          <a href="#example" className="transition hover:text-white">
            Evidence
          </a>
          <a href="#audiences" className="transition hover:text-white">
            For recruiters
          </a>
          <a href="#principles" className="transition hover:text-white">
            Principles
          </a>
        </nav>
        <div className="flex items-center gap-1 sm:gap-2">
          <Link
            to="/login"
            className="whitespace-nowrap rounded-full px-3 py-2 text-sm font-medium text-white/80 transition hover:text-white sm:px-4"
          >
            Sign in
          </Link>
          <Link to="/register" className={`${btn.glow} px-4! py-2!`}>
            Get started
          </Link>
        </div>
      </div>
    </header>
  )
}

/* ------------------------------------------------------------------ hero */

function Hero() {
  return (
    <section className="grain relative isolate min-h-[100svh] overflow-hidden bg-ink-950 text-white">
      <div
        className="absolute inset-0 -z-10 bg-[radial-gradient(55%_50%_at_72%_42%,rgb(118_89_255/0.30),transparent_70%),radial-gradient(35%_35%_at_88%_82%,rgb(45_212_191/0.16),transparent_70%),radial-gradient(50%_60%_at_0%_0%,rgb(57_37_139/0.55),transparent_70%)]"
        aria-hidden="true"
      />
      <div className="absolute inset-x-[-20%] bottom-0 -z-10 h-[38%] opacity-50" aria-hidden="true">
        <div className="grid-floor absolute inset-0" />
      </div>
      <div className="absolute inset-0 -z-10 opacity-55 md:opacity-100">
        <Scene variant="hero" />
      </div>
      {/* Keep the headline legible over the scene on smaller screens. */}
      <div
        className="absolute inset-0 -z-10 bg-[linear-gradient(90deg,rgb(6_7_26/0.85),rgb(6_7_26/0.35)_55%,transparent)] lg:bg-[linear-gradient(90deg,rgb(6_7_26/0.7),transparent_50%)]"
        aria-hidden="true"
      />

      <div className="relative z-10 mx-auto flex min-h-[100svh] max-w-7xl flex-col justify-center px-6 pb-28 pt-32">
        <div className="max-w-2xl">
          <p
            className="inline-flex animate-fade-up items-center gap-2 rounded-full border border-white/10 bg-white/5 px-3 py-1.5 text-xs font-medium text-white/75 backdrop-blur"
            style={{ animationDelay: '60ms' }}
          >
            <span className="relative flex size-2">
              <span className="absolute inset-0 animate-ping rounded-full bg-match-400 opacity-60" />
              <span className="relative size-2 rounded-full bg-match-400" />
            </span>
            Explainable resume–job matching
          </p>
          <h1 className="mt-7 font-display text-[clamp(3.3rem,8.4vw,7.25rem)] leading-[0.9] tracking-[-0.025em]">
            <span className="block animate-fade-up" style={{ animationDelay: '140ms' }}>
              See exactly
            </span>
            <span className="block animate-fade-up" style={{ animationDelay: '260ms' }}>
              why you <em className="text-gradient pr-3">match.</em>
            </span>
          </h1>
          <p
            className="mt-7 max-w-xl animate-fade-up text-lg leading-relaxed text-white/70 sm:text-xl"
            style={{ animationDelay: '380ms' }}
          >
            HireSense reads your resume and a job description, then shows the evidence behind every matched skill and
            the gaps worth closing next. Recruiters get explained shortlists. People make the decisions.
          </p>
          <div className="mt-10 flex animate-fade-up flex-wrap items-center gap-3" style={{ animationDelay: '500ms' }}>
            <Link to="/register" className={btn.glow}>
              Create a free account
              <Icon name="arrowRight" className="size-4" />
            </Link>
            <a href="#how" className={btn.ghostDark}>
              See how it works
            </a>
          </div>
          <ul
            className="mt-14 flex animate-fade-up flex-wrap gap-x-6 gap-y-2 text-xs text-white/55"
            style={{ animationDelay: '640ms' }}
            aria-label="What the 3D scene shows"
          >
            {LEGEND.map((l) => (
              <li key={l.label} className="flex items-center gap-2">
                <span className={`size-2 rounded-full ${l.dot}`} />
                {l.label}
              </li>
            ))}
          </ul>
        </div>
      </div>

      <a
        href="#how"
        className="absolute bottom-8 left-1/2 z-10 hidden -translate-x-1/2 flex-col items-center gap-2 text-[11px] uppercase tracking-[0.3em] text-white/40 transition hover:text-white/80 md:flex"
      >
        Scroll
        <span className="grid size-9 animate-float place-items-center rounded-full border border-white/15">
          <Icon name="arrowDown" className="size-4" />
        </span>
      </a>
    </section>
  )
}

/* ------------------------------------------------------------------ alias ticker */

function AliasTicker() {
  const items = [...ALIASES, ...ALIASES]
  return (
    <section className="relative border-y border-white/5 bg-ink-950 py-9 text-white" aria-label="Skill recognition">
      <div className="mx-auto flex max-w-7xl flex-col gap-6 px-6 lg:flex-row lg:items-center lg:gap-10">
        <p className="shrink-0 text-sm leading-relaxed text-white/55 lg:w-60">
          Reads skills the way people actually write them.
        </p>
        <div className="relative min-w-0 flex-1 overflow-hidden [mask-image:linear-gradient(to_right,transparent,black_8%,black_92%,transparent)]">
          <ul className="flex w-max animate-marquee gap-3 hover:[animation-play-state:paused]">
            {items.map(([from, to], i) => (
              <li
                key={i}
                aria-hidden={i >= ALIASES.length}
                className="flex items-center gap-2.5 whitespace-nowrap rounded-full border border-white/10 bg-white/[0.04] px-4 py-2 text-sm"
              >
                <span className="font-mono text-white/50">{from}</span>
                <Icon name="arrowRight" className="size-3.5 text-match-300" />
                <span className="font-medium text-white/90">{to}</span>
              </li>
            ))}
          </ul>
        </div>
      </div>
    </section>
  )
}

/* ------------------------------------------------------------------ how it works */

function StepVisual({ kind }: { kind: 'upload' | 'job' | 'evidence' }) {
  if (kind === 'upload') {
    return (
      <div className="relative mx-auto h-36 w-32">
        <div className="absolute inset-0 translate-x-3 translate-y-2 rotate-6 rounded-xl border border-slate-200 bg-slate-50" />
        <div className="absolute inset-0 rounded-xl border border-slate-200 bg-white p-3 shadow-lg shadow-slate-900/5 transition-transform duration-500 group-hover:-translate-y-1 group-hover:-rotate-2">
          <div className="mb-2 text-[10px] font-bold text-red-500">PDF</div>
          {[90, 70, 82, 55, 75, 60].map((w, i) => (
            <div key={i} className="mb-1.5 h-1.5 rounded-full bg-slate-100" style={{ width: `${w}%` }} />
          ))}
        </div>
        <span className="absolute -bottom-2 -right-3 grid size-9 place-items-center rounded-full bg-ink-900 text-white shadow-lg">
          <Icon name="lock" className="size-4" />
        </span>
      </div>
    )
  }
  if (kind === 'job') {
    return (
      <div className="mx-auto h-36 w-full max-w-60 rounded-xl border border-slate-200 bg-white p-4 shadow-lg shadow-slate-900/5 transition-transform duration-500 group-hover:-translate-y-1">
        <div className="h-2 w-28 rounded-full bg-slate-800" />
        <div className="mt-2 h-1.5 w-20 rounded-full bg-slate-200" />
        <div className="mt-4 flex flex-wrap gap-1.5">
          {['Python', 'SQL', 'Docker', 'React'].map((s) => (
            <span key={s} className="rounded-md border border-brand-200 bg-brand-50 px-2 py-0.5 text-[10px] font-medium text-brand-700">
              {s}
            </span>
          ))}
          <span className="rounded-md border border-dashed border-gap-400 bg-amber-50 px-2 py-0.5 text-[10px] font-medium text-amber-700">
            Kubernetes
          </span>
        </div>
      </div>
    )
  }
  return (
    <div className="mx-auto h-36 w-full max-w-60 space-y-2.5 rounded-xl border border-slate-200 bg-white p-4 shadow-lg shadow-slate-900/5 transition-transform duration-500 group-hover:-translate-y-1">
      {[
        { s: 'Python', w: 92, ok: true },
        { s: 'SQL', w: 78, ok: true },
        { s: 'Kubernetes', w: 18, ok: false },
      ].map((r) => (
        <div key={r.s} className="flex items-center gap-2">
          <span
            className={`grid size-5 shrink-0 place-items-center rounded-full ${r.ok ? 'bg-match-400/15 text-match-600' : 'bg-gap-400/20 text-amber-600'}`}
          >
            <Icon name={r.ok ? 'check' : 'minusCircle'} className="size-3" />
          </span>
          <span className="w-16 text-[10px] font-medium text-slate-600">{r.s}</span>
          <span className="h-1.5 flex-1 overflow-hidden rounded-full bg-slate-100">
            <span
              className={`block h-full rounded-full ${r.ok ? 'bg-linear-to-r from-match-400 to-brand-500' : 'bg-gap-400'}`}
              style={{ width: `${r.w}%` }}
            />
          </span>
        </div>
      ))}
      <div className="pt-1 text-[10px] text-slate-400">Every line links to its source</div>
    </div>
  )
}

const STEPS: { icon: IconName; visual: 'upload' | 'job' | 'evidence'; title: string; text: string }[] = [
  {
    icon: 'upload',
    visual: 'upload',
    title: 'Upload your resume',
    text: 'Add a PDF. It is stored privately under a random name, and only you can open it.',
  },
  {
    icon: 'briefcase',
    visual: 'job',
    title: 'Choose a job',
    text: 'Pick one from the board, or paste a description from any other site to use as a personal target.',
  },
  {
    icon: 'sparkles',
    visual: 'evidence',
    title: 'See the evidence',
    text: 'Matched skills come with the resume line that proves them. Gaps name the requirement they come from.',
  },
]

const FACTS = [
  { value: '284', label: 'skills recognised' }, // ai-service/data/skills.json 2026.12.3
  { value: '650+', label: 'spellings and abbreviations' },
  { value: '12', label: 'skill categories' },
  { value: '0', label: 'protected traits used' },
]

function HowItWorks() {
  return (
    <section id="how" className="relative scroll-mt-16 overflow-hidden bg-slate-50 py-28 sm:py-36">
      <div
        className="pointer-events-none absolute -top-40 left-1/2 h-80 w-[60rem] -translate-x-1/2 rounded-full bg-brand-200/40 blur-3xl"
        aria-hidden="true"
      />
      <div className="relative mx-auto max-w-7xl px-6">
        <Reveal className="max-w-3xl">
          <Eyebrow>How it works</Eyebrow>
          <h2 className="mt-4 font-display text-5xl leading-[1.02] tracking-tight text-ink-900 sm:text-6xl">
            From a PDF to a clear next step, in three moves.
          </h2>
        </Reveal>

        <div className="mt-16 grid gap-6 md:grid-cols-3">
          {STEPS.map((s, i) => (
            <Reveal key={s.title} delay={i * 130} className="h-full">
              <TiltCard className="group h-full rounded-3xl">
                <article className="flex h-full flex-col rounded-3xl border border-slate-200/80 bg-white/80 p-7 shadow-[0_20px_50px_-30px_rgb(15_23_42/0.25)] backdrop-blur">
                  <div className="flex items-center justify-between">
                    <span className="font-display text-6xl leading-none text-slate-200">0{i + 1}</span>
                    <span className="grid size-11 place-items-center rounded-2xl bg-ink-900 text-white shadow-lg shadow-ink-900/20">
                      <Icon name={s.icon} />
                    </span>
                  </div>
                  <div className="my-8">
                    <StepVisual kind={s.visual} />
                  </div>
                  <h3 className="text-lg font-semibold text-ink-900">{s.title}</h3>
                  <p className="mt-2 text-[15px] leading-relaxed text-slate-600">{s.text}</p>
                </article>
              </TiltCard>
            </Reveal>
          ))}
        </div>

        <Reveal delay={150}>
          <dl className="mt-16 grid grid-cols-2 gap-px overflow-hidden rounded-3xl border border-slate-200 bg-slate-200 md:grid-cols-4">
            {FACTS.map((f) => (
              <div key={f.label} className="bg-white px-6 py-7">
                <dt className="sr-only">{f.label}</dt>
                <dd>
                  <span className="block font-display text-5xl leading-none text-ink-900">{f.value}</span>
                  <span className="mt-2 block text-sm text-slate-500">{f.label}</span>
                </dd>
              </div>
            ))}
          </dl>
        </Reveal>
      </div>
    </section>
  )
}

/* ------------------------------------------------------------------ example analysis */

const METERS = [
  // Scoring v1: 3 shown + Docker listed only (half credit) of 5 required = 0.7 x 50.
  { label: 'Required skills', detail: '3 of 5, 1 listed', got: 35, of: 50 },
  { label: 'Preferred skills', detail: '1 of 2', got: 10, of: 20 },
  { label: 'Relevant experience', detail: 'similarity', got: 14, of: 20 },
  { label: 'Education', detail: 'meets', got: 10, of: 10 },
]

const EVIDENCE: { skill: string; state: 'match' | 'weak' | 'gap'; note: string }[] = [
  { skill: 'Python', state: 'match', note: '“Built a REST API in Python (FastAPI) for an internal inventory tool.”' },
  { skill: 'SQL', state: 'match', note: '“Wrote PostgreSQL reports used by the finance team each month.”' },
  { skill: 'Docker', state: 'weak', note: 'Listed under Skills only, with no project that shows it.' },
  { skill: 'Kubernetes', state: 'gap', note: 'Required by the job. No mention found in the resume.' },
]

function MatchCard() {
  const score = METERS.reduce((sum, m) => sum + m.got, 0) // 69
  const len = 2 * Math.PI * 46
  return (
    <div className="relative rounded-[28px] border border-white/10 bg-[linear-gradient(160deg,rgb(35_38_74/0.9),rgb(12_14_34/0.95))] p-6 shadow-[0_40px_120px_-40px_rgb(118_89_255/0.55)] sm:p-8">
      <div className="flex flex-wrap items-center justify-between gap-3 text-xs">
        <span className="rounded-full border border-gap-400/30 bg-gap-400/10 px-2.5 py-1 font-medium text-gap-300">
          Illustrative example · fictional resume
        </span>
        <span className="text-white/45">Backend Developer · example job</span>
      </div>

      <div className="mt-7 grid items-center gap-8 sm:grid-cols-[auto_1fr]">
        <div className="relative mx-auto size-40">
          <svg viewBox="0 0 110 110" className="size-full -rotate-90" aria-hidden="true">
            <defs>
              <linearGradient id="score-grad" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" stopColor="#5eead4" />
                <stop offset="1" stopColor="#7659ff" />
              </linearGradient>
            </defs>
            <circle cx="55" cy="55" r="46" fill="none" stroke="rgb(255 255 255 / 0.08)" strokeWidth="9" />
            <circle
              cx="55"
              cy="55"
              r="46"
              fill="none"
              stroke="url(#score-grad)"
              strokeWidth="9"
              strokeLinecap="round"
              className="score-arc"
              style={{ '--arc-len': len.toFixed(2), '--arc-off': (len * (1 - score / 100)).toFixed(2) } as CSSProperties}
            />
          </svg>
          <div className="absolute inset-0 grid place-items-center text-center">
            <div>
              <div className="font-display text-6xl leading-none">{score}</div>
              <div className="mt-1 text-[9px] uppercase leading-tight tracking-[0.16em] text-white/50">
                Estimated
                <br />
                match
              </div>
            </div>
          </div>
        </div>
        <ul className="space-y-3.5">
          {METERS.map((m, i) => (
            <li key={m.label}>
              <div className="flex items-baseline justify-between text-xs">
                <span className="text-white/75">
                  {m.label} <span className="text-white/35">· {m.detail}</span>
                </span>
                <span className="tabular-nums text-white/55">
                  {m.got}/{m.of}
                </span>
              </div>
              <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-white/[0.07]">
                <div
                  className="meter-fill h-full rounded-full bg-linear-to-r from-match-400 to-brand-500"
                  style={{ '--fill': m.got / m.of, '--i': i } as CSSProperties}
                />
              </div>
            </li>
          ))}
        </ul>
      </div>

      <ul className="mt-8 space-y-2.5">
        {EVIDENCE.map((e) => (
          <li key={e.skill} className="flex gap-3 rounded-2xl border border-white/[0.06] bg-white/[0.03] p-3.5">
            <span
              className={`mt-0.5 grid size-6 shrink-0 place-items-center rounded-full ${
                e.state === 'match'
                  ? 'bg-match-400/15 text-match-300'
                  : e.state === 'weak'
                    ? 'bg-brand-400/15 text-brand-300'
                    : 'bg-gap-400/15 text-gap-300'
              }`}
            >
              <Icon name={e.state === 'gap' ? 'minusCircle' : e.state === 'weak' ? 'text' : 'check'} className="size-3.5" />
            </span>
            <div className="min-w-0 text-sm">
              <div className="flex flex-wrap items-center gap-2">
                <span className="font-semibold text-white">{e.skill}</span>
                <span className="text-[10px] uppercase tracking-[0.15em] text-white/40">
                  {e.state === 'match' ? 'evidence' : e.state === 'weak' ? 'weak evidence' : 'gap'}
                </span>
              </div>
              <p className="mt-0.5 leading-relaxed text-white/60">{e.note}</p>
            </div>
          </li>
        ))}
      </ul>
      <p className="mt-5 text-center text-[11px] text-white/40">Guidance, not a verdict. A person always makes the decision.</p>
    </div>
  )
}

function ExampleSection() {
  return (
    <section id="example" className="grain relative isolate scroll-mt-16 overflow-hidden bg-ink-950 py-28 text-white sm:py-36">
      <div
        className="absolute inset-0 -z-10 bg-[radial-gradient(40%_50%_at_80%_50%,rgb(118_89_255/0.22),transparent_70%),radial-gradient(30%_40%_at_10%_90%,rgb(45_212_191/0.12),transparent_70%)]"
        aria-hidden="true"
      />
      <div className="relative z-10 mx-auto grid max-w-7xl items-center gap-16 px-6 lg:grid-cols-[1fr_1.05fr]">
        <Reveal>
          <Eyebrow dark>Evidence, not guesswork</Eyebrow>
          <h2 className="mt-4 font-display text-5xl leading-[1.02] tracking-tight sm:text-6xl">
            Every score <em className="text-gradient pr-2">shows its working.</em>
          </h2>
          <p className="mt-6 max-w-lg text-lg leading-relaxed text-white/65">
            A skill only counts as matched when HireSense can point to where it appears in the resume. Skills listed
            with nothing to back them up are flagged as weak evidence, and every gap names the requirement it comes
            from.
          </p>
          <ul className="mt-8 space-y-3 text-white/75">
            {[
              'Required skills weigh most, then preferred skills, relevant experience and education.',
              'The score is an estimate, never a pass or fail.',
              'Every analysis records the scoring version used, so results can be explained later.',
            ].map((t) => (
              <li key={t} className="flex gap-3">
                <span className="mt-1 grid size-5 shrink-0 place-items-center rounded-full bg-match-400/15 text-match-300">
                  <Icon name="check" className="size-3" />
                </span>
                {t}
              </li>
            ))}
          </ul>
        </Reveal>
        <Reveal delay={160}>
          <TiltCard max={4} className="rounded-[28px]">
            <MatchCard />
          </TiltCard>
        </Reveal>
      </div>
    </section>
  )
}

/* ------------------------------------------------------------------ audiences */

const AUDIENCES: {
  id: string
  icon: IconName
  title: string
  lead: string
  points: string[]
  cta: { to: string; label: string }
  tone: string
  badge: string
}[] = [
  {
    id: 'seekers',
    icon: 'target',
    title: 'For job seekers',
    lead: 'Know where you stand before you apply, and what to work on next.',
    points: [
      'Your resume is private by default. Only you can open the file.',
      'Matched skills link to the line in your resume that proves them.',
      'Gaps are listed with the requirement they come from.',
      'Compare against any job, even one you found on another site.',
    ],
    cta: { to: '/register', label: 'Create a job seeker account' },
    tone: 'from-teal-50 via-white to-white',
    badge: 'bg-match-400/15 text-match-600',
  },
  {
    id: 'recruiters',
    icon: 'users',
    title: 'For recruiters',
    lead: 'Post a structured job and review applicants with the reasons in front of you.',
    points: [
      'Required and preferred skills, recognised against a shared skill list.',
      'Applicants ranked by estimated match, with the evidence shown.',
      'Notes and stages to track each applicant through review.',
      'Protected traits are never part of the match.',
    ],
    cta: { to: '/register?role=recruiter', label: 'Start hiring' },
    tone: 'from-brand-50 via-white to-white',
    badge: 'bg-brand-500/10 text-brand-600',
  },
]

function Audiences() {
  return (
    <section id="audiences" className="scroll-mt-16 bg-white py-28 sm:py-36">
      <div className="mx-auto max-w-7xl px-6">
        <Reveal className="max-w-3xl">
          <Eyebrow>Two sides, one source of truth</Eyebrow>
          <h2 className="mt-4 font-display text-5xl leading-[1.02] tracking-tight text-ink-900 sm:text-6xl">
            Built for both sides of the table.
          </h2>
        </Reveal>
        <div className="mt-16 grid gap-6 lg:grid-cols-2">
          {AUDIENCES.map((a, i) => (
            <Reveal key={a.id} delay={i * 140} className="h-full">
              <TiltCard max={4} className="h-full rounded-[28px]">
                <article
                  className={`flex h-full flex-col rounded-[28px] border border-slate-200/80 bg-linear-to-br ${a.tone} p-8 shadow-[0_30px_80px_-50px_rgb(15_23_42/0.35)] sm:p-10`}
                >
                  <span className={`grid size-12 place-items-center rounded-2xl ${a.badge}`}>
                    <Icon name={a.icon} className="size-6" />
                  </span>
                  <h3 className="mt-6 font-display text-4xl text-ink-900">{a.title}</h3>
                  <p className="mt-2 text-slate-600">{a.lead}</p>
                  <ul className="mt-8 flex-1 space-y-4">
                    {a.points.map((p) => (
                      <li key={p} className="flex gap-3 text-[15px] text-slate-700">
                        <span className="mt-0.5 grid size-5 shrink-0 place-items-center rounded-full bg-ink-900 text-white">
                          <Icon name="check" className="size-3" />
                        </span>
                        {p}
                      </li>
                    ))}
                  </ul>
                  <Link to={a.cta.to} className={`${btn.link} mt-10 inline-flex items-center gap-1.5 text-base!`}>
                    {a.cta.label}
                    <Icon name="arrowRight" className="size-4" />
                  </Link>
                </article>
              </TiltCard>
            </Reveal>
          ))}
        </div>
      </div>
    </section>
  )
}

/* ------------------------------------------------------------------ principles */

const PRINCIPLES: { icon: IconName; title: string; text: string }[] = [
  {
    icon: 'scale',
    title: 'Guidance, not verdicts',
    text: 'Scores are shown as an estimated match. Nothing is ever labelled pass or fail.',
  },
  {
    icon: 'shield',
    title: 'Evidence or it doesn’t count',
    text: 'A skill is matched only when we can show where it appears in the resume.',
  },
  {
    icon: 'eyeOff',
    title: 'Blind to who you are',
    text: 'Name, photo, age, gender, religion, caste, disability and address are never used in matching.',
  },
  {
    icon: 'userCheck',
    title: 'People decide',
    text: 'HireSense never rejects anyone. Every hiring decision is made by a person.',
  },
]

function Principles() {
  return (
    <section id="principles" className="scroll-mt-16 bg-slate-50 py-28 sm:py-36">
      <div className="mx-auto max-w-7xl px-6">
        <div className="grid gap-12 lg:grid-cols-[0.8fr_1.2fr]">
          <Reveal>
            <Eyebrow>Responsible by design</Eyebrow>
            <h2 className="mt-4 font-display text-5xl leading-[1.02] tracking-tight text-ink-900 sm:text-6xl">
              Fair rules, written down.
            </h2>
            <p className="mt-6 max-w-md text-lg leading-relaxed text-slate-600">
              Hiring tools shape people’s lives. These rules are built into how HireSense works, not added as a
              disclaimer at the end.
            </p>
          </Reveal>
          <div className="grid gap-5 sm:grid-cols-2">
            {PRINCIPLES.map((p, i) => (
              <Reveal key={p.title} delay={i * 110} className="h-full">
                <article className="group h-full rounded-3xl border border-slate-200/80 bg-white p-7 transition duration-500 ease-out-expo hover:-translate-y-1 hover:shadow-[0_30px_60px_-35px_rgb(100_64_246/0.45)]">
                  <span className="grid size-11 place-items-center rounded-2xl bg-brand-50 text-brand-600 transition duration-500 group-hover:bg-ink-900 group-hover:text-white">
                    <Icon name={p.icon} />
                  </span>
                  <h3 className="mt-5 text-lg font-semibold text-ink-900">{p.title}</h3>
                  <p className="mt-2 text-[15px] leading-relaxed text-slate-600">{p.text}</p>
                </article>
              </Reveal>
            ))}
          </div>
        </div>
      </div>
    </section>
  )
}

/* ------------------------------------------------------------------ closing CTA + footer */

function ClosingCta() {
  return (
    <section className="grain relative isolate overflow-hidden bg-ink-950 py-28 text-center text-white sm:py-36">
      <div
        className="absolute inset-0 -z-10 bg-[radial-gradient(45%_55%_at_50%_45%,rgb(118_89_255/0.32),transparent_70%)]"
        aria-hidden="true"
      />
      <div className="relative z-10 mx-auto max-w-3xl px-6">
        <Reveal>
          <Orb className="mx-auto size-44 sm:size-52" />
          <h2 className="mt-12 font-display text-5xl leading-[1.02] tracking-tight sm:text-7xl">
            Apply with <em className="text-gradient pr-2">evidence.</em>
          </h2>
          <p className="mx-auto mt-6 max-w-xl text-lg text-white/65">
            Upload a resume, pick a job, and see what lines up and what’s missing. It takes a couple of minutes.
          </p>
          <div className="mt-10 flex flex-wrap justify-center gap-3">
            <Link to="/register" className={btn.glow}>
              Create a free account
              <Icon name="arrowRight" className="size-4" />
            </Link>
            <Link to="/login" className={btn.ghostDark}>
              Sign in
            </Link>
          </div>
        </Reveal>
      </div>
    </section>
  )
}

function Footer() {
  return (
    <footer className="border-t border-white/10 bg-ink-950 text-white/50">
      <div className="mx-auto flex max-w-7xl flex-col gap-6 px-6 py-10 text-sm md:flex-row md:items-center md:justify-between">
        <div className="space-y-2">
          <Logo tone="light" />
          <p>A portfolio project built with Laravel, FastAPI and React. All demo data is fictional.</p>
        </div>
        <nav className="flex gap-6" aria-label="Footer">
          <Link to="/login" className="transition hover:text-white">
            Sign in
          </Link>
          <Link to="/register" className="transition hover:text-white">
            Create account
          </Link>
          <a href="#principles" className="transition hover:text-white">
            Principles
          </a>
          <Link to="/privacy" className="transition hover:text-white">
            Privacy
          </Link>
        </nav>
      </div>
    </footer>
  )
}

export default function LandingPage() {
  return (
    <div className="bg-ink-950">
      <a
        href="#how"
        className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[60] focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:text-ink-900"
      >
        Skip to content
      </a>
      <LandingNav />
      <main>
        <Hero />
        <AliasTicker />
        <HowItWorks />
        <ExampleSection />
        <Audiences />
        <Principles />
        <ClosingCta />
      </main>
      <Footer />
    </div>
  )
}
