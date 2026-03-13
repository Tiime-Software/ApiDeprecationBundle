# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

Symfony bundle (`tiime/api-deprecation-bundle`) that manages API endpoint deprecation via HTTP headers (RFC 9745, RFC 8594) with brownout support. Requires PHP >= 8.3, Symfony 6.4+/7.x.

## Commands

All commands run through Docker — PHP/Composer are **not** on the host.

```bash
make install          # composer install
make test             # phpunit
make phpstan          # static analysis (level max)
make infection        # mutation testing (80% MSI threshold)
make qa               # all checks: test + phpstan + infection
```

Run a single test:
```bash
docker compose run --rm php vendor/bin/phpunit --filter=TestClassName::testMethodName
```

Direct Docker access:
```bash
docker compose run --rm php <command>
```

## Architecture

**Request flow:** Controller attribute → event listener → HTTP headers / 410 Gone.

1. `#[ApiDeprecated]` attribute on controller method or class declares deprecation metadata (since, sunset, link, brownout strategy name).
2. `DeprecationHeaderListener` subscribes to two kernel events:
   - `CONTROLLER`: resolves the attribute, checks if sunset has passed or brownout is active → throws `GoneHttpException` (410) if so, otherwise stores attribute on the request.
   - `RESPONSE` (priority -10): reads stored attribute and adds `Deprecation`, `Sunset`, `Link` headers.
3. `BrownoutChecker` determines if current time falls within a brownout window. Phases are defined relative to sunset (e.g., "starts 30 days before"), each with a cron schedule and duration. The smallest active `startsBefore` wins. Supports PSR-20 `ClockInterface` injection for deterministic testing.
4. `HeaderBuilder` formats headers per RFC specs (RFC 9745 `@timestamp`, RFC 7231 HTTP-date for Sunset, RFC 8594 Link relation).

**Bundle configuration** (`config/definition.php`): enabled toggle, `gone_after_sunset` (410 vs passthrough), named brownout strategies with phases.

## Testing

- PHPUnit 10/11 with strict mode (`failOnRisky`, `failOnWarning`)
- Property-based testing via `innmind/black-box` (PHPUnit extension registered in `phpunit.xml.dist`)
- Mutation testing via Infection (80% MSI minimum)
- CI matrix: PHP 8.3/8.4 × Symfony 6.4/7.x × prefer-lowest/prefer-stable

## Quality Gates

All must pass before merge: PHPUnit tests, PHPStan level max, Infection MSI ≥ 80%.

<!-- rtk-instructions v2 -->
# RTK (Rust Token Killer) - Token-Optimized Commands

## Golden Rule

**Always prefix commands with `rtk`**. If RTK has a dedicated filter, it uses it. If not, it passes through unchanged. This means RTK is always safe to use.

**Important**: Even in command chains with `&&`, use `rtk`:
```bash
# ❌ Wrong
git add . && git commit -m "msg" && git push

# ✅ Correct
rtk git add . && rtk git commit -m "msg" && rtk git push
```

## RTK Commands by Workflow

### Build & Compile (80-90% savings)
```bash
rtk cargo build         # Cargo build output
rtk cargo check         # Cargo check output
rtk cargo clippy        # Clippy warnings grouped by file (80%)
rtk tsc                 # TypeScript errors grouped by file/code (83%)
rtk lint                # ESLint/Biome violations grouped (84%)
rtk prettier --check    # Files needing format only (70%)
rtk next build          # Next.js build with route metrics (87%)
```

### Test (90-99% savings)
```bash
rtk cargo test          # Cargo test failures only (90%)
rtk vitest run          # Vitest failures only (99.5%)
rtk playwright test     # Playwright failures only (94%)
rtk test <cmd>          # Generic test wrapper - failures only
```

### Git (59-80% savings)
```bash
rtk git status          # Compact status
rtk git log             # Compact log (works with all git flags)
rtk git diff            # Compact diff (80%)
rtk git show            # Compact show (80%)
rtk git add             # Ultra-compact confirmations (59%)
rtk git commit          # Ultra-compact confirmations (59%)
rtk git push            # Ultra-compact confirmations
rtk git pull            # Ultra-compact confirmations
rtk git branch          # Compact branch list
rtk git fetch           # Compact fetch
rtk git stash           # Compact stash
rtk git worktree        # Compact worktree
```

Note: Git passthrough works for ALL subcommands, even those not explicitly listed.

### GitHub (26-87% savings)
```bash
rtk gh pr view <num>    # Compact PR view (87%)
rtk gh pr checks        # Compact PR checks (79%)
rtk gh run list         # Compact workflow runs (82%)
rtk gh issue list       # Compact issue list (80%)
rtk gh api              # Compact API responses (26%)
```

### JavaScript/TypeScript Tooling (70-90% savings)
```bash
rtk pnpm list           # Compact dependency tree (70%)
rtk pnpm outdated       # Compact outdated packages (80%)
rtk pnpm install        # Compact install output (90%)
rtk npm run <script>    # Compact npm script output
rtk npx <cmd>           # Compact npx command output
rtk prisma              # Prisma without ASCII art (88%)
```

### Files & Search (60-75% savings)
```bash
rtk ls <path>           # Tree format, compact (65%)
rtk read <file>         # Code reading with filtering (60%)
rtk grep <pattern>      # Search grouped by file (75%)
rtk find <pattern>      # Find grouped by directory (70%)
```

### Analysis & Debug (70-90% savings)
```bash
rtk err <cmd>           # Filter errors only from any command
rtk log <file>          # Deduplicated logs with counts
rtk json <file>         # JSON structure without values
rtk deps                # Dependency overview
rtk env                 # Environment variables compact
rtk summary <cmd>       # Smart summary of command output
rtk diff                # Ultra-compact diffs
```

### Infrastructure (85% savings)
```bash
rtk docker ps           # Compact container list
rtk docker images       # Compact image list
rtk docker logs <c>     # Deduplicated logs
rtk kubectl get         # Compact resource list
rtk kubectl logs        # Deduplicated pod logs
```

### Network (65-70% savings)
```bash
rtk curl <url>          # Compact HTTP responses (70%)
rtk wget <url>          # Compact download output (65%)
```

### Meta Commands
```bash
rtk gain                # View token savings statistics
rtk gain --history      # View command history with savings
rtk discover            # Analyze Claude Code sessions for missed RTK usage
rtk proxy <cmd>         # Run command without filtering (for debugging)
rtk init                # Add RTK instructions to CLAUDE.md
rtk init --global       # Add RTK to ~/.claude/CLAUDE.md
```

## Token Savings Overview

| Category | Commands | Typical Savings |
|----------|----------|-----------------|
| Tests | vitest, playwright, cargo test | 90-99% |
| Build | next, tsc, lint, prettier | 70-87% |
| Git | status, log, diff, add, commit | 59-80% |
| GitHub | gh pr, gh run, gh issue | 26-87% |
| Package Managers | pnpm, npm, npx | 70-90% |
| Files | ls, read, grep, find | 60-75% |
| Infrastructure | docker, kubectl | 85% |
| Network | curl, wget | 65-70% |

Overall average: **60-90% token reduction** on common development operations.
<!-- /rtk-instructions -->