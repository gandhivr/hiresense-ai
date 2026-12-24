import hmac
from typing import Annotated

from fastapi import Depends, HTTPException, Security, status
from fastapi.security import APIKeyHeader

from app.config import Settings, get_settings

# Declared as an API-key scheme so the /docs page shows an "Authorize" button for it.
_token_header = APIKeyHeader(
    name="X-Internal-Token",
    auto_error=False,
    description="Shared secret: AI_INTERNAL_TOKEN in ai-service/.env (same value as AI_SERVICE_TOKEN in backend/.env).",
)


def require_internal_token(
    settings: Annotated[Settings, Depends(get_settings)],
    x_internal_token: Annotated[str | None, Security(_token_header)] = None,
) -> None:
    """Reject any internal call that does not carry the shared service token."""
    if x_internal_token is None or not hmac.compare_digest(
        x_internal_token.encode(), settings.internal_token.encode()
    ):
        raise HTTPException(status_code=status.HTTP_401_UNAUTHORIZED, detail="invalid internal token")
