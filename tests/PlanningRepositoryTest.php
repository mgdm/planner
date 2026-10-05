<?php

declare(strict_types=1);

namespace Tests;

use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

final class PlanningRepositoryTest extends PlanningTestCase
{
    public function testDatabaseEnforcesOneMealAndOneEventPerSlot(): void
    {
        $id = $this->planner->saveEntry($this->meal());
        $entry = $this->entries->find($id);
        try {
            $this->entries->save($entry);
            self::fail('Expected duplicate slot rejection.');
        } catch (PDOException) {
            self::assertCount(1, $this->entries->between('2026-09-30', '2026-09-30'));
        }
        $eventId = $this->planner->saveEvent($this->eventInput(['blocks_meal' => 0]));
        $this->expectException(PDOException::class);
        $this->events->save($this->events->find($eventId));
    }

    #[DataProvider('invalidRows')]
    public function testDatabaseRejectsInvalidCalendarRows(array $changes): void
    {
        $row = $this->meal(['servings' => 2, 'portions_prepared' => 2, 'locked' => 0]);
        $this->expectException(PDOException::class);
        $this->entries->save(array_replace($row, $changes));
    }

    public static function invalidRows(): iterable
    {
        foreach ([['date' => '2026-02-30'], ['date' => 'nonsense'], ['meal_slot' => 'snack'], ['recipe_id' => 9999], ['recipe_id' => null], ['servings' => null], ['servings' => 0], ['portions_prepared' => null], ['portions_prepared' => 0], ['locked' => 2], ['status' => 'invalid']] as $changes) {
            yield [$changes];
        }
    }
}
