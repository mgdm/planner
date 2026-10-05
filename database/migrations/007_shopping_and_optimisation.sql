CREATE TABLE shopping_lists (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL CHECK(length(trim(title)) > 0),
    starts_on TEXT NOT NULL CHECK(length(starts_on) = 10 AND date(starts_on, '+0 days') = starts_on),
    ends_on TEXT NOT NULL CHECK(length(ends_on) = 10 AND date(ends_on, '+0 days') = ends_on),
    include_optional INTEGER NOT NULL DEFAULT 0 CHECK(include_optional IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    CHECK(ends_on >= starts_on)
);

CREATE TABLE shopping_list_items (
    id INTEGER PRIMARY KEY,
    shopping_list_id INTEGER NOT NULL REFERENCES shopping_lists(id) ON DELETE CASCADE,
    ingredient_id INTEGER REFERENCES ingredients(id) ON DELETE SET NULL,
    aggregation_key TEXT,
    name TEXT NOT NULL CHECK(length(trim(name)) > 0),
    category TEXT NOT NULL DEFAULT 'Other',
    quantity REAL CHECK(quantity > 0),
    unit TEXT,
    state TEXT NOT NULL DEFAULT 'needed' CHECK(state IN ('needed', 'already_have', 'bought')),
    manual INTEGER NOT NULL DEFAULT 0 CHECK(manual IN (0, 1)),
    position INTEGER NOT NULL DEFAULT 0 CHECK(position >= 0),
    notes TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    UNIQUE(shopping_list_id, aggregation_key)
);
CREATE INDEX shopping_list_items_list ON shopping_list_items(shopping_list_id, position, id);
CREATE INDEX shopping_list_items_ingredient ON shopping_list_items(ingredient_id);

CREATE TABLE shopping_list_item_sources (
    id INTEGER PRIMARY KEY,
    shopping_list_item_id INTEGER NOT NULL REFERENCES shopping_list_items(id) ON DELETE CASCADE,
    meal_plan_entry_id INTEGER REFERENCES meal_plan_entries(id) ON DELETE SET NULL,
    recipe_id INTEGER REFERENCES recipes(id) ON DELETE SET NULL,
    recipe_name TEXT NOT NULL,
    required_quantity REAL,
    required_unit TEXT,
    meal_date TEXT NOT NULL,
    meal_slot TEXT NOT NULL,
    CHECK(required_quantity IS NULL OR required_quantity > 0)
);
CREATE INDEX shopping_list_sources_item ON shopping_list_item_sources(shopping_list_item_id);

CREATE TABLE ingredient_purchase_options (
    id INTEGER PRIMARY KEY,
    ingredient_id INTEGER NOT NULL REFERENCES ingredients(id) ON DELETE CASCADE,
    quantity REAL NOT NULL CHECK(quantity > 0),
    unit TEXT NOT NULL CHECK(length(trim(unit)) > 0),
    label TEXT NOT NULL CHECK(length(trim(label)) > 0),
    preferred INTEGER NOT NULL DEFAULT 0 CHECK(preferred IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    UNIQUE(ingredient_id, quantity, unit)
);
CREATE INDEX ingredient_purchase_options_ingredient ON ingredient_purchase_options(ingredient_id, preferred DESC, id);
CREATE UNIQUE INDEX ingredient_purchase_options_one_preferred ON ingredient_purchase_options(ingredient_id) WHERE preferred = 1;

ALTER TABLE planner_settings ADD COLUMN max_cooking_nights INTEGER CHECK(max_cooking_nights BETWEEN 0 AND 7);
ALTER TABLE planner_settings ADD COLUMN preferred_freezer_meals_min INTEGER NOT NULL DEFAULT 0 CHECK(preferred_freezer_meals_min BETWEEN 0 AND 21);
ALTER TABLE planner_settings ADD COLUMN preferred_freezer_meals_max INTEGER NOT NULL DEFAULT 21 CHECK(preferred_freezer_meals_max BETWEEN 0 AND 21);
ALTER TABLE planner_settings ADD COLUMN preferred_batch_day INTEGER CHECK(preferred_batch_day BETWEEN 1 AND 7);
