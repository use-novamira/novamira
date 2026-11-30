<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Novamira\OAuth\Bridge;

use Novamira\Vendor\Nyholm\Psr7\Factory\Psr17Factory;
use Novamira\Vendor\Nyholm\Psr7\ServerRequest;
use Novamira\Vendor\Nyholm\Psr7\Stream;
use Novamira\Vendor\Psr\Http\Message\ResponseInterface;
use Novamira\Vendor\Psr\Http\Message\ServerRequestInterface;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit();
}

function to_psr7(WP_REST_Request $req): ServerRequestInterface
{
    $headers = [];
    // @mago-expect analysis:mixed-assignment
    foreach ($req->get_headers() as $name => $values) {
        $headers[$name] = $values;
    }
    $psr = new ServerRequest($req->get_method(), rest_url($req->get_route()), $headers);
    $psr = $psr
        ->withQueryParams($req->get_query_params())
        ->withParsedBody($req->get_body_params())
        ->withCookieParams($_COOKIE);
    $body = $req->get_body();
    if ($body !== '') {
        $psr = $psr->withBody(Stream::create($body));
    }
    return $psr;
}

function from_psr7(ResponseInterface $resp): WP_REST_Response
{
    $body = (string) $resp->getBody();
    // @mago-expect analysis:mixed-assignment
    $data = json_decode($body, associative: true);
    if (!is_array($data)) {
        $data = ['raw' => $body];
    }
    $out = new WP_REST_Response($data, $resp->getStatusCode());
    foreach ($resp->getHeaders() as $name => $values) {
        $out->header((string) $name, implode(', ', $values));
    }
    return $out;
}

function new_psr7_response(): ResponseInterface
{
    return (new Psr17Factory())->createResponse(200);
}

/**
 * Build a minimal PSR-7 request from PHP superglobals.
 * Used in the Bearer middleware where WP_REST_Request is not available.
 */
function psr7_from_globals(): ServerRequestInterface
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $isHttps = ($_SERVER['HTTPS'] ?? '') !== '';
    $uri =
        ($isHttps ? 'https' : 'http')
        . '://'
        . ($_SERVER['HTTP_HOST'] ?? 'localhost')
        . ($_SERVER['REQUEST_URI'] ?? '/');

    $headers = [];
    foreach ($_SERVER as $key => $value) {
        if (!str_starts_with($key, 'HTTP_')) {
            continue;
        }
        if (!is_string($value)) {
            continue;
        }
        $name = str_replace(search: '_', replace: '-', subject: strtolower(substr(string: $key, offset: 5)));
        $headers[$name] = [$value];
    }

    return new ServerRequest($method, $uri, $headers);
}
