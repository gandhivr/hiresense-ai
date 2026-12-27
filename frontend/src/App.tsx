import { MutationCache, QueryCache, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ComponentType, ReactNode } from 'react'
import { createBrowserRouter, RouterProvider } from 'react-router'
import { FullPageMessage, GuestOnly, HomeRedirect, RequireRole } from './auth/guards'
import AppLayout from './components/AppLayout'
import PageLoading from './components/PageLoading'
import RouteError from './components/RouteError'
import { ApiError } from './lib/api'
import { rememberSignOutReason, signOutReasonFor } from './lib/session'

/*
 * Pages download per area on the first visit to it: sign-in, candidate, recruiter, admin. The
 * landing page then doesn't carry the whole app, and moving around inside an area is instant.
 * While a page opened by its address downloads, its `hydrateFallbackElement` shows; when a link
 * leads to a new area, the current page stays (with a progress line in the header) until it's ready.
 */
const guest = () => import('./routes/guest')
const candidate = () => import('./routes/candidate')
const recruiter = () => import('./routes/recruiter')
const admin = () => import('./routes/admin')
const account = () => import('./routes/account')
const notFound = () => import('./pages/Dashboards')

function page<M>(load: () => Promise<M>, pick: (module: M) => ComponentType, fallback: ReactNode = <PageLoading />) {
  return {
    lazy: async () => ({ Component: pick(await load()) }),
    hydrateFallbackElement: fallback,
  }
}

const guestLoading = <FullPageMessage text="Loading…" loading />

/**
 * Any 401 means the session has ended: it expired, or an admin suspended the account. Forget
 * the signed-in user, and the route guards send the browser to the sign-in page.
 */
const onAuthError = (error: unknown) => {
  if (!(error instanceof ApiError) || error.status !== 401) return
  if (queryClient.getQueryData(['me'])) rememberSignOutReason(signOutReasonFor(error.message))
  queryClient.setQueryData(['me'], null)
}

const queryClient: QueryClient = new QueryClient({
  queryCache: new QueryCache({ onError: onAuthError }),
  mutationCache: new MutationCache({ onError: onAuthError }),
  defaultOptions: {
    queries: {
      refetchOnWindowFocus: false,
      // Don't retry "not found / forbidden / validation" errors; they won't change on retry.
      retry: (count, error) => !(error instanceof ApiError && error.status >= 400 && error.status < 500) && count < 2,
    },
  },
})

const router = createBrowserRouter([
  {
    // A page that fails to download (a tab opened before a new release) or crashes while rendering.
    errorElement: <RouteError />,
    children: [
      { path: '/', element: <HomeRedirect /> },
      {
        element: <GuestOnly />,
        children: [
          { path: '/login', ...page(guest, (m) => m.LoginPage, guestLoading) },
          { path: '/register', ...page(guest, (m) => m.RegisterPage, guestLoading) },
          { path: '/forgot-password', ...page(guest, (m) => m.ForgotPasswordPage, guestLoading) },
        ],
      },
      // Email links: they work whether or not this browser is signed in, and for any account.
      { path: '/reset-password', ...page(guest, (m) => m.ResetPasswordPage, guestLoading) },
      { path: '/verify-email', ...page(account, (m) => m.VerifyEmailPage, guestLoading) },
      // Taking an assessment: a page of its own, without the app's menus.
      {
        element: <RequireRole roles={['candidate']} />,
        children: [{ path: '/candidate/assessments/:id/take', ...page(candidate, (m) => m.TakeAssessmentPage, guestLoading) }],
      },
      {
        element: <AppLayout />,
        children: [
          { path: '/privacy', ...page(account, (m) => m.PrivacyPage) },
          {
            element: <RequireRole roles={['candidate', 'recruiter', 'admin']} />,
            children: [{ path: '/account', ...page(account, (m) => m.AccountPage) }],
          },
          {
            element: <RequireRole roles={['candidate']} />,
            children: [
              { path: '/candidate', ...page(candidate, (m) => m.CandidateDashboard) },
              { path: '/candidate/resumes', ...page(candidate, (m) => m.ResumesPage) },
              { path: '/candidate/resumes/:id', ...page(candidate, (m) => m.ResumeDetailPage) },
              { path: '/candidate/jobs', ...page(candidate, (m) => m.JobsBrowsePage) },
              { path: '/candidate/jobs/:id', ...page(candidate, (m) => m.JobDetailPage) },
              { path: '/candidate/targets', ...page(candidate, (m) => m.TargetsPage) },
              { path: '/candidate/analyses', ...page(candidate, (m) => m.AnalysesPage) },
              { path: '/candidate/analyses/:id', ...page(candidate, (m) => m.AnalysisPage) },
              { path: '/candidate/applications', ...page(candidate, (m) => m.ApplicationsPage) },
              { path: '/candidate/applications/:id', ...page(candidate, (m) => m.ApplicationPage) },
              { path: '/candidate/practice', ...page(candidate, (m) => m.PracticePage) },
              { path: '/candidate/practice/:id', ...page(candidate, (m) => m.PracticeSetPage) },
              { path: '/candidate/assessments', ...page(candidate, (m) => m.AssessmentsPage) },
              { path: '/candidate/assessments/:id', ...page(candidate, (m) => m.AssessmentIntroPage) },
            ],
          },
          {
            element: <RequireRole roles={['recruiter']} />,
            children: [
              { path: '/recruiter', ...page(recruiter, (m) => m.RecruiterDashboard) },
              { path: '/recruiter/jobs', ...page(recruiter, (m) => m.RecruiterJobsPage) },
              { path: '/recruiter/jobs/new', ...page(recruiter, (m) => m.RecruiterJobFormPage) },
              { path: '/recruiter/jobs/:id', ...page(recruiter, (m) => m.JobDetailPage) },
              { path: '/recruiter/jobs/:id/edit', ...page(recruiter, (m) => m.RecruiterJobFormPage) },
              { path: '/recruiter/jobs/:id/applicants', ...page(recruiter, (m) => m.ApplicantsPage) },
              { path: '/recruiter/applications/:id', ...page(recruiter, (m) => m.ApplicantPage) },
              { path: '/recruiter/applications/:id/interview/:roundId', ...page(recruiter, (m) => m.PrepareInterviewPage) },
              { path: '/recruiter/questions', ...page(recruiter, (m) => m.QuestionBankPage) },
              { path: '/recruiter/jobs/:id/assessment', ...page(recruiter, (m) => m.JobAssessmentPage) },
              { path: '/recruiter/assessments/:id', ...page(recruiter, (m) => m.AttemptReviewPage) },
            ],
          },
          {
            element: <RequireRole roles={['admin']} />,
            children: [
              { path: '/admin', ...page(admin, (m) => m.AdminOverviewPage) },
              { path: '/admin/users', ...page(admin, (m) => m.AdminUsersPage) },
              { path: '/admin/activity', ...page(admin, (m) => m.AdminActivityPage) },
            ],
          },
          { path: '*', ...page(notFound, (m) => m.NotFoundPage) },
        ],
      },
    ],
  },
])

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>
  )
}
