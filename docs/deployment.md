# Deployment and monitoring

A push to `main` or `master` starts production deploy immediately. It does not wait for CI. The full CI suite still runs on that push and on pull requests, in parallel, and a pull request does not deploy. The remote script reuses installed PHP and JS dependencies when `composer.lock` and `package-lock.json` are unchanged, and it keeps existing OG and WebP files when their inputs are unchanged. A lockfile change still installs before the site reopens.

When you change the HTML shell, offline fallback, or the precache list in
`public/sw.js`, bump the `CACHE` version string (e.g. `karlhill-offline-v4` →
`v5`) so clients drop stale caches on activate.

**Use the GitHub Actions Deploy workflow.** It streams a tarball of the repo over SSH straight into the Docker app container (`docker exec ... tar xzf - -C /var/www/html`) — it never touches the host's git checkout, so it can't be blocked by host-vs-container file ownership. Add these **environment secrets** under Settings → Environments → production:

| Secret | Value |
|--------|-------|
| `DEPLOY_HOST` | `karlhill.com` |
| `DEPLOY_USER` | `karl` |
| `DEPLOY_SSH_KEY` | private SSH key with access to the server |
| `DEPLOY_CONTAINER` | `karl-karlhill-1` (optional) |

With those set, a push to `main` or `master` deploys that commit. You can also dispatch Deploy manually from the Actions tab. Asset compilation still runs in the remote script. Dependency installation runs only when the lockfile changed or the install is missing.

Deployments are serialized and enable Laravel's pre-rendered maintenance page **before** transferring files. Visitors receive a deliberate HTTP 503 with a 60-second retry hint while dependencies, assets, and caches change, instead of intermittent HTTP 500s. Local bootstrap cache files are excluded from the transfer. The remote script also enables maintenance for standalone use and runs `artisan up` only after all build, optimization, and permission steps succeed. The workflow checks the public homepage after reopening.

The maintenance view in `resources/views/errors/503.blade.php` explains that an update is being installed. It is self-contained and does not load Vite assets or the normal layout, so it remains usable while dependencies and bundles are being replaced. A decorative CSS status dot pulses gently only when the visitor has not requested reduced motion.

If deployment fails, the site intentionally stays in maintenance mode. Fix the failure and rerun Deploy; do not reopen a partially updated application. If the application is independently verified healthy, an operator can run `php artisan up` inside the app container to reopen it.

> **Don't use `scripts/deploy.sh` unless the Actions workflow itself is down.** It runs `git pull` on the *host*, which requires the host user to own every tracked file. The app container writes some paths as its own runtime user, so a host-side `git pull` can start failing with `Permission denied` on unlink/create — and recovering requires root on the box, which you may not have. This has already caused a real production incident (a stale deploy left `/lead` 404ing — that path now redirects to the Jacobs case study) that had to be fixed by reaching into the container as root. If the Actions workflow is genuinely unavailable, fix ownership from *inside* the container (`docker exec -u root ... chown`) before falling back to this script — don't `sudo chown` the host tree.

## Monitoring

- **Errors** — set `LOG_STACK=daily,slack` and `LOG_SLACK_WEBHOOK_URL` in production. The `slack` channel has its own `LOG_SLACK_LEVEL` (default `error`) so the file log can stay verbose. A Discord webhook works when suffixed with `/slack`.
- **Browser reports** — with `REPORTING_ENABLED=true`, CSP/NEL/integrity reports posted to `/report` are retained in `storage/app/reports/latest.json` and mirrored to the log at `REPORTING_LOG_LEVEL` (default `warning`; `none` to silence), so they flow to the same sink as exceptions. `INTEGRITY_POLICY=auto` promotes to an enforcing `Integrity-Policy` header once Vite SRI hashes exist and no integrity violations remain in that window.

SSH shortcut:

```bash
make ssh   # uses SSH_USER and PRODUCTION from .env
```
