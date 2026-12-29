## What changed and why

<!-- What does this PR do, and what problem does it solve? -->

## AI use (required, see AI-GUIDELINES.md)

- [ ] No AI tools were used for this change.
- [ ] AI tools were used. Tool/model: <!-- e.g. Claude, GPT-5, Copilot – be specific -->
- [ ] AI-assisted parts: <!-- files/functions/sections, or "none" -->

<!-- If AI was used, the submitter confirms: I read the full diff, I can
     explain every changed line, and I ran the tests listed below. -->

## Checklist

- [ ] I read the `AGENTS.md` for the touched folder(s) and followed it
- [ ] I read the complete diff myself before opening this PR
- [ ] Changes are limited to what the task requires (no drive-by refactors or reformatting)
- [ ] Every API, function and config key I used actually exists in this codebase
- [ ] English comments only (and only where they explain *why*); LF, UTF-8 (no BOM)
- [ ] `cargo test --locked --workspace` passes
- [ ] Extension mock tests (`make test`) pass, if touched
- [ ] `php plugin/tests/loot_tables_test.php` passes, if touched
- [ ] PHP 8.4 only -- no `PHP_VERSION_ID` branches added
- [ ] Interfaces changed on all sides together (see `AGENTS.md` table)
- [ ] No existing tests weakened, deleted or skipped; golden files untouched unless intended

## Test results

<!-- Paste the actual output. "CI will tell us" is not a test result. -->

```
<output>
```
