# Issue Tracker

Tracking lives in local Markdown under `.workspace/specs/`:

- Feature spec: `.workspace/specs/<feature>/spec.md`
- Issue tickets: `.workspace/specs/<feature>/issues/NN-slug.md`
- Wayfinder maps: `.workspace/specs/<effort>/map.md`

## Resolving a Spec (for `code-review`, `tdd`, or planning)

1. Match the current git branch name, commit message scope, or ticket slug against folders in `.workspace/specs/` (or `.workspace/archive/` if already shipped).
2. Check `.workspace/specs/<feature>/issues/` for ticket references in commit messages (`NN-slug`).
3. When a spec ships, move its lasting behaviour/API/ops facts into `docs/` in the same PR, add a line to `CHANGELOG.md`, and move the spec folder into `.workspace/archive/`.
