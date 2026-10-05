<?php

declare(strict_types=1);

namespace Tests;

use App\Repository\PlannerSettingsRepository;
use App\Service\PlannerSettingsService;
use App\Service\ValidationException;

final class HouseholdServingsTest extends PlanningTestCase
{
    public function testHouseholdDefaultAndPreparedPortionsAreDistinct(): void
    {
        $settings = new PlannerSettingsService(new PlannerSettingsRepository($this->pdo));
        self::assertSame(2, $settings->defaultPeople());
        $settings->save(['default_people' => 3]);

        $entry = $this->planner->saveEntry($this->meal());
        self::assertSame(3, $this->entries->find($entry)['servings']);
        self::assertSame(4, $this->entries->find($entry)['portions_prepared']);

        $entry = $this->planner->saveEntry($this->meal(['date' => '2026-10-01', 'servings' => 5]));
        self::assertSame(5, $this->entries->find($entry)['servings']);
        self::assertSame(5, $this->entries->find($entry)['portions_prepared']);
    }

    public function testPreparedPortionsCannotBeLessThanPortionsServed(): void
    {
        $this->expectException(ValidationException::class);
        $this->planner->saveEntry($this->meal(['servings' => 3, 'portions_prepared' => 2]));
    }

    public function testOnlyRecordedSurplusCanBecomeFreezerStock(): void
    {
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'freezable' => 1], $this->recipeId);
        $entry = $this->planner->saveEntry($this->meal(['servings' => 2, 'portions_prepared' => 4]));
        try {
            $this->planner->completeEntry($entry, ['freeze_portions' => 3]);
            self::fail('Expected excess frozen portions to be rejected.');
        } catch (ValidationException) {
            self::assertSame('planned', $this->entries->find($entry)['status']);
        }
        $this->planner->completeEntry($entry, ['freeze_portions' => 2, 'frozen_on' => '2026-09-30']);
        self::assertSame(2, (int) $this->pdo->query('SELECT portions_available FROM freezer_batches')->fetchColumn());
    }
}
