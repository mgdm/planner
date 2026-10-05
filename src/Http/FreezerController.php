<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\FreezerInventoryService;
use App\Service\RecipeService;
use App\Service\ValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class FreezerController
{
    public function __construct(private FreezerInventoryService $freezer, private RecipeService $recipes, private View $view) {}

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'freezer/index.twig', ['batches' => $this->freezer->all()]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->form($response, $this->freezer->new($request->getQueryParams()));
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        return $this->form($response, $this->freezer->get((int) $args['id']));
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        $id = isset($args['id']) ? (int) $args['id'] : null;
        $input = (array) $request->getParsedBody();
        try {
            $this->freezer->save($input, $id);
            return $this->view->redirect($response, '/freezer');
        } catch (ValidationException $error) {
            $batch = FormValues::scalars($input) + ['id' => $id];
            if ($id !== null) {
                $batch = array_replace($this->freezer->get($id), $batch);
            }
            return $this->form($response, $batch, $error->errors, 422);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        try {
            $this->freezer->delete((int) $args['id']);
            return $this->view->redirect($response, '/freezer');
        } catch (ValidationException $error) {
            return $this->form($response, $this->freezer->get((int) $args['id']), $error->errors, 422);
        }
    }

    private function form(Response $response, array $batch, array $errors = [], int $status = 200): Response
    {
        return $this->view->render($response, 'freezer/form.twig', [
            'batch' => $batch, 'recipes' => $this->recipes->search(['freezable' => 1]), 'errors' => $errors,
        ], $status);
    }
}
