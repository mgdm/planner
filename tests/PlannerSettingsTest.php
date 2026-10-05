<?php

declare(strict_types=1);

namespace Tests;

use App\Repository\PlannerSettingsRepository;
use App\Service\PlannerSettingsService;
use App\Service\ValidationException;

final class PlannerSettingsTest extends DatabaseTestCase
{
    public function testPreferenceRangesAndShoppingWeightsPersist(): void
    {
        $service = new PlannerSettingsService(new PlannerSettingsRepository($this->pdo));
        $service->save([
            'default_people' => 3, 'max_cooking_nights' => 4,
            'preferred_freezer_meals_min' => 1, 'preferred_freezer_meals_max' => 2,
            'preferred_batch_cooks_min' => 1, 'preferred_batch_cooks_max' => 3,
            'preferred_batch_day' => 7,
            'distinct_ingredient_weight' => 3, 'ingredient_reuse_weight' => 4,
            'package_surplus_weight' => 9,
        ]);
        $settings = $service->get();
        self::assertSame(3, $settings['default_people']);
        self::assertSame(1, $settings['preferred_batch_cooks_min']);
        self::assertSame(3, $settings['preferred_batch_cooks_max']);
        self::assertSame(9, $settings['package_surplus_weight']);
    }

    public function testInvalidRangesAndWeightsAreRejectedWithoutChangingSettings(): void
    {
        $service = new PlannerSettingsService(new PlannerSettingsRepository($this->pdo));
        $before = $service->get();
        foreach ([
            ['preferred_batch_cooks_min' => 3, 'preferred_batch_cooks_max' => 2],
            ['preferred_batch_cooks_min' => 22],
            ['package_surplus_weight' => 21],
            ['ingredient_reuse_weight' => -1],
        ] as $input) {
            try {
                $service->save($input);
                self::fail('Expected invalid planner preference.');
            } catch (ValidationException) {
                self::assertSame($before, $service->get());
            }
        }
    }
}
