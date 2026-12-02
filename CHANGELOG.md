# Changelog

All notable changes to Watchdog will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- Nothing yet

### Changed
- The `docker` and `docker_exec` checks resolve the Docker API endpoint from the `DOCKER_SOCKET_PATH` environment variable (default `/var/run/docker.sock`) instead of a hard-coded constant, so the socket path can be overridden without code changes (#131)

### Deprecated
- Nothing yet

### Removed
- Nothing yet

### Fixed
- Console containers (agent, worker, scheduler) are no longer reported `unhealthy`: the agent image drops the inherited web healthcheck and the local compose worker/scheduler use the `php bin/console about` check (#124)

### Security
- The `docker_exec` check is opt-in: by default the Docker socket proxy is read-only and forwards only `GET /containers/{name}/json` (the `docker` check). The exec endpoints (`POST /containers/{name}/exec`, `POST /exec/{id}/start`, `GET /exec/{id}/json`) — arbitrary command execution inside the target container — are enabled only by adding the `compose.docker-exec.yml` overlay (`make <target> DOCKER_EXEC=1`). Without it the proxy rejects every write request, so an installation that does not use `docker_exec` grants no Docker write access at all (#135)
- The `worker` no longer mounts the raw Docker socket: a `wollomatic/socket-proxy` service now sits in front of `/var/run/docker.sock` on local, stage and live, and the worker reaches it over TCP (`DOCKER_SOCKET_PATH=tcp://docker-proxy:2375`). The proxy forwards only the endpoints the checks use and rejects everything else (e.g. `POST /containers/create`); the exec endpoints among them are opt-in (#135). The raw socket and the Docker group live on the proxy, which runs on an internal, port-less network reachable only by the worker. `DOCKER_SOCKET_PATH` now accepts a `tcp://host:port` endpoint in addition to a unix socket path (#134)
- The `worker` and `scheduler` containers no longer run as root: both use a non-root user (`1001:82`) in `compose.yml`, `compose.stage.yml` and `compose.live.yml`. The worker gets UID 1001 so it does not share the agent's UID (82), and GID 82 (`www-data`) keeps the shared `/app/var` (SQLite DB, cache, log) writable. The Dockerfile makes `/app/var` group-writable with setgid and `bin/console` / `public/index.php` set `umask(0002)` so files created at runtime (e.g. the rotating dev log) stay writable across the app, worker and scheduler UIDs; existing installations run a one-time ownership migration (`make stage-fix-var-perms` / `make live-fix-var-perms`, see `docs/docker-best-practices.md`) (#133)
- The `scheduler` container no longer has access to the Docker socket on stage and live: the `/var/run/docker.sock` mount and the Docker `group_add` are removed from `scheduler` in `compose.stage.yml` and `compose.live.yml`. The scheduler only dispatches due checks to the worker, which keeps Docker access and runs the checks (#132)
- The Symfony profiler and debug toolbar now require admin authentication: the `security: false` firewall is limited to static assets, so `_profiler`/`_wdt` fall through to the `ROLE_ADMIN` firewall instead of being reachable without authentication (notably on stage) (#113)

## [1.1.1] - 2026-10-25

### Added
- add File Reachability check (#118)

### Fixed
- take the File Reachability URL as free text (#119)

## [1.1.0] - 2026-10-25

### Added
- add entry for Claude worktrees

### Changed
- bump the symfony-updates group across 1 directory with 9 updates (#114)
- bump doctrine/orm (#111)
- bump the composer-all group across 1 directory with 5 updates (#108)
- bump the symfony-updates group across 1 directory with 19 updates (#109)
- bump symfony/ux-turbo from 2.36.0 to 3.4.0 (#102)
- bump the composer-all group across 1 directory with 2 updates (#103)
- bump the symfony-updates group across 1 directory with 12 updates (#104)
- bump symfony/stimulus-bundle from 2.36.0 to 3.4.0 (#101)
- bump the symfony-updates group across 1 directory with 9 updates (#98)
- bump the composer-all group across 1 directory with 3 updates (#95)
- bump symfonycasts/tailwind-bundle from 0.14.0 to 1.0.0 (#94)
- bump the composer-all group with 2 updates (#91)
- bump the symfony-updates group across 1 directory with 5 updates (#88)
- bump the composer-all group with 2 updates (#89)
- bump doctrine/doctrine-migrations-bundle (#90)
- bump the actions-all group with 2 updates (#87)

### Fixed
- correct scheduler command in dev compose file (#107)

## [1.0.1] - 2026-06-19

### Changed
- delegate UI labels to CheckRegistry via Twig filter (#86)
- limit agent image build on PRs to Dockerfile changes only
- pin clone to latest tag and add update instructions

### Fixed
- replace missed check.label with check_label filter
- show effective warn threshold in load average OK message (#85)
- refresh full check definition on run-now, not just config (#84)

## [1.0.0] - 2026-06-18

### Added
- Initial release of Watchdog — self-hosted uptime and infrastructure monitoring
- **Dashboard** with real-time check status overview, color-coded badges, and client-side filtering by status and check type
- **10+ check types**: HTTP, DNS, SSL Certificate, TCP Port, Disk Space, Docker container health, DockerExec, Log File pattern matching, File Age, Process liveness, Redis, HTTP Content
- **Agent system**: lightweight agent Docker image for remote server checks — config pull API, results push API, agent management UI, on-demand run-now endpoint
- **Scheduler**: interval-based and daily time-anchored check execution, dispatches dynamically without restart
- **Alert emails**: per-check failure and recovery notifications with SMTP support
- **Client / contact book**: group checks by client, manage contacts per client, assign checks to clients
- **Check history**: per-check result history with configurable retention and duration display
- **Schema-driven config forms**: no raw JSON — type-specific fields rendered dynamically
- **Multi-environment Docker setup**: local dev, stage, and live compose targets with FrankenPHP Worker Mode
- **BDFL governance**: PolyForm NC license, CLA, branch protection, community files

### Security
- Timing-safe agent token verification via `hash_equals()` (#66)
- API rate limiting: sliding window, 60 req/min per IP with filesystem-backed cache pool (#67)
- HTTP security headers: CSP, HSTS, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, Permissions-Policy (#68)
- Security warning for database DSN credentials in check configuration UI (#69)
- HTTPS enforcement documentation for all deployment environment files (#70, #71)
- ReDoS protection for log file regex patterns via `pcre.backtrack_limit` + non-empty test input (#72)
- SSRF prevention in DNS resolver: rejects hostnames, private/reserved IP ranges (RFC1918, loopback, link-local) (#74)
- Agent-submitted timestamp plausibility window (-5 min / +1 min) to prevent backdated results (#76)
- Replaced weak `APP_SECRET` placeholder with generation instructions (#77)
- Security warnings in `docker-compose.agent.yml` for `pid: host` and full filesystem mount (#78)

[Unreleased]: https://github.com/markus-michalski/watchdog/compare/v1.1.1...HEAD
[1.0.0]: https://github.com/markus-michalski/watchdog/releases/tag/v1.0.0
[1.0.1]: https://github.com/markus-michalski/watchdog/releases/tag/v1.0.1
[1.1.0]: https://github.com/markus-michalski/watchdog/releases/tag/v1.1.0
[1.1.1]: https://github.com/markus-michalski/watchdog/releases/tag/v1.1.1
