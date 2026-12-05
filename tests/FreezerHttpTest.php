<?php

declare(strict_types=1);

namespace Tests;

use App\Bootstrap;
use App\Repository\FreezerBatchRepository;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class FreezerHttpTest extends PlanningTestCase
{
    private App $app;
    private FreezerBatchRepository $batches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'freezable' => 1], $this->recipeId);
        $this->batches = new FreezerBatchRepository($this->pdo);
        $this->app = Bootstrap::create($this->pdo, 'freezer-csrf');
    }

    private function request(string $method, string $path, array $data = []): ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($data));
    }

    public function testBatchReservationAndCompletionWorkflow(): void
    {
        self::assertSame(403, $this->request('POST', '/freezer/batches', [])->getStatusCode());
        $response = $this->request('POST', '/freezer/batches', ['_csrf' => 'freezer-csrf', 'recipe_id' => $this->recipeId, 'portions_available' => 6, 'frozen_on' => '2026-09-20', 'notes' => 'Chilli night']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/freezer', $response->getHeaderLine('Location'));
        $batch = $this->batches->all()[0];
        $html = (string) $this->request('GET', '/freezer')->getBody();
        self::assertStringContainsString('Chilli night', $html);
        self::assertStringContainsString('Add freezer batch', $html);

        $meal = $this->request('POST', '/planner/entries', ['_csrf' => 'freezer-csrf', 'date' => '2026-09-30', 'meal_slot' => 'dinner', 'status' => 'planned', 'freezer_batch_id' => $batch['id'], 'freezer_portions' => 2]);
        self::assertSame(303, $meal->getStatusCode());
        $entry = $this->entries->at('2026-09-30', 'dinner');
        self::assertSame(2, $this->batches->find((int) $batch['id'])['portions_reserved']);
        self::assertStringContainsString('Use a meal from the freezer instead', (string) $this->request('GET', '/planner/entries/' . $entry['id'] . '/edit')->getBody());

        self::assertSame(303, $this->request('POST', '/planner/entries/' . $entry['id'] . '/complete', ['_csrf' => 'freezer-csrf'])->getStatusCode());
        self::assertSame(4, $this->batches->find((int) $batch['id'])['portions_available']);
        self::assertSame(0, $this->batches->find((int) $batch['id'])['portions_reserved']);
        $week = (string) $this->request('GET', '/planner?week=2026-09-30')->getBody();
        self::assertStringContainsString('Completed', $week);
        self::assertStringContainsString('From freezer', $week);
        $view = (string) $this->request('GET', '/planner/entries/' . $entry['id'] . '/edit')->getBody();
        self::assertStringContainsString('<h1>Completed meal</h1>', $view);
        self::assertStringContainsString('2 served · 2 from freezer', $view);
        self::assertStringNotContainsString('Unlock meal', $view);
        self::assertStringNotContainsString('Mark meal completed', $view);
    }

    public function testCompletingCookedMealCanCreateBatch(): void
    {
        $entry = $this->planner->saveEntry($this->meal(['portions_prepared' => 5]));
        $week = (string) $this->request('GET', '/planner?week=2026-09-30')->getBody();
        self::assertStringContainsString('/planner/entries/' . $entry . '/edit#complete-meal', $week);
        $response = $this->request('POST', '/planner/entries/' . $entry . '/complete', ['_csrf' => 'freezer-csrf', 'freeze_portions' => 3, 'frozen_on' => '2026-09-30']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame(3, $this->batches->all()[0]['portions_available']);
        self::assertSame('completed', $this->entries->find($entry)['status']);
    }
}
