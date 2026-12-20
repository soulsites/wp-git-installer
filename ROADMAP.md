# WP Git Installer — Roadmap

Goal: retain fast one-click development synchronization while adding reliable, versioned WordPress deployments. Keep this project independent of TheColorProject.

## Phase 1 — Development workflow
- Support themes as well as plugins, with validated target directories and package headers.
- Explicit branch, tag and commit selection; show installed and remote revision.
- Preserve existing one-click sync; warn before destructive resets and never overwrite local changes silently.
- Prevent concurrent deployments with a per-target lock.

## Phase 2 — Release mode
- List GitHub releases and install explicitly selected ZIP assets, including prebuilt JS/CSS.
- Pin release version and commit; verify trusted SHA-256 manifest where available.
- Validate archive paths, package identity and compatibility before installation; reject traversal and unsafe symlinks.
- Stage files outside live directories; back up current version, switch safely, verify health and support rollback. Document filesystem limitations and database migration caveats.
- Display available updates, deployment history and clear error messages.

## Phase 3 — Security hardening
- Audit capabilities, nonces, repository URL validation, shell invocation and filesystem boundaries.
- Prefer scoped read-only fine-grained credentials, configurable outside the database; avoid tokens in command arguments, remote URLs and logs.
- Protect Git metadata and temporary files from web access. Test interrupted deployment and credential cleanup.

## Phase 4 — Optional automation
- Staging-only automatic updates and authenticated webhooks; production requires explicit release approval by default.
- GitHub Actions examples for tested plugin/theme ZIP builds, checksum manifests and release publication.

## Acceptance criteria
Existing workflows remain compatible; theme and plugin fixtures install and update successfully; invalid packages leave live files unchanged; rollback restores prior files; secrets are never exposed in logs. Test on staging before production. No implementation or full security audit has been completed by this roadmap.
