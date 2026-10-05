<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\EventService;
use App\Service\PlannerQueryService;
use App\Service\ValidationException;
use App\Support\Calendar;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class EventController
{
    public function __construct(private PlannerQueryService $planner, private EventService $events, private View $view) {}

    public function create(Request $request, Response $response): Response
    {
        try {
            return $this->form($response, $this->events->new($request->getQueryParams()));
        } catch (ValidationException $error) {
            return $this->form($response, $this->events->new([]), $error->errors, 422);
        }
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        return $this->form($response, $this->events->get((int) $args['id']));
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        $id = isset($args['id']) ? (int) $args['id'] : null;
        $input = (array) $request->getParsedBody();
        if ($id !== null) {
            $this->events->get($id);
        }
        try {
            $id = $this->events->save($input, $id);
            return $this->back($response, $this->events->get($id)['date']);
        } catch (ValidationException $error) {
            return $this->form($response, array_replace($input, ['id' => $id]), $error->errors, 422);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        return $this->back($response, $this->events->delete((int) $args['id']));
    }

    private function form(Response $response, array $event, array $errors = [], int $status = 200): Response
    {
        $week = null;
        try {
            $week = $this->planner->week($event['date'] ?? null)['start'];
        } catch (ValidationException) {
        }
        return $this->view->render($response, 'planner/event.twig', [
            'event' => FormValues::scalars($event), 'slots' => Calendar::SLOTS, 'week_start' => $week, 'errors' => $errors,
        ], $status);
    }

    private function back(Response $response, string $date): Response
    {
        return $this->view->redirect($response, '/planner?week=' . $this->planner->week($date)['start']);
    }
}
