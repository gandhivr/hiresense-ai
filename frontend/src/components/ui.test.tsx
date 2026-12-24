import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { ActivityRow, HealthCard } from '../features/admin/components'
import type { AuditEntry } from '../features/admin/hooks'
import { EmptyState, ErrorNote, Pagination, StatusBadge } from './ui'

describe('StatusBadge', () => {
  it('uses plain words for resume and analysis states', () => {
    render(
      <>
        <StatusBadge status="parsed" />
        <StatusBadge status="pending" />
        <StatusBadge status="published" label="Open" />
      </>,
    )
    expect(screen.getByText('Ready')).toBeInTheDocument()
    expect(screen.getByText('Waiting to be read')).toBeInTheDocument()
    expect(screen.getByText('Open')).toBeInTheDocument()
  })
})

describe('Pagination', () => {
  it('is hidden for a single page', () => {
    const { container } = render(<Pagination page={1} lastPage={1} onChange={() => {}} />)
    expect(container).toBeEmptyDOMElement()
  })

  it('disables the ends and reports the page asked for', () => {
    const onChange = vi.fn()
    render(<Pagination page={1} lastPage={3} onChange={onChange} />)
    expect(screen.getByRole('button', { name: 'Previous' })).toBeDisabled()
    fireEvent.click(screen.getByRole('button', { name: 'Next' }))
    expect(onChange).toHaveBeenCalledWith(2)
    expect(screen.getByText('Page 1 of 3')).toBeInTheDocument()
  })
})

describe('EmptyState and ErrorNote', () => {
  it('show their message, and ErrorNote shows nothing without an error', () => {
    const { container } = render(<ErrorNote error={null} />)
    expect(container).toBeEmptyDOMElement()
    render(
      <>
        <EmptyState title="No jobs here yet">Create one</EmptyState>
        <ErrorNote error={new Error('The AI service isn’t responding.')} />
      </>,
    )
    expect(screen.getByText('No jobs here yet')).toBeInTheDocument()
    expect(screen.getByRole('alert')).toHaveTextContent('The AI service isn’t responding.')
  })
})

describe('admin components', () => {
  const failedSignIn: AuditEntry = {
    id: 7,
    action: 'auth.login_failed',
    action_label: 'Sign-in failed',
    area: 'auth',
    actor: null,
    actor_role: null,
    subject: { type: 'user', id: 3, name: 'Kiran Demo' },
    properties: { reason: 'wrong_password' },
    ip_address: '127.0.0.1',
    user_agent: 'Mozilla/5.0 (Windows NT 10.0) Chrome/140.0 Safari/537.36 Edg/140.0',
    created_at: new Date().toISOString(),
  }

  it('describes a failed sign-in without an actor', () => {
    render(
      <ul>
        <ActivityRow entry={failedSignIn} />
      </ul>,
    )
    expect(screen.getByText('Sign-in failed')).toBeInTheDocument()
    expect(screen.getByText('Someone not signed in')).toBeInTheDocument()
    expect(screen.getByText('Account: Kiran Demo')).toBeInTheDocument()
    expect(screen.getByText('Wrong password')).toBeInTheDocument()
    expect(screen.getByText('127.0.0.1 · Edge on Windows')).toBeInTheDocument()
    expect(screen.getByText('just now')).toBeInTheDocument()
  })

  it('compact rows leave out the details', () => {
    render(
      <ul>
        <ActivityRow entry={failedSignIn} compact />
      </ul>,
    )
    expect(screen.queryByText('Wrong password')).not.toBeInTheDocument()
  })

  it('health cards state their condition in words, not only colour', () => {
    render(
      <>
        <HealthCard title="AI service" icon="sparkles" tone="problem" message="The AI service could not be reached." />
        <HealthCard title="AI writing" icon="text" tone="off" message="Switched off." />
      </>,
    )
    expect(screen.getByText('Needs attention')).toBeInTheDocument()
    expect(screen.getByText('Switched off')).toBeInTheDocument()
  })
})
