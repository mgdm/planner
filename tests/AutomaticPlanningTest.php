<?php

declare(strict_types=1);

namespace Tests;

use App\Planning\MealScorer;
use App\Planning\ExplanationFormatter;
use App\Planning\ScheduleOptimizer;
use App\Repository\FreezerBatchRepository;
use App\Repository\PlannerSettingsRepository;
use App\Repository\PurchaseOptionRepository;
use App\Service\FreezerInventoryService;
use App\Service\AutomaticPlanningService;
use App\Service\ValidationException;
use App\Service\PlannerSettingsService;
use App\Support\UnitNormalizer;

final class AutomaticPlanningTest extends PlanningTestCase
{
    private function automatic(): AutomaticPlanningService
    {
        $batches = new FreezerBatchRepository($this->pdo);
        $freezer = new FreezerInventoryService($this->pdo, $batches, $this->recipes, $this->calendar);
        return new AutomaticPlanningService($this->pdo, $this->entries, $this->events, $this->recipes, $batches, $freezer, $this->calendar, new ScheduleOptimizer(new MealScorer(), new ExplanationFormatter(), new UnitNormalizer()), new PlannerSettingsService(new PlannerSettingsRepository($this->pdo)), new PurchaseOptionRepository($this->pdo));
    }

    public function testGenerationProtectsPastManualSkippedLockedAndBlockedSlots(): void
    {
        $past = $this->planner->saveEntry($this->meal(['date' => '2026-09-28']));
        $manual = $this->planner->saveEntry($this->meal());
        $skipped = $this->planner->saveEntry($this->meal(['date' => '2026-10-01', 'status' => 'skipped', 'recipe_id' => null]));
        $locked = $this->planner->saveEntry($this->meal(['date' => '2026-10-02', 'locked' => 1]));
        $this->planner->saveEvent($this->eventInput(['date' => '2026-10-03']));
        $before = array_map($this->entries->find(...), [$past, $manual, $skipped, $locked]);
        self::assertSame(1, $this->automatic()->generate(['week' => '2026-09-30', 'replace' => 1])['generated']);
        self::assertSame($before, array_map($this->entries->find(...), [$past, $manual, $skipped, $locked]));
        self::assertNull($this->entries->at('2026-09-29', 'dinner'));
        self::assertNull($this->entries->at('2026-10-03', 'dinner'));
        self::assertSame(1, $this->entries->at('2026-10-04', 'dinner')['automatic']);
        self::assertNull($this->entries->at('2026-10-04', 'lunch'));
    }

    public function testRegenerationIsDeterministicAndManualEditRemovesAutomaticOwnership(): void
    {
        $this->recipeService->save(['name' => 'Another recipe', 'servings' => 2]);
        $service = $this->automatic();
        self::assertSame(5, $service->generate(['week' => '2026-09-30'])['generated']);
        $original = $this->entries->between('2026-09-28', '2026-10-04');
        self::assertSame(0, $service->generate(['week' => '2026-09-30'])['generated']);
        self::assertSame(5, $service->generate(['week' => '2026-09-30', 'replace' => 1])['generated']);
        $regenerated = $this->entries->between('2026-09-28', '2026-10-04');
        self::assertSame(array_column($original, 'recipe_id'), array_column($regenerated, 'recipe_id'));
        self::assertSame(array_column($original, 'explanation'), array_column($regenerated, 'explanation'));
        $id = (int) $original[0]['id'];
        $this->planner->saveEntry($this->meal(['notes' => 'My choice']), $id);
        self::assertSame(0, $this->entries->find($id)['automatic']);
        self::assertSame('', $this->entries->find($id)['explanation']);
        $this->planner->setLocked((int) $original[1]['id'], true);
        self::assertSame(3, $service->generate(['week' => '2026-09-30', 'replace' => 1])['generated']);
        self::assertSame('My choice', $this->entries->find($id)['notes']);
    }

    public function testHistoryOpensWindowsAndFavoursDifferentRecipeUsingSameIngredient(): void
    {
        $herb = $this->ingredient();
        $a = $this->recipeService->save(['name' => 'Herb soup', 'servings' => 2, 'ingredients' => [['ingredient_id' => $herb]]]);
        $b = $this->recipeService->save(['name' => 'Herb pasta', 'servings' => 2, 'ingredients' => [['ingredient_id' => $herb]]]);
        $this->planner->saveEntry($this->meal(['date' => '2026-09-29', 'recipe_id' => $a]));
        $this->automatic()->generate(['week' => '2026-09-30']);
        $entry = array_values(array_filter($this->entries->between('2026-09-30', '2026-10-04'), static fn (array $entry): bool => (int) $entry['recipe_id'] === $b))[0];
        self::assertStringContainsString('Reuses Coriander introduced 2026-09-29', $entry['explanation']);
    }

    public function testInvalidInputAndEmptyCatalogueWriteNothing(): void
    {
        foreach ([['week' => 'invalid'], ['meal_slot' => 'midnight'], ['replace' => 'yes'], ['preferred_tag' => []]] as $input) {
            try {
                $this->automatic()->generate($input);
                self::fail('Expected invalid input');
            } catch (ValidationException) {
                self::assertSame([], $this->entries->between('0001-01-01', '9999-12-31'));
            }
        }
        $this->recipes->delete($this->recipeId);
        $this->expectException(ValidationException::class);
        $this->automatic()->generate(['week' => '2026-09-30']);
    }

    public function testFailedGenerationRollsBackWholeWeek(): void
    {
        $this->pdo->exec("CREATE TRIGGER reject_generated BEFORE INSERT ON meal_plan_entries WHEN NEW.date = '2026-10-02' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->automatic()->generate(['week' => '2026-09-30']);
            self::fail('Expected database failure');
        } catch (\PDOException) {
            self::assertSame([], $this->entries->between('2026-09-28', '2026-10-04'));
        }
    }

    public function testPastWeekIsUntouchedAndNonBlockingEventsAllowMeals(): void
    {
        self::assertSame(0, $this->automatic()->generate(['week' => '2026-09-21'])['generated']);
        $this->planner->saveEvent($this->eventInput(['blocks_meal' => 0]));
        self::assertSame(5, $this->automatic()->generate(['week' => '2026-09-30'])['generated']);
        self::assertNotNull($this->events->at('2026-09-30', 'dinner'));
    }

    public function testGenerationUsesHouseholdSizeAndRecipeBatchYield(): void
    {
        (new PlannerSettingsService(new PlannerSettingsRepository($this->pdo)))->save(['default_people' => 3]);
        $this->automatic()->generate(['week' => '2026-09-30']);
        $entry = $this->entries->at('2026-09-30', 'dinner');
        self::assertSame(3, $entry['servings']);
        self::assertSame(4, $entry['portions_prepared']);
    }

    public function testPreviewOffersAlternativesWithoutWritingAndSelectedOptionIsApplied(): void
    {
        $this->recipeService->save(['name' => 'Soup', 'servings' => 2]);
        $this->recipeService->save(['name' => 'Pasta', 'servings' => 2]);
        $service = $this->automatic();
        $preview = $service->preview(['week' => '2026-09-30']);
        self::assertGreaterThanOrEqual(2, count($preview['options']));
        self::assertSame([], $this->entries->between('2026-09-30', '2026-10-04'));
        $expected = array_map(static fn ($meal): int => (int) $meal->recipe['id'], $preview['options'][1]->suggestions);
        $service->apply(['week' => '2026-09-30'], 1);
        self::assertSame($expected, array_map(static fn (array $entry): int => (int) $entry['recipe_id'], $this->entries->between('2026-09-30', '2026-10-04')));
        self::assertStringContainsString('Shopping:', implode("\n", $preview['options'][0]->reasons));
    }

    public function testCookingAndFreezerPreferencesInfluenceWholeSchedule(): void
    {
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'freezable' => 1], $this->recipeId);
        $batches = new FreezerBatchRepository($this->pdo);
        $freezer = new FreezerInventoryService($this->pdo, $batches, $this->recipes, $this->calendar);
        $freezer->save(['recipe_id' => $this->recipeId, 'portions_available' => 10, 'frozen_on' => '2026-09-01']);
        (new PlannerSettingsService(new PlannerSettingsRepository($this->pdo)))->save([
            'default_people' => 2, 'max_cooking_nights' => 0,
            'preferred_freezer_meals_min' => 5, 'preferred_freezer_meals_max' => 5,
        ]);
        $option = $this->automatic()->preview(['week' => '2026-09-30'])['options'][0];
        self::assertSame(0, $option->cookingNights);
        self::assertSame(5, $option->freezerMeals);
    }

    public function testBatchCookingFrequencyAndPreferredDayInfluenceSchedule(): void
    {
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'freezable' => 1], $this->recipeId);
        $this->recipeService->save(['name' => 'Toast', 'servings' => 2]);
        (new PlannerSettingsService(new PlannerSettingsRepository($this->pdo)))->save([
            'preferred_batch_cooks_min' => 5, 'preferred_batch_cooks_max' => 5,
            'preferred_batch_day' => 3,
        ]);
        $option = $this->automatic()->preview(['week' => '2026-09-30'])['options'][0];
        self::assertSame(5, $option->batchCooks);
        self::assertStringContainsString('Batch-cooking target met', implode("\n", $option->reasons));
        self::assertStringContainsString('Preferred batch-cooking day matches', implode("\n", $option->reasons));
    }

    public function testAggressivePreferencesStillPreserveManualAndLockedMeals(): void
    {
        $manual = $this->planner->saveEntry($this->meal(['notes' => 'Manual choice']));
        $locked = $this->planner->saveEntry($this->meal(['date' => '2026-10-01', 'locked' => 1, 'notes' => 'Locked choice']));
        $before = [$this->entries->find($manual), $this->entries->find($locked)];
        (new PlannerSettingsService(new PlannerSettingsRepository($this->pdo)))->save([
            'max_cooking_nights' => 0,
            'preferred_freezer_meals_min' => 5, 'preferred_freezer_meals_max' => 5,
            'preferred_batch_cooks_min' => 5, 'preferred_batch_cooks_max' => 5,
            'distinct_ingredient_weight' => 20, 'ingredient_reuse_weight' => 20, 'package_surplus_weight' => 20,
        ]);
        $this->automatic()->generate(['week' => '2026-09-30', 'replace' => 1]);
        self::assertSame($before, [$this->entries->find($manual), $this->entries->find($locked)]);
    }

    public function testConfigurableShoppingWeightsAreUsedInScheduleScore(): void
    {
        $rice = $this->ingredientService->save(['name' => 'Rice']);
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'ingredients' => [['ingredient_id' => $rice, 'quantity' => 550, 'unit' => 'g']]], $this->recipeId);
        (new PurchaseOptionRepository($this->pdo))->save(['ingredient_id' => $rice, 'quantity' => 500, 'unit' => 'g', 'label' => '500 g bag', 'preferred' => 1]);
        (new PlannerSettingsService(new PlannerSettingsRepository($this->pdo)))->save([
            'distinct_ingredient_weight' => 3,
            'ingredient_reuse_weight' => 4,
            'package_surplus_weight' => 20,
        ]);
        $reasons = implode("\n", $this->automatic()->preview(['week' => '2026-09-30'])['options'][0]->reasons);
        self::assertStringContainsString('1 distinct ingredients × 3', $reasons);
        self::assertStringContainsString('4 repeated uses × 4', $reasons);
        self::assertStringContainsString('package-surplus penalty 10', $reasons);
    }

    public function testFreezerMealIsPreferredAndCapacityIsReservedOnce(): void
    {
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'freezable' => 1], $this->recipeId);
        $batches = new FreezerBatchRepository($this->pdo);
        $freezer = new FreezerInventoryService($this->pdo, $batches, $this->recipes, $this->calendar);
        $batch = $freezer->save(['recipe_id' => $this->recipeId, 'portions_available' => 6, 'frozen_on' => '2026-09-01']);
        $this->automatic()->generate(['week' => '2026-09-30']);
        $planned = $this->entries->between('2026-09-30', '2026-10-04');
        $freezerMeals = array_values(array_filter($planned, static fn (array $entry): bool => $entry['freezer_batch_id'] !== null));
        self::assertCount(3, $freezerMeals);
        self::assertSame($batch, $freezerMeals[0]['freezer_batch_id']);
        self::assertSame(2, $freezerMeals[0]['freezer_portions']);
        self::assertSame(2, $freezerMeals[1]['freezer_portions']);
        self::assertSame(2, $freezerMeals[2]['freezer_portions']);
        self::assertSame(6, $batches->find($batch)['portions_reserved']);
        self::assertStringContainsString('Uses freezer portions', $freezerMeals[0]['explanation']);
        self::assertSame(5, $this->automatic()->generate(['week' => '2026-09-30', 'replace' => 1])['generated']);
        self::assertSame(6, $batches->find($batch)['portions_reserved']);
    }
}
