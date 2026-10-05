<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\PlannerSettingsService;
use App\Service\ValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PlannerSettingsController
{
    public function __construct(private PlannerSettingsService $settings, private View $view) {}

    public function edit(Request $request, Response $response): Response
    {
        return $this->form($response, $this->settings->get(), saved: ($request->getQueryParams()['saved'] ?? null) === '1');
    }

    public function save(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        try {
            $this->settings->save($input);
            return $this->view->redirect($response, '/settings/planner?saved=1');
        } catch (ValidationException $error) {
            return $this->form($response, FormValues::scalars($input), $error->errors, 422);
        }
    }

    private function form(Response $response, array $settings, array $errors = [], int $status = 200, bool $saved = false): Response
    {
        return $this->view->render($response, 'settings/planner.twig', [
            'settings' => $settings,
            'saved' => $saved,
            'errors' => $errors,
        ], $status);
    }
}
