# Claude Code ToolBox — MCP & Skills awareness

_Generated: 2026-12-10T22:32:46.114Z_

## How to use this report

- **Saved copy:** This file is **`.claude/cloude-code-toolbox-mcp-skills-awareness.md`** — refreshed whenever the toolbox runs an MCP & Skills scan (including on workspace open when auto-scan is enabled). It is meant for **Claude Code workspace context** together with `CLAUDE.md` (which gets a shorter replaceable summary when auto-merge is on).
- **MCP:** Lists **configured** servers from Claude Code config (`~/.claude.json` for user scope, `.mcp.json` for project scope). Use `/mcp` in the Claude Code panel to connect servers for your session.
- **Skills:** **On-disk** folders with `SKILL.md`. Claude Code does not auto-load them; attach `SKILL.md` or paths in chat when useful.
- **Task routing:** When the user’s request matches a server’s purpose (e.g. Confluence → Confluence/Atlassian MCP), prefer that **server id** from the tables below.

---

## MCP — workspace

Workspace `mcp.json` _(folder: pirotecnia-sr-web)_

- **/Users/sergiolopez/Projects/TejuinoLabs/Pirotecnia_san_rafel/pirotecnia-sr-web/.mcp.json** — _File missing_

_No active workspace servers in mcp.json._

## MCP — user profile

- **/Users/sergiolopez/.claude.json** — _File exists — no servers defined_

_No active user-scoped servers in mcp.json._

## Skills (local `SKILL.md` folders)

### Project-scoped

_None found (or no workspace open)._

### User-scoped

- **skill-creator** — `/Users/sergiolopez/.claude/skills/skill-creator`
  - Create new skills, modify and improve existing skills. Use when users want to create a skill from scratch, edit, or optimize an existing skill.

- **apple-ios-expert** — `/Users/sergiolopez/.agents/skills/apple-ios-expert`
  - Guidance that narrows Swift and Apple-platform work to pragmatic, idiomatic implementations across SwiftUI, UIKit, SwiftData, concurrency, networking, logging, and testing. Use when implementing, designing, or debugging 

- **flutter-code-review** — `/Users/sergiolopez/.agents/skills/flutter-code-review`
  - Findings-first Flutter/Dart pull-request, branch, diff and working-tree code review for Codex. Coordinate focused specialist checks for Flutter widgets and accessibility, Riverpod/Cubit/Bloc state and async races, persis

- **flutter-expert** — `/Users/sergiolopez/.agents/skills/flutter-expert`
  - Pragmatic Flutter and Dart feature development, debugging, app architecture, MVVM, Clean Architecture, Riverpod, Bloc or Cubit, networking, navigation, lifecycle, and platform integrations. Use when implementing or chang

- **flutter-logging-expert** — `/Users/sergiolopez/.agents/skills/flutter-logging-expert`
  - Flutter and Dart diagnostics, privacy-safe structured logging, crash reporting, error boundaries, performance traces, networking and synchronization observability, and debugging production failures. Use when adding or au

- **flutter-persistence-expert** — `/Users/sergiolopez/.agents/skills/flutter-persistence-expert`
  - Flutter persistence and remote data consistency specialist for Drift/SQLite, sqflite, Hive, Isar, shared_preferences, flutter_secure_storage, repositories, caches, migrations, offline-first synchronization, conflict reso

- **flutter-test-expert** — `/Users/sergiolopez/.agents/skills/flutter-test-expert`
  - Flutter and Dart testing specialist for unit, widget, golden, integration, Riverpod provider, Bloc/Cubit, repository, persistence, network, asynchronous race, and regression tests. Use when adding or repairing flutter_te

- **flutter-ui-auditor** — `/Users/sergiolopez/.agents/skills/flutter-ui-auditor`
  - Audit and improve Flutter widget interfaces, Material and Cupertino patterns, adaptive layouts, navigation, accessibility, Semantics, localization, form feedback, UI state transitions, and rendering performance. Use for 

- **ios-code-review** — `/Users/sergiolopez/.agents/skills/ios-code-review`
  - Top-level iOS code review orchestration for Swift, SwiftUI, UIKit, SwiftData, CloudKit, concurrency, logging, tests, and app architecture. Use when reviewing iOS PRs, branches, diffs, working-tree changes, or specific Sw

- **ios-logging-expert** — `/Users/sergiolopez/.agents/skills/ios-logging-expert`
  - Expert guidance for adding, reviewing, and debugging Apple unified logging in Swift and SwiftUI apps. Use when working with Logger, OSLog, signposts, log levels, privacy/redaction, subsystem/category design, or performan

- **ios-test-expert** — `/Users/sergiolopez/.agents/skills/ios-test-expert`
  - Swift Testing specialist for modern iOS and SwiftUI apps. Use when planning, writing, or reviewing tests with the Swift Testing framework, including coverage gaps, test names, edge cases, and xcodebuild test commands.

- **ios-ui-auditor** — `/Users/sergiolopez/.agents/skills/ios-ui-auditor`
  - SwiftUI UI review specialist for modern iOS apps. Use when auditing screens for hierarchy, spacing, typography, accessibility, empty/loading/error states, tap targets, and view complexity.

- **laravel-code-review** — `/Users/sergiolopez/.agents/skills/laravel-code-review`
  - Findings-first Laravel PHP code review orchestration for pull requests, branch diffs, uncommitted edits, and selected files. Coordinate applicable specialist passes for Blade/Livewire UI, tests, logging, Eloquent/migrati

- **laravel-eloquent-expert** — `/Users/sergiolopez/.agents/skills/laravel-eloquent-expert`
  - Expert Laravel Eloquent and relational persistence guidance for MySQL/MariaDB/PostgreSQL/SQLite models, relations, queries, indexes, transactions, locking, schema migrations, data integrity, queue consistency, and multi-

- **laravel-expert** — `/Users/sergiolopez/.agents/skills/laravel-expert`
  - Pragmatic Laravel and PHP implementation guidance for controllers, requests, policies, services, Eloquent, APIs, jobs, events, Livewire integrations, and maintainable app architecture. Use when building, changing, or deb

- **laravel-logging-expert** — `/Users/sergiolopez/.agents/skills/laravel-logging-expert`
  - Laravel observability and troubleshooting specialist for Monolog channels, structured Log context, exception reporting, request and job correlation, database/query timing, queues, integrations, privacy-safe logs, and per

- **laravel-test-expert** — `/Users/sergiolopez/.agents/skills/laravel-test-expert`
  - Laravel test planning, implementation, and review using the project's installed Pest or PHPUnit, Feature/Unit tests, database factories, HTTP/auth/policy tests, Livewire components, queues, events, fakes, and reproducibl

- **laravel-ui-auditor** — `/Users/sergiolopez/.agents/skills/laravel-ui-auditor`
  - Focused Laravel interface auditing for Blade, Livewire, Alpine.js, Tailwind CSS, responsive screens, form validation, accessibility, and loading/empty/error states. Use when reviewing or improving UI screens or component

- **swiftdata-expert-skill** — `/Users/sergiolopez/.agents/skills/swiftdata-expert-skill`
  - Expert guidance for designing, implementing, migrating, and debugging SwiftData persistence in Swift and SwiftUI apps. Use when working with @Model schemas, @Relationship/@Attribute rules, Query or FetchDescriptor data a

---

## Suggested next steps

- **MCP:** Use this extension’s hub **MCP** tab, or `claude mcp list` in the terminal. In Claude Code, use `/mcp` to connect servers for the session.
- **Edit config:** Open `~/.claude.json` (user MCP) or `<workspace>/.mcp.json` (project MCP) via the extension commands.
- **Refresh this report:** run **Intelligence — scan MCP & Skills awareness** again after changing MCP config or adding skills.

_Report from Claude Code ToolBox extension._
