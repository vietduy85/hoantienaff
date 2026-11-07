# HoanTienAff AI Rules – Claude Code bundle

This bundle contains project-level instructions for Claude Code and a shared engineering standard.

## Fast installation (recommended: Claude Code)

1. Download and extract this ZIP.
2. Copy these items into the **root of your HoanTienAff repository** (the same folder that contains `artisan` and `composer.json`):
   - `CLAUDE.md`
   - `AGENTS.md`
   - the `docs` folder (contains `AI_WORKFLOW.md`)
3. If those files already exist, compare/merge first. Do not blindly overwrite existing project instructions.
4. Open a terminal in the HoanTienAff project root and start Claude Code:

   ```powershell
   cd D:\hoantienaff
   claude
   ```

5. In Claude Code, run:

   ```text
   /memory
   ```

   Confirm that `CLAUDE.md`, `AGENTS.md` and `docs/AI_WORKFLOW.md` are loaded. The `CLAUDE.md` file imports the other two.

6. Ask Claude to confirm:

   ```text
   Đọc CLAUDE.md, AGENTS.md và docs/AI_WORKFLOW.md.
   Tóm tắt các quy tắc bắt buộc, đặc biệt là quy tắc bảo vệ database,
   nghiệp vụ tài chính và production. Chỉ phân tích, không sửa file.
   ```

## If you use Claude.ai (web app), not Claude Code

Claude.ai does not automatically read files from your local `D:\hoantienaff` folder.

For a Project:
1. Create or open a Claude Project.
2. Open the Project instructions and paste the contents of `CLAUDE_PROJECT_INSTRUCTIONS.txt`.
3. Upload `AGENTS.md` and `docs/AI_WORKFLOW.md` to the Project knowledge/files area.
4. Start project conversations inside that Project.

For best results, use Claude Code in the repository: it can read the live source tree, tests and Git diff. Uploading documents to a Claude.ai Project supplies guidance/context, but does not itself grant access to your local code.

## Important

- The bundle does not modify your source code or database.
- Do not overwrite an existing `CLAUDE.md` or `AGENTS.md` without reviewing it.
- These rules do not authorize deployment, destructive database commands or production data changes.
- Keep secrets and `.env` files out of uploaded project knowledge and Git.

## Files

- `CLAUDE.md` – Claude Code entry point; imports the shared rules.
- `AGENTS.md` – shared engineering rules.
- `docs/AI_WORKFLOW.md` – step-by-step task workflows.
- `CLAUDE_PROJECT_INSTRUCTIONS.txt` – short instructions to paste into Claude.ai Project settings.
