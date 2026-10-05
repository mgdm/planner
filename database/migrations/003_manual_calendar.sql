CREATE TABLE meal_plan_entries (
    id INTEGER PRIMARY KEY,
    date TEXT NOT NULL CHECK(length(date) = 10 AND date GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]' AND date(date, '+0 days') IS NOT NULL AND date(date, '+0 days') = date),
    meal_slot TEXT NOT NULL CHECK(meal_slot IN ('breakfast', 'lunch', 'dinner')),
    recipe_id INTEGER REFERENCES recipes(id) ON DELETE RESTRICT,
    servings INTEGER CHECK(servings > 0),
    status TEXT NOT NULL DEFAULT 'planned' CHECK(status IN ('planned', 'skipped')),
    locked INTEGER NOT NULL DEFAULT 0 CHECK(locked IN (0, 1)),
    notes TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    CHECK((recipe_id IS NOT NULL AND servings IS NOT NULL) OR (status = 'skipped' AND recipe_id IS NULL AND servings IS NULL)),
    UNIQUE(date, meal_slot)
);
CREATE INDEX meal_plan_entries_recipe ON meal_plan_entries(recipe_id);

CREATE TABLE events (
    id INTEGER PRIMARY KEY,
    date TEXT NOT NULL CHECK(length(date) = 10 AND date GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]' AND date(date, '+0 days') IS NOT NULL AND date(date, '+0 days') = date),
    meal_slot TEXT NOT NULL CHECK(meal_slot IN ('breakfast', 'lunch', 'dinner')),
    description TEXT NOT NULL CHECK(length(trim(description)) > 0),
    blocks_meal INTEGER NOT NULL DEFAULT 1 CHECK(blocks_meal IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    UNIQUE(date, meal_slot)
);
