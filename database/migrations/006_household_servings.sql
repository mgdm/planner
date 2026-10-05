CREATE TABLE planner_settings (
    id INTEGER PRIMARY KEY CHECK(id = 1),
    default_people INTEGER NOT NULL DEFAULT 2 CHECK(default_people > 0),
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);
INSERT INTO planner_settings (id, default_people) VALUES (1, 2);

CREATE TABLE meal_plan_entries_new (
    id INTEGER PRIMARY KEY,
    date TEXT NOT NULL CHECK(length(date) = 10 AND date GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'),
    meal_slot TEXT NOT NULL CHECK(meal_slot IN ('breakfast', 'lunch', 'dinner')),
    recipe_id INTEGER REFERENCES recipes(id) ON DELETE RESTRICT,
    servings INTEGER CHECK(servings > 0),
    portions_prepared INTEGER CHECK(portions_prepared > 0),
    status TEXT NOT NULL DEFAULT 'planned' CHECK(status IN ('planned', 'skipped', 'completed')),
    locked INTEGER NOT NULL DEFAULT 0 CHECK(locked IN (0, 1)),
    notes TEXT NOT NULL DEFAULT '',
    automatic INTEGER NOT NULL DEFAULT 0 CHECK(automatic IN (0, 1)),
    explanation TEXT NOT NULL DEFAULT '',
    freezer_batch_id INTEGER REFERENCES freezer_batches(id) ON DELETE RESTRICT,
    freezer_portions INTEGER CHECK(freezer_portions > 0),
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    CHECK(date(date, '+0 days') IS NOT NULL AND date(date, '+0 days') = date),
    CHECK(
        (status = 'skipped' AND freezer_batch_id IS NULL AND freezer_portions IS NULL AND portions_prepared IS NULL)
        OR
        (status IN ('planned', 'completed') AND recipe_id IS NOT NULL AND servings IS NOT NULL AND (
            (freezer_batch_id IS NULL AND freezer_portions IS NULL AND portions_prepared IS NOT NULL)
            OR
            (freezer_batch_id IS NOT NULL AND freezer_portions IS NOT NULL AND portions_prepared IS NULL AND servings = freezer_portions)
        ))
    ),
    CHECK(recipe_id IS NOT NULL OR (status = 'skipped' AND servings IS NULL)),
    UNIQUE(date, meal_slot)
);
INSERT INTO meal_plan_entries_new (
    id, date, meal_slot, recipe_id, servings, portions_prepared, status, locked,
    notes, automatic, explanation, freezer_batch_id, freezer_portions,
    created_at, updated_at
)
SELECT
    id, date, meal_slot, recipe_id, servings,
    CASE WHEN status = 'skipped' OR freezer_batch_id IS NOT NULL THEN NULL ELSE servings END,
    status, locked, notes, automatic, explanation, freezer_batch_id,
    freezer_portions, created_at, updated_at
FROM meal_plan_entries;
DROP TABLE meal_plan_entries;
ALTER TABLE meal_plan_entries_new RENAME TO meal_plan_entries;
CREATE INDEX meal_plan_entries_recipe ON meal_plan_entries(recipe_id);
CREATE INDEX meal_plan_entries_freezer_batch ON meal_plan_entries(freezer_batch_id);
