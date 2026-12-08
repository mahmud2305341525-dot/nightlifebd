# Deploy NightLifeBD on Vercel with TiDB Cloud

This deployment uses Vercel's container runtime with FrankenPHP and an external
TiDB Cloud MySQL-compatible database. Local development remains unchanged:
`DB_CONNECTION=mysql` and port `3306` are still the defaults.

## Trade-offs and limits

- Vercel instances are serverless and can cold-start. Keep durable state in
  TiDB, external cache/queue services, and object storage rather than relying
  on instance memory or local files.
- The container filesystem is ephemeral. Files written to local storage may
  disappear between invocations; configure the existing upload disks for S3.
- Vercel Hobby Cron supports at most one run per day, with up to 59 minutes of
  timing variance. It cannot invoke this route every minute. Use an external
  scheduler for minute-level pings, or upgrade to a plan whose cron limits fit
  the workload.
- A `set_time_limit(280)` call does not extend Vercel's function execution
  limit. Long-running jobs can still be terminated by the platform; move
  lengthy work to a queue worker or another suitable service.

## 1. Create a TiDB Cloud Starter cluster

1. Create a TiDB Cloud Starter cluster and a database for NightLifeBD.
2. Create a database user and allow the network access required by your Vercel
   deployment. Avoid exposing the cluster to unrestricted network access when
   the provider offers a narrower option.
3. Use the cluster's MySQL-compatible endpoint and credentials. TiDB Cloud
   Starter connections use port `4000` and require TLS.
4. Confirm the cluster's CA/TLS instructions in TiDB Cloud. For the standard
   CA bundle in this image, configure
   `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt`.

## 2. Configure persistent uploads

Create a bucket with an S3-compatible provider such as Cloudflare R2 or
Backblaze B2. Create an access key limited to this bucket and configure the
provider endpoint, bucket, region, credentials, and public URL as appropriate.
Keep private uploads private; use a public bucket URL only for public assets.

`NIGHTLIFE_STORAGE=s3` selects S3 as the default for uploads and the default
filesystem disk. The existing per-disk settings remain available and take
precedence, so the disks can still be configured independently:

- `REPORT_PHOTOS_DRIVER=s3` for incident/report photos.
- `PRIVATE_STORAGE_DRIVER=s3` for private uploads.
- `VENDOR_QR_DRIVER=s3` for vendor QR uploads.
- `PUBLIC_STORAGE_DRIVER=s3` to use S3 for the public disk.
- The configured S3 credentials are `AWS_ACCESS_KEY_ID`,
  `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, and `AWS_BUCKET`.
- Set `AWS_ENDPOINT` for providers such as R2 or B2. Set `AWS_PUBLIC_URL` to
  the public asset base URL if your deployment needs one.
- Set per-disk overrides such as `PRIVATE_S3_ENDPOINT`,
  `PRIVATE_S3_BUCKET`, `PRIVATE_S3_KEY`, and `PRIVATE_S3_SECRET` when private
  storage needs separate credentials or a separate bucket.

Do not rely on Vercel's local disk for uploads or exports that must survive an
invocation.

## 3. Migrate and seed TiDB

From a trusted local machine with the project dependencies installed, use the
TiDB connection values in a local environment (do not commit these values):

```dotenv
DB_CONNECTION=mysql
DB_HOST=<TiDB Cloud endpoint>
DB_PORT=4000
DB_DATABASE=<database name>
DB_USERNAME=<database user>
DB_PASSWORD=<database password>
MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt
```

The CA path above is for the Vercel container. On a local machine, use the CA
bundle path appropriate to that operating system, or follow TiDB Cloud's
current TLS connection instructions. Then run:

```sh
php artisan migrate --force
php artisan db:seed --force
```

Seed only data appropriate for production; do not use development/demo
credentials or seeders that create sample accounts.

Review all migrations against TiDB before production use. TiDB is MySQL
compatible, not identical: supported MySQL syntax and behavior can vary by
TiDB version. In particular, verify `CHECK` constraints and any migration
that adds a constraint alongside a column against TiDB's current constraint
documentation, then test the full migration sequence on a disposable cluster.

## 4. Set Vercel environment variables

Import the repository into Vercel with the repository root as the project
root. `vercel.json` selects `Dockerfile.vercel`; keep `Dockerfile.vercel` and
`Caddyfile` at that root. Add the following values to Vercel's production
environment (and preview environments only if they should connect to separate
non-production services):

| Variable | Value |
| --- | --- |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | A generated Laravel key (`php artisan key:generate --show`) |
| `APP_URL` | The canonical deployed Vercel HTTPS origin (not a previous Render URL) |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST` | TiDB Cloud endpoint |
| `DB_PORT` | `4000` |
| `DB_DATABASE` | TiDB database name |
| `DB_USERNAME` | TiDB database user |
| `DB_PASSWORD` | TiDB database password |
| `MYSQL_ATTR_SSL_CA` | `/etc/ssl/certs/ca-certificates.crt` |
| `CRON_SECRET` | A long, random secret; use the same value in the pinger |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` | S3-compatible bucket credentials |
| `AWS_DEFAULT_REGION` | Provider-required region (often `auto` for R2) |
| `AWS_BUCKET` | Bucket name |
| `AWS_ENDPOINT` | Provider's S3 endpoint, if required |
| `AWS_PUBLIC_URL` | Public asset URL, if applicable |
| `NIGHTLIFE_STORAGE` | `s3` to use S3 as the default storage driver |
| `REPORT_PHOTOS_DRIVER`, `PRIVATE_STORAGE_DRIVER`, `VENDOR_QR_DRIVER` | `s3` for each upload type that must persist |
| `PUBLIC_STORAGE_DRIVER` | `s3` when public uploads must persist |

Use the application's required integrations and security settings as
appropriate (for example mail, `TURNSTILE_*`, and payment/webhook secrets).
Prefer database-backed or external session/cache state when it must be shared
across instances; do not use file sessions for serverless deployments. Configure
any queue backend with an actual worker—deploying the web container does not
start a queue worker.

Set `CORS_ALLOWED_ORIGINS` to the same canonical Vercel HTTPS origin as
`APP_URL`, and set `NIGHTLIFE_DEMO_ENABLED=false` in production. Browser-side
planner, heatmap, and nearby-data requests use same-origin relative paths, but
the canonical URL is still used for generated links outside a browser request,
such as mail and scheduled jobs.

The base `db:seed` creates roles, the configured administrator, and the curated
Dhaka safe-haven catalog used by Near Me and the heatmap. The planner and venue
dropdowns also require approved venue records. Import current Dhaka
OpenStreetMap venues from a trusted machine connected to the database (review
the dry run first) with `php artisan venues:import --dry-run`, then rerun
without `--dry-run`, or enter verified venues through the admin tools. Do not
seed `VenueSeeder` demo venues into production.

## 5. Configure the scheduler pinger

The route `GET /internal/schedule/run` is deliberately outside Laravel's web
middleware group. It returns 404 when `CRON_SECRET` is unset and 403 for an
invalid secret. Prefer sending the secret in an authorization header rather
than a URL, where it may appear in access logs:

```http
Authorization: Bearer <CRON_SECRET>
```

Configure an external scheduler such as cron-job.org to issue a GET request to
`https://<your-domain>/internal/schedule/run` every minute with that header.
If the service cannot set headers, it can send `?key=<CRON_SECRET>`, but this
is less desirable because query strings are commonly logged. The endpoint
returns JSON containing `ok`, `ran_at`, and Artisan output.

Vercel Hobby's own cron service cannot provide this one-minute schedule. Also
ensure the pinger does not overlap requests if schedule work may run longer
than a minute, and review each scheduled task's locking behavior for
multi-instance execution.

## 6. Verify the deployment

After deployment, check `/up`, confirm the application can read/write its
configured database and object storage, and test the scheduler endpoint with
an authorized request. Do not put the secret in shell history or share it in
logs, screenshots, or tickets. Check Vercel function logs and TiDB connection
metrics for TLS, timeout, or connection-limit issues.

References:

- [Vercel: Deploy Laravel on Vercel with Docker](https://vercel.com/kb/guide/laravel-php-with-docker)
- [Vercel Cron Jobs: Usage and Pricing](https://vercel.com/docs/cron-jobs/usage-and-pricing)
- [TiDB Cloud: Constraints](https://docs.pingcap.com/tidbcloud/constraints/)
