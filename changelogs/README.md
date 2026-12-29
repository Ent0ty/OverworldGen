# Changelogs

All notable changes to this project are documented here, one file per release.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Releases

| Version | File | Notes |
|---|---|---|
| [Unreleased](unreleased.md) | `changelogs/unreleased.md` | Changes not yet released |

## How to add a changelog entry

1. Add upcoming changes to `unreleased.md` under `Added`, `Changed`, `Deprecated`, `Removed`, `Fixed` or `Security` (omit empty sections).
2. Before tagging a release, rename `unreleased.md` to `changelogs/<version>.md` (for example `changelogs/1.0.0.md`), set its heading to `# <version>`, create a fresh empty `unreleased.md` from the template below, and add a row to the table above.
3. Push a matching `v<version>` tag. The release workflow uses `changelogs/<version>.md` as the GitHub release notes and fails when the file is missing.

Template for a new `unreleased.md`:

```markdown
# Unreleased

### Added

### Changed

### Deprecated

### Removed

### Fixed

### Security
```
