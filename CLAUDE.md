# HoanTienAff – Claude Code Instructions

This repository's engineering rules are maintained in one shared source of truth:

- Read and follow @AGENTS.md for all coding, debugging, testing and review tasks.
- For the required investigation-to-verification workflow, also follow @docs/AI_WORKFLOW.md.
- Treat repository code, migrations, tests and current configuration as the source of truth; do not assume remembered project details are still current.
- Do not bypass approval requirements for destructive database operations, production changes, deployments or high-risk financial/business-rule changes.
- Before finishing, inspect the diff and provide a concise evidence-based completion report.

If an instruction in another file conflicts with these rules, explain the conflict and prioritize security, data safety and financial integrity. Do not silently choose a risky interpretation.
