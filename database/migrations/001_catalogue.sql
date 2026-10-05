CREATE TABLE recipes (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL CHECK(length(trim(name)) > 0),
    servings INTEGER NOT NULL CHECK(servings > 0),
    prep_time_minutes INTEGER CHECK(prep_time_minutes >= 0),
    cook_time_minutes INTEGER CHECK(cook_time_minutes >= 0),
    instructions TEXT NOT NULL DEFAULT '',
    source_url TEXT,
    freezable INTEGER NOT NULL DEFAULT 0 CHECK(freezable IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);
CREATE TABLE ingredients (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL COLLATE NOCASE UNIQUE CHECK(length(trim(name)) > 0),
    category TEXT,
    perishability TEXT NOT NULL DEFAULT 'none' CHECK(perishability IN ('none', 'low', 'medium', 'high')),
    use_within_days INTEGER CHECK(use_within_days > 0),
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);
CREATE TABLE ingredient_aliases (
    id INTEGER PRIMARY KEY,
    ingredient_id INTEGER NOT NULL REFERENCES ingredients(id) ON DELETE CASCADE,
    alias TEXT NOT NULL COLLATE NOCASE UNIQUE CHECK(length(trim(alias)) > 0)
);
CREATE INDEX ingredient_aliases_ingredient ON ingredient_aliases(ingredient_id);
CREATE TABLE recipe_ingredients (
    id INTEGER PRIMARY KEY,
    recipe_id INTEGER NOT NULL REFERENCES recipes(id) ON DELETE CASCADE,
    ingredient_id INTEGER NOT NULL REFERENCES ingredients(id) ON DELETE RESTRICT,
    position INTEGER NOT NULL CHECK(position >= 0),
    quantity REAL CHECK(quantity > 0),
    unit TEXT,
    preparation TEXT,
    optional INTEGER NOT NULL DEFAULT 0 CHECK(optional IN (0, 1)),
    original_text TEXT NOT NULL DEFAULT '',
    UNIQUE(recipe_id, position)
);
CREATE INDEX recipe_ingredients_ingredient ON recipe_ingredients(ingredient_id);
CREATE TABLE recipe_tags (
    recipe_id INTEGER NOT NULL REFERENCES recipes(id) ON DELETE CASCADE,
    tag TEXT NOT NULL COLLATE NOCASE CHECK(length(trim(tag)) > 0),
    PRIMARY KEY(recipe_id, tag)
);
CREATE INDEX recipe_tags_tag ON recipe_tags(tag);
