<?php

declare(strict_types=1);

namespace Tests;

use App\Bootstrap;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class PlannerHttpTest extends PlanningTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = Bootstrap::create($this->pdo, 'calendar-csrf');
    }

    private function request(string $method, string $path, array $data = []): ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($data));
    }

    public function testAutomaticGenerationAndEscapedExplanationsPersist(): void
    {
        // A future week keeps this HTTP test independent of today's date.
        $week = (new \DateTimeImmutable('+14 days'))->format('Y-m-d');
        self::assertSame(403, $this->request('POST', '/planner/generate', ['week' => $week])->getStatusCode());
        self::assertSame(422, $this->request('POST', '/planner/generate', ['_csrf' => 'calendar-csrf', 'week' => ['bad']])->getStatusCode());
        $this->recipeService->save(['name' => '<script>alert(1)</script>', 'servings' => 2]);
        $response = $this->request('POST', '/planner/generate', ['_csrf' => 'calendar-csrf', 'week' => $week, 'meal_slot' => 'lunch']);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Review suggested schedules', (string) $response->getBody());
        self::assertStringContainsString('Recommended schedule', (string) $response->getBody());
        self::assertSame([], $this->entries->between('0001-01-01', '9999-12-31'));
        preg_match('/name="fingerprint" value="([a-f0-9]+)"/', (string) $response->getBody(), $matches);
        self::assertSame(422, $this->request('POST', '/planner/generate/apply', ['_csrf' => 'calendar-csrf', 'week' => $week, 'meal_slot' => 'lunch', 'option' => 0, 'fingerprint' => 'stale'])->getStatusCode());
        self::assertSame([], $this->entries->between('0001-01-01', '9999-12-31'));
        $response = $this->request('POST', '/planner/generate/apply', ['_csrf' => 'calendar-csrf', 'week' => $week, 'meal_slot' => 'lunch', 'option' => 0, 'fingerprint' => $matches[1]]);
        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString('&generated=7', $response->getHeaderLine('Location'));
        $response = $this->request('GET', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Generated 7 meals', (string) $response->getBody());
        self::assertStringContainsString('Why this recipe?', (string) $response->getBody());
        self::assertStringNotContainsString('<script>alert(1)</script>', (string) $response->getBody());
        self::assertStringContainsString('Total:', (string) $response->getBody());
        self::assertStringContainsString('Recent meal history', (string) $response->getBody());
    }

    public function testHomeAndWeekNavigationAndCreationForms(): void
    {
        self::assertSame('/planner', $this->request('GET', '/')->getHeaderLine('Location'));
        $response = $this->request('GET', '/planner?week=2026-09-30');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('28 Sep 2026', $html);
        self::assertStringContainsString('/planner?week=2026-09-21', $html);
        self::assertStringContainsString('/planner?week=2026-10-05', $html);
        self::assertStringContainsString('Fill the empty dinners', $html);
        self::assertStringContainsString('name="meal_slot" value="dinner"', $html);
        self::assertSame(7, substr_count($html, '<section class="planner-day'));
        self::assertSame(21, substr_count($html, '>Choose meal</a>'));
        $form = $this->request('GET', '/planner/entries/create?date=2026-10-02&meal_slot=lunch');
        self::assertSame(200, $form->getStatusCode());
        self::assertStringContainsString('value="2026-10-02"', (string) $form->getBody());
        self::assertStringContainsString('value="lunch" selected', (string) $form->getBody());
        self::assertSame(200, $this->request('GET', '/planner/events/create?date=2026-10-02&meal_slot=dinner')->getStatusCode());
        $skip = $this->request('GET', '/planner/entries/create?date=2026-10-02&meal_slot=dinner&status=skipped');
        self::assertStringContainsString('Skip Dinner on 2026-10-02?', (string) $skip->getBody());
        self::assertSame(422, $this->request('GET', '/planner?week=2026-02-30')->getStatusCode());
        self::assertSame(422, $this->request('GET', '/planner?week[]=bad')->getStatusCode());
    }

    public function testEmptyPlannerExplainsHowToAddTheFirstRecipe(): void
    {
        $this->recipeService->delete($this->recipeId);
        self::assertSame([], $this->recipeService->search());
        $html = (string) $this->request('GET', '/planner')->getBody();

        self::assertStringContainsString('Add a recipe to start planning', $html);
        self::assertStringContainsString('href="/imports"', $html);
        self::assertStringNotContainsString('>Plan dinners</button>', $html);
    }

    public function testOnlyPastDaysInTheCurrentWeekAreCollapsed(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'));
        $current = $twig->render('planner/week.twig', ['week' => $this->planner->week()]);
        self::assertMatchesRegularExpression(
            '/<details class="planner-past-days">(?:(?!id="day-2026-09-30").)*id="day-2026-09-29".*?<\/details>\s*<section class="planner-day today"/s',
            $current,
        );
        self::assertStringContainsString('2 days', $current);
        self::assertSame(7, substr_count($current, '<section class="planner-day'));

        foreach (['2026-09-23', '2026-10-07'] as $date) {
            $html = $twig->render('planner/week.twig', ['week' => $this->planner->week($date)]);
            self::assertStringNotContainsString('Earlier this week', $html);
            self::assertSame(7, substr_count($html, '<section class="planner-day'));
        }
    }

    public function testAssignLockUnlockMoveSkipAndClearThroughHttp(): void
    {
        $body = $this->meal(['_csrf' => 'calendar-csrf', 'servings' => '2', 'notes' => '<script>notes</script>']);
        $response = $this->request('POST', '/planner/entries', $body);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/planner?week=2026-09-28', $response->getHeaderLine('Location'));
        $id = $this->entries->at('2026-09-30', 'dinner')['id'];
        $week = (string) $this->request('GET', '/planner?week=2026-09-30')->getBody();
        self::assertStringContainsString('Lime rice', $week);
        self::assertStringContainsString('&lt;script&gt;notes&lt;/script&gt;', $week);
        self::assertStringNotContainsString('<script>', $week);
        self::assertSame(303, $this->request('POST', "/planner/entries/$id/lock", ['_csrf' => 'calendar-csrf', 'locked' => '1'])->getStatusCode());
        self::assertSame(422, $this->request('POST', "/planner/entries/$id", $body)->getStatusCode());
        self::assertSame(422, $this->request('POST', "/planner/entries/$id/delete", ['_csrf' => 'calendar-csrf'])->getStatusCode());
        $locked = $this->request('GET', "/planner/entries/$id/edit");
        self::assertStringContainsString('Unlock this entry', (string) $locked->getBody());
        self::assertStringNotContainsString('name="recipe_id"', (string) $locked->getBody());
        self::assertSame(422, $this->request('POST', "/planner/entries/$id/lock", ['_csrf' => 'calendar-csrf'])->getStatusCode());
        self::assertSame(1, $this->entries->find($id)['locked']);
        $this->request('POST', "/planner/entries/$id/lock", ['_csrf' => 'calendar-csrf', 'locked' => '0']);
        $body['date'] = '2026-10-06';
        $body['status'] = 'skipped';
        $moved = $this->request('POST', "/planner/entries/$id", $body);
        self::assertSame('/planner?week=2026-10-05', $moved->getHeaderLine('Location'));
        self::assertSame('skipped', $this->entries->find($id)['status']);
        self::assertSame(303, $this->request('POST', "/planner/entries/$id/delete", ['_csrf' => 'calendar-csrf'])->getStatusCode());
        self::assertNull($this->entries->find($id));
    }

    public function testEventWorkflowAndReferencedRecipeDeletionError(): void
    {
        $mealId = $this->planner->saveEntry($this->meal());
        $response = $this->request('POST', '/recipes/' . $this->recipeId . '/delete', ['_csrf' => 'calendar-csrf']);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('referenced by the calendar', (string) $response->getBody());
        $body = $this->eventInput(['_csrf' => 'calendar-csrf']);
        self::assertSame(422, $this->request('POST', '/planner/events', $body)->getStatusCode());
        $body['replace_meal'] = '1';
        self::assertSame(303, $this->request('POST', '/planner/events', $body)->getStatusCode());
        self::assertNull($this->entries->find($mealId));
        $event = $this->events->at('2026-09-30', 'dinner');
        $id = $event['id'];
        self::assertSame(200, $this->request('GET', "/planner/events/$id/edit")->getStatusCode());
        $html = (string) $this->request('GET', '/planner?week=2026-09-30')->getBody();
        self::assertStringContainsString('Eating out', $html);
        self::assertSame(20, substr_count($html, '>Choose meal</a>'));
        self::assertSame(422, $this->request('POST', '/planner/entries', $this->meal(['_csrf' => 'calendar-csrf']))->getStatusCode());
        $body['date'] = '2026-10-07';
        self::assertSame('/planner?week=2026-10-05', $this->request('POST', "/planner/events/$id", $body)->getHeaderLine('Location'));
        self::assertSame(303, $this->request('POST', "/planner/events/$id/delete", ['_csrf' => 'calendar-csrf'])->getStatusCode());
        self::assertNull($this->events->find($id));
    }

    public function testCsrfAndUnknownRecordsAndMalformedForms(): void
    {
        foreach (['/planner/entries', '/planner/events', '/planner/entries/1/lock', '/planner/entries/1/delete', '/planner/events/1/delete', '/planner/events/1'] as $path) {
            self::assertSame(403, $this->request('POST', $path)->getStatusCode());
        }
        foreach (['/planner/entries/999/edit', '/planner/events/999/edit'] as $path) {
            self::assertSame(404, $this->request('GET', $path)->getStatusCode());
        }
        foreach ([['date' => ['bad']], ['meal_slot' => ['bad']], ['servings' => '0'], ['notes' => ['bad']]] as $changes) {
            $response = $this->request('POST', '/planner/entries', $this->meal($changes + ['_csrf' => 'calendar-csrf']));
            self::assertSame(422, $response->getStatusCode());
        }
        self::assertSame(422, $this->request('POST', '/planner/events', $this->eventInput(['description' => [], '_csrf' => 'calendar-csrf']))->getStatusCode());
        self::assertSame([], $this->entries->between('2026-01-01', '2026-12-31'));
    }
}
