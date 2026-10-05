<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\IngredientService;
use App\Service\ValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class IngredientController
{
    public function __construct(private IngredientService $ingredients, private View $view) {}

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'ingredients/index.twig', ['ingredients' => $this->ingredients->all()]);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->view->render($response, 'ingredients/show.twig', ['ingredient' => $this->ingredients->get((int) $args['id'])]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'ingredients/form.twig', ['ingredient' => ['perishability' => 'none'], 'categories' => $this->ingredients->categories()]);
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        return $this->view->render($response, 'ingredients/form.twig', ['ingredient' => $this->ingredients->get((int) $args['id']), 'categories' => $this->ingredients->categories()]);
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        $id = isset($args['id']) ? (int) $args['id'] : null;
        $input = (array) $request->getParsedBody();
        try {
            $id = $this->ingredients->save($input, $id);
            return $this->view->redirect($response, '/ingredients/' . $id);
        } catch (ValidationException $error) {
            return $this->view->render($response, 'ingredients/form.twig', ['ingredient' => FormValues::ingredient(array_replace($input, ['id' => $id])), 'categories' => $this->ingredients->categories(), 'errors' => $error->errors], 422);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        try {
            $this->ingredients->delete($id);
            return $this->view->redirect($response, '/ingredients');
        } catch (ValidationException $error) {
            return $this->view->render($response, 'ingredients/show.twig', ['ingredient' => $this->ingredients->get($id), 'errors' => $error->errors], 422);
        }
    }
}
