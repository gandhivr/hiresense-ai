import { useState } from 'react'
import { Icon } from '../../components/icons'
import { EmptyState, ErrorNote, PageHeader, Pagination, Skeleton } from '../../components/ui'
import BankDrafts from '../../features/assessments/BankDrafts'
import { AnswerKey, QuestionBasis, SourceNote } from '../../features/assessments/components'
import { QUESTION_TYPE_LABEL } from '../../features/assessments/format'
import {
  useAddSamples,
  useDeleteQuestion,
  useQuestionBank,
  useSaveQuestion,
  type Question,
  type QuestionType,
} from '../../features/assessments/hooks'
import QuestionEditor from '../../features/assessments/QuestionEditor'
import { btn, card, input } from '../../lib/styles'

/** The organization's question bank (/recruiter/questions): what assessment rounds draw from. */
export default function QuestionBankPage() {
  const [type, setType] = useState<QuestionType | ''>('')
  const [topic, setTopic] = useState('')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<number | 'new' | null>(null)
  const { data, isLoading, error } = useQuestionBank({ type, topic, q: q.trim(), page })
  const samples = useAddSamples()
  const save = useSaveQuestion()
  const topics = data?.meta.topics ?? []
  const empty = data?.meta.bank_size === 0
  /** Opens the form for a question, without the last one's errors. */
  const edit = (id: number | 'new') => {
    save.reset()
    setEditing(id)
  }

  return (
    <section className="space-y-6">
      <PageHeader
        eyebrow="Assessments"
        title="Question bank"
        subtitle="Questions your team can use in a job’s assessment rounds. Candidates see the questions, never the answers or the marking guide."
        actions={
          !empty && (
            <button className={btn.primary} onClick={() => edit('new')} disabled={editing === 'new'}>
              <Icon name="plus" className="size-4" /> New question
            </button>
          )
        }
      />

      {editing === 'new' && <QuestionEditor save={save} topics={topics} onDone={() => setEditing(null)} />}

      {empty && editing !== 'new' && (
        <EmptyState title="Your question bank is empty">
          <p className="mx-auto max-w-lg">
            Start with 19 sample questions (aptitude, technical basics and two interview questions, every answer checked by hand), then
            edit them and add your own. Or write your first one.
          </p>
          <div className="mt-5 flex flex-wrap justify-center gap-2">
            <button className={btn.primary} onClick={() => samples.mutate()} disabled={samples.isPending}>
              <Icon name="sparkles" className="size-4" /> {samples.isPending ? 'Adding…' : 'Add sample questions'}
            </button>
            <button className={btn.secondary} onClick={() => edit('new')}>
              Write a question
            </button>
          </div>
          <div className="mt-3">
            <ErrorNote error={samples.error} />
          </div>
        </EmptyState>
      )}

      {data && <BankDrafts topics={topics} />}

      {!empty && (
        <div className="flex flex-wrap items-end gap-3">
          <label className="text-sm font-medium text-slate-700">
            Type
            <select
              className={`${input} mt-1 w-44`}
              value={type}
              onChange={(e) => {
                setType(e.target.value as QuestionType | '')
                setPage(1)
              }}
            >
              <option value="">All types</option>
              {(Object.keys(QUESTION_TYPE_LABEL) as QuestionType[]).map((t) => (
                <option key={t} value={t}>
                  {QUESTION_TYPE_LABEL[t]}
                </option>
              ))}
            </select>
          </label>
          <label className="text-sm font-medium text-slate-700">
            Topic
            <select
              className={`${input} mt-1 w-48`}
              value={topic}
              onChange={(e) => {
                setTopic(e.target.value)
                setPage(1)
              }}
            >
              <option value="">All topics</option>
              {topics.map((t) => (
                <option key={t} value={t}>
                  {t}
                </option>
              ))}
            </select>
          </label>
          <label className="min-w-56 flex-1 text-sm font-medium text-slate-700">
            Search
            <input
              className={`${input} mt-1`}
              type="search"
              value={q}
              placeholder="Words in the question"
              onChange={(e) => {
                setQ(e.target.value)
                setPage(1)
              }}
            />
          </label>
          {data && (
            <p className="pb-2.5 text-sm text-slate-500">
              {data.meta.total} of {data.meta.bank_size} {data.meta.bank_size === 1 ? 'question' : 'questions'}
            </p>
          )}
        </div>
      )}

      <ErrorNote error={error} />
      {isLoading && (
        <div className="space-y-3" aria-busy="true">
          <Skeleton className="h-24 w-full rounded-2xl" />
          <Skeleton className="h-24 w-full rounded-2xl" />
        </div>
      )}
      {data && !empty && data.data.length === 0 && <EmptyState title="No questions match">Try another type, topic or word.</EmptyState>}

      <ul className="space-y-3">
        {data?.data.map((question) =>
          editing === question.id ? (
            <li key={question.id}>
              <QuestionEditor question={question} save={save} topics={topics} onDone={() => setEditing(null)} />
            </li>
          ) : (
            <QuestionRow key={question.id} question={question} onEdit={() => edit(question.id)} />
          ),
        )}
      </ul>
      {data && <Pagination page={data.meta.current_page} lastPage={data.meta.last_page} onChange={setPage} />}
    </section>
  )
}

function QuestionRow({ question: q, onEdit }: { question: Question; onEdit: () => void }) {
  const [open, setOpen] = useState(false)
  const remove = useDeleteQuestion()
  const rounds = q.rounds_count ?? 0

  const confirmDelete = () =>
    window.confirm(
      rounds > 0
        ? `Delete this question? It will be taken out of ${rounds} ${rounds === 1 ? 'round' : 'rounds'}. Assessments already started keep their copy.`
        : 'Delete this question?',
    ) && remove.mutate(q.id)

  return (
    <li className={`p-4 sm:p-5 ${card}`}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-2 text-xs">
            <span className="rounded-full bg-brand-50 px-2 py-0.5 font-semibold text-brand-700">{QUESTION_TYPE_LABEL[q.type]}</span>
            {q.topic && <span className="rounded-full bg-slate-100 px-2 py-0.5 font-medium text-slate-600">{q.topic}</span>}
            <span className="text-slate-500">
              {q.marks} {q.marks === 1 ? 'mark' : 'marks'}
            </span>
            {rounds > 0 && (
              <span className="text-slate-400">
                · in {rounds} {rounds === 1 ? 'round' : 'rounds'}
              </span>
            )}
          </div>
          <p className={`mt-2 whitespace-pre-line text-[15px] text-ink-900 ${open ? '' : 'line-clamp-2'}`}>{q.body}</p>
        </div>
        <div className="flex shrink-0 gap-1">
          <button className={`${btn.secondary} px-3 py-1.5`} onClick={() => setOpen(!open)} aria-expanded={open}>
            {open ? 'Hide answer' : 'Show answer'}
          </button>
          <button className={`${btn.secondary} px-3 py-1.5`} onClick={onEdit}>
            Edit
          </button>
          <button className={`${btn.danger} px-3 py-1.5`} onClick={confirmDelete} disabled={remove.isPending} aria-label="Delete question">
            <Icon name="trash" className="size-4" />
          </button>
        </div>
      </div>
      {open && (
        <>
          <AnswerKey question={q} />
          {q.source?.result === 'supported' && (
            <div className="mt-3">
              <SourceNote source={q.source} />
            </div>
          )}
          <QuestionBasis aiDrafted={q.ai_drafted} />
        </>
      )}
      <ErrorNote error={remove.error} />
    </li>
  )
}
