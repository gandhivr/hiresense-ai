import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { AiGeneration, MarkSuggestion } from '../ai/hooks'
import { AssessmentNotesCard, MarkingHelp, SuggestedMark } from './AiMarking'
import type { AttemptReview, ReviewedQuestion } from './hooks'
import { useMarkSuggestions } from './useMarkSuggestions'

/** All people and answers here are fictional. */
const question: ReviewedQuestion = {
  position: 1,
  type: 'short_text',
  topic: null,
  body: 'Process or thread?',
  marks: 2,
  options: null,
  correct_options: null,
  code_language: null,
  key_points: [
    { text: 'A process has its own memory', marks: 1 },
    { text: 'Threads share it', marks: 1 },
  ],
  answer: { selected_options: [], text: 'A process has separate memory.', marks_awarded: null, marked_by: null, marker: null, marked_at: null },
}

const suggestion: MarkSuggestion = {
  position: 1,
  marks: 1,
  hidden_parts: 1,
  points: [
    { text: 'A process has its own memory', max: 1, marks: 1, verdict: 'covered', quote: 'A process has separate memory.', note: 'It says so.' },
    { text: 'Threads share it', max: 1, marks: 0, verdict: 'not_covered', quote: null, note: 'Nothing on this.' },
  ],
}

const attempt = (over: Partial<AttemptReview> = {}) =>
  ({ id: 7, application_id: 3, status: 'submitted', marks: { awarded: 1, available: 3, to_mark: 1 }, questions: [question], ai: { marks: null, summary: null }, ...over }) as AttemptReview

const summary = {
  id: 4,
  kind: 'assessment_summary',
  status: 'completed',
  model: { provider: 'ollama', name: 'llama3.2', prompt_version: 'notes-1', runs_locally: true },
  assessment_summary: { overview: '1 of 3 marks (33%).', went_well: [], missed: [{ position: 1, point: 'Nothing on shared memory.' }], to_ask: [], marks_awarded: 1 },
} as unknown as AiGeneration

function serve(enabled: boolean) {
  const calls: { url: string; method: string; body: unknown }[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      calls.push({ url: String(url), method: init?.method ?? 'GET', body: init?.body ? JSON.parse(String(init.body)) : null })
      const data = String(url).endsWith('/ai/status')
        ? { enabled, ready: enabled, provider: 'ollama', model: 'llama3.2', message: '', runs_locally: true }
        : String(url).includes('/ai/generations/')
          ? summary
          : attempt()
      return new Response(JSON.stringify({ data }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    }),
  )
  return calls
}

function show(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>)
}

function Help({ a }: { a: AttemptReview }) {
  return <MarkingHelp marking={useMarkSuggestions(a)} />
}

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
})

describe('a suggested mark', () => {
  it('shows what it is based on, and saves nothing until someone chooses it', async () => {
    const calls = serve(true)
    show(<SuggestedMark attemptId={7} question={question} suggestion={suggestion} />)

    expect(screen.getByText('AI suggestion: 1 of 2')).toBeTruthy()
    expect(screen.getByText('A process has separate memory.')).toBeTruthy()
    expect(screen.getByText('Not covered')).toBeTruthy()
    expect(screen.getByText(/looked like instructions to an AI/)).toBeTruthy()
    expect(calls).toEqual([])

    fireEvent.click(screen.getByRole('button', { name: 'Use this mark (1)' }))
    await waitFor(() => expect(calls.some((c) => c.method === 'PUT')).toBe(true))
    const put = calls.find((c) => c.method === 'PUT')
    expect(put?.url).toMatch(/\/recruiter\/assessments\/7\/answers\/1\/marks$/)
    expect(put?.body).toEqual({ marks: 1 })
  })

  it('is a range with no one-click mark while a point is unsettled', () => {
    serve(true)
    const points = [suggestion.points![0], { ...suggestion.points![1], verdict: 'unclear' as const, note: '' }]
    show(<SuggestedMark attemptId={7} question={question} suggestion={{ ...suggestion, points }} />)
    expect(screen.getByText('AI suggestion: 1 to 2 of 2')).toBeTruthy()
    expect(screen.getByText('Check by hand')).toBeTruthy()
    expect(screen.getByText(/couldn’t settle one point/)).toBeTruthy()
    expect(screen.queryByRole('button')).toBeNull()
  })

  it('has no button once the mark is the same, and says why when there is no suggestion', () => {
    serve(true)
    const marked = { ...question, answer: { ...question.answer, marks_awarded: 1 } }
    show(<SuggestedMark attemptId={7} question={marked} suggestion={suggestion} />)
    expect(screen.queryByRole('button')).toBeNull()
    cleanup()
    show(<SuggestedMark attemptId={7} question={question} suggestion={{ position: 1, error: 'It is too long.' }} />)
    expect(screen.getByText(/It is too long\./)).toBeTruthy()
  })
})

describe('asking for suggestions', () => {
  it('is offered when AI writing is on and hidden when it is off', async () => {
    serve(true)
    show(<Help a={attempt()} />)
    expect(await screen.findByRole('button', { name: 'Suggest marks' })).toBeTruthy()
    cleanup()

    const calls = serve(false)
    const { container } = show(<Help a={attempt()} />)
    await waitFor(() => expect(calls.length).toBe(1))
    expect(container.textContent).toBe('')
  })
})

describe('the notes on a test', () => {
  it('wait until every answer has its mark', async () => {
    serve(true)
    show(<AssessmentNotesCard attempt={attempt()} />)
    expect(await screen.findByText(/One answer still needs a mark/)).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Write summary' })).toBeNull()
  })

  it('say when the marks have changed since', async () => {
    serve(true)
    const ai = { marks: null, summary }
    show(<AssessmentNotesCard attempt={attempt({ ai, marks: { awarded: 1, available: 3, to_mark: 0 } })} />)
    expect(await screen.findByText('1 of 3 marks (33%).')).toBeTruthy()
    expect(screen.getByRole('link', { name: 'Question 2' }).getAttribute('href')).toBe('#question-2')
    expect(screen.queryByText(/Marks have changed/)).toBeNull()
    cleanup()
    show(<AssessmentNotesCard attempt={attempt({ ai, marks: { awarded: 2, available: 3, to_mark: 0 } })} />)
    expect(await screen.findByText(/Marks have changed/)).toBeTruthy()
  })
})
