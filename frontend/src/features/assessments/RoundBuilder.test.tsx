import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { AiGeneration, DraftedQuestion, ModelStatus } from '../ai/hooks'
import { suggestedMinutes } from './format'
import RoundBuilder from './RoundBuilder'

/** All questions here are fictional. */
const question = (index: number, over: Partial<DraftedQuestion> = {}): DraftedQuestion => ({
  index,
  state: 'new',
  type: 'single_choice',
  topic: 'Python',
  body: `Question number ${index}?`,
  marks: 1,
  options: ['Right', 'Wrong'],
  correct: [0],
  key_points: [],
  code_language: null,
  about: null,
  reason: 'Because.',
  checked: 'agreed',
  source: { result: 'not_found', source: null, title: null, url: null, quote: null },
  question_id: null,
  edited: false,
  ...over,
})

const supported = {
  result: 'supported' as const,
  source: 'Python documentation',
  title: 'Data structures',
  url: 'https://docs.python.org/3/tutorial/datastructures.html',
  quote: 'Tuples are immutable.',
}

const round = (questions: DraftedQuestion[], over: Partial<AiGeneration> = {}) =>
  ({
    id: 7,
    kind: 'round_draft',
    status: 'completed',
    model: { provider: 'gemini', name: 'gemini-test', prompt_version: 'bank-1', runs_locally: false },
    error_message: null,
    round: { type: 'technical', wanted: questions.length, parts_done: 3, parts: 3 },
    drafts: { request: { count: questions.length }, questions },
    ...over,
  }) as unknown as AiGeneration

type Call = { url: string; method: string; body: unknown }

type Setup = { writer?: Partial<ModelStatus>; drafts?: AiGeneration[]; room?: boolean; publishedAt?: string; later?: AiGeneration[] }

function show({ writer = {}, drafts = [], room = true, publishedAt, later }: Setup = {}) {
  const calls: Call[] = []
  const off = { enabled: false, ready: false, provider: null, model: null, message: 'Off', runs_locally: false }
  const status = {
    ...off,
    question_writer: { enabled: true, ready: true, provider: 'gemini', model: 'gemini-test', message: '', runs_locally: false, ...writer },
    source_check: true,
    auto_draft_rounds: true,
  }
  let list = drafts
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      const path = String(url)
      const method = init?.method ?? 'GET'
      const body = init?.body ? JSON.parse(String(init.body)) : null
      calls.push({ url: path, method, body })
      let data: unknown = list
      if (path.endsWith('/ai/status')) data = status
      else if (later) list = later // what the next look finds
      if (method === 'PATCH') {
        const d = list[0]
        const questions = d.drafts!.questions.map((q) => (q.index === body.index ? { ...q, state: body.dismissed ? 'dismissed' : 'new' } : q))
        data = { ...d, drafts: { ...d.drafts, questions } }
        list = [data as AiGeneration]
      }
      if (method === 'POST' && path.endsWith('/approve')) {
        list = []
        data = { id: 1 }
      }
      return new Response(JSON.stringify({ data }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    }),
  )
  const view = render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <RoundBuilder jobId={3} publishedAt={publishedAt} room={room} />
    </QueryClientProvider>,
  )
  return { calls, ...view }
}

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
})

describe('drafting a whole round', () => {
  it('says what goes to a hosted model, and works while the main model is off', async () => {
    const { calls } = show()
    expect(await screen.findByText(/sent to Google \(Gemini\), and nothing about any applicant/)).toBeTruthy()
    fireEvent.change(screen.getByLabelText('Kind of round'), { target: { value: 'interview' } })
    fireEvent.click(screen.getByRole('button', { name: 'Draft this round' }))
    await waitFor(() => expect(calls.some((c) => c.method === 'POST')).toBe(true))
    const sent = calls.find((c) => c.method === 'POST')
    expect(sent?.url).toMatch(/\/recruiter\/jobs\/3\/round-drafts$/)
    expect(sent?.body).toEqual({ type: 'interview', count: 5 })
  })

  it('is hidden when no model writes questions, unless a draft is waiting', async () => {
    const { calls, container } = show({ writer: { enabled: false, ready: false } })
    await waitFor(() => expect(calls.length).toBe(2))
    expect(container.textContent).toBe('')
    cleanup()
    show({ writer: { enabled: false, ready: false }, drafts: [round([question(0)])] })
    expect(await screen.findByRole('button', { name: 'Approve and add this round' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Draft this round' })).toBeNull()
  })

  it('shows where an answer was found, and says when nothing backs it', async () => {
    show({
      drafts: [
        round([
          question(0, { source: supported }),
          question(1),
          question(2, { question_id: 40, reason: null, checked: null, source: null }),
          question(3, { edited: true, source: null, checked: null }),
        ]),
      ],
    })
    const list = await screen.findByRole('list', { name: 'Drafted questions' })
    const link = within(list).getByRole('link')
    expect([link.getAttribute('href'), link.getAttribute('rel')]).toEqual([supported.url, 'noreferrer'])
    expect(within(list).getByText(/Tuples are immutable/)).toBeTruthy()
    expect(within(list).getAllByText(/Check it yourself/)).toHaveLength(1)
    expect(within(list).getByText('From your question bank')).toBeTruthy()
    expect(within(list).getAllByRole('button', { name: 'Edit' })).toHaveLength(3) // not the bank's own
    expect(list.textContent).not.toMatch(/verified|guaranteed|correct answer/i)
  })

  it('is approved once, with the questions a person kept', async () => {
    const { calls } = show({ drafts: [round([question(0), question(1, { type: 'code', options: [], correct: [], marks: 3 })])] })
    fireEvent.click((await screen.findAllByRole('button', { name: 'Remove' }))[0])
    expect(await screen.findByText('Removed:')).toBeTruthy()
    const form = screen.getByRole('form', { name: 'Approve the technical round' })
    expect(within(form).getByText(/1 question, 3 marks/)).toBeTruthy()
    expect((within(form).getByLabelText('Time (minutes)') as HTMLInputElement).value).toBe('15')
    fireEvent.click(within(form).getByLabelText('Monitor the test')) // the camera goes with it
    fireEvent.click(within(form).getByRole('button', { name: 'Approve and add this round' }))
    await waitFor(() => expect(calls.some((c) => c.url.endsWith('/recruiter/round-drafts/7/approve'))).toBe(true))
    expect(calls.find((c) => c.url.endsWith('/approve'))?.body).toEqual({ title: 'Technical test', duration_minutes: 15, monitored: false, camera: false })
    await waitFor(() => expect(screen.queryByRole('form', { name: 'Approve the technical round' })).toBeNull())
  })

  it('can be read but not approved or changed while it is written', async () => {
    show({ drafts: [round([question(0)], { status: 'running', round: { type: 'technical', wanted: 8, parts_done: 1, parts: 5 } })] })
    expect(await screen.findByText('Writing questions: 1 of 8 so far…')).toBeTruthy()
    expect(screen.getByText('Question number 0?')).toBeTruthy()
    for (const name of ['Approve and add this round', 'Edit', 'Remove']) expect(screen.queryByRole('button', { name })).toBeNull()
  })

  it('finds the drafts that publishing started a moment later', async () => {
    show({ publishedAt: new Date().toISOString(), later: [round([question(0)])] })
    expect(await screen.findByRole('button', { name: 'Draft this round' })).toBeTruthy()
    expect(screen.queryByText('Question number 0?')).toBeNull()
    expect(await screen.findByText('Question number 0?', {}, { timeout: 4000 })).toBeTruthy()
  })

  it('explains a draft that is short or failed', async () => {
    show({ drafts: [round([question(0)], { error_message: 'The AI model stopped responding, so some questions are missing.', round: { type: 'technical', wanted: 4, parts_done: 1, parts: 4 } })] })
    expect(await screen.findByText(/some questions are missing/)).toBeTruthy()
    expect(screen.getByText(/3 fewer than you asked for/)).toBeTruthy()
    cleanup()
    show({ drafts: [round([], { status: 'failed', error_message: 'None of the drafted questions passed the checks.' })], room: false })
    expect(await screen.findByText(/None of the drafted questions/)).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Throw away' })).toBeTruthy()
  })
})

describe('suggestedMinutes', () => {
  it('rounds up to five minutes and never goes under the shortest round', () => {
    expect(suggestedMinutes([])).toBe(5)
    expect(suggestedMinutes(['single_choice', 'single_choice'])).toBe(5)
    expect(suggestedMinutes(['single_choice', 'single_choice', 'short_text', 'code'])).toBe(20)
  })
})
