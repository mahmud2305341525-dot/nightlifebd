# NightLifeBD — Phase 9, Batch 6: Docker Verification Report

**Date:** 2026-12-07  
**Status Summary:** **BLOCKED** (Docker CLI/daemon unavailable on local Windows host)

## 1. Status Matrix
| Check | Status | Details |
|---|---|---|
| Local Vite build (`npm run build`) | **VERIFIED** | `vite 7.3.7`, 59 modules transformed, built in `1.92s`, exit `0`. |
| Laravel cache compatibility (`config:cache`, `route:cache`, `optimize:clear`) | **VERIFIED** | `ConfigCache=0`, `RouteCache=0`. |
| `Dockerfile`, `.dockerignore`, `docker/*` static inspection | **VERIFIED** | Multi-stage `node:20-alpine` -> `composer:2` -> `php:8.2-fpm-alpine` + Nginx; excludes `.env` and `*.sqlite`; binds `${PORT:-10000}`; Cron/Worker mode skips `route:cache`/`view:cache`. |
| `docker build` & live container boot / `/health/live` / graceful `SIGTERM` | **BLOCKED** | `Get-Command docker` returned empty (`docker` is not installed on this Windows host). |
| `FAILED` checks | None | — |

## 2. Verification Commands for a Docker-Enabled Host
```bash
docker build -t nightlifebd:staging .
docker run --rm -d -p 10000:10000 -e PORT=10000 -e APP_ENV=production -e APP_DEBUG=false \
  -e APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" \
  -e NIGHTLIFE_PAYMENTS_DRIVER=none -e NIGHTLIFE_DEMO_ENABLED=false \
  --name nl_verify nightlifebd:staging
curl -fsS http://127.0.0.1:10000/health/live
docker logs nl_verify
docker stop nl_verify
```
