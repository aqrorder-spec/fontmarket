<?php

declare(strict_types=1);

namespace Common\Http;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * PRD §11.3 error envelope: code, message, request_id, errors[].
 * No stack traces / SQL / secrets ever leave the server.
 */
final class ErrorResponse
{
    /**
     * @param list<array<string, string>> $fieldErrors [['field' =>, 'message' =>]]
     */
    public static function json(
        ResponseInterface $response,
        string $errorCode,
        string $message,
        int $status = 400,
        array $fieldErrors = [],
    ): ResponseInterface {
        return $response->setStatusCode($status)->setJSON([
            'error' => [
                'code'       => $errorCode,
                'message'    => $message,
                'request_id' => service('request')->getHeaderLine('X-Request-Id') ?: substr(md5(uniqid('', true)), 0, 12),
                'errors'     => $fieldErrors,
            ],
        ]);
    }
}
