<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\PurchaseOptionService;
use App\Service\ValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseOptionController
{
    public function __construct(private PurchaseOptionService $options, private View $view) {}

    public function index(Request $request, Response $response, array $args): Response
    {
        return $this->render($response, (int) $args['ingredient']);
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        $ingredientId = (int) $args['ingredient'];
        $input = (array) $request->getParsedBody();
        try {
            $this->options->save($ingredientId, $input);
            return $this->view->redirect($response, "/ingredients/$ingredientId/purchase-options");
        } catch (ValidationException $error) {
            return $this->render($response, $ingredientId, FormValues::scalars($input), $error->errors, 422);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $ingredientId = (int) $args['ingredient'];
        $this->options->delete($ingredientId, (int) $args['id']);
        return $this->view->redirect($response, "/ingredients/$ingredientId/purchase-options");
    }

    private function render(Response $response, int $ingredientId, array $draft = [], array $errors = [], int $status = 200): Response
    {
        return $this->view->render($response, 'ingredients/purchase_options.twig', $this->options->forIngredient($ingredientId) + ['draft' => $draft, 'errors' => $errors], $status);
    }
}
