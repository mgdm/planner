<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\ShoppingListService;
use App\Service\PurchaseOptionService;
use App\Service\ValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ShoppingListController
{
    public function __construct(private ShoppingListService $shopping, private PurchaseOptionService $purchaseOptions, private View $view) {}

    public function index(Request $request, Response $response): Response
    {
        $input = $request->getQueryParams();
        try {
            $list = $this->shopping->generate($input);
            foreach ($list['groups'] as &$items) {
                foreach ($items as &$item) {
                    $item['purchase_suggestions'] = $this->purchaseOptions->suggestions($item);
                }
                unset($item);
            }
            unset($items);
            return $this->view->render($response, 'shopping/list.twig', ['list' => $list]);
        } catch (ValidationException $error) {
            return $this->view->render($response, 'shopping/list.twig', [
                'list' => ['start' => is_string($input['start'] ?? null) ? $input['start'] : '', 'end' => is_string($input['end'] ?? null) ? $input['end'] : '', 'include_optional' => false, 'groups' => [], 'item_count' => 0],
                'errors' => $error->errors,
            ], 422);
        }
    }
}
