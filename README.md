# local-pos

Retail POS: Laravel back office and API, offline-first counter app, GST compliance.

**Proprietary.** This code is not open source. Copyright (c) 2026 Nitin Singh, all rights reserved; see [LICENSE.md](LICENSE.md). Being able to see the repository grants no right to use, copy or distribute it.

## Documents

| Document | Purpose |
| --- | --- |
| [docs/architecture.md](docs/architecture.md) | Approved architecture and feature specification (read-only) |
| [docs/build-brief.md](docs/build-brief.md) | Build brief: interim hosting, role hierarchy, configurability, deployment |
| [docs/decisions/](docs/decisions/) | Architecture decision records |
| [docs/runbooks/local-dev.md](docs/runbooks/local-dev.md) | Setting up local development |
| [docs/runbooks/phase0-host-checks.md](docs/runbooks/phase0-host-checks.md) | Host checks to run before the first deploy |
| [CLAUDE.md](CLAUDE.md) | Standing rules for development sessions |
| [CHANGELOG.md](CHANGELOG.md) | Changes by release |
| [LICENSE.md](LICENSE.md) | Proprietary: all rights reserved |

## Repository layout

| Path | Contents |
| --- | --- |
| `/server` | Laravel 13 application: API, back office, Super Admin (from PR-02) |
| `/counter` | Tauri 2 counter application (Phase 2) |
| `/packages/ui` | Shared React and TypeScript components and design tokens |
| `/docs` | Architecture, brief, decisions, runbooks |
| `/scripts` | Developer scripts, such as the database tunnel |
| `/.github` | CI and deploy workflows, Dependabot |
