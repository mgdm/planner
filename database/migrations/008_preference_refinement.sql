ALTER TABLE planner_settings ADD COLUMN preferred_batch_cooks_min INTEGER NOT NULL DEFAULT 0 CHECK(preferred_batch_cooks_min BETWEEN 0 AND 21);
ALTER TABLE planner_settings ADD COLUMN preferred_batch_cooks_max INTEGER NOT NULL DEFAULT 21 CHECK(preferred_batch_cooks_max BETWEEN 0 AND 21);
ALTER TABLE planner_settings ADD COLUMN distinct_ingredient_weight INTEGER NOT NULL DEFAULT 1 CHECK(distinct_ingredient_weight BETWEEN 0 AND 20);
ALTER TABLE planner_settings ADD COLUMN ingredient_reuse_weight INTEGER NOT NULL DEFAULT 2 CHECK(ingredient_reuse_weight BETWEEN 0 AND 20);
ALTER TABLE planner_settings ADD COLUMN package_surplus_weight INTEGER NOT NULL DEFAULT 5 CHECK(package_surplus_weight BETWEEN 0 AND 20);
