# Changelog

## [1.1.0] - 2026-12-09

### Added

- Laravel 13 support. `illuminate/console`, `illuminate/http` and `illuminate/support` now accept
  `^13.0` alongside `^10.0`, `^11.0` and `^12.0`. No source changes were required: the agent only
  uses APIs that are stable across those majors.

### Changed

- `orchestra/testbench` dev constraint extended to `^11` so the suite runs against Laravel 13.

### Compatibility

- PHP 8.1 – 8.5, Laravel 10 – 13, from one codebase.
- Verified: 192 tests pass on Laravel 13.46.0 (testbench 11.3.1) and on Laravel 12.62.0
  (testbench 10.11.0). Dependency resolution still succeeds for Laravel 10, 11 and 12.

### Also in this release

Commits that were on `main` but never tagged, included here because the tag points at the tip:

- Per-run conditional config revalidation with ETag support; API key authentication removed from the
  config request.
- Log collection starts at EOF by default, with opt-in tailing of existing lines.
- First run ships the initial log tail once, and the local state is versioned.
- `LogsCollector` redesigned for channel-based incremental streaming.

## [1.0.2]

- Earlier releases are not documented here; they predate this changelog.
