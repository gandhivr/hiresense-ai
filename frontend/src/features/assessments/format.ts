import type { AnswerValue, AttemptStatus, PaperQuestion, QuestionAbout, QuestionType, RoundType } from './hooks'

export const QUESTION_TYPE_LABEL: Record<QuestionType, string> = {
  single_choice: 'Single choice',
  multiple_choice: 'Multiple choice',
  short_text: 'Short answer',
  long_text: 'Long answer',
  code: 'Code',
}

export const ROUND_TYPE_LABEL: Record<RoundType, string> = {
  aptitude: 'Aptitude',
  technical: 'Technical',
  interview: 'Interview',
}

/** What each round type is for, shown when setting one up. */
export const ROUND_TYPE_HINT: Record<RoundType, string> = {
  aptitude: 'Reasoning and numbers. Choice questions mark themselves.',
  technical: 'Skills for the job: choice, short answers and code.',
  interview: 'Written answers, one question at a time. You prepare questions for each applicant.',
}

/** Interview questions are answered in writing. */
export const INTERVIEW_TYPES: QuestionType[] = ['long_text', 'short_text', 'code']

/** What a prepared question starts from, for the hiring team. */
export const ABOUT_LABEL: Record<QuestionAbout['kind'], string> = {
  resume: 'From their resume',
  gap: 'A skill the job asks for',
  skill: 'A skill the job asks for',
  responsibility: 'A duty of the job',
}

/** Whole minutes for each question, for the team setting up a timed interview. Null when there are no questions. */
export const minutesEach = (minutes: number, questions: number) => (questions > 0 ? Math.floor(minutes / questions) : null)

/** Minutes a question of each type usually needs, for a first suggestion. */
const USUAL_MINUTES: Record<QuestionType, number> = { single_choice: 1.5, multiple_choice: 1.5, short_text: 3, long_text: 6, code: 12 }

/** A time to start from for these questions, in steps of five. The shortest a round can be is 5. */
export const suggestedMinutes = (types: QuestionType[]) =>
  Math.max(5, Math.ceil(types.reduce((sum, t) => sum + USUAL_MINUTES[t], 0) / 5) * 5)

/** The candidate's words for each status. */
export const CANDIDATE_STATUS: Record<AttemptStatus, string> = {
  invited: 'Waiting for you',
  expired: 'Invitation expired',
  in_progress: 'In progress',
  submitted: 'Submitted',
}

/** The hiring team's words for each status. */
export const TEAM_STATUS: Record<AttemptStatus, string> = {
  invited: 'Invited',
  expired: 'Expired, not started',
  in_progress: 'Taking it now',
  submitted: 'Submitted',
}

/** Colour for a status chip. */
export const STATUS_TONE: Record<AttemptStatus, string> = {
  invited: 'bg-brand-50 text-brand-700 ring-brand-200',
  expired: 'bg-slate-100 text-slate-600 ring-slate-200',
  in_progress: 'bg-amber-50 text-amber-800 ring-amber-200',
  submitted: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
}

/** 1 → "1", 1.5 → "1.5", 2.25 → "2.25". */
export const formatMarks = (n: number) => String(Math.round(n * 100) / 100)

/** Whether two marks are the same. An answer that isn't marked yet matches nothing. */
export const sameMarks = (a: number | null, b: number | null) => a !== null && b !== null && Math.abs(a - b) < 0.001

/** "3 of 8 marks (38%)". */
export function marksSummary(awarded: number, available: number): string {
  const percent = available > 0 ? Math.round((awarded / available) * 100) : 0
  return `${formatMarks(awarded)} of ${formatMarks(available)} marks (${percent}%)`
}

/** A countdown: "1:05:09", "12:04", "0:09". Never negative. */
export function formatCountdown(ms: number): string {
  const total = Math.max(0, Math.ceil(ms / 1000))
  const h = Math.floor(total / 3600)
  const m = Math.floor((total % 3600) / 60)
  const s = total % 60
  const ss = String(s).padStart(2, '0')
  return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`
}

/** How urgent the time left is, for the timer's colour. */
export function timeTone(ms: number): 'calm' | 'soon' | 'last' {
  if (ms <= 60_000) return 'last'
  if (ms <= 5 * 60_000) return 'soon'
  return 'calm'
}

export function isChoice(type: QuestionType): boolean {
  return type === 'single_choice' || type === 'multiple_choice'
}

/** Whether an answer has anything in it (what the navigator marks as answered). */
export function isAnswered(question: Pick<PaperQuestion, 'type'>, value: AnswerValue | undefined): boolean {
  if (!value) return false
  return isChoice(question.type) ? (value.selected_options ?? []).length > 0 : (value.text ?? '').trim() !== ''
}

/** The key points' marks together, and whether they match the question's marks. */
export function keyPointTotal(points: { marks: number | string }[], marks: number): { total: number; matches: boolean } {
  const total = points.reduce((sum, p) => sum + (Number(p.marks) || 0), 0)
  return { total: Math.round(total * 100) / 100, matches: points.length === 0 || Math.abs(total - marks) < 0.001 }
}
