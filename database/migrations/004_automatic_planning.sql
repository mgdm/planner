ALTER TABLE meal_plan_entries ADD COLUMN automatic INTEGER NOT NULL DEFAULT 0 CHECK(automatic IN (0, 1));
ALTER TABLE meal_plan_entries ADD COLUMN explanation TEXT NOT NULL DEFAULT '';
