# Meal planner

Milestones A, B, C, C1, C2, D, E, and F0–F5 from [PLAN.md](PLAN.md): a server-rendered PHP 8.3 application using Slim 4, Twig, PDO, and SQLite. Includes recipe and ingredient CRUD, canonical ingredient aliases, recipe ingredient quantities and original wording, tags, combined name/tag/ingredient/freezable filtering, reviewed recipe imports from plain text, JSON, or public recipe URLs, a weekly calendar with explainable multi-schedule planning, household and batch portion tracking, prepared-meal freezer inventory, saved shopping lists, package-size suggestions, and configurable planning preferences.

## Run with Nix

Install Nix with flakes enabled, then from this directory:

```sh
nix develop
composer install
composer migrate
composer serve
```

Open http://127.0.0.1:8080 for the weekly planner. Use **Recipes** to create or import recipes; create canonical ingredients first when entering a recipe manually. Recipe forms support adding rows via a normal form submission and removing rows with a checkbox. No JavaScript is required.

The flake provides PHP 8.3, its SQLite, cURL, DOM and PHPUnit extensions, Composer, and the SQLite CLI on Apple Silicon/Intel macOS and ARM/x86 Linux. `flake.lock` pins Nix dependencies; `composer.lock` pins PHP dependencies.

Commands can also run directly through the flake:

```sh
nix develop -c composer install
nix develop -c composer migrate
nix develop -c composer test
nix develop -c composer lint
nix develop -c composer analyse
nix develop -c composer serve
```

## Deploy on Proxmox with NixOS

Build the preconfigured LXC template from a Git checkout on an x86-64 Linux machine with Nix and flakes enabled, or from macOS with an x86-64 Linux Nix builder configured. If building from a working copy before committing the new module, add it to the Git index with `git add -N nix/proxmox-lxc.nix` so Nix can see it.

```sh
nix build '.#packages.x86_64-linux.proxmox-lxc'
ls result/tarball/*.tar.xz
```

Upload the archive to Proxmox storage that accepts **Container templates**. Create an **unprivileged** container with **Nesting** enabled and a LAN IP configured in Proxmox. Start it and open `http://CONTAINER_IP/planner`. For a root shell, run `pct enter CTID` on the Proxmox host. The app has no login, so keep it on a trusted network. [NixOS Proxmox LXC documentation](https://wiki.nixos.org/wiki/Proxmox_Virtual_Environment#LXC)

The image includes the app and its locked Composer dependencies. On first boot, it creates and migrates the SQLite database at `/var/lib/meal-planner/planner.sqlite`. Include the container in your Proxmox backups.

To import an existing database into a fresh container, take a SQLite snapshot with `sqlite3 var/planner.sqlite '.backup planner-export.sqlite'`. Copy the snapshot to the Proxmox host, then run `pct push CTID planner-export.sqlite /tmp/planner-export.sqlite`. In the container, replace the empty database before using the app:

```sh
systemctl stop phpfpm-planner planner-migrate
install -o meal-planner -g meal-planner -m 0600 \
  /tmp/planner-export.sqlite /var/lib/meal-planner/planner.sqlite
systemctl start phpfpm-planner
```

To update, back up the container, copy the updated Git checkout into it, and run `nixos-rebuild switch --flake /path/to/planner#planner`. The database lives outside the Nix store and migrations run before PHP-FPM starts.

### Access the planner over Tailscale

The container runs Tailscale in userspace mode, which works without passing `/dev/net/tun` through from Proxmox. After the first boot or rebuild, enter the container with `pct enter CTID` and enroll it in your tailnet:

```sh
tailscale up --accept-dns=false
```

Follow the sign-in URL. The flag keeps the container's existing DNS settings. Once the device is connected, use Tailscale Serve to get a private HTTPS URL for the planner:

```sh
tailscale serve --bg http://127.0.0.1:80
tailscale serve status
```

If prompted, enable HTTPS for your tailnet. Open the URL printed by Serve from a device on your tailnet. Enrollment and the Serve configuration persist across container restarts. Your tailnet's access rules control who can reach the Serve URL. [Tailscale userspace networking](https://tailscale.com/docs/concepts/userspace-networking) · [Tailscale Serve](https://tailscale.com/docs/reference/tailscale-cli/serve)

## Configuration

- `DB_PATH`: SQLite file path; defaults to `var/planner.sqlite`. Use an absolute path for a custom location. Parent directories are created automatically.
- `APP_TIMEZONE`: timezone used to determine today and the current week; defaults to `Europe/London`. Use an IANA name such as `America/New_York`. Calendar dates are stored as date-only values.
- `APP_DEBUG=1`: show detailed HTTP errors during development; disabled by default.

The SQLite connection enables foreign keys, WAL mode, and a five-second busy timeout. In-memory test databases use SQLite's memory journal instead of WAL. Database files live outside the public document root.

Run `composer migrate` explicitly before first use and after adding migrations. Migrations are numbered `.sql` files in `database/migrations`; each runs transactionally, under a write lock, and is recorded in `schema_migrations`. Running the command again skips applied versions. Add a new migration rather than editing an applied one. There is no destructive rollback command.

## Structure and behaviour

- `src/Bootstrap.php`: explicit dependency wiring, routes, session-backed CSRF protection, and middleware. No service locator is needed.
- `src/Http`: controllers translate requests and render Twig responses; validation failures return 422, missing records 404, and successful writes redirect with 303.
- `src/Service`: validates and normalizes data independently of HTTP, coordinates CRUD, and defines user-facing errors.
- `src/Repository`: prepared PDO queries and atomic aggregate persistence. Ingredient names and aliases share a case-insensitive namespace; conflicts are checked inside a write transaction. SQLite's built-in case folding is ASCII-only.
- `templates`: escaped, server-rendered catalogue, planner, freezer, settings, and shopping-list pages.
- `tests`: isolated SQLite tests for migrations, repositories, services, and Slim HTTP workflows.

Recipe saves replace ingredient rows and tags in one transaction. Ingredient order and original text are preserved, common units are normalized, and custom units are allowed. Quantity and cooking times may be unknown; servings must be positive. Recipes may be saved without ingredients or instructions while being drafted. Names/aliases are trimmed, tags are lowercase and deduplicated. A referenced ingredient cannot be deleted; deleting a recipe removes its links and tags while preserving canonical ingredients.

All mutations require POST and a session CSRF token. The application is a local, single-user meal planner with no authentication. For deployment, point the web server at `public/`, route requests to `public/index.php`, provide PHP sessions and write access to the database directory, and add access control before exposing private recipes. The PHP development server binds to loopback only.

General pantry and fridge inventory remain outside these milestones.


## Import recipes (Milestone B)

Run `nix develop -c composer install` and `nix develop -c composer migrate` after updating. The second migration adds import receipts for duplicate-submission protection and preserves existing catalogue data.

Choose **Import recipe** beside **Create recipe** on the recipe list:

1. Type or paste a Markdown-style recipe, fetch a public recipe URL, or paste/upload a `.json`/`.jsonld` file (at most 1 MiB). For pasted/uploaded JSON, select canonical format or Schema.org JSON-LD.
2. Preview the recipe. Canonical names and aliases suggest ingredient matches; unknown names remain unresolved.
3. For every row, choose an existing ingredient or explicitly select **Create a new canonical ingredient** and review its name and metadata. Repeated new names share the first row's metadata. Matching a row never adds an alias automatically.
4. Check the confirmation box and import. The recipe, new ingredients, and receipt commit in one transaction. Any failure rolls everything back.

To correct recipe details or parsed quantities, expand **Edit recipe details before importing**, edit the canonical JSON, and preview again. Changing the document resets ingredient mapping choices. Cancelling or abandoning a preview writes nothing to the catalogue or database.

Plain-text recipes require a `# Recipe name`, a positive `Servings: 4` field, then `## Ingredients` and `## Instructions` in that order. Ingredients must be bullets; instructions must be numbered or bulleted. Optional metadata supports prep/cook time in whole minutes, yes/no freezability, comma-separated tags, and an HTTP/HTTPS source. Append `(optional)` to an ingredient when needed. Simple quantities, fractions, common units, and comma-separated preparation are suggestions; ranges and unfamiliar wording remain intact for correction during review. Arbitrary prose and general Markdown interpretation are deliberately unsupported. See [the plain-text example](examples/plain-text-recipe.md).

Every converted plain-text recipe is encoded as canonical JSON and validated before preview. The canonical format is defined by [recipe-v1.schema.json](schemas/recipe-v1.schema.json) and enforced using Opis JSON Schema before preview and again before persistence. See [the canonical example](examples/recipe-v1.json) and [the JSON-LD example](examples/schemaorg-recipe.json).

Required fields are `format: "mealplanner.recipe"`, `version: 1`, `name`, positive integer `servings`, a non-empty `ingredients` array, and a non-empty `instructions` array of text steps. Optional fields include prep/cook minutes, `freezable`, `source.url` (HTTP/HTTPS), and tags. Ingredient rows require a name and may include positive quantity, unit, preparation, optional status, and original text. Null quantities/times represent unknown values. Unknown properties and versions are rejected. Limits include 100 ingredient rows, 500 instruction steps, and 100 tags; see the schema for field length and numeric bounds.

Schema.org support accepts a Recipe object, arrays, `@graph`, and recipes under `mainEntity`. It recognizes Recipe type URLs and arrays of types, integer yields or text such as "4 servings", ISO day/hour/minute/second durations, text instructions, `HowToStep`, and nested `HowToSection`. Cuisine/category/keywords become tags. Ambiguous yields require an explicit servings override. Multiple recipes require selecting and pasting one Recipe object. Unsupported instruction structures are rejected rather than dropping steps.

Ingredient text conversion is intentionally conservative: obvious numeric quantities, common fractions, units, and comma-separated preparation are suggested. Ranges and unfamiliar phrasing stay as text for human reconciliation; all original ingredient wording is preserved verbatim. HTML in other JSON-LD text is converted to plain text, and all previews are escaped. Unsupported durations remain unknown with a warning. This is a JSON-LD Recipe adapter, not a general JSON-LD processor: the converter never fetches remote contexts or linked node references. The separate URL importer fetches the supplied webpage as described below. There is no LLM dependency.

A preview carries a session-bound signature, expires after one hour, and must be revalidated on confirmation. Double submission of the same review returns the existing recipe instead of importing twice. Receipts survive recipe deletion, so replay cannot recreate a deleted recipe. A fresh preview intentionally permits importing another copy. Session expiry requires a new preview.

Import code lives in `src/Import` (schema validation, JSON-LD conversion, signed reviews), `RecipeImportService` (reconciliation and atomic persistence), and `ImportController` (HTTP input and views). Nested repository writes use savepoints inside the import transaction. Tests cover validation, conversion, read-only previews, matching, explicit creation, transaction rollback, stale mappings, tampering/expiry, duplicate submissions, uploads, and HTTP workflows.


## Manual calendar (Milestone C)

Run `nix develop -c composer migrate` after updating. Migration `003_manual_calendar.sql` adds meal-plan entries and events without changing existing recipes or imports. The home page now opens **Planner** at `/planner`.

The planner shows Monday through Sunday as compact day cards with breakfast, lunch, and dinner rows. Use **Previous**, **Next**, **This week**, or **Jump to another week** to navigate. A date picker selection opens the week containing that day. Today is determined using `APP_TIMEZONE`.

- **Choose meal** assigns a recipe with portions served, portions prepared, and optional notes. Blank portions served use the planner's household default; blank portions prepared use at least the recipe yield and enough for everyone. Each slot can hold one meal entry.
- **Edit / replace / move** lets you choose another recipe, change its portion counts or notes, or move the entry by changing its date and slot. Moving to an occupied or blocked destination is rejected without changing either slot.
- **Keep this meal (lock)** protects an entry from edits, replacement, movement, skipping, or removal. Use **Unlock meal** explicitly before making changes. Meals start unlocked unless you check the lock option when saving. A lock protects the calendar assignment; the underlying recipe can still be edited in the catalogue.
- **Skip this slot** creates a skipped entry. A skipped entry can retain a recipe and servings or have neither. Change its status back to planned and choose a recipe to restore it. **Clear this slot** removes the calendar entry while keeping the recipe.
- **Eating out / add event** creates a separate event. A blocking event prevents assignments to its slot. A non-blocking event is a reminder that can coexist with a meal, including a locked meal. Each slot supports one event.

A blocking event does not silently discard a meal. Select **clear its existing unlocked meal or skipped entry** to replace one; a locked entry must be unlocked first. Event edits can move the event to another date or slot. Moving/removing an event does not move meals or restore a meal that was explicitly cleared. Removing a blocking event makes its slot available again.

Recipes referenced by calendar entries cannot be deleted. Clear or replace those entries first, including skipped entries retaining a recipe. The recipe detail page explains this if deletion is attempted.

`PlannerQueryService` builds the weekly read model, while `MealPlanService` and `EventService` validate commands, enforce locks and conflicts, and perform writes inside SQLite transactions. `PlanningService` remains a small compatibility facade for non-HTTP callers. `MealPlanRepository` and `EventRepository` handle persistence. Dates are strict `YYYY-MM-DD` values; weeks are computed with calendar-day arithmetic across month/year boundaries and daylight-saving changes. The lock flag is separate from the `planned`/`skipped`/`completed` status. Completed meals are immutable history; Milestone D adds automatic generation and Milestone E adds freezer lifecycle behaviour below.

Tests cover week boundaries/timezones, assignments, replacement, moving, skips, lock enforcement, event conflicts, transaction rollback, database constraints, referenced-recipe deletion, and CSRF-protected HTTP workflows.


## Import from a URL (Milestone C1)

Run `nix develop -c composer install` after updating; no database migration is needed for C1. The runtime now explicitly requires PHP's cURL and DOM extensions, which the Nix flake supplies.

Open **Recipes → Import recipe**, paste the public webpage address under **From a recipe URL**, and choose **Fetch recipe**. A single discovered recipe opens the usual validation and ingredient review. When several recipes are found, select **Preview this recipe** on the desired candidate. A malformed JSON-LD block does not hide valid recipes in other blocks.

If an extracted recipe needs correction (for example, its yield says “1 loaf”), the candidate screen retains the JSON-LD and offers a servings override. Previewing a selection or editing extracted JSON reuses that document and does not fetch the page again. The final import still requires ingredient reconciliation and explicit confirmation; fetching and previewing write nothing to the database.

The importer recognizes Schema.org Recipe objects in inline `application/ld+json` script blocks, including arrays, `@graph`, and `mainEntity` containers. It preserves original ingredient text and uses a valid HTTP/HTTPS source URL from the metadata when available. Otherwise, the final fetched URL (after redirects) becomes the source. Identical recipe objects are deduplicated. Candidate titles and extracted JSON are escaped when displayed.

The fetcher:

- Accepts public HTTP/HTTPS URLs without embedded credentials, up to 2048 characters.
- Resolves and validates every destination, including every redirect. Private, loopback, link-local, reserved, multicast, and IPv6 translation/tunnelling addresses are rejected. Mixed public/private DNS results are rejected as a whole.
- Pins approved DNS addresses into a fresh cURL request, preventing a second DNS lookup from changing the destination. Environment proxies and `.netrc` credentials are disabled; TLS certificate/hostname verification stays enabled.
- Follows at most three redirects, detects loops, and resolves relative redirect locations against the current page.
- Uses a five-second connection timeout and a fifteen-second transfer timeout per HTTP request. DNS resolution uses the system resolver and its timeout policy.
- Limits each response to 2 MiB of decoded HTML and 64 KiB of headers. Only `text/html` and `application/xhtml+xml` responses with HTTP 200 are parsed. Each JSON-LD block/recipe is limited to 1 MiB, with at most 20 distinct recipe candidates.

Pages requiring login, blocking automated requests, or rendering their recipe data only with JavaScript may not import. The page explains fetch/parse failures and keeps paste/upload available. This milestone does not crawl links, execute JavaScript, fetch remote JSON-LD contexts or external script files, bypass access controls, or parse microdata/RDFa or arbitrary recipe prose. It does not require an LLM.

`src/Import/Http` isolates URL policy, DNS, redirect handling, and bounded cURL transport. `RecipeMetadataExtractor` parses HTML separately, and `UrlRecipeImportService` connects fetching and extraction without database dependencies. Tests use local HTML fixtures, fake DNS/HTTP responses, and a mocked cURL executor; they never depend on live recipe sites.

If URL fetching fails, use **Paste page HTML** on the import page. Copy the source or rendered HTML from your browser after opening the recipe and dismissing any banner. HTML is limited to 2 MiB and must contain Schema.org Recipe JSON-LD. The optional source URL is prefilled after a failed fetch; it is used only when the metadata has no valid source URL. Parsing makes no network requests and executes no scripts. Multiple recipes can be selected, and all imports still require review and confirmation before saving.

## Automatic planning (Milestone D)

Run `nix develop -c composer migrate` after updating. Migration `004_automatic_planning.sql` adds automatic provenance and saved scoring explanations; existing entries remain manual.

On the weekly planner, choose **Plan dinners** for the common one-click flow. Expand **Plan another meal or change options** to plan breakfast or lunch, prefer a tag, or replace unlocked automatic meals. Empty slots from today onwards are considered. Past meals, manual choices, skipped slots, locked suggestions, and blocking events are preserved. Previewing performs no writes; choosing a schedule writes the whole result in one transaction. Editing a suggestion makes it manual; locking preserves its automatic provenance. A tag is a scoring preference, not a dietary constraint. All saved recipes are eligible for the selected slot.

`ScheduleOptimizer` performs deterministic bounded beam search over a repository snapshot, while `MealScorer` scores individual candidates and `ExplanationFormatter` renders each persisted meal explanation. Candidate keys break ties. Recent repeats receive a penalty; recipes not scheduled recently receive up to +10. Required canonical ingredients receive reuse bonuses of +24/+12/+4 for high/medium/low perishability, and introduction penalties of −12/−6/−2. Upcoming fixed meals can offset introduction costs; recipes already scheduled later in the week incur −30. Preferred tags add +5. **Why this recipe?** shows the selected meal's score components and alternatives from its planning step. Explanations are snapshots from generation time, not live scores. Successful application redirects back to the week, so refreshing the page does not resubmit it.

Ingredient useful lifetimes define inclusive reuse windows, with defaults of 3/7/14 days for high/medium/low perishability and a maximum planning horizon of 365 days. Reuse never extends the original window. Staples (`none`) and optional ingredients do not open windows or contribute overlap scores. Windows are reconstructed from calendar context across all meal slots; no inventory quantities or food-safety claims are inferred.

Recent history includes completed meals and past planned meals, with the latter retained as a compatibility proxy for meals eaten before completion tracking was introduced. Mark missed meals as skipped. The planner displays the previous 42 days before the selected week (or today, if earlier); generation also accounts for earlier meals in the generated week and fixed upcoming meals.

## Freezer inventory (Milestone E)

Run `nix develop -c composer migrate` after updating. Migration `005_freezer.sql` adds freezer batches, reservation links, and the completed meal status while preserving existing calendar entries.

Use **Freezer** to record a prepared batch for a recipe marked **Suitable for freezing**. A batch tracks remaining available portions, portions reserved by planned meals, its frozen date, and notes. Available includes reserved portions; unreserved is the amount that can still be planned. Existing batches may be adjusted down only as far as their reserved count.

When choosing a calendar meal, select either a freezer batch and portion count or a recipe to cook. Saving a freezer meal reserves its portions atomically. Moving it keeps the reservation; skipping, clearing, replacing it with an event, or changing it to a cooked meal releases the reservation. Marking it completed reduces both available and reserved portions. Completed meals are retained as locked meal history and cannot be edited, unlocked, or cleared.

When completing a normally cooked meal from a freezable recipe, leftover portions can optionally create a new freezer batch. This is always explicit; completing a meal never guesses how much was frozen. A meal taken from the freezer cannot create another batch.

Automatic planning treats each batch with unreserved portions as a separate candidate. It gives older freezer stock a modest bonus, does not open fresh-ingredient windows for prepared freezer meals, can use a partially remaining batch, and reserves every selected portion in the same transaction as the generated week. Regenerating automatic meals first releases their old reservations inside that transaction. Freezer-use targets are configurable under planner settings.

## Household portions and generated shopping lists (Milestones F0–F1)

Run `nix develop -c composer migrate` after updating. Migration `006_household_servings.sql` adds the household-size setting and records portions prepared separately from portions served. Existing cooked entries preserve their serving count as the prepared count; freezer and skipped entries have no newly prepared portions.

Open **Settings** to choose the default number of people eating, initially 2. New manual and automatically generated cooked meals use that number as portions served. A recipe still records its base yield: planning a four-portion recipe for two people therefore defaults to two portions served and four prepared. The completion form offers only the recorded surplus for optional freezer stock. Freezer meals reserve the number of portions served and do not record newly prepared portions.

Use **Shopping** in the navigation or **Make shopping list** on the weekly planner to generate a list for a date range. It includes planned cooked meals and excludes completed, skipped, and freezer-supplied meals. Quantities scale by prepared portions divided by recipe yield. Canonical ingredients aggregate across recipes; `kg`/`g` and `l`/`ml` are converted, identical custom units are added, and incompatible units remain separate. Ingredients without structured quantities remain visible as **Quantity not specified**. Optional ingredients are excluded unless explicitly included, and every item lists its source meals. The generated view is print-friendly; it can then be saved for the actionable F2 workflow below.

## Saved lists, package sizes, and schedule optimisation (Milestones F2–F4)

Run `nix develop -c composer migrate` after updating. Migration `007_shopping_and_optimisation.sql` adds saved shopping-list snapshots and their source records, ingredient purchase options, and whole-week planning preferences.

After generating a shopping list, choose **Save this list** to create a stable snapshot. Saved lists support `needed`, `already_have`, and `bought` states, editable quantities and notes, manual items, deletion, and retained source-meal details. **Preview refresh from plan** shows generated additions, removals, and changed quantities before applying them. Refresh preserves manual items plus the state and notes of matching generated items. Recipe or calendar deletion clears source foreign keys while retaining the captured recipe name and requirement.

Use **Package sizes** on an ingredient to add purchase options and choose one preferred size. Compatible shopping-list quantities receive advisory package counts and expected surplus. Weight and volume units use the same conservative `kg`/`g` and `l`/`ml` conversions as list aggregation; incompatible domain units are ignored. All compatible suggestions remain visible on saved lists, while the required recipe quantity remains unchanged.

Planner **Settings** also contain maximum cooking nights, a preferred freezer-meal range, and a preferred batch-cooking day. `ScheduleOptimizer` performs a deterministic bounded beam search, keeping up to twelve partial schedules and branching across up to five choices per open slot. Whole schedules combine the existing recipe score with distinct-ingredient cost, ingredient reuse, preferred-package surplus, cooking-night penalties, freezer targets, and batch-day bonuses. Fixed manual and locked meals participate in those totals but are never replaced.

Automatic planning previews up to three ranked schedules with cooking nights, freezer use, ingredient count, meals, and scoring reasons. Each preview carries a fingerprint of the exact proposed assignments and portions. Applying an option recalculates inside the write transaction and rejects the operation if that fingerprint is stale. Freezer reservations and regenerated automatic entries therefore commit or roll back together.

## Preference refinement (Milestone F5)

Run `nix develop -c composer migrate` after updating. Migration `008_preference_refinement.sql` adds batch-cooking target ranges and shopping-score weights.

A batch cook means a cooked, freezable recipe whose planned prepared portions exceed the portions being served. Planner settings can target a minimum and maximum number of these meals and optionally prefer a weekday. The weekday bonus applies only to actual batch cooks; simply choosing a freezable recipe without surplus does not qualify.

The shopping score exposes three integer weights from 0 to 20: distinct ingredient cost, repeated ingredient benefit, and preferred-package surplus cost. Zero disables that factor, while a larger number gives it more influence relative to recipe scores. Schedule explanations show the active multipliers and resulting package-surplus penalty.

Cooking-night limits, freezer-use ranges, and batch-cooking ranges guide ranking and may be missed when fixed meals or available candidates make them impossible. Manual meals, locked entries, skipped slots, blocking events, and freezer capacity remain authoritative regardless of preference values.
