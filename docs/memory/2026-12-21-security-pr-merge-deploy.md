# 2026-12-21 — Review/merge pentest PRs and deploy 2.0.1

## Outcome

Reviewed and merged all 12 Muse security PRs (#2–#13) into `main` (`9cbbeb6`).
Version bumped to **2.0.1** (`package.json`, `APP_VERSION`, settings docs) and deployed
to both `geek-blog` and `firstclass-blog` via Bare.

## Notes

- Cross-PR integration: hashed auth token at rest + column-scoped updates compare token
  version hashes in the transactional guard; atomic onboarding combines setup token,
  validation and `settingsInsert`/`settingsUpdateColumns`; SQL pagination keeps `LIKE`
  escaping; RSS SQL feed keeps XML escaping; public settings auth uses `verifyAuthToken`.
- Test suite: 869 passed / 0 failed / 1 skipped (importer fixture absent).
- Docs updated for new env vars, hardening behavior, and Nginx deny rules.
- `bare deploy --help` is not a help flag: Bare treats it as `deploy`. It had partially
  deployed 2.0.1 before being interrupted; cleaned the lock/incomplete release and
  redeployed with `bare deploy --no-bump`.
