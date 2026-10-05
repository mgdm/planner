<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\AutomaticPlanningService;
use App\Service\Input;
use App\Service\FreezerInventoryService;
use App\Service\MealPlanService;
use App\Service\PlannerQueryService;
use App\Service\RecipeService;
use App\Service\ValidationException;
use App\Support\Calendar;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PlannerController
{
    public function __construct(private PlannerQueryService $planner, private MealPlanService $meals, private RecipeService $recipes, private FreezerInventoryService $freezer, private View $view, private AutomaticPlanningService $automatic) {}

    public function index(Request $request, Response $response): Response
    {
        try {
            $query = $request->getQueryParams();
            $generated = Input::integer($query['generated'] ?? null, 'generated', 0, true);
            return $this->view->render($response, 'planner/week.twig', [
                'week' => $this->planner->week($query['week'] ?? null),
                'generation' => $generated === null ? null : ['generated' => $generated],
                'has_recipes' => $this->recipes->search() !== [],
            ]);
        } catch (ValidationException $error) {
            return $this->view->render($response, 'planner/week.twig', ['week' => $this->planner->week(), 'has_recipes' => $this->recipes->search() !== [], 'errors' => $error->errors], 422);
        }
    }

    public function generate(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        try {
            return $this->view->render($response, 'planner/options.twig', ['preview' => $this->automatic->preview($input)]);
        } catch (ValidationException $error) {
            try {
                $week = $this->planner->week($input['week'] ?? null);
            } catch (ValidationException) {
                $week = $this->planner->week();
            }
            return $this->view->render($response, 'planner/week.twig', ['week' => $week, 'errors' => $error->errors], 422);
        }
    }

    public function apply(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        try {
            $result = $this->automatic->apply($input, $input['option'] ?? null, $input['fingerprint'] ?? '');
            return $this->view->redirect($response, '/planner?week=' . $result['week'] . '&generated=' . $result['generated']);
        } catch (ValidationException $error) {
            try {
                return $this->view->render($response, 'planner/options.twig', ['preview' => $this->automatic->preview($input), 'errors' => $error->errors], 422);
            } catch (ValidationException) {
                return $this->view->render($response, 'planner/week.twig', ['week' => $this->planner->week(), 'errors' => $error->errors], 422);
            }
        }
    }

    public function create(Request $request, Response $response): Response
    {
        try {
            return $this->form($response, $this->meals->new($request->getQueryParams()));
        } catch (ValidationException $error) {
            return $this->form($response, $this->meals->new([]), $error->errors, 422);
        }
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        return $this->form($response, $this->meals->get((int) $args['id']));
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        $id = isset($args['id']) ? (int) $args['id'] : null;
        $input = (array) $request->getParsedBody();
        if ($id !== null) {
            $this->meals->get($id);
        }
        try {
            $id = $this->meals->save($input, $id);
            return $this->back($response, $this->meals->get($id)['date']);
        } catch (ValidationException $error) {
            return $this->form($response, array_replace($input, ['id' => $id]), $error->errors, 422);
        }
    }

    public function lock(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        try {
            $date = $this->meals->setLocked($id, ((array) $request->getParsedBody())['locked'] ?? null);
            return $this->back($response, $date);
        } catch (ValidationException $error) {
            return $this->form($response, $this->meals->get($id), $error->errors, 422);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        try {
            return $this->back($response, $this->meals->delete($id));
        } catch (ValidationException $error) {
            return $this->form($response, $this->meals->get($id), $error->errors, 422);
        }
    }

    public function complete(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        try {
            return $this->back($response, $this->meals->complete($id, (array) $request->getParsedBody()));
        } catch (ValidationException $error) {
            return $this->form($response, $this->meals->get($id), $error->errors, 422);
        }
    }

    private function form(Response $response, array $entry, array $errors = [], int $status = 200): Response
    {
        $current = isset($entry['id']) ? $this->meals->get((int) $entry['id']) : null;
        $week = null;
        try {
            $week = $this->planner->week($current['date'] ?? $entry['date'] ?? null)['start'];
        } catch (ValidationException) {
            // Keep invalid submitted dates visible while returning to the current week on cancel.
        }
        return $this->view->render($response, 'planner/entry.twig', [
            'entry' => FormValues::scalars($entry), 'current' => $current,
            'protected' => (bool) ($current['locked'] ?? false),
            'recipes' => $this->recipes->search(), 'slots' => Calendar::SLOTS,
            'freezer_batches' => $this->freezer->all(),
            'week_start' => $week, 'errors' => $errors,
        ], $status);
    }

    private function back(Response $response, string $date): Response
    {
        return $this->view->redirect($response, '/planner?week=' . $this->planner->week($date)['start']);
    }
}
