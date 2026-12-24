# syntax=docker/dockerfile:1
# React app, built once and served by nginx, which also passes /api and /sanctum to Laravel.
# Build context: the repository root.

FROM node:26-bookworm-slim AS build
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
# Type-checks, then builds into dist/.
RUN npm run build

FROM nginx:stable-alpine
COPY infrastructure/frontend/forwarded.conf /etc/nginx/conf.d/00-forwarded.conf
COPY infrastructure/frontend/nginx.conf /etc/nginx/conf.d/default.conf
COPY infrastructure/frontend/security-headers.conf /etc/nginx/snippets/security-headers.conf
COPY infrastructure/frontend/proxy.conf /etc/nginx/snippets/proxy.conf
COPY --from=build /app/dist /usr/share/nginx/html
