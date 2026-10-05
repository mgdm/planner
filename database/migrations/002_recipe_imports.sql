-- A review can be committed only once, even on double submission or a network retry.
-- Keep the receipt after recipe deletion so replay cannot recreate deleted recipes.
CREATE TABLE recipe_imports (
    review_id TEXT PRIMARY KEY,
    recipe_id INTEGER REFERENCES recipes(id) ON DELETE SET NULL,
    imported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
