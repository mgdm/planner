<?php

declare(strict_types=1);

namespace Tests;

use App\Repository\PurchaseOptionRepository;
use App\Repository\ShoppingListRepository;
use App\Service\PurchaseOptionService;
use App\Service\SavedShoppingListService;
use App\Service\ShoppingListService;
use App\Support\UnitNormalizer;

final class SavedShoppingListTest extends PlanningTestCase
{
    private SavedShoppingListService $saved;

    protected function setUp(): void
    {
        parent::setUp();
        $units = new UnitNormalizer();
        $purchases = new PurchaseOptionService($this->pdo, new PurchaseOptionRepository($this->pdo), $this->ingredients, $units);
        $this->saved = new SavedShoppingListService($this->pdo, new ShoppingListRepository($this->pdo), new ShoppingListService($this->entries, $this->calendar, $units), $this->ingredients, $units, $purchases);
    }

    public function testSnapshotsStayStableAndRefreshPreservesStateNotesAndManualItems(): void
    {
        $rice = $this->ingredientService->save(['name' => 'Rice', 'category' => 'Pantry']);
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'ingredients' => [['ingredient_id' => $rice, 'quantity' => 300, 'unit' => 'g']]], $this->recipeId);
        $entry = $this->planner->saveEntry($this->meal(['portions_prepared' => 4]));
        $id = $this->saved->create(['start' => '2026-09-30', 'end' => '2026-10-01', 'title' => 'Weekend shop']);
        $list = $this->saved->get($id);
        self::assertSame('Weekend shop', $list['title']);
        self::assertSame('300', $list['items'][0]['display_quantity']);
        $itemId = (int) $list['items'][0]['id'];
        $this->saved->setState($id, $itemId, 'bought');
        $this->saved->updateItem($id, $itemId, [
            'ingredient_id' => $rice, 'name' => 'Rice', 'category' => 'Pantry',
            'quantity' => 300, 'unit' => 'g', 'state' => 'bought', 'notes' => 'Cupboard shelf',
        ]);
        $this->saved->addManual($id, ['name' => 'Kitchen roll', 'category' => 'Household', 'quantity' => 1, 'unit' => 'item']);

        $this->planner->saveEntry($this->meal(['servings' => 2, 'portions_prepared' => 8]), $entry);
        self::assertSame('300', $this->saved->get($id)['items'][1]['display_quantity']);
        $preview = $this->saved->refreshPreview($id);
        self::assertCount(1, $preview['refresh']['changed']);
        $this->saved->refresh($id);
        $items = $this->saved->get($id)['items'];
        $generated = array_values(array_filter($items, static fn (array $item): bool => !$item['manual']))[0];
        $manual = array_values(array_filter($items, static fn (array $item): bool => (bool) $item['manual']))[0];
        self::assertSame('600', $generated['display_quantity']);
        self::assertSame('bought', $generated['state']);
        self::assertSame('Cupboard shelf', $generated['notes']);
        self::assertSame('Kitchen roll', $manual['name']);

        $this->planner->deleteEntry($entry);
        $snapshot = $this->saved->get($id);
        $generated = array_values(array_filter($snapshot['items'], static fn (array $item): bool => !$item['manual']))[0];
        self::assertNull($generated['sources'][0]['meal_plan_entry_id']);
        self::assertSame('Lime rice', $generated['sources'][0]['recipe_name']);
    }
}
