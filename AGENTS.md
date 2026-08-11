# AGENTS.md

## Mission and completion standard

Develop this repository autonomously and leave it in a verified, documented
state. A change is complete only when implementation, relevant tests, canonical
documentation, and affected cross-references agree.

Use reasonable repository evidence to resolve routine details. Ask for user
direction only when a missing decision would materially change behavior, data,
security, or scope.

## Required workflow

1. Read `git status` and preserve unrelated user changes and untracked files.
2. Locate applicable instructions, canonical documentation, implementation,
   configuration, call sites, and tests before editing.
3. Define the affected contract: inputs, outputs, errors, side effects,
   authorization, persistence, compatibility, and configuration.
4. Implement the smallest complete change. Do not add speculative abstractions,
   compatibility layers, or empty directories.
5. Add or update unit and integration tests for every changed behavior.
6. Update canonical documentation and all affected links/examples in the same
   change set.
7. Run focused checks first, then the relevant complete suite.
8. Review `git diff`, run `git diff --check`, and report results and any checks
   that could not run.

Never claim a command or test passed unless it was executed successfully.

## Canonical repository references

If current source/tests and documentation disagree, establish the implemented
behavior from source and tests, then correct the canonical documentation. Do
not silently change behavior merely to match stale prose.

## General coding rules

- Use 4 spaces for indentation.
- Use PSR-4 compatible class and file names.
- Use `snake_case` lower-case function and variable names in PHP.
- Name functions from general to specific, for example use
  `employee_contract_save()` rather than `save_employee_contract()`.
- Keep code simple and explicit. Reuse existing contracts before adding a new
  abstraction.
- Leave at least two blank lines between functions or methods. When a PHP file
  contains multiple classes, leave at least four blank lines between classes.

Every new or changed function must have a concise explanation between its
declaration and opening brace:

```php
function employee_contract_validate(array $contract): void
// Validate one employee contract before persistence.
// The input is normalized by the caller and must contain the complete writable projection.
{
    // reject an invalid date range before any external side effect
}
```

Inside a function, add short `//` comments before meaningful logical blocks.
Block comments start with lower-case text and explain intent or invariants, not
obvious syntax. The comment should explain what the block does. Additional lines may be added to 
describe details if it is needed for clarity. Do not keep youself brief and give a good explanation at a level of mid-experienced progammer.

## PHP, persistence, and side effects

- Add `declare(strict_types=1);` to new PHP files.
- For `array`-type parameters use type declaration unless the array is supposed to be a plain array. For example
```
   class ExampleClass {
    /** @var array<string, array<string, ModuleExtension>> */
    private array $extensions_by_point;
    /** @param array<string, class-string<AbstractModule>> $module_classes */
    public function __construct(array $module_classes)
    /** @return list<ModuleExtension> */
    public function extensions(string $point): array
   }
```

## Testing and verification

Choose checks according to the affected layer:

```bash
# Complete PHP API suite
vendor/php_modules/bin/phpunit --configuration phpunit.xml

# Whitespace/error-marker check
git diff --check
```

Tests must cover success, validation failures, authorization failures,
important boundaries, and side-effect failure behavior. A regression fix must
include a test that fails without the fix.

## Documentation rules

Documentation is required for every added, changed, deprecated, renamed, or
removed public behavior.

- Keep common documentation under `docs/`.
- Name canonical files after the service, object, module, or logical block; do
  not use `README.md` as the canonical filename.
- Split large topics by highest-level logical blocks and provide one index in
  the dedicated folder.
- Maintain one canonical source of truth. Link to it instead of duplicating
  behavior in migration guides or examples.
- Use exact code identifiers, signatures, defaults, and repository-relative
  paths.
- Document purpose, public interface, parameters, returns, errors, side
  effects, invariants, dependencies, configuration, examples, tests, and
  compatibility when applicable.
- Clearly label requirements, recommendations, examples, and historical notes.
- Never describe planned behavior as implemented. State missing consumers,
  tests, or integrations explicitly.
- Remove obsolete documentation or label genuinely useful historical material
  and link it to the current replacement.
- Make references to relevant sections of the Slim PHP Framework docs: (https://www.slimframework.com/docs/v4/#welcome)

Before completion, verify documented paths and links and confirm that another
agent can use or modify the behavior without reconstructing it solely from
source code.

## Final handoff

Report:

- the implemented outcome;
- important architectural or compatibility decisions;
- tests/checks run and their results;
- checks not run and why; and
- any remaining blocker or follow-up that is genuinely outside the requested
  scope.

Do not include unrelated worktree changes in the handoff as if they were part
of the task.
