<?php

declare(strict_types=1);

namespace Tests;

use App\Repository\FreezerBatchRepository;
use App\Service\FreezerInventoryService;
use App\Service\ValidationException;

final class FreezerTest extends PlanningTestCase
{
    private FreezerBatchRepository $batches;
    private FreezerInventoryService $freezer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'freezable' => 1], $this->recipeId);
        $this->batches = new FreezerBatchRepository($this->pdo);
        $this->freezer = new FreezerInventoryService($this->pdo, $this->batches, $this->recipes, $this->calendar);
    }

    private function batch(int $portions = 6): int
    {
        return $this->freezer->save(['recipe_id' => $this->recipeId, 'portions_available' => $portions, 'frozen_on' => '2026-09-20', 'notes' => 'First batch']);
    }

    public function testPlanningReservesCompletionConsumesAndClearingReleases(): void
    {
        $batch = $this->batch();
        $entry = $this->planner->saveEntry($this->meal(['recipe_id' => '', 'servings' => '', 'freezer_batch_id' => $batch, 'freezer_portions' => 2]));
        self::assertSame(6, $this->batches->find($batch)['portions_available']);
        self::assertSame(2, $this->batches->find($batch)['portions_reserved']);
        self::assertSame($this->recipeId, $this->entries->find($entry)['recipe_id']);
        $this->planner->deleteEntry($entry);
        self::assertSame(0, $this->batches->find($batch)['portions_reserved']);

        $entry = $this->planner->saveEntry($this->meal(['date' => '2026-09-29', 'recipe_id' => '', 'servings' => '', 'freezer_batch_id' => $batch, 'freezer_portions' => 2]));
        $this->planner->completeEntry($entry);
        self::assertSame(4, $this->batches->find($batch)['portions_available']);
        self::assertSame(0, $this->batches->find($batch)['portions_reserved']);
        self::assertSame('completed', $this->entries->find($entry)['status']);
        self::assertSame(1, $this->entries->find($entry)['locked']);
        self::assertCount(1, $this->planner->week('2026-10-05')['history']);
        $this->expectException(ValidationException::class);
        $this->planner->deleteEntry($entry);
    }

    public function testSkippingOrBlockingAFreezerMealReleasesReservation(): void
    {
        $batch = $this->batch();
        $entry = $this->planner->saveEntry($this->meal(['freezer_batch_id' => $batch, 'freezer_portions' => 3]));
        $this->planner->saveEntry($this->meal(['status' => 'skipped', 'freezer_batch_id' => $batch, 'freezer_portions' => 3]), $entry);
        self::assertSame(0, $this->batches->find($batch)['portions_reserved']);
        self::assertNull($this->entries->find($entry)['freezer_batch_id']);
        $this->planner->deleteEntry($entry);
        $this->planner->saveEntry($this->meal(['freezer_batch_id' => $batch, 'freezer_portions' => 2]));
        $this->planner->saveEvent($this->eventInput(['replace_meal' => 1]));
        self::assertSame(0, $this->batches->find($batch)['portions_reserved']);
    }

    public function testCompletingBatchCookCanCreateStockExplicitly(): void
    {
        $entry = $this->planner->saveEntry($this->meal(['portions_prepared' => 7]));
        $this->planner->completeEntry($entry, ['freeze_portions' => 5, 'frozen_on' => '2026-09-30']);
        $batch = $this->batches->all()[0];
        self::assertSame(5, $batch['portions_available']);
        self::assertSame($this->recipeId, $batch['recipe_id']);
        self::assertStringContainsString('completing meal', $batch['notes']);
    }

    public function testInventoryValidationProtectsReservationsAndDates(): void
    {
        $batch = $this->batch();
        $this->planner->saveEntry($this->meal(['freezer_batch_id' => $batch, 'freezer_portions' => 4]));
        foreach ([
            ['recipe_id' => $this->recipeId, 'portions_available' => 3, 'frozen_on' => '2026-09-20'],
            ['recipe_id' => $this->recipeId, 'portions_available' => 6, 'frozen_on' => '2026-10-02'],
        ] as $input) {
            try {
                $this->freezer->save($input, $batch);
                self::fail('Expected validation failure');
            } catch (ValidationException) {
                self::assertSame(6, $this->batches->find($batch)['portions_available']);
            }
        }
        try {
            $this->planner->saveEntry($this->meal(['date' => '2026-10-01', 'freezer_batch_id' => $batch, 'freezer_portions' => 3]));
            self::fail('Expected insufficient portions');
        } catch (ValidationException) {
            self::assertSame(4, $this->batches->find($batch)['portions_reserved']);
        }
    }
}
