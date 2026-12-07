# NightLifeBD — Complete Project GitHub Remaining Items

**Date:** 2026-12-07

## 1. Historical Git Secret Warning (Not Rewritten)
- `git log --all --oneline -- .env .env.production .env.backup` shows `.env` existed in early history commits `4bbcdd5` and `8bae5ea` before being untracked in `4cfa892` (`Security: Untrack .env from version control`).
- **Policy Followed:** Git history was **not** rewritten or force-pushed.
- **Required Action:** Rotate any API keys, database passwords, or `APP_KEY` values that ever appeared in those early commits before deploying to staging/production.

## 2. Checks Blocked or External to Local Host
- **Docker build & container boot:** `docker` is not installed locally (`Dockerfile` must be built/verified on Docker host or Render).
- **Live PostgreSQL 15+:** `psql` and `pdo_pgsql` are not installed locally (must be verified in CI or Render PostgreSQL staging).
- **Live external S3/R2 bucket & Render services:** Not provisioned/tested locally (`NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false` preserved).
- **`main` branch divergence:** Local `main` (`46d841b`) is separate from active working branch `Marufs-bd`; this synchronization targets `Marufs-bd` -> `origin/Marufs-bd` only.
