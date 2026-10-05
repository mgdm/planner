<?php

declare(strict_types=1);

namespace Tests;

use App\Repository\FreezerBatchRepository;
use App\Service\FreezerInventoryService;
use App\Service\ShoppingListService;
use App\Service\ValidationException;
use App\Support\UnitNormalizer;

final class ShoppingListTest extends PlanningTestCase
{
    private ShoppingListService $shopping;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shopping = new ShoppingListService($this->entries, $this->calendar, new UnitNormalizer());
    }

    public function testListScalesPreparedPortionsAggregatesUnitsAndShowsSources(): void
    {
        $tomato = $this->ingredientService->save(['name' => 'Tomatoes', 'category' => 'Vegetables']);
        $oil = $this->ingredientService->save(['name' => 'Olive oil', 'category' => 'Pantry']);
        $salt = $this->ingredientService->save(['name' => 'Salt', 'category' => 'Pantry']);
        $basil = $this->ingredientService->save(['name' => 'Basil', 'category' => 'Herbs']);
        $first = $this->recipeService->save(['name' => 'Tomato bake', 'servings' => 4, 'freezable' => 1, 'ingredients' => [
            ['ingredient_id' => $tomato, 'quantity' => 500, 'unit' => 'g'],
            ['ingredient_id' => $oil, 'quantity' => 1, 'unit' => 'l'],
            ['ingredient_id' => $salt],
            ['ingredient_id' => $basil, 'quantity' => 1, 'unit' => 'bunch', 'optional' => 1],
        ]]);
        $second = $this->recipeService->save(['name' => 'Tomato pasta', 'servings' => 2, 'ingredients' => [
            ['ingredient_id' => $tomato, 'quantity' => 0.25, 'unit' => 'kg'],
            ['ingredient_id' => $tomato, 'quantity' => 1, 'unit' => 'tin'],
        ]]);

        $this->planner->saveEntry($this->meal(['recipe_id' => $first, 'servings' => 2, 'portions_prepared' => 4]));
        $this->planner->saveEntry($this->meal(['date' => '2026-10-01', 'recipe_id' => $second, 'servings' => 2, 'portions_prepared' => 2]));
        $batchService = new FreezerInventoryService($this->pdo, new FreezerBatchRepository($this->pdo), $this->recipes, $this->calendar);
        $batch = $batchService->save(['recipe_id' => $first, 'portions_available' => 2, 'frozen_on' => '2026-09-20']);
        $this->planner->saveEntry($this->meal(['date' => '2026-10-02', 'recipe_id' => '', 'freezer_batch_id' => $batch, 'freezer_portions' => 2]));
        $this->planner->saveEntry($this->meal(['date' => '2026-10-03', 'recipe_id' => $second, 'status' => 'skipped']));
        $completed = $this->planner->saveEntry($this->meal(['date' => '2026-10-04', 'meal_slot' => 'lunch', 'recipe_id' => $second]));
        $this->planner->completeEntry($completed);

        $list = $this->shopping->generate(['start' => '2026-09-30', 'end' => '2026-10-04']);
        $items = array_merge(...array_values($list['groups']));
        $byNameAndUnit = [];
        foreach ($items as $item) {
            $byNameAndUnit[$item['name'] . ':' . ($item['unit'] ?? 'none') . ':' . ($item['quantity'] === null ? 'unknown' : 'known')] = $item;
        }
        self::assertSame('750', $byNameAndUnit['Tomatoes:g:known']['display_quantity']);
        self::assertCount(2, $byNameAndUnit['Tomatoes:g:known']['sources']);
        self::assertSame('1', $byNameAndUnit['Tomatoes:tin:known']['display_quantity']);
        self::assertSame('1000', $byNameAndUnit['Olive oil:ml:known']['display_quantity']);
        self::assertNull($byNameAndUnit['Salt:none:unknown']['display_quantity']);
        self::assertArrayNotHasKey('Basil:bunch:known', $byNameAndUnit);

        $withOptional = $this->shopping->generate(['start' => '2026-09-30', 'end' => '2026-10-04', 'include_optional' => 1]);
        self::assertSame(5, $withOptional['item_count']);
    }

    public function testInvalidRangesAreRejected(): void
    {
        foreach ([['start' => 'bad', 'end' => '2026-10-01'], ['start' => '2026-10-02', 'end' => '2026-10-01'], ['start' => '2026-01-01', 'end' => '2027-12-31']] as $range) {
            try {
                $this->shopping->generate($range);
                self::fail('Expected invalid shopping-list range.');
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
    }
}
