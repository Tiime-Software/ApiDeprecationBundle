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

**Bundle configuration** (`config/definition.php`): enabled toggle, `response_on_sunset` (410 vs passthrough), named brownout strategies with phases.

## Testing

- PHPUnit 10/11 with strict mode (`failOnRisky`, `failOnWarning`)
- Property-based testing via `innmind/black-box` (PHPUnit extension registered in `phpunit.xml.dist`)
- Mutation testing via Infection (80% MSI minimum)
- CI matrix: PHP 8.3/8.4 × Symfony 6.4/7.x × prefer-lowest/prefer-stable

## Quality Gates

All must pass before merge: PHPUnit tests, PHPStan level max, Infection MSI ≥ 80%.
