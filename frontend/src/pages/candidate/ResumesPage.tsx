import { useRef, useState, type ChangeEvent, type DragEvent } from 'react'
import { Link } from 'react-router'
import { EmptyState, ErrorNote, PageHeader, StatusBadge } from '../../components/ui'
import { formatBytes, formatDate } from '../../lib/format'
import { Icon } from '../../components/icons'
import { btn, card } from '../../lib/styles'
import {
  MAX_RESUMES,
  checkResumeFile,
  useDeleteResume,
  useReplaceResume,
  useResumes,
  isStuck,
  useRetryParse,
  useUploadResume,
  type Resume,
} from '../../features/resumes/hooks'
import { ApiError } from '../../lib/api'

const errorText = (e: unknown) =>
  e instanceof ApiError ? (e.messagesFor('file')[0] ?? e.message) : e instanceof Error ? e.message : 'Upload failed.'

export default function ResumesPage() {
  const { data: resumes, isLoading, error } = useResumes()
  const uploadMutation = useUploadResume()
  const [message, setMessage] = useState<string | null>(null)
  const [dragging, setDragging] = useState(false)
  const inputRef = useRef<HTMLInputElement>(null)
  const atLimit = (resumes?.length ?? 0) >= MAX_RESUMES

  const handle = (file: File | undefined) => {
    if (!file) return
    const problem = checkResumeFile(file)
    if (problem) return setMessage(problem)
    setMessage(null)
    uploadMutation.mutate(file, { onError: (e) => setMessage(errorText(e)) })
  }

  const onDrop = (e: DragEvent) => {
    e.preventDefault()
    setDragging(false)
    if (!atLimit) handle(e.dataTransfer.files[0])
  }

  return (
    <section className="space-y-6">
      <PageHeader
        title="My resumes"
        subtitle="PDF only, up to 5 MB. Your files are private: only you can open them. Each one is read automatically so you can check the skills found."
      />

      <div
        onDragOver={(e) => {
          e.preventDefault()
          setDragging(true)
        }}
        onDragLeave={() => setDragging(false)}
        onDrop={onDrop}
        className={`relative overflow-hidden rounded-3xl border-2 border-dashed px-6 py-12 text-center transition duration-300 ease-out-expo ${
          dragging ? 'scale-[1.01] border-brand-500 bg-brand-50/80' : 'border-slate-300/80 bg-white/70 hover:border-brand-300'
        }`}
      >
        <div
          className="pointer-events-none absolute inset-x-0 -top-28 mx-auto size-56 rounded-full bg-brand-200/50 blur-3xl"
          aria-hidden="true"
        />
        <span
          className={`relative mx-auto mb-4 grid size-14 place-items-center rounded-2xl text-white shadow-lg shadow-brand-700/30 transition duration-500 ease-out-expo ${
            dragging ? '-translate-y-1 rotate-6 bg-brand-600' : 'bg-ink-900'
          }`}
        >
          <Icon name="upload" className="size-6" />
        </span>
        <p className="relative text-slate-700">
          {atLimit ? `You have ${MAX_RESUMES} resumes, the maximum. Delete or replace one to upload another.` : 'Drag a PDF here, or'}
        </p>
        {!atLimit && (
          <button
            className={`${btn.primary} relative mt-4`}
            disabled={uploadMutation.isPending}
            onClick={() => inputRef.current?.click()}
          >
            {uploadMutation.isPending ? 'Uploading…' : 'Choose a PDF'}
          </button>
        )}
        <input
          ref={inputRef}
          type="file"
          accept="application/pdf,.pdf"
          className="hidden"
          aria-label="Upload resume PDF"
          onChange={(e: ChangeEvent<HTMLInputElement>) => {
            handle(e.target.files?.[0])
            e.target.value = ''
          }}
        />
        {message && (
          <p role="alert" className="relative mt-3 text-sm text-red-600">
            {message}
          </p>
        )}
      </div>

      <ErrorNote error={error} />
      {isLoading && <p className="text-slate-500">Loading…</p>}
      {resumes && resumes.length === 0 && <EmptyState title="No resumes yet">Upload your first PDF above.</EmptyState>}

      <ul className="space-y-3">
        {resumes?.map((r) => <ResumeRow key={r.id} resume={r} />)}
      </ul>
    </section>
  )
}

function ResumeRow({ resume }: { resume: Resume }) {
  const replace = useReplaceResume()
  const remove = useDeleteResume()
  const retry = useRetryParse()
  const [message, setMessage] = useState<string | null>(null)
  const inputRef = useRef<HTMLInputElement>(null)

  const onReplace = (file: File | undefined) => {
    if (!file) return
    const problem = checkResumeFile(file)
    if (problem) return setMessage(problem)
    setMessage(null)
    replace.mutate({ id: resume.id, file }, { onError: (e) => setMessage(errorText(e)) })
  }

  return (
    <li className={`space-y-2 p-4 transition duration-300 hover:-translate-y-0.5 sm:p-5 ${card}`}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex min-w-0 items-center gap-3.5">
          <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-red-50 text-red-500 ring-1 ring-red-100">
            <Icon name="file" />
          </span>
          <div className="min-w-0">
            <Link
              to={`/candidate/resumes/${resume.id}`}
              className="block truncate font-medium text-ink-900 underline-offset-4 hover:underline"
              title={resume.original_filename}
            >
              {resume.original_filename}
            </Link>
            <p className="text-xs text-slate-500">
              {formatBytes(resume.file_size)} · uploaded {formatDate(resume.updated_at)}
              {resume.parse_status === 'parsed' && resume.skills_count !== undefined && ` · ${resume.skills_count} skills found`}
            </p>
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <StatusBadge status={resume.parse_status} />
          {resume.parse_status === 'parsed' && (
            <Link to={`/candidate/resumes/${resume.id}`} className={btn.primary}>
              Review skills
            </Link>
          )}
          {(resume.parse_status === 'failed' || isStuck(resume)) && (
            <button
              className={btn.primary}
              disabled={retry.isPending}
              onClick={() => retry.mutate(resume.id, { onError: (e) => setMessage(errorText(e)) })}
            >
              <Icon name="refresh" className="size-4" /> {resume.parse_status === 'failed' ? 'Try again' : 'Read now'}
            </button>
          )}
          <a href={resume.file_url} target="_blank" rel="noopener" referrerPolicy="same-origin" className={btn.secondary}>
            View
          </a>
          <button className={btn.secondary} disabled={replace.isPending} onClick={() => inputRef.current?.click()}>
            {replace.isPending ? 'Replacing…' : 'Replace'}
          </button>
          <button
            className={btn.danger}
            disabled={remove.isPending}
            onClick={() =>
              window.confirm(
                `Delete "${resume.original_filename}"? The file, the skills read from it and its analyses are removed permanently. Applications you've sent keep their own copy.`,
              ) &&
              remove.mutate(resume.id, { onError: (e) => setMessage(errorText(e)) })
            }
          >
            Delete
          </button>
          <input
            ref={inputRef}
            type="file"
            accept="application/pdf,.pdf"
            className="hidden"
            aria-label={`Replace ${resume.original_filename}`}
            onChange={(e) => {
              onReplace(e.target.files?.[0])
              e.target.value = ''
            }}
          />
        </div>
      </div>
      {resume.parse_status === 'failed' && resume.parse_error && <p className="text-sm text-red-600">{resume.parse_error}</p>}
      {message && (
        <p role="alert" className="text-sm text-red-600">
          {message}
        </p>
      )}
    </li>
  )
}
