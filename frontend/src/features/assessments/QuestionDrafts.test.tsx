import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { createMemoryRouter, RouterProvider } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import PrepareInterviewPage from '../../pages/recruiter/PrepareInterviewPage'
import type { AiGeneration, DraftedQuestion } from '../ai/hooks'
import BankDrafts from './BankDrafts'
import type { InterviewPlan } from './hooks'

/** All people and questions here are fictional. */
const draft = (over: Partial<DraftedQuestion>): DraftedQuestion => ({
  index: 0,
  state: 'new',
  type: 'single_choice',
  topic: 'SQL',
  body: 'What does SELECT DISTINCT do?',
  marks: 1,
  options: ['Sorts the rows', 'Removes duplicate rows', 'Counts the rows', 'Locks the table'],
  correct: [1],
  key_points: [],
  code_language: null,
  about: null,
  reason: 'DISTINCT keeps one of each row.',
  checked: 'agreed',
  source: null,
  question_id: null,
  edited: false,
  ...over,
})

const generation = (questions: DraftedQuestion[], over: Partial<AiGeneration> = {}) =>
  ({
    id: 9,
    kind: 'question_drafts',
    status: 'completed',
    model: { provider: 'ollama', name: 'llama3.2', prompt_version: 'bank-1', runs_locally: true },
    drafts: { request: { count: 3 }, questions },
    dropped: 1,
    ...over,
  }) as unknown as AiGeneration

const interviewDraft = generation(
  [
    draft({
      type: 'long_text',
      topic: 'FastAPI',
      body: 'How did you design the booking API?',
      marks: 2,
      options: [],
      correct: [],
      key_points: [
        { text: 'Compares two designs', marks: 1 },
        { text: 'Says how they tested it', marks: 1 },
      ],
      about: { kind: 'resume', text: 'Built a booking API' },
      reason: null,
      checked: null,
    }),
  ],
  { kind: 'interview_draft' },
)

const plan = (over: Partial<InterviewPlan> = {}): InterviewPlan => ({
  candidate: 'Kiran Demo',
  job: { id: 1, title: 'Python Developer' },
  round: { id: 5, title: 'Written interview', duration_minutes: 10, common_questions: 1 },
  latest_attempt: null,
  can_draft: true,
  max: 15,
  questions: [],
  draft: interviewDraft,
  ...over,
})

type Call = { url: string; method: string; body: unknown }

function serve({ enabled = true, bank = null, interview = plan() }: { enabled?: boolean; bank?: AiGeneration | null; interview?: InterviewPlan }) {
  const calls: Call[] = []
  const model = { enabled, ready: enabled, provider: 'ollama', model: 'llama3.2', message: '', runs_locally: true }
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      calls.push({ url: String(url), method: init?.method ?? 'GET', body: init?.body ? JSON.parse(String(init.body)) : null })
      const path = String(url)
      const data = path.endsWith('/ai/status')
        ? { ...model, question_writer: model, source_check: false, auto_draft_rounds: false }
        : path.includes('/ai/generations/')
          ? (bank ?? interview.draft)
          : path.endsWith('/questions/drafts')
            ? bank
            : interview
      return new Response(JSON.stringify({ data }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    }),
  )
  return calls
}

const client = () => new QueryClient({ defaultOptions: { queries: { retry: false } } })

const showBank = () =>
  render(
    <QueryClientProvider client={client()}>
      <BankDrafts topics={['SQL']} />
    </QueryClientProvider>,
  )

const showInterview = () => {
  const router = createMemoryRouter([{ path: '/recruiter/applications/:id/interview/:roundId', element: <PrepareInterviewPage /> }], {
    initialEntries: ['/recruiter/applications/3/interview/5'],
  })
  return render(
    <QueryClientProvider client={client()}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  )
}

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
})

describe('AI drafts for the question bank', () => {
  it('are hidden when AI writing is off', async () => {
    const calls = serve({ enabled: false })
    const { container } = showBank()
    await waitFor(() => expect(calls.length).toBe(1))
    expect(container.textContent).toBe('')
  })

  it('warn when the model did not agree with its own answer, and never claim an answer is right', async () => {
    serve({ bank: generation([draft({ checked: 'disagreed' }), draft({ index: 1, body: 'What does COUNT do?' })]) })
    showBank()
    expect(await screen.findByText(/the AI didn’t choose this answer/)).toBeTruthy()
    expect(screen.getByText(/It can still be wrong, so check it yourself/)).toBeTruthy()
    expect(screen.getByText(/2 drafts to check\. 1 was left out/)).toBeTruthy()
  })

  it('go into the bank only through the form, with a link to the draft', async () => {
    const calls = serve({ bank: generation([draft({})]) })
    showBank()
    fireEvent.click(await screen.findByRole('button', { name: 'Check and add' }))
    const form = screen.getByRole('form', { name: 'Check this draft' })
    expect((within(form).getByLabelText('Option 2 is correct') as HTMLInputElement).checked).toBe(true)
    fireEvent.change(within(form).getByLabelText('Question'), { target: { value: 'What does DISTINCT do in a query?' } })
    expect(calls.some((c) => c.method === 'POST')).toBe(false)

    fireEvent.click(within(form).getByRole('button', { name: 'Add to the bank' }))
    await waitFor(() => expect(calls.some((c) => c.method === 'POST')).toBe(true))
    const sent = calls.find((c) => c.method === 'POST')
    expect(sent?.url).toMatch(/\/recruiter\/questions$/)
    expect(sent?.body).toMatchObject({ draft_id: 9, draft_index: 0, body: 'What does DISTINCT do in a query?', correct: [1], topic: 'SQL' })
  })

  it('are not offered again for a moment after one is added', async () => {
    const bank = generation([draft({}), draft({ index: 1, body: 'What is a view?' })])
    serve({ bank })
    showBank()
    fireEvent.click((await screen.findAllByRole('button', { name: 'Check and add' }))[0])
    bank.drafts!.questions[0].state = 'added' // what the server says once it is saved
    let offered = false
    const watch = new MutationObserver(() => (offered ||= screen.queryAllByRole('button', { name: 'Check and add' }).length > 1))
    watch.observe(document.body, { childList: true, subtree: true })
    fireEvent.click(screen.getByRole('button', { name: 'Add to the bank' }))
    expect(await screen.findByText('Added:')).toBeTruthy()
    watch.disconnect()
    expect(offered).toBe(false)
  })

  it('stay in a short line once added or put aside', async () => {
    serve({ bank: generation([draft({ state: 'added' }), draft({ index: 1, state: 'dismissed', body: 'What is a join?' }), draft({ index: 2, body: 'What is a view?' })]) })
    showBank()
    const list = await screen.findByRole('list', { name: 'Drafts' })
    expect(within(list).getByText('Added:')).toBeTruthy()
    expect(within(list).getAllByRole('button', { name: 'Bring back' })).toHaveLength(1)
    expect(within(list).getAllByRole('button', { name: 'Check and add' })).toHaveLength(1)
  })
})

describe('preparing an interview', () => {
  it('shows what a draft is about, and offers only written kinds of question', async () => {
    const calls = serve({})
    showInterview()
    expect(await screen.findByRole('heading', { name: 'Questions for Kiran Demo' })).toBeTruthy()
    expect(await screen.findByText('“Built a booking API”', { exact: false })).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Check and add' }))
    const form = screen.getByRole('form', { name: 'Check this draft' })
    expect(within(within(form).getByLabelText('Type')).getAllByRole('option').map((o) => o.textContent)).toEqual(['Long answer', 'Short answer', 'Code'])
    fireEvent.click(within(form).getByRole('button', { name: 'Add question' }))
    await waitFor(() => expect(calls.some((c) => c.method === 'POST')).toBe(true))
    expect(calls.find((c) => c.method === 'POST')?.url).toMatch(/\/recruiter\/applications\/3\/rounds\/5\/questions$/)
  })

  it('works by hand when AI writing is off, and says when the time is short', async () => {
    const question = { id: 1, type: 'long_text' as const, topic: null, body: 'Why this job?', marks: 2, key_points: null, code_language: null, about: null, ai_drafted: false }
    serve({ enabled: false, interview: plan({ draft: null, questions: [1, 2, 3].map((id) => ({ ...question, id })) }) })
    showInterview()
    expect(await screen.findByText(/4 questions, about 2 minutes each\. 1 comes from the round itself and is asked first\./)).toBeTruthy()
    expect(screen.getByText(/That’s short for written answers/)).toBeTruthy()
    expect(screen.getByText(/Question 2 · Long answer/)).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Write a question' })).toBeTruthy()
    expect(screen.queryByText('Draft questions with AI')).toBeNull()
  })

  it('says that a sent invitation keeps its questions', async () => {
    serve({ interview: plan({ latest_attempt: 'invited' }) })
    showInterview()
    expect(await screen.findByText(/with the questions as they were then/)).toBeTruthy()
  })
})
