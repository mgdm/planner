# Meal Planner Project Plan

## Goal

Build a meal planning application using **PHP**, **Slim**, and **SQLite** that can:

- Store recipes and their required ingredients.
- Understand which ingredients are short-lived/perishable.
- Prefer sequences of meals that reuse short-lived ingredients before they spoil.
- Generate a meal schedule for each day.
- Allow users to override or lock scheduled meals because of events or other constraints.
- Import recipes from a structured interchange format, suitable for LLM extraction from recipe websites.
- Track portions of prepared meals stored in the freezer and make them available to future meal plans.

The planner should remain deterministic, testable, and explainable. LLMs may be used at the import boundary, but should not be required for core scheduling logic.

---

## Current Implementation Status

Updated 5 October 2026.

Milestones A, B, C, C1, C2, D, E, and F0–F5 are implemented. The application
currently includes:

- Recipe and canonical ingredient CRUD, aliases, tags, filtering, quantities,
  original ingredient wording, categories, and reusable category suggestions.
- Reviewed imports from canonical JSON, Schema.org JSON-LD, public recipe URLs,
  pasted webpage HTML, and the documented Markdown-style plain-text format.
- A compact weekly planner with manual meals, skipped meals, events, locks,
  household and batch portions, completion history, and explainable automatic
  schedule generation.
- Prepared-meal freezer inventory with reservations, consumption, cancellation,
  and explicit creation of freezer batches from cooked surplus.
- Generated and saved shopping lists, item states, manual items, deliberate
  refresh previews, package-size suggestions, and print-friendly output.
- Deterministic whole-week schedule comparison with cooking, freezer,
  batch-cooking, ingredient-reuse, and expected-surplus preferences.
- A server-rendered interface with progressive enhancement only; there is no
  JavaScript SPA.

SQLite migrations currently run through migration 008. The milestone sections
below retain the design constraints and exit criteria as an implementation
record.

---

## Core Domains

### Recipes

Responsibilities:

- Recipe metadata.
- Servings.
- Preparation and cooking times.
- Instructions.
- Tags.
- Ingredients and quantities.
- Whether a recipe is suitable for freezing.
- Source URL / provenance.

### Ingredients

Responsibilities:

- Canonical ingredient names.
- Aliases/synonyms.
- Perishability.
- Typical useful lifetime once purchased/opened.
- Ingredient categories.

The canonical ingredient should be distinct from the original recipe text.

Example:

```text
Original: "1 small bunch fresh coriander, roughly chopped"

Canonical ingredient: Coriander
Quantity:             1
Unit:                 bunch
Preparation:          roughly chopped
Original text:        preserved verbatim
```

### Planning

Responsibilities:

- Assign recipes to dates and meal slots.
- Generate plans automatically.
- Preserve manual choices.
- Handle events such as eating out.
- Lock entries so automatic replanning cannot alter them.
- Explain why meals were suggested.

### Inventory

Initial scope should focus on **prepared freezer meals**, rather than attempting full pantry/fridge stock management.

Responsibilities:

- Track freezer batches.
- Track portions available.
- Reserve portions when scheduled.
- Consume portions only when a meal is completed.
- Allow freezer meals to appear as planning candidates.

### Import

Responsibilities:

- Import a canonical JSON recipe format.
- Validate imported documents.
- Reconcile ingredient names against canonical ingredients and aliases.
- Support Schema.org `Recipe` JSON-LD as an additional input format.
- Allow review before committing imported data.

---

## Application Architecture

Use a conventional server-rendered Slim application.

Suggested UI stack:

- Slim
- Twig
- HTMX for small interactive actions
- SQLite

High-level flow:

```text
Browser
   |
   v
Slim routes/controllers
   |
   +-- RecipeService
   +-- PlanningService
   +-- InventoryService
   +-- ImportService
           |
           v
      Repositories
           |
           v
        SQLite
```

Avoid introducing a SPA unless the UI later clearly requires one.

---

## Suggested Project Structure

```text
src/
    Domain/
        Recipe.php
        Ingredient.php
        MealPlan.php
        MealPlanEntry.php
        FreezerBatch.php

    Repository/
        RecipeRepository.php
        IngredientRepository.php
        MealPlanRepository.php
        InventoryRepository.php

    Service/
        RecipeImportService.php
        IngredientMatcher.php
        MealPlanningService.php
        MealScoringService.php
        InventoryService.php

    Http/
        RecipeController.php
        PlannerController.php
        InventoryController.php
        ImportController.php

    Support/
        Clock.php
        UnitNormalizer.php

templates/
    recipes/
    planner/
    inventory/
    import/

database/
    migrations/
    seeds/

public/
    index.php

tests/
```

Keep planning/scoring logic separate from HTTP concerns so it can be unit-tested independently.

---

## Initial Database Model

### recipes

Suggested fields:

```text
id
name
servings
prep_time_minutes
cook_time_minutes
instructions
source_url
freezable
created_at
updated_at
```

### ingredients

Suggested fields:

```text
id
name
category
perishability
use_within_days
created_at
updated_at
```

Possible perishability values:

```text
none
low
medium
high
```

### ingredient_aliases

```text
id
ingredient_id
alias
```

Example aliases for one ingredient:

```text
spring onion
spring onions
green onion
green onions
scallion
scallions
```

### recipe_ingredients

```text
id
recipe_id
ingredient_id
quantity
unit
preparation
optional
original_text
```

Do not over-engineer unit conversion initially.

Normalise obvious units where practical:

```text
g
kg
ml
l
item
```

Allow domain-specific units such as:

```text
bunch
clove
packet
tin
handful
```

### recipe_tags

```text
recipe_id
tag
```

Use tags initially for values such as:

```text
quick
vegetarian
mexican
batch-cook
winter
```

Keep behavioural properties such as `freezable`, `servings`, and cooking time as actual fields.

### meal_plan_entries

Suggested fields:

```text
id
date
meal_slot
recipe_id
servings
status
locked
notes
```

Suggested statuses:

```text
planned
locked
completed
skipped
replaced
```

### events

Suggested fields:

```text
id
date
meal_slot
description
blocks_meal
```

Do not represent events as fake recipes.

### freezer_batches

Suggested fields:

```text
id
recipe_id
portions_available
portions_reserved
frozen_at
best_before
notes
```

Planning a freezer meal should reserve portions. Completing the meal should consume them.

---

## Ingredient Reuse Model

The planner should favour reuse of ingredients that are already required by nearby meals, particularly ingredients with short shelf lives.

Do not create rigid clusters manually.

Instead derive recipe affinity from shared ingredients.

Example:

```text
Chicken tacos
    coriander
    lime
    spring onions
    avocado

Thai curry
    coriander
    lime
    coconut milk
    chilli

Black bean chilli
    coriander
    lime
    black beans
```

These recipes naturally form a useful relationship cluster.

Shared staples such as salt or rice should contribute little or nothing to affinity.

Shared highly perishable ingredients should contribute strongly.

---

## Open Ingredient Windows

When a meal introduces a perishable ingredient, create a temporary planning incentive to reuse that ingredient before its useful lifetime expires.

Example:

```text
coriander:
    introduced: Monday
    desirable-use-before: Friday
```

Recipes containing coriander receive a scoring bonus from Tuesday through Friday.

This should be a planning concept, not necessarily a persistent database entity in the first implementation.

---

## Planning Engine

Start with a weighted scoring engine.

For each unlocked date, evaluate candidate meals.

Positive factors:

```text
+ uses short-lived ingredient already introduced
+ uses ingredients already in stock
+ consumes an ageing freezer meal
+ matches preferred tags
+ has not been eaten recently
+ creates useful overlap with upcoming meals
```

Negative factors:

```text
- repeats a recently eaten recipe
- introduces many new perishable ingredients
- requires ingredients unlikely to be reused
- violates user constraints
```

The first implementation should be **weighted greedy selection**.

Pseudo-flow:

```text
for each unplanned/unlocked date:
    score all eligible recipes
    choose highest scoring acceptable recipe
    update active ingredient windows
```

Future evolution:

1. Weighted greedy selection.
2. Generate multiple candidate weeks with small randomisation.
3. Beam search over partial schedules.
4. Add explicit planning constraints/preferences.

Avoid a formal constraint solver initially.

---

## Explainable Planning

The scoring system should expose reasons for each selection.

Example debug output:

```text
Why was Thai Green Curry selected?

+24  uses coriander bought Monday
+18  uses remaining spring onions
+10  hasn't been eaten for 42 days
 +5  tagged "quick"
 -4  introduces fresh ginger

Total: 53
```

This should first exist as developer/debug output and can later become user-facing explanation text.

Example user-facing wording:

> Suggested because it uses the coriander and spring onions needed for Monday's tacos.

---

## Overrides and Events

Manual choices must always take priority over automatic planning.

Rules:

- Locked meals must never be altered by automatic replanning.
- Events can block a meal slot.
- Replanning should affect only unlocked future entries.
- The user should be able to replace or manually choose any scheduled meal.

Example:

```text
Mon   Chicken curry
Tue   Pasta
Wed   Dinner out           LOCKED
Thu   Chilli               LOCKED
Fri   <unplanned>
Sat   <unplanned>
Sun   <unplanned>
```

"Replan" should only populate or alter Friday through Sunday in this example.

---

## Freezer Inventory

Initial freezer workflow:

```text
Recipe: Beef chilli
Cooked: 8 portions
Consumed immediately: 2
Frozen: 6
```

Creates:

```text
Freezer batch
-------------
Beef chilli
6 portions
Frozen: 12 September
```

If two freezer portions are planned:

```text
available: 6
reserved:  2
```

Once the meal is marked completed:

```text
available: 4
reserved:  0
```

If the meal is cancelled, release the reservation.

The planner should consider freezer portions as candidate meals.

---

## Batch Cooking

Recipes should eventually support batch behaviour.

Example:

```text
Default servings: 8
Typical immediate servings: 2
Freezable: yes
```

A completed meal may generate freezer inventory automatically.

Future preference examples:

```text
Cook at most 4 evenings/week
Use freezer meals 1-2 times/week
Batch cook on Sunday
```

These preferences do not need to be implemented in the first release.

---

## Canonical Recipe Import Format

Define a small, versioned JSON format owned by the application.

Example:

```json
{
  "format": "mealplanner.recipe",
  "version": 1,
  "name": "Chicken Tacos",
  "servings": 4,
  "source": {
    "url": "https://example.com/chicken-tacos"
  },
  "ingredients": [
    {
      "name": "chicken breast",
      "quantity": 500,
      "unit": "g"
    },
    {
      "name": "coriander",
      "quantity": 1,
      "unit": "bunch"
    },
    {
      "name": "lime",
      "quantity": 2,
      "unit": "item"
    }
  ],
  "instructions": [
    "Cook the chicken.",
    "Prepare the vegetables.",
    "Assemble the tacos."
  ],
  "tags": [
    "mexican",
    "quick"
  ]
}
```

Create and enforce a JSON Schema for this format.

---

## Import Pipeline

Preferred flow:

```text
Recipe webpage
      |
      v
LLM extraction / Schema.org parser
      |
      v
Canonical recipe JSON
      |
      v
JSON Schema validation
      |
      v
Ingredient matching
      |
      v
Human review
      |
      v
Database import
```

An LLM must not write directly into the database.

Unknown ingredient names should be reviewed and mapped to an existing canonical ingredient or added deliberately.

---

## Schema.org Support

Support Schema.org `Recipe` JSON-LD as an additional input format.

Useful fields commonly available include:

- name
- recipeYield
- prepTime
- cookTime
- recipeIngredient
- recipeInstructions
- recipeCategory
- recipeCuisine

Treat `recipeIngredient` as free-form text requiring parsing/reconciliation.

Convert Schema.org input into the canonical application JSON format before import.

The URL import milestone will fetch a recipe webpage and extract its structured
metadata before passing the selected recipe through this same conversion,
validation, ingredient reconciliation, and review flow.

---

## User Interface

The week view should be the primary interface.

Example:

```text
          THIS WEEK

MON   Chicken tacos
      uses coriander, lime

TUE   Mushroom pasta
      25 min

WED   -- Dinner out --

THU   Thai green curry
      uses coriander + lime from Monday

FRI   Beef chilli
      freezer - 2 portions

SAT   [ Choose meal ]

SUN   Lentil dhal
      batch cook - freezes 4 portions

[ Replan unlocked meals ]
```

Selecting a day should offer actions such as:

```text
Keep this meal
Replace this meal
Choose manually
Eating elsewhere
Skip
Move to another day
```

---

## Recipe Library

Support filtering/searching by properties such as:

```text
cuisine
vegetarian/vegan
main ingredient
quick
batch cooking
freezable
difficulty
meal type
season
```

Start with tags for descriptive properties and explicit columns only for values that affect application behaviour.

---

## Shopping Lists and Package-Aware Planning

Shopping-list generation and package-aware planning are now implemented through
Milestones F1–F5.

Flow:

```text
meal plan
    |
    v
aggregate recipe ingredients
    |
    v
subtract known inventory
    |
    v
combine compatible units
    |
    v
shopping list
```

Configured package sizes can provide purchase suggestions.

Example:

```text
Monday requires: 150 g spinach
Shop package:    250 g
Likely leftover: 100 g
```

The planner can reward nearby recipes that use the remaining spinach while
keeping package suggestions advisory.

---

## Development Milestones

### Milestone A - Recipe Catalogue

Status: **Complete.**

Implement:

- Recipe CRUD.
- Canonical ingredients.
- Ingredient aliases.
- Recipe ingredients.
- Tags.
- Recipe search/filtering.
- SQLite migrations.

Exit criterion:

The application is useful as a standalone recipe catalogue.

### Milestone B - Import

Status: **Complete.**

Implement:

- Canonical recipe JSON format.
- JSON Schema validation.
- Import preview.
- Ingredient reconciliation.
- Schema.org `Recipe` conversion.

Exit criterion:

Recipes can be reliably imported without directly trusting external or LLM-produced data.

### Milestone C - Manual Calendar

Status: **Complete.**

Implement:

- Weekly planner UI.
- Assign recipes manually.
- Meal slots.
- Lock entries.
- Events/eating out.
- Previous/next week navigation.

Exit criterion:

The application is useful as a manual meal planner.

### Milestone C1 - Import from a URL

Status: **Complete.**

Builds on Milestone B's import pipeline. Existing milestone letters remain
unchanged.

Implement:

- A recipe URL input alongside the existing paste/upload import options.
- Server-side fetching of public HTTP/HTTPS webpages, with request timeouts,
  response-size limits, and a bounded number of redirects. Reject credentials
  in URLs and private, loopback, or link-local destinations; validate resolved
  addresses and every redirect to prevent access to internal services.
- HTML parsing to discover structured recipe metadata, initially Schema.org
  `Recipe` objects in `application/ld+json` script blocks.
- Support for multiple JSON-LD blocks, arrays, and `@graph` containers. Ignore
  unrelated metadata and allow the user to choose when several recipes are
  found. A malformed block must not hide valid recipes in other blocks.
- Conversion of the selected recipe to canonical JSON, followed by the existing
  schema validation, ingredient reconciliation, and editable import preview.
- Preservation of original ingredient text and source provenance, using the
  fetched page URL when the recipe metadata does not provide a valid source URL.
- Clear feedback for inaccessible pages, unsupported metadata, and pages with
  no structured recipe data, with the existing paste/upload options as fallback.
- A fetcher separate from metadata extraction and conversion, with fixture-based
  parser tests and mocked HTTP tests for redirects, limits, failures, and blocked
  destinations. Tests must not depend on live recipe websites.

Scope:

- Fetch the supplied webpage only; do not crawl linked pages or retrieve remote
  JSON-LD contexts.
- Do not execute page JavaScript, bypass login/paywalls, or infer recipes from
  arbitrary prose in this milestone.
- Microdata, RDFa, site-specific extraction, and browser-rendered pages can be
  added later if needed.
- Fetching and previewing must not save recipes or ingredients. Persistence
  still requires explicit confirmation through the existing reviewed import.

Exit criterion:

A user can paste a public recipe URL containing supported structured metadata,
review the extracted recipe and ingredient mappings, and import it without
manually copying JSON-LD or requiring an LLM.

### Milestone C2 - Import from Plain Text

Status: **Complete.**

Builds on Milestone B's reviewed import pipeline.

Implement:

- A text area for typing or pasting a recipe directly.
- A small Markdown-style format with a level-one recipe title, explicit
  `Servings: value` metadata, and `## Ingredients` and `## Instructions`
  sections.
- Optional prep time, cook time, freezability, tags, and source metadata.
- Bulleted ingredient lines, with conservative reuse of the Schema.org
  ingredient-line parser and support for an `(optional)` suffix.
- Numbered or bulleted instruction steps.
- Conversion to canonical recipe JSON, followed by the existing schema
  validation, ingredient reconciliation, signed preview, and atomic import.
- Clear validation errors for missing or reordered sections, unknown metadata,
  and unlisted ingredient or instruction lines.

Constraints:

- This is a structured plain-text adapter, not arbitrary prose or general
  Markdown extraction.
- Each ingredient and instruction occupies one line.
- Simple quantities, fractions, common units, and comma-separated preparation
  may be inferred. Ranges, alternatives, and unfamiliar wording remain as
  original text for human correction.
- Parsing and previewing do not write to the catalogue. Saving still requires
  explicit ingredient reconciliation and confirmation.

Exit criterion:

A user can type a recipe in the documented text format, review all converted
fields and ingredient mappings, and save it through the same guarded workflow
as every other import source.

### Milestone D - Automatic Planning

Status: **Complete.**

Implement:

- Perishability metadata.
- Recent meal history.
- Meal scoring engine.
- Open ingredient windows.
- Automatic filling of unlocked dates.
- Explanation/debug scoring output.

Exit criterion:

The planner can generate sensible weeks while preferentially reusing perishable ingredients.

### Milestone E - Freezer

Status: **Complete.**

Implement:

- Freezer batches.
- Portion counts.
- Reservations.
- Consumption/cancellation behaviour.
- Freezer meals as planning candidates.
- Optional creation of freezer stock after batch cooking.

Exit criterion:

Prepared freezer meals participate correctly in automatic meal planning.

### Milestone F - Better Optimisation

Status: **Complete through F5.**

Build Milestone F incrementally, starting with shopping lists. Shopping-list
quantities and unit handling provide useful functionality immediately and form
the basis for later package-aware planning.

#### Milestone F0 - Household Size and Batch Quantities

Status: **Complete.**

Separate the number of people eating from the number of portions being
prepared. A recipe's `servings` field remains its base yield; it does not imply
that every planned meal has that many diners.

Add a planner setting for the default number of people eating. It should
initially default to 2 and remain overridable on each meal entry for guests or
absences.

For cooked meals, track both:

```text
portions_to_serve
portions_to_prepare
```

For example:

```text
Default people eating: 2
Recipe base yield:      4 portions
Portions to serve:      2
Portions to prepare:    4
Potential leftovers:   2
Shopping scale:         4 / 4 = 1 recipe batch
```

The existing meal-entry `servings` value can retain the meaning of portions
served for backwards compatibility. Add a separate prepared-portions field for
cooked meals and label both concepts clearly in the UI.

Rules:

- New manual and automatic meals default portions served to the planner's
  household setting.
- A cooked meal defaults portions prepared to at least the recipe's base yield
  and at least the portions being served, with an explicit per-meal override.
- Shopping quantities scale by `portions prepared / recipe base yield`.
- A freezer meal reserves only the portions being served and has no portions
  prepared because it requires no new cooking or shopping.
- Completing a cooked, freezable meal may offer
  `portions prepared - portions served` as the suggested amount to freeze, but
  the user must confirm or change it explicitly.
- Do not assume that every surplus portion was frozen or otherwise add it to an
  inventory automatically.
- Existing cooked entries should migrate with equal served and prepared values;
  existing freezer entries retain their reserved portion count and no prepared
  value.

Exit criterion:

A two-person plan can schedule a four-portion recipe, buy ingredients for all
four portions, serve two portions, and explicitly freeze up to two leftovers.

#### Milestone F1 - Generated Shopping Lists

Status: **Complete.**

Add a **Shopping list** action to each planner week. Generate the list for a
selected date range from planned meals, whether those meals were selected
manually or automatically.

The generated list should:

- Include entries with `planned` status.
- Exclude skipped and completed entries.
- Exclude meals supplied by a freezer batch.
- Scale ingredient quantities by
  `portions prepared / recipe base yield` for cooked meals.
- Match ingredients by canonical ingredient ID rather than display text.
- Group compatible quantities for the same ingredient.
- Keep incompatible units as separate lines.
- Exclude optional ingredients by default, with an option to include them.
- Group items by ingredient category.
- Show the meals which require each item.
- Provide a print-friendly server-rendered view.

Keep initial unit aggregation conservative:

- Convert `kg` to/from `g` and `l` to/from `ml`.
- Add identical domain units such as `tin`, `clove`, `bunch`, and `item`.
- Do not guess conversions between incompatible representations such as one
  onion and 200 g of onion.
- Retain ingredients without a structured quantity as `quantity not
  specified` and show their source meals.

Suggested implementation pieces:

- `ShoppingListService` for calculation and aggregation.
- Small quantity and unit value objects, including `UnitNormalizer`.
- A thin `ShoppingListController`.
- Twig views for generating and printing a list.
- Bounded repository queries for the selected meal and ingredient range.

This first slice can be computed on demand and does not require a database
migration.

Exit criterion:

A planner week produces an accurate, printable shopping list which respects
serving counts, optional ingredients, and freezer meals.

#### Milestone F2 - Saved and Actionable Lists

Status: **Complete.**

Persist shopping-list snapshots so that calendar or recipe changes do not
unexpectedly alter a list while it is being used.

Suggested tables:

```text
shopping_lists
--------------
id
title
starts_on
ends_on
created_at
updated_at

shopping_list_items
-------------------
id
shopping_list_id
ingredient_id nullable
name
category
quantity nullable
unit nullable
state
manual
position
notes

shopping_list_item_sources
--------------------------
shopping_list_item_id
meal_plan_entry_id nullable
recipe_id nullable
recipe_name
required_quantity nullable
required_unit nullable
```

Item states should initially be:

```text
needed
already_have
bought
```

Support:

- Checking off items using ordinary HTML forms.
- Adding and editing manual items.
- Marking an item as already available without introducing general pantry
  inventory.
- Displaying the meals responsible for each generated item.
- Refreshing a list from its plan with a preview of additions, removals, and
  quantity changes.
- Preserving manual items and completed checkboxes during refresh where
  possible.
- Retaining item and source snapshots when recipes subsequently change.

Exit criterion:

A shopping list remains stable, can be checked off and edited, and can be
deliberately refreshed after the meal plan changes.

#### Milestone F3 - Package Sizes

Status: **Complete.**

Add optional purchase choices without replacing the underlying required
quantity.

Suggested table:

```text
ingredient_purchase_options
---------------------------
id
ingredient_id
quantity
unit
label
preferred
```

For example, a requirement of 1.2 kg with a preferred 500 g pack may suggest:

```text
3 x 500 g packs
Buy: 1.5 kg
Expected surplus: 300 g
```

Package suggestions should be advisory. Users can select another configured
size or retain the raw required quantity. Domain units work only when the
recipe and package units are directly compatible.

Exit criterion:

Common ingredients receive sensible purchase suggestions while the exact
recipe requirement remains visible.

#### Milestone F4 - Shopping-Aware Planning

Status: **Complete.**

Extend automatic planning to compare several whole-week schedules rather than
choosing each recipe greedily in isolation.

Implement:

- A deterministic bounded beam search over candidate schedules.
- Maximum cooking-night preferences.
- Preferred freezer-meal counts.
- Preferred batch-cooking days.
- Shopping score components for distinct ingredient count, perishable reuse,
  package surplus, and ingredients already needed by fixed meals.
- A preview of several candidate schedules before one is applied.
- An explanation of each schedule's cooking nights, freezer use, ingredient
  reuse, and estimated package surplus.

Derive recipe relationships from shared canonical ingredients at runtime
initially. Do not persist a relationship graph unless profiling shows a need.
The current deterministic scorer should remain the foundation for individual
recipe scores.

Exit criterion:

The user can compare and apply explainable candidate weeks which balance meal
preferences, cooking effort, freezer use, and shopping efficiency.

#### Milestone F5 - Preference Refinement

Status: **Complete.**

Refine the constraints and scoring introduced above with:

- Configurable cooking-night limits.
- Freezer-use target ranges.
- Batch-cooking frequency and preferred-day settings.
- Package-size and expected-surplus weighting.
- Tests showing that manual and locked decisions continue to override all
  optimisation preferences.

Keep general pantry inventory outside Milestone F. The per-list
`already_have` state covers the immediate shopping workflow without requiring
stock counts, expiry tracking, purchase history, or inventory reconciliation.

Overall exit criterion:

The planner produces explainable candidate weeks and accurate, usable shopping
lists while continuing to respect manual choices, locked meals, freezer
reservations, and deterministic behaviour.

---

## Implementation Principles

1. **Manual decisions override automation.**
2. **The planner must be deterministic and testable.**
3. **Planning decisions should be explainable.**
4. **Keep canonical ingredients separate from recipe wording.**
5. **Preserve original imported ingredient text.**
6. **Treat perishability as planning metadata, not scientific truth.**
7. **Prefer incremental optimisation over complex solver infrastructure.**
8. **Do not require an LLM at runtime.**
9. **Validate all imported structured data before persistence.**
10. **Keep the first inventory implementation focused on prepared freezer meals.**

---

## Implemented Technical Baseline

The original bootstrap task is complete. The application uses PHP 8.3, Slim 4,
Twig, PDO, and SQLite, with:

- Explicit dependency wiring in `Bootstrap`.
- Foreign keys, WAL mode, a busy timeout, and numbered transactional migrations.
- Repository and service layers with thin HTTP controllers.
- Strict types and modern PHP conventions throughout application and test code.
- Escaped server-rendered Twig views and CSRF protection for every mutation.
- PHPUnit repository, service, parser, planning, and HTTP workflow coverage.
- PHPStan analysis and PHP syntax checks through Composer scripts.
- A Nix flake for the supported local development and test environment.

---

## Long-Term Product Model

The planner should not simply answer:

> What seven meals should I eat?

It should answer:

> Given what is already available, what will be bought, what will perish, what has been eaten recently, what is in the freezer, and which dates are constrained, what sequence of meals makes sensible use of those resources?

That principle should guide future features and architecture decisions.
