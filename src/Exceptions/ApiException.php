<?php

namespace Ferga\ZainCash\Exceptions;

use Illuminate\Http\Client\Response;

/**
 * ZainCash answered with an HTTP error or a body we could not read.
 *
 * The response object itself is not kept: it can carry the request, and
 * with it the access token.
 */
class ApiException extends ZainCashException
{
    /**
     * @param  array<array-key, mixed>|null  $body
     */
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $apiMessage = null,
        public readonly ?array $body = null,
    ) {
        parent::__construct($message, $httpStatus ?? 0);
    }

    public static function fromResponse(string $operation, Response $response, bool $keepBody = true): self
    {
        $body = $response->json();
        $body = is_array($body) ? $body : null;
        $apiMessage = null;

        foreach (['message', 'error_description', 'errorMessage', 'error', 'data.message'] as $key) {
            $value = data_get($body ?? [], $key);

            if (is_string($value) && $value !== '') {
                $apiMessage = $value;
                break;
            }
        }

        $message = "ZainCash {$operation} failed with HTTP {$response->status()}".($apiMessage ? ": {$apiMessage}" : '.');

        return new self($message, $response->status(), $apiMessage, $keepBody ? $body : null);
    }

    /**
     * ZainCash refused, giving its reason in the body of an HTTP 200 answer.
     *
     * @param  array<array-key, mixed>  $body
     */
    public static function refused(string $operation, Response $response, string $reason, array $body): self
    {
        return new self("ZainCash {$operation} refused: {$reason}", $response->status(), $reason, $body);
    }

    public static function unexpectedBody(string $operation, Response $response, string $missing, bool $keepBody = true): self
    {
        $body = $response->json();

        return new self(
            "ZainCash {$operation} answered without {$missing}. Check the field names in config('zaincash.fields').",
            $response->status(),
            null,
            $keepBody && is_array($body) ? $body : null,
        );
    }
}
