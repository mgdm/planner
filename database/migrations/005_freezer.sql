CREATE TABLE freezer_batches (
    id INTEGER PRIMARY KEY,
    recipe_id INTEGER NOT NULL REFERENCES recipes(id) ON DELETE RESTRICT,
    portions_available INTEGER NOT NULL CHECK(portions_available >= 0),
    portions_reserved INTEGER NOT NULL DEFAULT 0 CHECK(portions_reserved >= 0 AND portions_reserved <= portions_available),
    frozen_on TEXT NOT NULL CHECK(length(frozen_on) = 10 AND frozen_on GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]' AND date(frozen_on, '+0 days') IS NOT NULL AND date(frozen_on, '+0 days') = frozen_on),
    notes TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);
CREATE INDEX freezer_batches_recipe ON freezer_batches(recipe_id);

CREATE TABLE meal_plan_entries_new (
    id INTEGER PRIMARY KEY,
    date TEXT NOT NULL CHECK(length(date) = 10 AND date GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'),
    meal_slot TEXT NOT NULL CHECK(meal_slot IN ('breakfast', 'lunch', 'dinner')),
    recipe_id INTEGER REFERENCES recipes(id) ON DELETE RESTRICT,
    servings INTEGER CHECK(servings > 0),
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
    CHECK((recipe_id IS NOT NULL AND servings IS NOT NULL) OR (status = 'skipped' AND recipe_id IS NULL AND servings IS NULL)),
    CHECK((freezer_batch_id IS NULL AND freezer_portions IS NULL) OR (freezer_batch_id IS NOT NULL AND freezer_portions IS NOT NULL AND recipe_id IS NOT NULL AND servings = freezer_portions)),
    UNIQUE(date, meal_slot)
);
INSERT INTO meal_plan_entries_new (id, date, meal_slot, recipe_id, servings, status, locked, notes, automatic, explanation, created_at, updated_at)
SELECT id, date, meal_slot, recipe_id, servings, status, locked, notes, automatic, explanation, created_at, updated_at FROM meal_plan_entries;
DROP TABLE meal_plan_entries;
ALTER TABLE meal_plan_entries_new RENAME TO meal_plan_entries;
CREATE INDEX meal_plan_entries_recipe ON meal_plan_entries(recipe_id);
CREATE INDEX meal_plan_entries_freezer_batch ON meal_plan_entries(freezer_batch_id);
