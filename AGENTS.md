# Pimcore

## Review guidelines

Apply these guidelines when reviewing changes to PHP code or PHP behaviour.
Follow affected callers, Symfony configuration, schemas, tests, and docs even
when they are outside the changed PHP files.

### Findings

- Use the PR title, description, and discussion to understand the intended
  behaviour. Verify it against the diff and relevant repository code.
- Report actionable issues introduced by the PR, including P2 findings with
  concrete impact. Anchor each finding to the smallest relevant changed line
  range. Explain what fails, under which conditions, and what the author
  should change.
- Inspect nearby legacy code for context. Leave unrelated issues and style
  preferences out of the review. State material verification gaps in the
  summary.
- Skip formatting, line length, import order, unused imports, and routine
  diagnostics covered by CI. Report correctness, security, and compatibility
  issues even when static analysis passes.

### Behaviour and compatibility

- Check whether the original failure can still occur through another caller,
  input, or execution path. For shared behaviour, inspect affected callers
  and extension points.
- Keep behaviour in its owning service, hydrator, or model. Flag a misplaced
  fix when it leaves a path broken or duplicates a rule that must stay
  consistent.
- Check compatibility of public APIs, subclass overrides, OpenAPI schemas,
  DTOs, and events. Name the affected caller or integration and describe the
  break. Check whether an intentional break is documented.
- For persisted or cached data, follow the write, rename, and delete paths.
  Check cleanup and invalidation against what subsequent reads return.
  Verify that PHP validation matches the database contract, including
  character versus byte limits.

### Regression tests

- For a behavioural fix, look for a regression test that fails on the previous
  implementation and passes with the fix. If coverage is missing, name the
  scenario and the narrowest suitable test layer.
- Check that each new regression test can run in its intended suite and CI
  configuration. Inspect its base class and fixtures. For DB-backed Pimcore
  tests, verify the `needsDb()` opt-in where the base class requires it.
- Check that the test asserts the observable result and, where relevant, the
  resulting state. Report a concrete setup failure or a test that can pass
  while the bug remains. Check both an allowed and a denied case when the
  change affects both.

### PHP and Symfony

- Require `declare(strict_types=1);` in new PHP files. Expect types on new and
  changed signatures where compatible with inherited and public contracts.
  Leave legacy file headers alone unless the PR already edits them.
- Use the narrowest visibility. Mark new classes `@internal` unless they are
  intentional extension points or public APIs.
- Prefer constructor injection, interface dependencies, and `readonly` where
  the lifecycle permits it. Add setters only where mutation is needed.
- Catch specific exceptions where recovery is possible. Preserve the original
  exception when wrapping it in a domain exception. Reserve `Throwable` for
  boundaries that deliberately handle all failures. Explain intentional
  exception swallowing.
- Prefer guard clauses and explicit checks where `empty()` would conflate
  values such as `0`, `"0"`, and `null`.
- Declare new public constants only in interfaces. Flag public constants
  introduced outside an interface as violations of Pimcore's coding guidelines.
  For existing public constants, check backward compatibility before suggesting
  a move or removal.
- Prefer enums for closed sets in new code and typed objects for records with
  a stable shape. Keep value objects immutable and self-validating. Preserve
  existing scalar contracts at public boundaries.
- Follow Symfony conventions and use the framework's existing mechanisms.
  Flag duplicated business rules when the copies can diverge.
- For DBAL, bind values as parameters. Use `quote()` only when binding a value
  is impractical. Validate or allowlist dynamic identifiers and quote them
  with `quoteIdentifier()`. Never mix named and positional placeholders in
  the same query.

### Documentation and migrations

- Flag missing documentation or upgrade notes when users or integrators need
  them to understand an observable change.
- Verify that upgrade notes are in the canonical file and under the correct
  release section on the target branch.
- For database schema changes, check both the migration and `install.sql`
  so upgraded and fresh installations agree.

### Security-sensitive changes

- Consult the [Pimcore platform threat model](docs/security/threat-model.md)
  for the trust boundaries affected by the diff. Verify the relevant controls
  and assumptions against the branch under review.
- Trace untrusted input through deserialization, authentication,
  authorization, SQL, and file handling. Check validation, authorization,
  and context-appropriate escaping at the relevant boundaries.
- For changes to authentication, routing, or policy enforcement, trace the
  affected framework entry point and any relevant proxy, configuration, or
  fallback path. Check that the intended protection holds across those paths.
- Describe the affected path and impact of each security finding. Request
  maintainer security review if a material security assumption remains
  unverified.
