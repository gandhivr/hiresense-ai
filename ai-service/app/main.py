import logging
import time
import uuid
from typing import Annotated

from fastapi import APIRouter, Depends, FastAPI, File, HTTPException, Request, UploadFile, status
from fastapi.responses import JSONResponse

from app.config import Settings, get_settings
from app.llm import assessments as llm_assessments
from app.llm import drafts as llm_drafts
from app.llm import sources as llm_sources
from app.llm import tasks as llm_tasks
from app.llm.providers import LLMError, LLMProvider, get_provider, get_question_writer
from app.llm.schemas import (
    AssessmentSummaryRequest,
    AssessmentSummaryResponse,
    InterviewDraftRequest,
    InterviewDraftResponse,
    InterviewQuestionsRequest,
    InterviewQuestionsResponse,
    JobInterviewRequest,
    LLMStatus,
    MarkAnswerRequest,
    MarkAnswerResponse,
    QuestionDraftsRequest,
    QuestionDraftsResponse,
    RecruiterSummaryRequest,
    RecruiterSummaryResponse,
    ResumeSuggestionsRequest,
    ResumeSuggestionsResponse,
    WriterStatus,
)
from app.matching.scoring import VERSIONS, match
from app.parsing.job import PARSER_VERSION as JOB_PARSER_VERSION
from app.parsing.job import parse_job_text
from app.parsing.pdf import PdfError, read_pdf
from app.parsing.resume import PARSER_VERSION as RESUME_PARSER_VERSION
from app.parsing.resume import parse_resume_lines
from app.schemas import (
    EducationRequirement,
    Evidence,
    JobSkillOut,
    MatchRequest,
    MatchResponse,
    ParseJobRequest,
    ParseJobResponse,
    ParseResumeResponse,
    ResumeEducation,
    ResumeItem,
    ResumeSection,
    ResumeSkill,
)
from app.security import require_internal_token
from app.skills import get_taxonomy

logger = logging.getLogger("hiresense.ai")
if not logger.handlers:  # INFO lines (model call sizes and timings) next to uvicorn's own log
    _handler = logging.StreamHandler()
    _handler.setFormatter(logging.Formatter("%(levelname)s:     %(name)s - %(message)s"))
    logger.addHandler(_handler)
    logger.setLevel(logging.INFO)

app = FastAPI(
    title="HireSense AI service",
    version="0.8.0",
    description="Internal service for Laravel: reads resumes and job descriptions and explains how well they match.",
)


@app.middleware("http")
async def correlation_and_limits(request: Request, call_next):
    """Carry Laravel's X-Correlation-ID through (or create one), and refuse oversized bodies early."""
    cid = request.headers.get("x-correlation-id") or uuid.uuid4().hex
    request.state.correlation_id = cid

    try:
        settings = get_settings()
        upload_limit, json_limit = settings.max_upload_bytes, settings.max_json_bytes
    except Exception:  # misconfigured token: /health still answers, /internal refuses in the dependency
        upload_limit, json_limit = 5 * 1024 * 1024, 1024 * 1024
    limit = upload_limit + 64 * 1024 if request.url.path.endswith("/parse-resume") else json_limit
    length = request.headers.get("content-length")
    if length and length.isdigit() and int(length) > limit:
        response = JSONResponse(
            status_code=status.HTTP_413_REQUEST_ENTITY_TOO_LARGE,
            content={"detail": {"code": "too_large", "message": "The request is too large."}},
        )
    else:
        started = time.perf_counter()
        response = await call_next(request)
        # Log only metadata: never resume or job text.
        logger.info(
            "%s %s -> %s in %.0f ms [cid=%s]",
            request.method, request.url.path, response.status_code, (time.perf_counter() - started) * 1000, cid,
        )
    response.headers["X-Correlation-ID"] = cid
    return response


@app.get("/health")
def health() -> dict[str, str]:
    return {"status": "ok"}


def _error(status_code: int, code: str, message: str) -> HTTPException:
    return HTTPException(status_code=status_code, detail={"code": code, "message": message})


internal = APIRouter(prefix="/internal/v1", dependencies=[Depends(require_internal_token)])


@internal.get("/ping")
def ping() -> dict[str, str]:
    return {"status": "ok"}


@internal.post("/parse-resume", response_model=ParseResumeResponse)
def parse_resume(
    file: Annotated[UploadFile, File(description="The resume PDF")],
    settings: Annotated[Settings, Depends(get_settings)],
) -> ParseResumeResponse:
    data = file.file.read(settings.max_upload_bytes + 1)
    if len(data) > settings.max_upload_bytes:
        raise _error(413, "too_large", f"The resume must be {settings.max_upload_bytes // (1024 * 1024)} MB or smaller.")
    try:
        pdf = read_pdf(data, max_pages=settings.max_pdf_pages)
    except PdfError as e:
        raise _error(422, e.code, e.message) from e

    taxonomy = get_taxonomy()
    parsed = parse_resume_lines(pdf.lines, taxonomy)
    warnings = list(parsed.warnings)
    if pdf.unreadable_glyphs > 20:
        warnings.append("unreadable_characters")

    return ParseResumeResponse(
        parser_version=RESUME_PARSER_VERSION,
        taxonomy_version=taxonomy.version,
        page_count=pdf.page_count,
        sections=[
            ResumeSection(
                type=s.type,
                heading=s.heading,
                page=s.page,
                text="\n".join(i.text for i in s.items),
                items=[ResumeItem(text=i.text, page=i.page) for i in s.items],
            )
            for s in parsed.sections
        ],
        skills=[
            ResumeSkill(
                name=s.name,
                category=s.category,
                strength=s.strength,
                mentions=s.mentions,
                evidence=[Evidence(text=e.text, section=e.section, page=e.page) for e in s.evidence],
            )
            for s in parsed.skills
        ],
        education=ResumeEducation(highest_level=parsed.education_level, certifications=parsed.certifications),
        warnings=warnings,
    )


@internal.post("/parse-job", response_model=ParseJobResponse)
def parse_job(body: ParseJobRequest) -> ParseJobResponse:
    taxonomy = get_taxonomy()
    job = parse_job_text(body.description, taxonomy, title=body.title)
    return ParseJobResponse(
        parser_version=JOB_PARSER_VERSION,
        taxonomy_version=taxonomy.version,
        title=job.title,
        required_skills=[JobSkillOut(name=s.name, source=s.source) for s in job.required],
        preferred_skills=[JobSkillOut(name=s.name, source=s.source) for s in job.preferred],
        alternatives=job.alternatives,
        experience_min_years=job.experience_min_years,
        responsibilities=job.responsibilities,
        education_requirement=(
            EducationRequirement(
                level=job.education.level,
                equivalent_experience_ok=job.education.equivalent_experience_ok,
                certifications=job.education.certifications,
                certifications_any_of=job.education.certifications_any_of,
                text=job.education.text,
            )
            if job.education
            else None
        ),
    )


@internal.post("/match", response_model=MatchResponse)
def match_resume(body: MatchRequest, settings: Annotated[Settings, Depends(get_settings)]) -> MatchResponse:
    if settings.score_version not in VERSIONS:
        raise _error(500, "bad_config", f"Unknown score version {settings.score_version!r}.")
    return match(body, get_taxonomy(), settings.score_version)


# ------------------------------------------------------------------ language-model features (Phase 6)

# unavailable -> 503 so Laravel's queue retries later; the rest are final answers for this request.
_LLM_HTTP = {"unavailable": 503, "malformed": 422, "refused": 422, "too_long": 422}
Provider = Annotated[LLMProvider | None, Depends(get_provider)]
# May be Gemini. Only for requests without a resume, an answer or a name.
QuestionWriter = Annotated[LLMProvider | None, Depends(get_question_writer)]


def _llm(provider: LLMProvider | None, call):
    if provider is None:
        raise _error(422, "llm_disabled", "AI writing features are switched off on this server.")
    try:
        return call(provider)
    except LLMError as e:
        raise _error(_LLM_HTTP.get(e.code, 503), f"llm_{e.code}", e.message) from e


@internal.get("/llm/status", response_model=LLMStatus)
def llm_status(provider: Provider, writer: QuestionWriter, settings: Annotated[Settings, Depends(get_settings)]) -> LLMStatus:
    def state(p: LLMProvider | None) -> WriterStatus:
        if p is None:
            return WriterStatus(enabled=False, provider=None, model=None, ready=False, message="AI writing features are switched off.")
        s = p.status()
        return WriterStatus(enabled=True, provider=s.provider, model=s.model, ready=s.ready, message=s.message)

    main = state(provider)
    return LLMStatus(
        **main.model_dump(), question_writer=main if writer is provider else state(writer), source_check=settings.source_check,
    )


@internal.post("/llm/interview-questions", response_model=InterviewQuestionsResponse)
def llm_interview_questions(body: InterviewQuestionsRequest, provider: Provider) -> InterviewQuestionsResponse:
    return _llm(provider, lambda p: llm_tasks.interview_questions(body, p, get_taxonomy()))


@internal.post("/llm/resume-suggestions", response_model=ResumeSuggestionsResponse)
def llm_resume_suggestions(body: ResumeSuggestionsRequest, provider: Provider) -> ResumeSuggestionsResponse:
    return _llm(provider, lambda p: llm_tasks.resume_suggestions(body, p, get_taxonomy()))


@internal.post("/llm/recruiter-summary", response_model=RecruiterSummaryResponse)
def llm_recruiter_summary(body: RecruiterSummaryRequest, provider: Provider) -> RecruiterSummaryResponse:
    return _llm(provider, lambda p: llm_tasks.recruiter_summary(body, p, get_taxonomy()))


@internal.post("/llm/mark-answer", response_model=MarkAnswerResponse)
def llm_mark_answer(body: MarkAnswerRequest, provider: Provider) -> MarkAnswerResponse:
    return _llm(provider, lambda p: llm_assessments.mark_answer(body, p))


@internal.post("/llm/assessment-summary", response_model=AssessmentSummaryResponse)
def llm_assessment_summary(body: AssessmentSummaryRequest, provider: Provider) -> AssessmentSummaryResponse:
    return _llm(provider, lambda p: llm_assessments.assessment_summary(body, p))


@internal.post("/llm/draft-interview", response_model=InterviewDraftResponse)
def llm_draft_interview(body: InterviewDraftRequest, provider: Provider) -> InterviewDraftResponse:
    return _llm(provider, lambda p: llm_drafts.draft_interview(body, p, get_taxonomy()))


@internal.post("/llm/draft-questions", response_model=QuestionDraftsResponse)
def llm_draft_questions(
    body: QuestionDraftsRequest, provider: QuestionWriter, settings: Annotated[Settings, Depends(get_settings)],
) -> QuestionDraftsResponse:
    if body.verify:
        checker = llm_sources.check_answers if settings.source_check else None
        return _llm(provider, lambda p: llm_drafts.draft_verified(body, p, checker))
    return _llm(provider, lambda p: llm_drafts.draft_questions(body, p))


@internal.post("/llm/draft-job-interview", response_model=InterviewDraftResponse)
def llm_draft_job_interview(body: JobInterviewRequest, provider: QuestionWriter) -> InterviewDraftResponse:
    return _llm(provider, lambda p: llm_drafts.draft_job_interview(body, p, get_taxonomy()))


app.include_router(internal)
