# HoanTienAff – AI Development Workflow

This document operationalizes `AGENTS.md`. Use it for bug fixes, features, database work, integrations and financial changes.

## A. Classify the task

Before editing, classify the task:

| Risk | Typical examples | Required approach |
|---|---|---|
| LOW | Copy text, isolated styling, small UI adjustment | Inspect relevant files, make minimal change, run focused checks |
| MEDIUM | Controller/service behavior, report query, frontend interaction | Trace callers and dependencies, plan, add/update tests, regression check |
| HIGH | Schema/migration, order sync, external API, commission/cashback logic | Detailed impact analysis, test plan, data compatibility review; ask if business behavior or operational scope is unclear |
| CRITICAL | Production data, wallet balances, withdrawals, deployment, destructive operation | Explicit approval for the exact operation; backup/rollback plan; never infer authorization |

Risk is determined by the highest-impact plausible consequence, not by the number of files changed.

## B. Investigation checklist

1. Restate the requested outcome in testable terms.
2. Inspect Git status and current branch; preserve all existing user changes.
3. Locate the relevant route, controller, model, service, job, event/listener, command and UI.
4. Trace upstream inputs and downstream effects.
5. Inspect relevant migrations and the actual schema in the target environment when authorized.
6. Read existing tests and project documentation.
7. Identify edge cases, duplicate processing, permissions and failure behavior.
8. Record assumptions and unresolved business decisions.

Do not begin implementation while a critical business assumption remains unresolved.

## C. Plan before implementation

Use a short plan:

- **Cause / current behavior:** what the code currently does.
- **Desired behavior:** observable acceptance criteria.
- **Files:** expected files to change.
- **Dependencies:** callers, modules, tables, jobs, APIs and UI affected.
- **Risks:** data, financial, compatibility and operational risks.
- **Verification:** exact tests/checks to run.

Keep the plan proportional to the task. Do not create paperwork for a trivial typo fix.

## D. Implementation rules

- Prefer a minimal, local patch.
- Preserve interfaces and data contracts.
- Reuse established project patterns.
- Add tests for the changed behavior.
- Do not mix unrelated refactoring with a bug fix.
- Do not silently change business rules.
- Do not run destructive commands or production operations without explicit approval.
- If investigation reveals the requested approach is unsafe, explain why and propose a safer alternative.

## E. Specialized workflows

### E1. Bug fix
1. Reproduce the bug or create a test that captures it.
2. Identify root cause rather than patching only the symptom.
3. Implement the smallest fix.
4. Run the new regression test.
5. Run related existing tests.
6. Inspect the diff for unintended changes.

### E2. New feature
1. Identify existing patterns and reusable components.
2. Define acceptance criteria and permission boundaries.
3. Consider validation, empty states, error states and concurrency.
4. Implement in small increments.
5. Test normal and failure paths.
6. Confirm no existing feature contract was unintentionally changed.

### E3. Database change
1. Inspect current migrations and actual target schema.
2. Check table size, nullability, defaults, indexes, foreign keys and existing data.
3. Prefer additive, backward-compatible migrations.
4. Plan data backfill separately when appropriate.
5. Provide rollback/recovery considerations.
6. Test upgrade behavior on representative data.
7. Do not execute production migration without explicit approval.

### E4. Affiliate order synchronization
1. Identify source platform and exact API/CSV format.
2. Trace normalization, identity keys, deduplication, persistence and status mapping.
3. Determine whether the data unit is order, order item or conversion.
4. Verify idempotency for repeated imports and retries.
5. Check pagination, rate limits, partial responses and timezone handling.
6. Reconcile source totals with database results.
7. Verify wallet/ledger side effects are not duplicated.
8. Report counts and differences with evidence; never invent reconciliation results.

### E5. Cashback, wallet and withdrawal
1. Locate the authoritative business rule and existing ledger flow.
2. Trace amount calculation through posting and reversal.
3. Check decimal precision, rounding, transaction boundaries and concurrency.
4. Verify authorization and state transitions.
5. Test duplicate requests and partial failure.
6. Obtain explicit approval before changing unclear financial rules or touching production data.

### E6. External integration
1. Inspect existing client, authentication and request conventions.
2. Verify current API documentation if the API contract is uncertain or may have changed.
3. Handle timeouts, retries, pagination, rate limits and malformed responses.
4. Redact credentials and sensitive fields from logs.
5. Mock external calls in tests where practical.
6. Do not test against real customer or production data without approval.

## F. Verification sequence

Run checks in this order where applicable:

1. Syntax or formatter check for changed files.
2. Focused unit/feature tests.
3. Related module tests.
4. Regression tests for dependent behavior.
5. Full relevant test suite if practical.
6. Frontend build or browser verification when UI assets changed.
7. Read-only schema/query inspection when database compatibility is involved.
8. Final Git diff and status review.

Use commands discovered from the repository's composer scripts, package scripts and documented workflow. Do not assume a test command or environment variable exists.

If a command fails:
- Capture the actual failure.
- Determine whether it is caused by the change or by environment/setup.
- Do not hide it or claim a pass.
- State what remains unverified.

## G. Completion report template

```text
KẾT QUẢ
- Trạng thái: Hoàn thành / Một phần / Bị chặn
- Nguyên nhân hoặc mục tiêu:
- Thay đổi:
- File đã sửa:
- Kiểm thử đã chạy:
- Kết quả thực tế:
- Rủi ro / việc chưa xác minh:
- Có cần thao tác production không: Có / Không
```

Use exact test counts and command results when available. Distinguish:
- Code changed.
- Tests passed locally.
- Integration tested against a sandbox.
- Production deployed.
- Production behavior verified.

These are separate states and must never be conflated.
