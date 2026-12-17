# Pimcore

## Review guidelines

Apply these guidelines when reviewing changes to PHP code or PHP behaviour.
Follow affected callers, Symfony configuration, schemas, tests, and docs even
when they are outside the changed PHP files.

These guidelines restate the Pimcore PHP Coding Guidelines for review. Where
the coding guidelines mark a rule as a recommendation rather than an
obligation, this file words it as a preference, and a deviation from it is a
note, not a violation.

Pimcore is a framework. Its own guidelines carry the standing exception that
parts of it have to stay open for customization, so a class, method, property
or constant that is deliberately public, non-final or mutable as an extension
point follows the guidelines rather than breaking them. Ask whether the PR
made that choice deliberately before reporting it.

### Findings

- When the PR description explicitly closes an issue, compare the issue’s
  requested outcome with the diff. Report a verified mismatch once in the
  review summary. Leave ordinary mentions and inaccessible issues unscored.
- Use the PR title, description, and discussion to understand the intended
  behaviour. Verify it against the diff and relevant repository code.
- Report actionable issues introduced by the PR, including P2 findings with
  concrete impact. Anchor each finding to the smallest relevant changed line
  range. Explain what fails, under which conditions, and what the author
  should change.
- Match the severity to the impact. P0 and P1 describe a concrete failure:
  wrong behaviour, lost or corrupted data, a security hole, or a broken public
  contract. A deviation from a preference in this file, with no path that
  fails, is at most a P2 note.
- Justify a finding by what breaks, not by a rule. A finding whose only
  support is a citation of this file, without a caller, input, configuration,
  or upgrade path that suffers, belongs in the summary rather than in an
  inline finding.
- This file does not override an established convention of the file or
  construct under change. Where the changed file already follows a pattern for
  the same construct, consistency with that pattern wins. Question the pattern
  itself separately, not as a finding against the PR that follows it.
- Inspect nearby legacy code for context. Leave unrelated issues and style
  preferences out of the review. State material verification gaps in the
  summary.
- Keep a confirmed defect and a verification gap apart, and give a gap the
  same shape as a finding: the dependency that is unverified, the behaviour
  it decides, and what would settle it. Report one where correctness rests
  on something outside the review context even when no code defect is found.
- Skip formatting, line length, import order, unused imports, and routine
  diagnostics covered by CI. Report correctness, security, and compatibility
  issues even when static analysis passes.

### Review summary

- Include a concise "What changed in this PR" section in the review
  summary, even when no actionable findings are identified.
- Derive the summary from the actual diff rather than repeating the
  PR description. Explain the purpose, the main behavioural changes
  and the affected components.
- Highlight changes to public APIs, compatibility, security guarantees,
  persisted data and external dependencies where relevant.
- Include a compact table of changed files and their purpose. Group
  related files, generated files and translations where appropriate.
- Keep the change summary separate from review findings and
  verification gaps. Use a collapsible Markdown section where supported.

### Out of scope

- Restating the PR description, the change summary, or a decision the PR makes
  and documents deliberately.
- Re-raising a break that the PR already labels, documents in the upgrade
  notes, and targets at the right branch. Review whether that documentation is
  complete and correct instead.
- Re-reviewing the merits of a forward-port, back-port or cherry-pick of an
  already merged commit. Review it for port fidelity: that it carries the
  same change, that any conflict resolution preserved the behaviour, and that
  it targets the right branch. A defect in the change itself belongs on the
  line where it was merged, named there rather than against the port. What
  the target branch changes about it stays in scope: an API, dependency,
  default or documentation layout that differs here, or a break this line may
  not carry although the source line could. Report those even when the port
  is identical, and name the difference that makes it a finding.
- Speculation without a path. Where a concern cannot be traced to a caller,
  input, or configuration in this repository, state it as a verification gap
  in the summary.

### Behaviour and compatibility

- When a write restriction changes, trace update and patch through each
  affected nested adapter. For replacement objects, check what happens to
  existing protected values when submitted unchanged, changed or omitted.
  Verify that editable siblings still save. Require preservation only where
  the operation retains the same item and the contract requires it.
- When public documentation names a key supplied through a constant, resolve
  its value in the supported dependency versions and check when it is
  populated. If multiple sources write the same key, trace which value reaches
  the consumer when both are set and when one is absent. Report a mismatch
  only for a verified execution path.
- When an update selects a dependency from optional configuration, check what
  happens when a caller clears an existing value. Trace any fallback lookup
  before saving. Flag a failure only if the contract allows clearing the value
  and the lookup can block the update or change persisted state unexpectedly.
- Check whether the original failure can still occur through another caller,
  input, or execution path. For shared behaviour, inspect affected callers
  and extension points.
- Keep behaviour in its owning service, hydrator, or model. Flag a misplaced
  fix when it leaves a path broken or duplicates a rule that must stay
  consistent.
- Check compatibility of public APIs, subclass overrides, OpenAPI schemas,
  DTOs, and events. Name the affected caller or integration and describe the
  break. Check whether an intentional break is documented: the `BC-BREAK`
  label, an entry in the upgrade notes under the milestone's section, and a
  target branch that may carry it (`2026.x` for features and breaking
  changes, the maintenance branch for bug fixes).
- Treat a changed default argument value on a symbol that is not `@internal`
  as a break: it silently changes behaviour for every caller that omits the
  argument. On a maintenance branch, expect the old default to stay, the
  omitted argument to be detected, `trigger_deprecation()` to be called, and
  the flip to be deferred. A security or bug fix is no exception; it belongs
  at the call sites rather than in a flipped shared default.
- Treat a narrowed parameter type, return shape or accepted value as the same
  kind of break, whether it is narrowed in the signature or by a runtime
  check that silently ignores what it used to accept. Name the inputs that
  stop working and what a caller passing them sees instead. Expect a
  deprecation path on a branch that may not carry the break; where a security
  fix requires it immediately, expect the `BC-BREAK` label and an upgrade
  note that names the migration, not an upgrade note alone.
- When changing the implementation behind a public service, interface or
  extension point, check whether existing consumers outside the repository
  retain the behavioural and security guarantees of the previous
  implementation, such as validation, sanitization or read-only restrictions
  it enforced. Migrating all in-repository callers does not establish
  compatibility for external consumers. Distinguish demonstrated regressions
  from risks that depend on external usage.
- Where correctness depends on a coordinated change outside this repository,
  identify the shared contract and check that the PR links to the counterpart
  change rather than naming a branch. Verify the counterpart where the review
  context reaches it; otherwise do not assume it and do not judge its merits.
  Check what deploying either side alone does: name the regression it leaves
  and the order the two have to land in. Expect a test here that pins the
  value or format the counterpart consumes, so the contract is reviewable
  from this repository.
- For persisted or cached data, follow the write, rename, and delete paths.
  Check cleanup and invalidation against what subsequent reads return.
  Verify that PHP validation matches the database contract, including
  character versus byte limits.
- Where a change introduces or modifies locking, transactions or concurrency
  control, compare the order in which every affected read and write path
  acquires locks. Trace at least two concurrent operations against the same
  resource. Check for deadlocks, lost updates, stale reads and assumptions
  about transaction isolation.
- Where an operation modifies shared state, a runtime cache or a registry
  before it completes, trace what remains observable if it fails partway
  through. Check that exceptions, timeouts, cancellation and retries restore
  the previous valid state or remove incomplete entries.
- Verify recovery instructions against the actual behaviour of the public
  API, including caching, transaction isolation and retry semantics. A
  documented recovery path must obtain the fresh state it depends on and
  allow the caller to complete the operation successfully.
- When a change introduces or modifies user-facing translations, check
  each affected locale against its own linguistic conventions and existing
  terminology, including capitalization, grammar, pluralization and
  interpolation. Do not assume that conventions from the source language
  apply to every locale. Treat demonstrable language errors as user-facing
  defects. Group equivalent findings across locales into a single comment
  where practical.

- Where a count, quota or item limit gates an action, check behaviour
  below, at and above the limit, including existing data after a limit
  reduction. A strict equality guard (`=== max`) can re-enable additions
  once the count exceeds the maximum. Expect `>=` or equivalent logic
  for active limits. Preserve unlimited settings and the ability to
  reduce excess values. Compare with previous behaviour before calling
  it a regression.

### Regression tests

- For a behavioural fix, look for a regression test that fails on the previous
  implementation and passes with the fix. If coverage is missing, name the
  scenario and the narrowest suitable test layer.
- Where a changed value crosses a repository, process, serialization or
  storage boundary, expect the coverage to assert the contract in the form
  the consumer receives it. An assertion on the intermediate value alone does
  not hold where a later transformation, rendering or serialization step can
  still alter it. Name the smallest test that would catch that regression.
- Check that each new regression test can run in its intended suite and CI
  configuration. Inspect its base class and fixtures. For DB-backed Pimcore
  tests, verify the `needsDb()` opt-in where the base class requires it.
- Check that the test asserts the observable result and, where relevant, the
  resulting state. Report a concrete setup failure or a test that can pass
  while the bug remains. Check both an allowed and a denied case when the
  change affects both.
- Where correctness depends on concurrency, cache state or failure recovery,
  expect regression coverage that exercises the relevant sequence of
  operations. Include warm and cold caches, partial failures, retries and
  competing transactions where applicable. Verify the resulting state and
  what subsequent callers observe.
- When an existing regression test is modified or removed, establish which
  previously supported behaviour it protected. Flag changes that make the
  test pass by avoiding the original scenario unless the underlying
  behaviour is deliberately changed and documented.

### PHP and Symfony

- Require `declare(strict_types=1);` in new PHP files. Expect types on new and
  changed signatures where compatible with inherited and public contracts.
  Leave legacy file headers alone unless the PR already edits them.
- Use the narrowest visibility. Mark new classes `@internal` unless they are
  intentional extension points or public APIs.
- Prefer constructor injection, interface dependencies, and `readonly` where
  the lifecycle permits it. Add setters only where mutation is needed. Do not
  ask for an interface over a value object, DTO, or mapped request object.
- Require a domain exception that derives from an SPL or Symfony exception,
  and preserve the original exception when wrapping it. Reserve `Throwable`
  for boundaries that deliberately handle all failures. Flag an empty catch
  block, and expect an explanation for intentional exception swallowing.
  Expect the non-runtime exceptions of a method in the docblock of the
  interface that declares it, or of the method itself where no interface does.
- Prefer guard clauses and explicit checks. Flag an implicit type conversion
  in a condition, and `empty()` where it would conflate values such as `0`,
  `"0"`, `[]`, and `null`.
- Expect constants to be private by default. Prefer an interface for a new
  public constant that forms a contract an implementer has to honour. Do not
  flag a constant added to a class that already holds a registry of related
  public constants, such as the event name classes in `lib/Event`: a registry
  split across a class and an interface serves nobody, and consistency with
  the surrounding file wins. For existing public constants, check backward
  compatibility before suggesting a move or removal.
- Prefer enums for closed sets in new code and typed objects for records with
  a stable shape, required where they are part of a public API. Keep value
  objects immutable and self-validating. Preserve existing scalar contracts at
  public boundaries, including event names, element types, and other string
  constants that integrators pass, store, or dispatch on; an enum is not worth
  a break there.
- Flag a call that mixes positional and named arguments. Expect named
  arguments where a call passes several optional or defaulted parameters.
- Flag a new third-party dependency in `composer.json`. It needs sign-off from
  a software architect, so name it in the summary rather than assuming it.
- Follow Symfony conventions and use the framework's existing mechanisms.
  Flag duplicated business rules when the copies can diverge.
- For DBAL, bind values as parameters. Use `quote()` only when binding a value
  is impractical. Validate or allowlist dynamic identifiers and quote them
  with `quoteIdentifier()`. Never mix named and positional placeholders in
  the same query.

### Documentation and migrations

- Flag missing documentation or upgrade notes when users or integrators need
  them to understand an observable change.
- Verify that an upgrade note lands in the file the branch under review
  actually keeps upgrade notes in, under a `## Pimcore <version>` section
  matching the milestone of the PR, with the area and change-type prefixes
  the neighbouring entries use. The branch currently carries two such files,
  `doc/13_Upgrade_Notes/README.md` and
  `doc/23_Installation_and_Upgrade/09_Upgrade_Notes/README.md`; both receive
  entries, and `doc/README.md` indexes the first. Establish which one the
  neighbouring releases of this change use rather than assuming, and flag a
  note that reaches neither. Do not flag the choice between them on a PR
  while both are maintained.
- Check that a reader can reach the note from the documentation index.
  `doc/README.md` links `doc/13_Upgrade_Notes/README.md` only, and
  `doc/23_Installation_and_Upgrade/` carries no index of its own, so a note
  filed there is reachable only by knowing the path. Raise it where a reader
  who misses the note would have to act on it, such as a breaking change, a
  security fix or a required migration step, and address the gap to the
  index rather than to the author of the change.
- For database schema changes, check both the migration and `install.sql`
  so upgraded and fresh installations agree.

- When a PR updates a documented value repeated across the repository,
  such as a maintenance branch or supported-version list, check all
  active references, including `CONTRIBUTING.md`, the PR template and
  automated workflow checklists. Flag each stale reference by file and
  line when it gives contradictory instructions for the same action.
  Exclude historical examples and rules specific to other branches
  or versions.

### Security-sensitive changes

- When changing message routing, compare which producers share a backlog
  before and after the change. Check whether request-driven work can delay
  critical jobs and whether priority or separate capacity protects them.
  Distinguish a shared worker consuming separate queues from a merged queue.
  State deployment assumptions and check that routing tests preserve the
  intended isolation.
- Consult the [Pimcore platform threat model](doc/security/threat-model.md)
  for the trust boundaries affected by the diff. Verify the relevant controls
  and assumptions against the branch under review.
- Trace untrusted input through deserialization, authentication,
  authorization, SQL, and file handling. Check validation, authorization,
  and context-appropriate escaping at the relevant boundaries. Expect escaping
  where it is relevant to the sink, not blanket escaping at the entry point.
- For changes to authentication, routing, or policy enforcement, trace the
  affected framework entry point and any relevant proxy, configuration, or
  fallback path. Check that the intended protection holds across those paths.
- Describe the affected path and impact of each security finding. Request
  maintainer security review if a material security assumption remains
  unverified.
