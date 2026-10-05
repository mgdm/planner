<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ResponseInterface;
use Twig\Environment;

final class View
{
    public function __construct(private Environment $twig) {}

    public function render(ResponseInterface $response, string $template, array $data = [], int $status = 200): ResponseInterface
    {
        $response->getBody()->write($this->twig->render($template, $data));
        return $response->withStatus($status)->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function redirect(ResponseInterface $response, string $location): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', $location);
    }
}
