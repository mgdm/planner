<?php

declare(strict_types=1);

namespace Tests;

use App\Service\NotFoundException;
use App\Service\ValidationException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

final class PlanningTest extends PlanningTestCase
{
    public function testAssignReplaceMoveAndClearPreserveRecipeCatalogue(): void
    {
        $id = $this->planner->saveEntry($this->meal());
        self::assertSame(2, $this->entries->find($id)['servings']);
        self::assertSame(4, $this->entries->find($id)['portions_prepared']);
        self::assertSame('Lime rice', $this->entries->find($id)['recipe_name']);
        $other = $this->recipeService->save(['name' => 'Soup', 'servings' => 2]);
        $this->planner->saveEntry($this->meal(['recipe_id' => $other, 'servings' => 3, 'notes' => 'Guests']), $id);
        self::assertSame($other, $this->entries->find($id)['recipe_id']);
        self::assertSame(3, $this->entries->find($id)['servings']);
        self::assertSame(3, $this->entries->find($id)['portions_prepared']);
        $this->planner->saveEntry($this->meal(['date' => '2026-10-06', 'meal_slot' => 'lunch']), $id);
        self::assertNull($this->entries->at('2026-09-30', 'dinner'));
        self::assertSame($id, $this->entries->at('2026-10-06', 'lunch')['id']);
        self::assertSame('2026-10-06', $this->planner->deleteEntry($id));
        self::assertNull($this->entries->find($id));
        self::assertCount(2, $this->recipes->all());
    }

    public function testWeekContainsAllDaysSlotsAndOnlyItsEntriesAndEvents(): void
    {
        $this->planner->saveEntry($this->meal());
        $this->planner->saveEntry($this->meal(['date' => '2026-10-05']));
        $this->planner->saveEvent($this->eventInput(['meal_slot' => 'lunch']));
        $week = $this->planner->week('2026-10-02');
        self::assertSame('2026-09-28', $week['start']);
        self::assertSame('2026-10-04', $week['end']);
        self::assertCount(7, $week['days']);
        self::assertCount(3, $week['days'][2]['slots']);
        self::assertSame('Lime rice', $week['days'][2]['slots'][2]['entry']['recipe_name']);
        self::assertSame('Eating out', $week['days'][2]['slots'][1]['event']['description']);
        self::assertNull($week['days'][0]['slots'][0]['entry']);
        self::assertCount(1, $this->entries->between($week['start'], $week['end']));
    }

    public function testSkippedSlotsCanBeEmptyOrRetainRecipeAndBeRestored(): void
    {
        $id = $this->planner->saveEntry($this->meal(['recipe_id' => '', 'status' => 'skipped']));
        self::assertNull($this->entries->find($id)['recipe_id']);
        self::assertNull($this->entries->find($id)['servings']);
        $this->planner->saveEntry($this->meal(), $id);
        self::assertSame('planned', $this->entries->find($id)['status']);
        $this->planner->saveEntry($this->meal(['status' => 'skipped']), $id);
        self::assertSame($this->recipeId, $this->entries->find($id)['recipe_id']);
        self::assertSame('skipped', $this->entries->find($id)['status']);
    }

    public function testLockRequiresExplicitUnlockForAllChanges(): void
    {
        $id = $this->planner->saveEntry($this->meal(['locked' => 1]));
        foreach ([
            fn () => $this->planner->saveEntry($this->meal(['notes' => 'Changed', 'locked' => 0]), $id),
            fn () => $this->planner->saveEntry($this->meal(['date' => '2026-10-01']), $id),
            fn () => $this->planner->deleteEntry($id),
            fn () => $this->planner->saveEvent($this->eventInput(['replace_meal' => 1])),
        ] as $operation) {
            try {
                $operation();
                self::fail('Expected locked meal rejection.');
            } catch (ValidationException $error) {
                self::assertStringContainsString('locked', $error->getMessage());
                self::assertSame('2026-09-30', $this->entries->find($id)['date']);
                self::assertSame('After work', $this->entries->find($id)['notes']);
            }
        }
        $this->planner->setLocked($id, '0');
        $this->planner->saveEntry($this->meal(['notes' => 'Changed']), $id);
        self::assertSame('Changed', $this->entries->find($id)['notes']);
        $this->planner->setLocked($id, '1');
        self::assertSame(1, $this->entries->find($id)['locked']);
    }

    public function testConflictingAssignmentsAndMovesDoNotOverwriteEitherMeal(): void
    {
        $id = $this->planner->saveEntry($this->meal());
        $other = $this->planner->saveEntry($this->meal(['date' => '2026-10-01', 'notes' => 'Keep destination']));
        foreach ([null, $id] as $updateId) {
            try {
                $this->planner->saveEntry($this->meal(['date' => '2026-10-01']), $updateId);
                self::fail('Expected conflict.');
            } catch (ValidationException) {
                self::assertSame('2026-09-30', $this->entries->find($id)['date']);
                self::assertSame('Keep destination', $this->entries->find($other)['notes']);
            }
        }
    }

    public function testNonblockingEventCoexistsAndBlockingRequiresExplicitReplacement(): void
    {
        $mealId = $this->planner->saveEntry($this->meal());
        $eventId = $this->planner->saveEvent($this->eventInput(['description' => 'Guests', 'blocks_meal' => 0]));
        self::assertNotNull($this->entries->find($mealId));
        try {
            $this->planner->saveEvent($this->eventInput(), $eventId);
            self::fail('Expected explicit replacement.');
        } catch (ValidationException) {
            self::assertSame(0, $this->events->find($eventId)['blocks_meal']);
            self::assertNotNull($this->entries->find($mealId));
        }
        $this->planner->saveEvent($this->eventInput(['replace_meal' => 1]), $eventId);
        self::assertNull($this->entries->find($mealId));
        self::assertSame(1, $this->events->find($eventId)['blocks_meal']);
        self::assertCount(1, $this->recipes->all());
        try {
            $this->planner->saveEntry($this->meal());
            self::fail('Expected blocked slot.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('blocks this slot', $error->getMessage());
        }
        $this->planner->deleteEvent($eventId);
        self::assertNotNull($this->entries->find($this->planner->saveEntry($this->meal())));
    }

    public function testEventsMoveAndDuplicateEventsAreRejected(): void
    {
        $id = $this->planner->saveEvent($this->eventInput());
        $this->planner->saveEvent($this->eventInput(['date' => '2026-10-02', 'meal_slot' => 'breakfast', 'description' => 'Brunch']), $id);
        self::assertNull($this->events->at('2026-09-30', 'dinner'));
        self::assertSame('Brunch', $this->events->find($id)['description']);
        $other = $this->planner->saveEvent($this->eventInput());
        try {
            $this->planner->saveEvent($this->eventInput(), $id);
            self::fail('Expected duplicate event conflict.');
        } catch (ValidationException) {
            self::assertSame('2026-10-02', $this->events->find($id)['date']);
            self::assertSame('Eating out', $this->events->find($other)['description']);
        }
    }

    public function testFailedEventWriteRestoresMealClearedWithinTransaction(): void
    {
        $id = $this->planner->saveEntry($this->meal());
        $this->pdo->exec("CREATE TRIGGER reject_event BEFORE INSERT ON events BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->planner->saveEvent($this->eventInput(['replace_meal' => 1]));
            self::fail('Expected write failure.');
        } catch (PDOException) {
            self::assertNotNull($this->entries->find($id));
            self::assertNull($this->events->at('2026-09-30', 'dinner'));
        }
    }

    public function testScheduledRecipeCannotBeDeletedUntilItsEntriesAreCleared(): void
    {
        $id = $this->planner->saveEntry($this->meal());
        try {
            $this->recipeService->delete($this->recipeId);
            self::fail('Expected referenced recipe rejection.');
        } catch (ValidationException) {
            self::assertNotNull($this->recipes->find($this->recipeId));
        }
        $this->planner->deleteEntry($id);
        $this->recipeService->delete($this->recipeId);
        self::assertNull($this->recipes->find($this->recipeId));
    }

    #[DataProvider('invalidMeals')]
    public function testInvalidAssignmentsDoNotPersist(array $changes): void
    {
        $this->expectException(ValidationException::class);
        $this->planner->saveEntry($this->meal($changes));
    }

    public static function invalidMeals(): iterable
    {
        foreach ([['date' => '2026-02-30'], ['date' => 'tomorrow'], ['date' => []], ['meal_slot' => 'snack'], ['meal_slot' => []], ['recipe_id' => ''], ['recipe_id' => 9999], ['servings' => 0], ['servings' => '1.5'], ['portions_prepared' => 1], ['portions_prepared' => '1.5'], ['status' => 'complete'], ['locked' => 'yes'], ['notes' => []], ['status' => 'skipped', 'recipe_id' => '', 'servings' => 2]] as $changes) {
            yield [$changes];
        }
    }

    public function testMissingRecordsAreNotFound(): void
    {
        foreach ([fn () => $this->planner->entry(999), fn () => $this->planner->event(999), fn () => $this->planner->saveEntry($this->meal(), 999), fn () => $this->planner->saveEvent($this->eventInput(), 999), fn () => $this->planner->deleteEntry(999), fn () => $this->planner->deleteEvent(999)] as $operation) {
            try {
                $operation();
                self::fail('Expected missing record.');
            } catch (NotFoundException) {
                self::assertTrue(true);
            }
        }
    }
}
