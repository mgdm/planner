<?php

declare(strict_types=1);

namespace Tests;

use App\Repository\PurchaseOptionRepository;
use App\Service\PurchaseOptionService;
use App\Support\UnitNormalizer;

final class PurchaseOptionTest extends DatabaseTestCase
{
    public function testPreferredCompatiblePackagesProduceAdvisoryCountsAndSurplus(): void
    {
        $ingredient = $this->ingredientService->save(['name' => 'Chicken']);
        $service = new PurchaseOptionService($this->pdo, new PurchaseOptionRepository($this->pdo), $this->ingredients, new UnitNormalizer());
        $service->save($ingredient, ['quantity' => 500, 'unit' => 'g', 'label' => '500 g pack', 'preferred' => 1]);
        $service->save($ingredient, ['quantity' => 1, 'unit' => 'kg', 'label' => '1 kg pack']);
        $service->save($ingredient, ['quantity' => 2, 'unit' => 'item', 'label' => 'Pair']);

        $suggestions = $service->suggestions(['ingredient_id' => $ingredient, 'quantity' => 1200.0, 'unit' => 'g']);
        self::assertCount(2, $suggestions);
        self::assertSame('500 g pack', $suggestions[0]['label']);
        self::assertSame(3, $suggestions[0]['packs']);
        self::assertSame('300', $suggestions[0]['surplus']);
        self::assertSame('g', $suggestions[0]['surplus_unit']);
        self::assertSame(2, $suggestions[1]['packs']);
        self::assertSame('800', $suggestions[1]['surplus']);
    }
}
