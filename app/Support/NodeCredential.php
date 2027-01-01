<?php

namespace App\Support;

use Illuminate\Http\Request;

final class NodeCredential
{
    /**
     * Only the node read routes negotiate header auth. Never put the decoded
     * credential back into the request, where it could be forwarded or logged.
     */
    public static function validationInput(Request $request): array
    {
        $input = $request->all();
        if ($request->isMethod('GET') && $request->is(
            'api/v1/server/UniProxy/config', 'api/v1/server/UniProxy/user',
            'api/v2/server/config', 'api/v2/server/user'
        )) {
            $input['token'] = self::resolve($request->headers->all('authorization'), $input);
        }

        return $input;
    }

    /** @param list<string> $headers */
    public static function resolve(array $headers, array $params): ?string
    {
        if (!$headers) {
            return is_string($params['token'] ?? null) ? $params['token'] : null;
        }
        if (count($headers) !== 1 || array_key_exists('token', $params)
            || !preg_match('/\ABearer xbnode1\.([A-Za-z0-9_-]+)\z/', $headers[0], $matches)) {
            return null;
        }

        $token = base64_decode(strtr($matches[1], '-_', '+/'), true);
        if ($token === false || $token === '' || !mb_check_encoding($token, 'UTF-8')
            || rtrim(strtr(base64_encode($token), '+/', '-_'), '=') !== $matches[1]) {
            return null;
        }

        return $token;
    }
}
